<?php

namespace Tests\Feature\Company\S368c4;

use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Models\BotcakeChat;
use App\Models\UploadLog;
use App\Services\MetaAds\AdPages;
use App\Services\MetaAds\Sync;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Company\C368b\TwoCompanies;
use Tests\Feature\MetaAds\MetaAdsTestCase;

require_once __DIR__ . '/../../368b/C/TwoCompanies.php';

/**
 * Spec 368c amendments 2 and 4: the ads rows carry their Facebook page id and their company (the run's), and no ad row
 * is dropped. An upload row's page id is the file's Page ID, the ad's stored page id, or Meta's. A row of a page in the
 * company's page list takes the list's name; any other row takes an earlier row's name or "Page <page id>" and its page
 * is listed as "Page not in your page list". The sync does the same, and renames the rows of a page once it is added.
 * Page P1 (page id p1) is likha's, the server's default company; Page I1 (p2) is incepxion's.
 */
class AdPagesUploadTest extends MetaAdsTestCase
{
    use TwoCompanies;

    private const DAY = '2026-10-20';

    private const HEADERS = ['Day', 'Ad ID', 'Account ID', 'Campaign ID', 'Ad set ID', 'Page name', 'Page ID', 'Campaign name', 'Ad set name',
        'Amount spent (PHP)', 'Impressions', 'Results', 'Result type', 'Link clicks', '3-second video plays', 'ThruPlays', 'Video plays at 50%'];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_11_369450_add_page_id_and_host_scope_to_ad_tables.php',
        ]]);
        Schema::table('upload_logs', fn (Blueprint $t) => $t->string('host_scope', 20)->nullable()); // spec 368c (#7)
        $this->pageSetting('Page I1', 'p2');
        Cache::flush();
        AdPages::flush();
    }

    /** One ads upload by $userId (as the company it runs for). $rows: [ad, page name, page id]. */
    private function upload(array $rows, ?int $userId = null, ?string $co = null): UploadLog
    {
        Storage::fake('local');
        $path = 'uploads/ads_manager_reports/t.xlsx';
        Storage::disk('local')->makeDirectory('uploads/ads_manager_reports');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile(Storage::disk('local')->path($path));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(self::HEADERS));
        foreach ($rows as [$ad, $page, $pageId]) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([self::DAY, $ad, '111', 'c-' . $ad, 'as-' . $ad, $page, $pageId, 'Camp', 'Adset',
                '100', '1500', '12', 'Messaging conversations started', '33', '', '', '']));
        }
        $writer->close();
        $work = function () use ($path, $userId) {
            $log = UploadLog::create(['type' => 'ads_manager_reports', 'disk' => 'local', 'path' => $path, 'original_name' => 't.xlsx',
                'status' => 'queued', 'user_id' => $userId]);
            (new ProcessAdsManagerReportsUpload($path, $userId, $log->id))->handle();

            return UploadLog::withoutGlobalScopes()->find($log->id);
        };

        return $co === null ? $work() : Company::as($co, $work);
    }

    public function test_S1_one_company_a_row_of_a_page_not_in_the_page_list_is_saved_with_its_page_id_and_listed(): void
    {
        $log = $this->upload([
            ['a1', 'Page P1', 'p1'],           // a page of the list
            ['a2', 'Juan Dela Cruz', ''],      // no page id in the file, none stored, no Meta connection
            ['a3', 'Other Page', 'p9'],        // a page id that is not in the page list
            ['a4', 'Other Page', 'p9'],
        ]);

        $this->assertSame('done', $log->status, (string) $log->error_message);
        $rows = DB::table('ads_manager_reports')->orderBy('ad_id')->get(['ad_id', 'page_id', 'page_name', 'host_scope'])->map(fn ($r) => array_values((array) $r))->all();
        // Release review: a page not in the list keeps the file's own Page Name (before the "Page <id>" placeholder).
        $this->assertSame([
            ['a1', 'p1', 'Page P1', null],
            ['a2', null, AdPages::NO_PAGE_ID_NAME, null], // no page id: the marker stays (Pages without a page ID)
            ['a3', 'p9', 'Other Page', null],
            ['a4', 'p9', 'Other Page', null],
        ], $rows, 'every row is saved, as the default company (NULL)');
        $this->assertSame(0, (int) $log->error_rows);
        $this->assertSame([
            ['page_id' => null, 'page_name' => AdPages::NO_PAGE_ID_NAME, 'rows' => 1, 'ads' => 1, 'not_asked' => true], // spec 373: its ad count; no Meta connection, so not asked
            ['page_id' => 'p9', 'page_name' => 'Other Page', 'rows' => 2],
        ], $log->protected_details['missing_pages']);
        // The creative and the catalog row of each ad carry its page id.
        $this->assertSame('p1', DB::table('ad_campaign_creatives')->where('ad_id', 'a1')->value('page_id'));
        $this->assertSame('p9', DB::table('ad_catalog')->where('ad_id', 'a3')->value('page_id'));
        $this->assertTrue(DB::table('ad_campaign_creatives')->where('ad_id', 'a2')->exists());
    }

    public function test_S1_a_row_of_a_page_not_in_the_list_borrows_the_name_of_an_earlier_row_of_its_ad(): void
    {
        DB::table('ads_manager_reports')->insert(['day' => '2026-10-01', 'ad_id' => 'a3', 'campaign_id' => 'c-a3', 'ad_set_id' => 'as-a3',
            'page_name' => 'Old Page', 'amount_spent_php' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $log = $this->upload([['a3', 'Other Page', 'p9']]);

        $this->assertSame('Old Page', DB::table('ads_manager_reports')->where('day', self::DAY)->where('ad_id', 'a3')->value('page_name'));
        $this->assertSame([['page_id' => 'p9', 'page_name' => 'Old Page', 'rows' => 1]], $log->protected_details['missing_pages']);
    }

    /**
     * Release review: a row's page name is the page list's name, else an earlier row of the same ad, else the file's own
     * Page Name, else the placeholder ("Page <id>", or "Page (no page id)").
     */
    public function test_S1_the_page_name_order_list_then_earlier_row_then_the_files_name_then_the_placeholder(): void
    {
        DB::table('ads_manager_reports')->insert(['day' => '2026-10-01', 'ad_id' => 'a8', 'campaign_id' => 'c-a8', 'ad_set_id' => 'as-a8',
            'page_name' => 'Old Page', 'amount_spent_php' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->upload([
            ['a1', 'Renamed In File', 'p1'],   // in the page list: the list's name
            ['a8', 'File Page 8', 'p6'],       // an earlier row of the ad: its name
            ['a5', 'File Page', 'p7'],         // the file's own Page Name
            ['a6', '', 'p8'],                  // no name in the file: the placeholder
            ['a7', 'File Page 7', ''],         // no page id: "Page (no page id)" even with a name in the file
        ]);

        $this->assertSame([
            'a1' => 'Page P1', 'a5' => 'File Page', 'a6' => 'Page p8', 'a7' => AdPages::NO_PAGE_ID_NAME, 'a8' => 'Old Page',
        ], DB::table('ads_manager_reports')->where('day', self::DAY)->orderBy('ad_id')->pluck('page_name', 'ad_id')->all());
    }

    public function test_S1_the_upload_screen_lists_each_missing_page_with_its_row_count(): void
    {
        $user = $this->user('CEO', 'ceo@example.test');
        $this->upload([['a2', 'Juan Dela Cruz', ''], ['a3', 'Other Page', 'p9'], ['a4', 'Other Page', 'p9']], $user->id);

        $html = $this->actingAs($user)->get('/ads_manager/report')->assertOk()->getContent();
        // Spec 373: "add it in page settings" only for the page id; the row without one has its own line.
        $this->assertStringContainsString('Page not in your page list: add it in page settings (1)', $html);
        $this->assertStringContainsString('page p9 · saved as "Other Page": 2 rows', $html);
        $this->assertStringContainsString(AdPages::NOT_ASKED . ': 1 ad, 1 row (saved under: ' . AdPages::NO_PAGE_ID_NAME . ')', $html); // no Meta connection
        $json = $this->actingAs($user)->getJson('/ads_manager/report/status')->assertOk()->json('logs');
        $this->assertSame(2, $json[0]['missing_pages']);
    }
    public function test_S1_a_row_without_a_page_id_in_the_file_resolves_through_its_ad(): void
    {
        DB::table('ad_catalog')->insert(['ad_id' => 'a1', 'page_id' => 'p1', 'first_started' => '2026-10-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ad_campaign_creatives')->insert(['ad_id' => 'a2', 'campaign_id' => 'c-a2', 'page_id' => 'p1', 'created_at' => now(), 'updated_at' => now()]);
        $this->upload([['a1', 'Page P1', ''], ['a2', 'Page P1', '']]);

        $this->assertSame(['a1' => 'p1', 'a2' => 'p1'], DB::table('ads_manager_reports')->orderBy('ad_id')->pluck('page_id', 'ad_id')->all());
    }

    public function test_S1_an_unknown_ad_is_asked_of_meta_with_the_companys_connection(): void
    {
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $asked = [];
        // Spec 373b: the lookup is one Graph batch call (Meta v26+ refuses the ids parameter); $asked keeps the ad ids
        // of each call, joined by commas, as before.
        $answers = ['1001' => ['id' => '1001', 'creative' => ['object_story_spec' => ['page_id' => 'p1']]],
            '1002' => ['id' => '1002', 'creative' => ['effective_object_story_id' => 'p2_55']]];
        Http::fake(function (Request $req) use (&$asked, $answers) {
            $calls = $req->method() === 'POST' ? (array) json_decode((string) ($req->data()['batch'] ?? '[]'), true) : [];
            $ids = array_map(fn ($c) => (string) parse_url((string) ($c['relative_url'] ?? ''), PHP_URL_PATH), $calls);
            $asked[] = implode(',', $ids);

            return Http::response(array_map(fn ($id) => ['code' => 200, 'body' => json_encode($answers[$id] ?? ['id' => $id])], $ids));
        });
        $this->upload([['1001', 'Page P1', ''], ['1002', 'Page P1', '']]);

        $this->assertSame(['1001,1002'], $asked);
        // 1001 is a page of the list; 1002's page (p2) is a page with no company row on a one-company server, so it is
        // in the list too (every page is the default company's).
        $this->assertSame(['1001' => 'p1', '1002' => 'p2'], DB::table('ads_manager_reports')->orderBy('ad_id')->pluck('page_id', 'ad_id')->all());
    }

    public function test_S2_two_companies_every_row_carries_the_uploaders_company_and_another_companys_page_is_listed(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $ivy = $this->user('Marketing', 'ivy@example.test');
        $this->userCompany($ivy->id, 'incepxion');
        Cache::flush();

        $log = $this->upload([['a1', 'Page P1', 'p1'], ['a2', 'Page I1', 'p2']], $ivy->id, 'incepxion');

        $rows = DB::table('ads_manager_reports')->orderBy('ad_id')->get(['ad_id', 'page_id', 'page_name', 'host_scope'])->map(fn ($r) => array_values((array) $r))->all();
        // likha's page name is never given to incepxion's row: it is not in incepxion's page list.
        $this->assertSame([['a1', 'p1', 'Page p1', 'incepxion'], ['a2', 'p2', 'Page I1', 'incepxion']], $rows);
        $this->assertSame('incepxion', DB::table('ad_campaign_creatives')->where('ad_id', 'a2')->value('host_scope'));
        $this->assertSame('incepxion', DB::table('ad_catalog')->where('ad_id', 'a1')->value('host_scope'));
        $this->assertSame([['page_id' => 'p1', 'page_name' => 'Page p1', 'rows' => 1]], $log->protected_details['missing_pages']);

        // The default company's upload writes no company (NULL = the server's own), as before; an earlier row of the
        // same ad of another company lends no name.
        $this->upload([['a5', 'Page I1', 'p2']], null, 'likha');
        $this->assertSame([null, 'p2', 'Page p2'], array_values((array) DB::table('ads_manager_reports')->where('ad_id', 'a5')->first(['host_scope', 'page_id', 'page_name'])));
    }
    public function test_S3_the_sync_stores_the_page_id_of_each_ad(): void
    {
        $importer = new ProcessAdsManagerReportsUpload('');
        $importer->importRows([['day' => self::DAY, 'ad_id' => 'a1', 'page_name' => 'Page P1', 'page_id' => 'p1', 'amount_spent_php' => 50.0]]);

        $this->assertSame('p1', DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('page_id'));
        $this->assertSame('p1', DB::table('ad_catalog')->where('ad_id', 'a1')->value('page_id'));
    }

    public function test_S4_migration_adds_both_columns_instant_and_is_safe_to_rerun(): void
    {
        $m = require base_path('database/migrations/2026_12_11_369450_add_page_id_and_host_scope_to_ad_tables.php');
        $this->assertSame('ALTER TABLE `ads_manager_reports` ADD COLUMN `page_id` VARCHAR(32) NULL, ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT',
            $m->addSql('ads_manager_reports', ['page_id', 'host_scope']));
        $this->assertSame('ALTER TABLE `ad_catalog` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addSql('ad_catalog', ['host_scope']));
        $m->up(); // the columns are there: nothing to do
        foreach ($m::TABLES as $t) {
            $this->assertTrue(Schema::hasColumn($t, 'page_id') && Schema::hasColumn($t, 'host_scope'), $t);
        }
    }

    public function test_S3_the_sync_saves_an_ad_of_a_page_not_in_the_list_with_its_page_id_and_lists_it(): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->actingAs($ana);
        $this->fakeGraph(['111' => [self::insight('111', 'a1', self::DAY, 10), self::insight('111', 'a9', self::DAY, 20)]],
            ['111' => [self::adDetail('a1'), self::adDetail('a9', ['creative' => ['object_story_spec' => ['page_id' => 'p9']]])]]);

        $this->post('/ads_manager/meta/sync', ['from' => self::DAY, 'to' => self::DAY])->assertRedirect('/ads_manager/report');

        $rows = DB::table('ads_manager_reports')->orderBy('ad_id')->get(['ad_id', 'page_id', 'page_name', 'host_scope', 'amount_spent_php'])
            ->map(fn ($r) => [$r->ad_id, $r->page_id, $r->page_name, $r->host_scope, (float) $r->amount_spent_php])->all();
        $this->assertSame([['a1', 'p1', 'Page P1', null, 10.0], ['a9', 'p9', 'Page p9', null, 20.0]], $rows, 'the spend of a9 is not dropped');
        $log = UploadLog::where('type', Sync::LOG_TYPE)->orderByDesc('id')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertSame(AdPages::MISSING . ': page p9 (saved as "Page p9"), 1 row', $log->error_message);
        $this->assertStringNotContainsString('No page name', (string) $log->error_message);
    }

    public function test_S3_two_companies_the_sync_saves_the_rows_as_its_company_whatever_their_page(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        Cache::flush();
        $importer = new ProcessAdsManagerReportsUpload('');
        Company::as('incepxion', fn () => $importer->importRows(AdPages::name([
            ['day' => self::DAY, 'ad_id' => 'a1', 'page_id' => 'p1', 'amount_spent_php' => 5.0],
            ['day' => self::DAY, 'ad_id' => 'a2', 'page_id' => 'p2', 'amount_spent_php' => 6.0],
        ])[0]));

        $rows = DB::table('ads_manager_reports')->orderBy('ad_id')->get(['ad_id', 'page_name', 'host_scope'])->map(fn ($r) => array_values((array) $r))->all();
        $this->assertSame([['a1', 'Page p1', 'incepxion'], ['a2', 'Page I1', 'incepxion']], $rows);
    }

    public function test_S3_after_the_page_is_added_the_next_sync_renames_its_rows_of_the_last_60_days(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-25 10:00', 'Asia/Manila'));
        $this->upload([['a3', 'Other Page', 'p9']]);                                       // 2026-10-20: Page p9
        $old = ['day' => '2026-08-01', 'ad_id' => 'a3', 'campaign_id' => 'c-a3', 'ad_set_id' => 'as-a3', 'page_id' => 'p9',
            'page_name' => 'Page p9', 'amount_spent_php' => 5, 'created_at' => now(), 'updated_at' => now()];
        DB::table('ads_manager_reports')->insert($old);                                     // older than 60 days
        $this->assertSame(0, AdPages::renameListed(), 'the first run notes the page list');

        $this->pageSetting('Page Nine', 'p9');
        BotcakeChat::forgetPageMap(); // the page list is cached; a page settings save clears it
        $this->assertSame(1, AdPages::renameListed());

        $this->assertSame('Page Nine', DB::table('ads_manager_reports')->where('day', self::DAY)->value('page_name'));
        $this->assertSame('Page p9', DB::table('ads_manager_reports')->where('day', '2026-08-01')->value('page_name'), 'older rows are left');
        $this->assertSame('Page Nine', DB::table('ad_catalog')->where('ad_id', 'a3')->value('page_name'));
        $this->assertSame('Page Nine', DB::table('ad_campaign_creatives')->where('ad_id', 'a3')->value('page_name'));
        $this->assertSame(0, AdPages::renameListed(), 'only pages added since the last run');

        // A new upload of the same ad now takes the list's name and lists nothing.
        $log = $this->upload([['a3', 'Other Page', 'p9']]);
        $this->assertArrayNotHasKey('missing_pages', (array) $log->protected_details);
    }

    public function test_S3_two_companies_the_rename_touches_only_the_companys_rows(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-25 10:00', 'Asia/Manila'));
        foreach ([['a1', null], ['a2', 'incepxion']] as [$ad, $host]) {
            DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'ad_id' => $ad, 'campaign_id' => 'c-' . $ad, 'ad_set_id' => 'as-' . $ad,
                'page_id' => 'p9', 'page_name' => 'Page p9', 'host_scope' => $host, 'amount_spent_php' => 5, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::flush();
        AdPages::renameListed('likha');
        AdPages::renameListed('incepxion');

        $this->pageSetting('Page Nine', 'p9');
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion', 'Page Nine' => 'likha']);
        Cache::flush();
        $this->assertSame(1, AdPages::renameListed('likha'));
        $this->assertSame(0, AdPages::renameListed('incepxion'));
        $this->assertSame(['a1' => 'Page Nine', 'a2' => 'Page p9'], DB::table('ads_manager_reports')->orderBy('ad_id')->pluck('page_name', 'ad_id')->all());
    }

    public function test_S3_the_missing_pages_of_the_last_60_days_for_the_owner_page(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-25 10:00', 'Asia/Manila'));
        $this->upload([['a1', 'Page P1', 'p1'], ['a2', 'Juan Dela Cruz', ''], ['a3', 'Other Page', 'p9'], ['a4', 'Other Page', 'p9']]);
        DB::table('ads_manager_reports')->insert(['day' => '2026-10-19', 'ad_id' => 'old', 'campaign_id' => 'c', 'ad_set_id' => 'as',
            'page_name' => 'Before page ids', 'amount_spent_php' => 7, 'created_at' => now(), 'updated_at' => now()]); // NULL page id, a real name

        $this->assertSame([
            ['page_id' => 'p9', 'page_name' => 'Other Page', 'rows' => 2, 'spend' => 200.0, 'last_day' => '2026-10-20'],
            ['page_id' => null, 'page_name' => AdPages::NO_PAGE_ID_NAME, 'rows' => 1, 'spend' => 100.0, 'last_day' => '2026-10-20'],
        ], AdPages::missingPages());

        $this->pageSetting('Page Nine', 'p9');
        BotcakeChat::forgetPageMap();
        AdPages::renameListed();
        $this->assertSame([null], array_column(AdPages::missingPages(), 'page_id'), 'listed until the page is added');
    }
    public function test_S4_one_company_the_rename_and_the_missing_pages_add_no_company_sql(): void
    {
        $this->pageSetting('Page Nine', 'p9');
        $sql = $this->sqlOf(fn () => [AdPages::renameListed(), AdPages::missingPages()]);
        $this->assertNoCompanySql($sql);
    }

    public function test_S4_one_company_the_upload_adds_no_company_sql(): void
    {
        $sql = $this->sqlOf(fn () => $this->upload([['a1', 'Page P1', 'p1']]));
        $this->assertNoCompanySql(array_values(array_filter($sql, fn ($s) => !str_contains($s, 'from "upload_logs"') && !str_contains($s, 'into "upload_logs"'))));
    }
}

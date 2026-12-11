<?php

namespace Tests\Feature\Company\S368c4;

use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Models\UploadLog;
use App\Services\MetaAds\AdPages;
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
 * Spec 368c amendment 2: the ads rows carry their Facebook page id and their company, and every row of an ads upload
 * must resolve to a page id of the uploader's company's page list (the file's Page ID, the ad's stored page id, or
 * Meta's). Unresolved rows are not saved and are listed on the upload log. Page P1 (page id p1) is likha's, the server's
 * default company; Page I1 (p2) is incepxion's.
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

    public function test_S1_one_company_a_row_without_a_page_id_of_the_page_list_is_not_saved_and_is_listed(): void
    {
        $log = $this->upload([
            ['a1', 'Page P1', 'p1'],           // resolves: saved
            ['a2', 'Juan Dela Cruz', ''],      // no page id in the file, none stored, no Meta connection
            ['a3', 'Other Page', 'p9'],        // a page id that is not in the page list
        ]);

        $this->assertSame("done", $log->status, (string) $log->error_message);
        $this->assertSame(['a1'], DB::table('ads_manager_reports')->pluck('ad_id')->all());
        $this->assertSame('p1', DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('page_id'));
        $this->assertNull(DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('host_scope')); // the default company
        $this->assertSame(2, (int) $log->error_rows);
        $un = $log->protected_details['unresolved'];
        $this->assertSame(2, $un['count']);
        $this->assertSame([['a2', 'Juan Dela Cruz', AdPages::NO_PAGE_ID], ['a3', 'Other Page', AdPages::NOT_IN_LIST]],
            array_map(fn ($r) => [$r['ad_id'], $r['page_name'], $r['reason']], $un['rows']));
        // The creative and the catalog row of the saved ad carry its page id.
        $this->assertSame('p1', DB::table('ad_campaign_creatives')->where('ad_id', 'a1')->value('page_id'));
        $this->assertSame('p1', DB::table('ad_catalog')->where('ad_id', 'a1')->value('page_id'));
        $this->assertFalse(DB::table('ad_campaign_creatives')->where('ad_id', 'a2')->exists());
    }

    public function test_S1_the_upload_screen_lists_the_rows_not_saved_with_their_reason(): void
    {
        $user = $this->user('CEO', 'ceo@example.test');
        $this->upload([['a2', 'Juan Dela Cruz', ''], ['a3', 'Other Page', 'p9']], $user->id);

        $html = $this->actingAs($user)->get('/ads_manager/report')->assertOk()->getContent();
        $this->assertStringContainsString('2 rows not saved: no page from your page list', $html);
        $this->assertStringContainsString('Juan Dela Cruz · ad a2', $html);
        $this->assertStringContainsString(AdPages::NO_PAGE_ID, $html);
        $this->assertStringContainsString('page p9: ' . AdPages::NOT_IN_LIST, $html);
        $json = $this->actingAs($user)->getJson('/ads_manager/report/status')->assertOk()->json('logs');
        $this->assertSame(2, $json[0]['unresolved']);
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
        Http::fake(function (Request $req) use (&$asked) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $asked[] = $q['ids'] ?? '';

            return Http::response(['1001' => ['id' => '1001', 'creative' => ['object_story_spec' => ['page_id' => 'p1']]],
                '1002' => ['id' => '1002', 'creative' => ['effective_object_story_id' => 'p2_55']]]);
        });
        $this->upload([['1001', 'Page P1', ''], ['1002', 'Page P1', '']]);

        $this->assertSame(['1001,1002'], $asked);
        // 1001 is a page of the list; 1002's page (p2) is a page with no company row on a one-company server, so it is
        // in the list too (every page is the default company's).
        $this->assertSame(['1001' => 'p1', '1002' => 'p2'], DB::table('ads_manager_reports')->orderBy('ad_id')->pluck('page_id', 'ad_id')->all());
    }

    public function test_S2_two_companies_a_row_resolves_only_to_the_uploaders_pages_and_carries_its_company(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $ivy = $this->user('Marketing', 'ivy@example.test');
        $this->userCompany($ivy->id, 'incepxion');
        Cache::flush();

        $log = $this->upload([['a1', 'Page P1', 'p1'], ['a2', 'Page I1', 'p2']], $ivy->id, 'incepxion');

        $this->assertSame(['a2'], DB::table('ads_manager_reports')->pluck('ad_id')->all());
        $this->assertSame(['p2', 'incepxion'], array_values((array) DB::table('ads_manager_reports')->where('ad_id', 'a2')->first(['page_id', 'host_scope'])));
        $this->assertSame('incepxion', DB::table('ad_campaign_creatives')->where('ad_id', 'a2')->value('host_scope'));
        $this->assertSame('incepxion', DB::table('ad_catalog')->where('ad_id', 'a2')->value('host_scope'));
        $this->assertSame([['a1', AdPages::NOT_IN_LIST]], array_map(fn ($r) => [$r['ad_id'], $r['reason']], $log->protected_details['unresolved']['rows']));

        // The default company's upload writes no company (NULL = the server's own), as before.
        $this->upload([['a1', 'Page P1', 'p1']], null, 'likha');
        $this->assertNull(DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('host_scope'));
        $this->assertSame('p1', DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('page_id'));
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

    public function test_S4_one_company_the_upload_adds_no_company_sql(): void
    {
        $sql = $this->sqlOf(fn () => $this->upload([['a1', 'Page P1', 'p1']]));
        $this->assertNoCompanySql(array_values(array_filter($sql, fn ($s) => !str_contains($s, 'from "upload_logs"') && !str_contains($s, 'into "upload_logs"'))));
    }
}

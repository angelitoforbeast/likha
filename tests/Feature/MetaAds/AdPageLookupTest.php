<?php

namespace Tests\Feature\MetaAds;

use App\Models\UploadLog;
use App\Services\MetaAds\AdPages;
use App\Services\MetaAds\Connections;
use App\Services\MetaAds\Graph;
use App\Services\MetaAds\Sync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\C368b\TwoCompanies;

require_once __DIR__ . '/../Company/368b/C/TwoCompanies.php';

/**
 * Spec 373: the Meta sync finds the page id of an ad it has no detail for (an archived ad: Meta's ads list leaves it
 * out) the way a file upload does: the ad's stored page id (ad_catalog, ad_campaign_creatives), else Meta's answer for
 * the ad, asked once per run. The run log names each page on its own line; "add it in page settings" is said only for a
 * page id not in the page list. ads:fill-page-ids fills the old rows (dry run unless --apply). Fake Graph only.
 * Page P1 (page id p1) is in the page list.
 */
class AdPageLookupTest extends MetaAdsTestCase
{
    use TwoCompanies;

    private const DAY = '2026-12-10';

    /** @var list<array{ids: string, token: string}> the page lookups asked of the fake Meta */
    private array $lookups = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_11_369450_add_page_id_and_host_scope_to_ad_tables.php',
        ]]);
        Schema::table('upload_logs', fn (Blueprint $t) => $t->string('host_scope', 20)->nullable());
        Cache::flush();
        AdPages::flush();
        Sync::setWriteMode(true);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-13 10:00', 'Asia/Manila'));
    }

    /** @var int requests that still used the `?ids=` lookup (spec 373b: Meta v26+ refuses it) */
    private int $idsRequests = 0;

    /** @var list<array{method: string, form: array}> every page-lookup request, as sent */
    private array $lookupRequests = [];

    /** @var list<string|null> the `fields` of every batch sub-request */
    private array $batchFields = [];

    /**
     * The fake Graph: $insights / $ads per account (the ads list answers only the ads given, as Meta leaves archived
     * ads out), and the page lookup answers $pages (ad id => page id); an ad not in $pages has no page.
     * Spec 373b: the lookup is a batch POST to the Graph root (`batch=[{method, relative_url: "<ad>?fields=..."}]`),
     * recorded in $lookups as before (the ad ids joined by commas, and the token). The old `?ids=` lookup is refused
     * with error 100, as Meta v26+ refuses it. $lookupError answers the whole batch call; $subError(ad, token) may
     * answer one sub-request with [error, http code].
     */
    private function fake(array $insights, array $ads, array $pages, ?array $lookupError = null, ?\Closure $subError = null): void
    {
        Http::fake(function (Request $req) use ($insights, $ads, $pages, $lookupError, $subError) {
            $path = trim(preg_replace('#^/v25\.0#', '', (string) parse_url($req->url(), PHP_URL_PATH)), '/');
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $token = trim(str_replace('Bearer', '', $req->header('Authorization')[0] ?? ''));
            if (preg_match('#^act_(\d+)/insights$#', $path, $m)) return Http::response(['data' => $insights[$m[1]] ?? []]);
            if (preg_match('#^act_(\d+)/ads$#', $path, $m)) return Http::response(['data' => $ads[$m[1]] ?? []]);
            if ($path === '' && isset($q['ids'])) {
                $this->idsRequests++;
                $this->lookupRequests[] = ['method' => $req->method(), 'form' => $q];

                return Http::response(['error' => ['message' => 'The ids query parameter is deprecated in v26.0+.', 'type' => 'OAuthException', 'code' => 100]], 400);
            }
            if ($path === '' && $req->method() === 'POST' && isset($req->data()['batch'])) {
                $this->lookupRequests[] = ['method' => 'POST', 'form' => $req->data()];
                $ids = [];
                foreach ((array) json_decode((string) $req->data()['batch'], true) as $call) {
                    $u = parse_url((string) ($call['relative_url'] ?? ''));
                    parse_str((string) ($u['query'] ?? ''), $cq);
                    $ids[] = (string) ($u['path'] ?? '');
                    $this->batchFields[] = $cq['fields'] ?? null;
                }
                $this->lookups[] = ['ids' => implode(',', $ids), 'token' => $token];
                if ($lookupError !== null) return Http::response($lookupError[0], $lookupError[1]);
                $out = [];
                foreach ($ids as $id) {
                    // Spec 374: false = no sub-response at all (null), as Meta answers a sub-request that timed out.
                    if ($subError !== null && ($err = $subError($id, $token)) === false) {
                        $out[] = null;
                        continue;
                    }
                    if ($subError !== null && $err !== null) {
                        $out[] = ['code' => $err[1], 'body' => json_encode(['error' => $err[0]])];
                        continue;
                    }
                    $out[] = ['code' => 200, 'body' => json_encode(['id' => $id] + (isset($pages[$id])
                        ? ['creative' => ['id' => 'cr' . $id, 'actor_id' => $pages[$id]]] : ['creative' => ['id' => 'cr' . $id]]))];
                }

                return Http::response($out);
            }

            return Http::response(['error' => ['message' => 'unexpected ' . $path, 'code' => 100]], 400);
        });
    }

    private function sync(string $from = self::DAY, string $to = self::DAY): UploadLog
    {
        $log = app(Sync::class)->run(Sync::startLog($from, $to, null), $from, $to);

        return UploadLog::withoutGlobalScopes()->find($log->id);
    }

    private function report(string $day, string $ad, ?string $pageId, string $name, ?string $host = null): int
    {
        return DB::table('ads_manager_reports')->insertGetId(['day' => $day, 'ad_id' => $ad, 'campaign_id' => 'c' . $ad, 'ad_set_id' => 'as' . $ad,
            'page_id' => $pageId, 'page_name' => $name, 'host_scope' => $host, 'amount_spent_php' => 10,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    }

    /** @return array<string, ?string> ad id => page id of the report rows of $day */
    private function pageIds(string $day = self::DAY): array
    {
        return DB::table('ads_manager_reports')->where('day', $day)->orderBy('ad_id')->pluck('page_id', 'ad_id')->all();
    }

    public function test_the_sync_asks_meta_for_the_page_of_an_archived_ad_and_saves_it(): void
    {
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        // 1007 is archived: it has insights, but Meta's ads list leaves it out, so the sync has no detail for it.
        $this->fake(['111' => [self::insight('111', '1001', self::DAY, 10), self::insight('111', '1007', self::DAY, 20)]],
            ['111' => [self::adDetail('1001')]], ['1007' => 'p1']);

        $log = $this->sync();

        $this->assertSame(['1001' => 'p1', '1007' => 'p1'], $this->pageIds());
        $this->assertSame('Page P1', DB::table('ads_manager_reports')->where('ad_id', '1007')->value('page_name'));
        $this->assertSame('p1', DB::table('ad_catalog')->where('ad_id', '1007')->value('page_id'));
        $this->assertSame('p1', DB::table('ad_campaign_creatives')->where('ad_id', '1007')->value('page_id'));
        $this->assertSame([['ids' => '1007', 'token' => self::TOKEN_ANA]], $this->lookups, 'only the ad without a page id is asked');
        $this->assertSame('done', $log->status);
        $this->assertNull($log->error_message, 'the page is in the page list: nothing to report');
    }

    public function test_the_sync_takes_the_stored_page_id_of_the_ad_before_asking_meta(): void
    {
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        // The ad's catalog row has its page id (written while the ad was still listed); its account is not there.
        DB::table('ad_catalog')->insert(['ad_id' => '1008', 'page_id' => 'p1', 'account_id' => null, 'first_started' => '2026-12-01',
            'created_at' => now(), 'updated_at' => now()]);
        $this->fake(['111' => [self::insight('111', '1008', self::DAY, 10)]], ['111' => []], []);

        $this->sync();

        $this->assertSame(['1008' => 'p1'], $this->pageIds());
        $this->assertSame([], $this->lookups, 'the stored page id needs no Meta call');
    }

    public function test_each_ad_without_a_page_id_is_asked_once_per_run(): void
    {
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fake(['111' => [self::insight('111', '1007', self::DAY, 10)]], ['111' => []], []); // Meta has no page for it

        $this->sync('2026-12-09', self::DAY);

        $this->assertCount(1, $this->lookups, 'two days, one lookup');
        $this->assertSame(1, DB::table('ads_manager_reports')->whereNull('page_id')->count(), 'the row is still saved');
    }

    public function test_the_run_log_names_each_page_and_never_pools_the_rows_without_a_page_id(): void
    {
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->report('2026-12-01', '1007', null, 'Nadine Quijano');
        $this->report('2026-12-01', '1009', null, 'Other Name');
        $this->fake(['111' => [
            self::insight('111', '1007', self::DAY, 10),
            self::insight('111', '1009', self::DAY, 10),
            self::insight('111', '1010', self::DAY, 10),
            self::insight('111', '1011', self::DAY, 10),
        ]], ['111' => [self::adDetail('1011', ['creative' => ['object_story_spec' => ['page_id' => 'p9']]])]], []);

        $log = $this->sync();

        $this->assertSame(implode("\n", [
            AdPages::MISSING . ': page p9 (saved as "Page p9"), 1 row',
            'No page id from Meta: 3 ads, 3 rows (saved under: Nadine Quijano, Other Name, ' . AdPages::NO_PAGE_ID_NAME . ')',
        ]), $log->error_message);
        $this->assertStringNotContainsString('settings: no page id', (string) $log->error_message);
    }

    public function test_only_a_page_id_not_in_the_list_says_add_it_in_page_settings(): void
    {
        $this->assertSame([AdPages::MISSING . ': page p9 (saved as "Page p9"), 2 rows'],
            AdPages::lines([['page_id' => 'p9', 'page_name' => 'Page p9', 'rows' => 2]]));
        $lines = AdPages::lines(AdPages::name([
            ['ad_id' => '1', 'page_id' => null], ['ad_id' => '1', 'page_id' => null], ['ad_id' => '2', 'page_id' => ''],
        ])[1]);
        $this->assertSame(['No page id from Meta: 2 ads, 3 rows (saved under: ' . AdPages::NO_PAGE_ID_NAME . ')'], $lines);
    }

    public function test_pages_without_a_page_id_lists_one_entry_per_saved_name(): void
    {
        $this->report(self::DAY, 'a1', 'p9', 'Page p9');
        $this->report(self::DAY, 'a2', 'p9', 'Other Page');
        $this->report(self::DAY, 'a3', null, AdPages::NO_PAGE_ID_NAME);

        $pages = AdPages::missingPages();

        $this->assertEqualsCanonicalizing([['p9', 'Page p9', 1], ['p9', 'Other Page', 1], [null, AdPages::NO_PAGE_ID_NAME, 1]],
            array_map(fn ($p) => [$p['page_id'], $p['page_name'], $p['rows']], $pages));
    }

    public function test_the_fill_command_dry_run_writes_nothing_and_apply_fills_only_null_rows(): void
    {
        // Two connections; the ad's account is only on its creative row (222), so Ben's connection is asked.
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->connect($this->user('Marketing', 'ben@example.test'), self::TOKEN_BEN, ['222']);
        DB::table('ad_catalog')->insert(['ad_id' => '1007', 'page_id' => null, 'account_id' => null, 'first_started' => '2026-12-01',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('ad_campaign_creatives')->insert(['ad_id' => '1007', 'campaign_id' => 'c1007', 'account_id' => '222', 'page_id' => null,
            'created_at' => now(), 'updated_at' => now()]);
        $r1 = $this->report(self::DAY, '1007', null, 'Nadine Quijano');
        $r2 = $this->report('2026-12-09', '1007', null, 'Nadine Quijano');
        $r3 = $this->report(self::DAY, '1001', 'p8', 'Page p8');            // has a page id: left alone
        $r4 = $this->report(self::DAY, '1012', null, 'Someone');            // Meta has no page for it
        $r5 = $this->report('2026-09-01', '1013', null, 'Old');             // older than --days
        $this->fake([], [], ['1007' => 'p1']);

        $this->assertSame(0, Artisan::call('ads:fill-page-ids'));
        $out = Artisan::output();
        $this->assertStringContainsString('page p1 (Page P1): 2 rows', $out);
        $this->assertStringContainsString('No page id from Meta: 1 ad, 1 row', $out);
        $this->assertStringContainsString('Dry run', $out);
        $this->assertSame([null, null, 'p8', null, null], array_values(DB::table('ads_manager_reports')->orderBy('id')->pluck('page_id')->all()));
        $this->assertNull(DB::table('ad_catalog')->where('ad_id', '1007')->value('page_id'));
        $for1007 = array_filter($this->lookups, fn ($l) => in_array('1007', explode(',', $l['ids']), true));
        $this->assertSame([self::TOKEN_BEN], array_values(array_unique(array_column($for1007, 'token'))), 'the connection that lists the account');
        // 1012 has no known account: every connection is asked, as before.
        $this->assertCount(2, array_filter($this->lookups, fn ($l) => $l['ids'] === '1012'));
        $this->assertStringNotContainsString('1013', implode(',', array_column($this->lookups, 'ids')));

        $this->lookups = [];
        $this->assertSame(0, Artisan::call('ads:fill-page-ids', ['--apply' => true]));
        $rows = DB::table('ads_manager_reports')->orderBy('id')->get()->keyBy('id');
        $this->assertSame(['p1', 'p1', 'p8', null, null], [$rows[$r1]->page_id, $rows[$r2]->page_id, $rows[$r3]->page_id, $rows[$r4]->page_id, $rows[$r5]->page_id]);
        $this->assertSame('Nadine Quijano', $rows[$r1]->page_name, 'a page name is never changed');
        $this->assertSame('2026-12-01 00:00:00', (string) $rows[$r1]->updated_at, 'updated_at is the time the numbers changed');
        $this->assertSame('p1', DB::table('ad_catalog')->where('ad_id', '1007')->value('page_id'));
        $this->assertSame('p1', DB::table('ad_campaign_creatives')->where('ad_id', '1007')->value('page_id'));
    }

    public function test_the_fill_command_limit_stops_after_that_many_rows(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->report('2026-12-08', '1007', null, 'A');
        $this->report('2026-12-09', '1008', null, 'B');
        $this->report(self::DAY, '1009', null, 'C');
        $this->fake([], [], ['1007' => 'p1', '1008' => 'p1', '1009' => 'p1']);

        Artisan::call('ads:fill-page-ids', ['--apply' => true, '--limit' => 2]);

        $this->assertSame(2, DB::table('ads_manager_reports')->whereNotNull('page_id')->count());
    }

    public function test_two_companies_the_fill_command_touches_only_its_companys_rows(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $this->pageSetting('Page I1', 'p2');
        $ivy = $this->user('Marketing', 'ivy@example.test');
        $this->userCompany($ivy->id, 'incepxion');
        $this->connect($ivy, self::TOKEN_BEN, ['222']);
        $this->report(self::DAY, '1007', null, 'Ivy Ad', 'incepxion');
        $this->report(self::DAY, '1008', null, 'Likha Ad', null);
        Cache::flush();
        $this->fake([], [], ['1007' => 'p2', '1008' => 'p1']);

        $this->assertSame(0, Artisan::call('ads:fill-page-ids', ['--apply' => true, '--company' => 'incepxion']));

        $this->assertSame(['1007' => 'p2', '1008' => null], $this->pageIds());
        $this->assertSame([['ids' => '1007', 'token' => self::TOKEN_BEN]], $this->lookups);
    }

    /** @return array<string, ?string> day => page id of the report rows */
    private function byDay(): array
    {
        return DB::table('ads_manager_reports')->orderBy('day')->pluck('page_id', 'day')->map(fn ($p) => $p)->all();
    }

    public function test_review_M1_the_fill_command_fills_the_newest_day_first_within_the_limit(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->report('2026-11-01', '1007', null, 'Old');
        $this->report(self::DAY, '1009', null, 'New');
        $this->fake([], [], ['1007' => 'p1', '1009' => 'p1']);

        Artisan::call('ads:fill-page-ids', ['--apply' => true, '--limit' => 1]);

        $this->assertSame(['2026-11-01' => null, self::DAY => 'p1'], $this->byDay());
    }

    public function test_review_M1_from_and_to_are_inclusive_and_days_counts_today(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        foreach (['2026-12-05' => '1005', '2026-12-06' => '1006', '2026-12-12' => '1012', '2026-12-13' => '1013'] as $day => $ad) {
            $this->report($day, $ad, null, 'Ad ' . $ad);
        }
        $this->fake([], [], ['1005' => 'p1', '1006' => 'p1', '1012' => 'p1', '1013' => 'p1']);

        $this->assertSame(0, Artisan::call('ads:fill-page-ids', ['--apply' => true, '--from' => '2026-12-06', '--to' => '2026-12-12']));
        $this->assertSame(['2026-12-05' => null, '2026-12-06' => 'p1', '2026-12-12' => 'p1', '2026-12-13' => null], $this->byDay());

        // --days=N reads N days ending today (Dec 13): --days=1 is today only.
        Artisan::call('ads:fill-page-ids', ['--apply' => true, '--days' => 1]);
        $this->assertSame(['2026-12-05' => null, '2026-12-06' => 'p1', '2026-12-12' => 'p1', '2026-12-13' => 'p1'], $this->byDay());

        $this->assertSame(1, Artisan::call('ads:fill-page-ids', ['--from' => '12/06/2026']), 'a bad date is refused');
    }

    public static function lookupErrors(): array
    {
        return [
            'expired token 190' => [['error' => ['message' => 'Session has expired', 'code' => 190]], 400],
            'rate limit 17'     => [['error' => ['message' => 'User request limit reached', 'code' => 17]], 400],
            'transient 2'       => [['error' => ['message' => 'Service temporarily unavailable', 'code' => 2, 'is_transient' => true]], 500],
            'server 500'        => [[], 500],
        ];
    }

    /** @dataProvider lookupErrors */
    #[\PHPUnit\Framework\Attributes\DataProvider('lookupErrors')]
    public function test_review_m1_a_meta_lookup_error_keeps_the_sync_done_and_is_not_named_as_no_page_id(array $body, int $status): void
    {
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fake(['111' => [self::insight('111', '1001', self::DAY, 10), self::insight('111', '1007', self::DAY, 20)]],
            ['111' => [self::adDetail('1001')]], [], [$body, $status]);

        $log = $this->sync('2026-12-09', self::DAY);

        $this->assertSame('done', $log->status);
        $this->assertSame(2, DB::table('ads_manager_reports')->count(), 'every row is saved');
        $this->assertSame(30.0, (float) DB::table('ads_manager_reports')->sum('amount_spent_php'));
        // Two days, one ad: its row is written (and counted) once per day.
        $this->assertSame(AdPages::NOT_ASKED . ': 1 ad, 2 rows (saved under: ' . AdPages::NO_PAGE_ID_NAME . ')', $log->error_message);
        $this->assertStringNotContainsString(AdPages::NO_PAGE_ID, (string) $log->error_message);
        $this->assertCount(1, $this->lookups, 'a failed ad is not asked again in the same run');
    }

    /**
     * Spec 374: the app-wide limit (4) on the lookup does not only fail the lookup: it pauses the app's Graph calls for 5
     * minutes, so the rest of the run is not asked and the run is partial. The rows already read are saved. (A 17, one
     * user's limit, keeps the sync done: lookupErrors above.)
     */
    public function test_374_the_app_limit_on_the_lookup_pauses_the_rest_of_the_run(): void
    {
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fake(['111' => [self::insight('111', '1001', self::DAY, 10), self::insight('111', '1007', self::DAY, 20)]],
            ['111' => [self::adDetail('1001')]], [], [['error' => ['message' => 'Application request limit reached', 'code' => 4]], 400]);

        $log = $this->sync('2026-12-09', self::DAY);

        $this->assertSame('partial', $log->status);
        $this->assertSame(2, DB::table('ads_manager_reports')->count(), 'the rows read before the pause are saved');
        $this->assertStringContainsString('act_111: ', (string) $log->error_message);
        $this->assertStringContainsString('rate limited, skipped', (string) $log->error_message);
        $this->assertStringNotContainsString(AdPages::NO_PAGE_ID, (string) $log->error_message);
        $this->assertCount(1, $this->lookups);
    }

    public function test_review_m1_an_ad_not_asked_is_counted_apart_in_the_fill_command(): void
    {
        $this->report(self::DAY, '1007', null, 'A'); // no Meta connection: not asked
        $this->fake([], [], []);

        Artisan::call('ads:fill-page-ids');
        $out = Artisan::output();

        $this->assertStringContainsString(AdPages::NOT_ASKED . ': 1 ad, 1 row', $out);
        $this->assertStringNotContainsString(AdPages::NO_PAGE_ID, $out);
    }

    public function test_review_m2_an_expired_connection_is_not_asked(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111'], ['status' => 'expired']);
        $this->connect($this->user('Marketing', 'ben@example.test'), self::TOKEN_BEN, ['222']);
        $this->report(self::DAY, '1007', null, 'A');
        $this->fake([], [], ['1007' => 'p1']);

        Artisan::call('ads:fill-page-ids', ['--apply' => true]);

        $this->assertSame([['ids' => '1007', 'token' => self::TOKEN_BEN]], $this->lookups);
        $this->assertSame([self::DAY => 'p1'], $this->byDay());
    }

    public function test_review_m4_two_companies_the_sync_asks_with_its_own_companys_connection(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $this->pageSetting('Page I1', 'p2');
        $ana = $this->user('Marketing', 'ana@example.test');
        $ivy = $this->user('Marketing', 'ivy@example.test');
        $this->userCompany($ana->id, 'likha');
        $this->userCompany($ivy->id, 'incepxion');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->connect($ivy, self::TOKEN_BEN, ['222']);
        foreach (['likha' => '111', 'incepxion' => '222'] as $co => $acc) {
            \App\Support\Company::as($co, function () use ($acc) {
                Sync::setWriteMode(true);
                Sync::setAccounts([$acc]);
            });
        }
        Cache::flush();
        // Neither ad is in Meta's ads list (archived): both are looked up, each with its company's token.
        $this->fake(['111' => [self::insight('111', '1007', self::DAY, 10)], '222' => [self::insight('222', '2007', self::DAY, 20)]],
            [], ['1007' => 'p1', '2007' => 'p2']);

        $likha = \App\Support\Company::as('likha', fn () => $this->sync());
        $incepxion = \App\Support\Company::as('incepxion', fn () => $this->sync());

        $this->assertSame('done', $likha->status);
        $this->assertSame('done', $incepxion->status);
        $this->assertSame([['ids' => '1007', 'token' => self::TOKEN_ANA], ['ids' => '2007', 'token' => self::TOKEN_BEN]], $this->lookups);
        $rows = DB::table('ads_manager_reports')->orderBy('ad_id')->get(['ad_id', 'page_id', 'page_name', 'host_scope'])->map(fn ($r) => array_values((array) $r))->all();
        $this->assertSame([['1007', 'p1', 'Page P1', null], ['2007', 'p2', 'Page I1', 'incepxion']], $rows);
    }

    private function lookup(): AdPages
    {
        return new AdPages(app(Graph::class), app(Connections::class));
    }

    public function test_373b_the_lookup_never_sends_ids_and_reads_the_pages_from_one_batch_call(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        // 1009 already has its page id: it is never asked.
        DB::table('ad_catalog')->insert(['ad_id' => '1009', 'page_id' => 'p1', 'account_id' => null, 'first_started' => '2026-12-01',
            'created_at' => now(), 'updated_at' => now()]);
        $this->report(self::DAY, '1007', null, 'A');
        $this->report(self::DAY, '1008', null, 'B');
        $this->report(self::DAY, '1009', null, 'C');
        $this->fake([], [], ['1007' => 'p1', '1008' => 'p1']);

        $this->assertSame(0, Artisan::call('ads:fill-page-ids'));
        $out = Artisan::output();

        $this->assertSame(0, $this->idsRequests, 'the ids parameter is refused by Meta v26+: never sent');
        $this->assertStringContainsString('page p1 (Page P1): 3 rows', $out);
        $this->assertStringNotContainsString(AdPages::NOT_ASKED, $out);
        $this->assertSame([['ids' => '1007,1008', 'token' => self::TOKEN_ANA]], $this->lookups, 'one batch call; the stored ad is not asked');
        $this->assertSame([AdPages::API_FIELDS, AdPages::API_FIELDS], $this->batchFields);
        $this->assertSame('POST', $this->lookupRequests[0]['method']);
        $this->assertArrayNotHasKey('ids', $this->lookupRequests[0]['form']);
        $this->assertSame([['method' => 'GET', 'relative_url' => '1007?fields=' . rawurlencode(AdPages::API_FIELDS)],
            ['method' => 'GET', 'relative_url' => '1008?fields=' . rawurlencode(AdPages::API_FIELDS)]],
            json_decode($this->lookupRequests[0]['form']['batch'], true));
        $this->assertStringNotContainsString(self::TOKEN_ANA, json_encode($this->lookupRequests), 'the token is in the header only');
    }

    public function test_373b_one_failed_sub_response_marks_only_its_ad(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fake([], [], ['1007' => 'p1', '1008' => 'p1'], null, fn (string $ad) => $ad === '1008'
            ? [['message' => 'Unsupported get request. Object with ID 1008 does not exist', 'type' => 'GraphMethodException', 'code' => 100, 'error_subcode' => 33], 400]
            : null);
        $p = $this->lookup();

        $this->assertSame(['1007' => 'p1'], $p->pageIds(['1007', '1008']), '1008 failed: unknown, not "no page"');
        $this->assertSame(['1008' => 100], $p->failures());
        $this->assertSame(['code' => 100, 'class' => 'invalid parameter'], $p->lastError());

        // The failed ad is not asked again in the same run; the filled one needs no call.
        $this->assertSame(['1007' => 'p1'], $p->pageIds(['1007', '1008']));
        $this->assertCount(1, $this->lookups);
    }

    public function test_373b_more_than_50_ads_are_split_into_batches_of_at_most_50(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $ads = array_map(fn ($i) => (string) (5000 + $i), range(1, 120));
        $this->fake([], [], array_fill_keys($ads, 'p1'));

        $found = $this->lookup()->pageIds($ads);

        $this->assertCount(120, array_filter($found, fn ($p) => $p === 'p1'));
        $this->assertSame([50, 50, 20], array_map(fn ($l) => count(explode(',', $l['ids'])), $this->lookups));
        $this->assertSame(0, $this->idsRequests);
    }

    public static function subResponseErrors(): array
    {
        return [
            'expired token 190' => [['message' => 'Error validating access token: Session has expired', 'type' => 'OAuthException', 'code' => 190], 400, true],
            'rate limit 17'     => [['message' => 'User request limit reached', 'type' => 'OAuthException', 'code' => 17], 400, true],
            'invalid 100'       => [['message' => 'Unsupported get request.', 'type' => 'GraphMethodException', 'code' => 100], 400, false],
        ];
    }

    /** @dataProvider subResponseErrors */
    #[\PHPUnit\Framework\Attributes\DataProvider('subResponseErrors')]
    public function test_373b_a_token_error_inside_a_sub_response_retires_the_token_as_a_whole_call_error_does(array $error, int $status, bool $retired): void
    {
        // No known account: every connection is asked, Ana's first.
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->connect($this->user('Marketing', 'ben@example.test'), self::TOKEN_BEN, ['222']);
        $this->fake([], [], ['1007' => 'p1', '1008' => 'p1'], null,
            fn (string $ad, string $token) => $ad === '1007' && $token === self::TOKEN_ANA ? [$error, $status] : null);
        Log::spy();
        $p = $this->lookup();

        $this->assertSame(['1007' => 'p1'], $p->pageIds(['1007']), 'the next connection reads the ad');
        $this->assertSame(['1008' => 'p1'], $p->pageIds(['1008']));

        $this->assertSame(array_merge(
            [['ids' => '1007', 'token' => self::TOKEN_ANA], ['ids' => '1007', 'token' => self::TOKEN_BEN]],
            [['ids' => '1008', 'token' => $retired ? self::TOKEN_BEN : self::TOKEN_ANA]],
        ), $this->lookups, $retired ? 'the token is not used again in this run' : 'a bad request for one ad keeps the token');
        $this->assertSame($error['code'], $p->lastError()['code']);
        Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'Graph error ' . $error['code'])
            && !str_contains($m, self::TOKEN_ANA) && !str_contains($m, self::TOKEN_BEN));
    }

    public function test_373b_the_fill_command_counts_a_meta_error_apart_and_a_request_level_100_stops_the_other_connections(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->connect($this->user('Marketing', 'ben@example.test'), self::TOKEN_BEN, ['222']);
        $this->report(self::DAY, '1007', null, 'A');
        $this->report('2026-12-09', '1007', null, 'A');
        $this->report(self::DAY, '1008', null, 'B');
        $this->fake([], [], ['1007' => 'p1', '1008' => 'p1'],
            [['error' => ['message' => 'Invalid parameter', 'type' => 'OAuthException', 'code' => 100]], 400]);

        $this->assertSame(0, Artisan::call('ads:fill-page-ids'));
        $out = Artisan::output();

        $this->assertStringContainsString('Meta error 100: 2 ads, 3 rows', $out);
        $this->assertStringNotContainsString(AdPages::NOT_ASKED, $out, 'asked and failed is not "not asked"');
        $this->assertCount(1, $this->lookups, 'the request itself is wrong: the other connection is not tried');
    }

    public function test_374_5a_ads_of_a_batch_whose_tokens_are_all_retired_take_the_retiring_code_not_a_later_error(): void
    {
        // Ana reads account 111 only, Ben 222 only.
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->connect($this->user('Marketing', 'ben@example.test'), self::TOKEN_BEN, ['222']);
        $this->fake([], [], [], null, fn (string $ad, string $token) => match (true) {
            $token === self::TOKEN_ANA => [['message' => 'User request limit reached', 'type' => 'OAuthException', 'code' => 17], 400],
            default                    => [['message' => 'Unsupported get request.', 'type' => 'GraphMethodException', 'code' => 100], 400],
        });
        $p = $this->lookup();

        $p->pageIds(['1007'], null, ['1007' => '111']); // retires Ana's token with 17
        $p->pageIds(['2007'], null, ['2007' => '222']); // an unrelated later error: 100, Ben's token kept
        $this->assertSame(['code' => 100, 'class' => 'invalid parameter'], $p->lastError());

        $p->pageIds(['1008'], null, ['1008' => '111']); // Ana's token is retired: not asked
        $this->assertCount(2, $this->lookups, '1008 is not asked');
        $this->assertSame(['1007' => 17, '2007' => 100, '1008' => 17], $p->failures(), '1008 takes the code that retired its token');
    }

    public function test_374_5b_a_null_sub_response_is_transient_with_class_no_answer(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fake([], [], ['1007' => 'p1', '1008' => 'p1', '1009' => 'p1'], null, fn (string $ad) => $ad === '1008' ? false : null);
        $p = $this->lookup();

        $this->assertSame(['1007' => 'p1'], $p->pageIds(['1007', '1008']));
        $this->assertSame(['1008' => 0], $p->failures());
        $this->assertSame(['code' => 0, 'class' => 'no answer'], $p->lastError());
        // Transient: the token is kept for the next ads.
        $this->assertSame(['1009' => 'p1'], $p->pageIds(['1009']), 'the token still asks');
    }

    public function test_373b_the_fill_command_keeps_not_asked_apart_from_meta_errors(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->report(self::DAY, '1007', null, 'A');
        $this->report(self::DAY, '1008', null, 'B');
        $this->report(self::DAY, 'x1', null, 'C'); // not an ad id: never asked
        $this->fake([], [], ['1007' => 'p1'], null, fn (string $ad) => $ad === '1008'
            ? [['message' => 'An unknown error occurred', 'type' => 'OAuthException', 'code' => 1, 'is_transient' => true], 500] : null);

        $this->assertSame(0, Artisan::call('ads:fill-page-ids', ['--apply' => true]));
        $out = Artisan::output();

        $this->assertStringContainsString('page p1 (Page P1): 1 row', $out);
        $this->assertStringContainsString('Meta error 1: 1 ad, 1 row', $out);
        $this->assertStringContainsString(AdPages::NOT_ASKED . ': 1 ad, 1 row', $out);
        $this->assertSame(['1007' => 'p1', '1008' => null, 'x1' => null], $this->pageIds());
    }
}

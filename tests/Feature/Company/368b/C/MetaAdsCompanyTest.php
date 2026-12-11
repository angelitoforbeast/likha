<?php

namespace Tests\Feature\Company\C368b;

require_once __DIR__ . '/TwoCompanies.php';

use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Services\MetaAds\Connections;
use App\Services\MetaAds\DataHealth;
use App\Services\MetaAds\HourlySpend;
use App\Services\MetaAds\HourlyTimeline;
use App\Services\MetaAds\Sync;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\MetaAds\MetaAdsTestCase;

/**
 * Spec 368b slice C, Meta Ads background work (S-368b.3) and its one-company sameness (S-368b.4). Page P1 is likha (the
 * server's default company), Page I1 (Facebook page p2) is incepxion. Ana (likha) reads ad account 111, Ivy (incepxion)
 * reads 222.
 */
class MetaAdsCompanyTest extends MetaAdsTestCase
{
    use TwoCompanies;

    private const DAY = '2026-10-20';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_05_13_120000_create_cpp_snapshots_table.php']]);
        // Spec 368c (#7): an upload log carries its company.
        if (!\Illuminate\Support\Facades\Schema::hasColumn('upload_logs', 'host_scope')) {
            \Illuminate\Support\Facades\Schema::table('upload_logs', fn (\Illuminate\Database\Schema\Blueprint $t) => $t->string('host_scope', 20)->nullable());
        }
        $this->pageSetting('Page I1', 'p2');
    }

    private function twoCompanyConnections(): array
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $ivy = $this->user('Marketing', 'ivy@example.test');
        $this->userCompany($ana->id, 'likha');
        $this->userCompany($ivy->id, 'incepxion');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->connect($ivy, self::TOKEN_BEN, ['222']);

        return [$ana, $ivy];
    }

    public function test_S_368b_3_each_company_sees_only_its_own_users_connections(): void
    {
        [$ana, $ivy] = $this->twoCompanyConnections();
        $c = app(Connections::class);

        $this->assertSame([$ana->id], array_values(array_unique(array_column(Company::as('likha', fn () => $c->all()), 'user_id'))));
        $this->assertSame([$ivy->id], array_values(array_unique(array_column(Company::as('incepxion', fn () => $c->all()), 'user_id'))));
        $this->assertSame(['222'], array_map('strval', array_keys(Company::as('incepxion', fn () => $c->accounts()))));
        $ref = array_key_first(Company::as('likha', fn () => $c->all()));
        $this->assertNull(Company::as('incepxion', fn () => $c->find($ref)), 'another company\'s connection is not found');
        $this->assertNotNull(Company::as('likha', fn () => $c->find($ref)));
    }

    public function test_S_368b_3_a_sync_for_one_company_reads_its_accounts_and_writes_every_row_as_its_own(): void
    {
        $this->twoCompanyConnections();
        Company::as('incepxion', function () {
            Sync::setWriteMode(true);
            Sync::setAccounts(['222']);
        });
        // Likha's own row of ad a1 (same day): never read or changed by Incepxion's run.
        DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'ad_id' => 'a1', 'page_name' => 'Page P1', 'amount_spent_php' => 80,
            'created_at' => now(), 'updated_at' => now()]);
        $this->fakeGraph(
            insights: ['111' => [self::insight('111', 'a1', self::DAY, 999)], '222' => [self::insight('222', 'i1', self::DAY, 50), self::insight('222', 'x1', self::DAY, 70)]],
            // x1 is an ad of Likha's page p1 run from Incepxion's account: saved as Incepxion's row (spec 368c amendment 4:
            // no ad row is dropped), under "Page p1", never under Likha's page name, and listed as not in the page list.
            ads: ['111' => [self::adDetail('a1')], '222' => [self::adDetail('i1', ['creative' => ['object_story_spec' => ['page_id' => 'p2']]]), self::adDetail('x1')]],
        );

        $log = Company::as('incepxion', fn () => app(Sync::class)->run(Sync::startLog(self::DAY, self::DAY, null), self::DAY, self::DAY));

        $this->assertSame(['a1' => 'Page P1', 'i1' => 'Page I1', 'x1' => 'Page p1'], DB::table('ads_manager_reports')->orderBy('ad_id')->pluck('page_name', 'ad_id')->all());
        $this->assertSame(80.0, (float) DB::table('ads_manager_reports')->where('ad_id', 'a1')->value('amount_spent_php'));
        $this->assertSame([self::TOKEN_BEN], array_values(array_unique(array_column(array_filter($this->graphRequests, fn ($r) => str_contains($r['path'], 'insights')), 'token'))),
            'only Incepxion\'s connection is asked');
        $this->assertSame(2, (int) $log->fresh()->inserted);
        $this->assertSame(0, (int) $log->fresh()->skipped);
        $this->assertSame('Page p1', DB::table('ad_campaign_creatives')->where('ad_id', 'x1')->value('page_name'));
        $this->assertStringContainsString('Page not in your page list: add it in page settings: page p1', (string) $log->fresh()->error_message);
    }

    public function test_S_368b_3_a_sync_import_writes_every_row_as_the_runs_company_named_from_its_own_page_list(): void
    {
        // Spec 368c amendment 4 replaces "only the company's pages": every row is written, as the run's company; a page
        // of another company keeps no name of that company ("Page p2").
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $rows = [
            ['day' => self::DAY, 'ad_id' => 'a1', 'page_id' => 'p1', 'amount_spent_php' => 10],
            ['day' => self::DAY, 'ad_id' => 'i1', 'page_id' => 'p2', 'amount_spent_php' => 20],
        ];

        $res = Company::as('likha', fn () => (new ProcessAdsManagerReportsUpload(''))->importRows(\App\Services\MetaAds\AdPages::name($rows)[0]));

        $this->assertSame([2, 0], [$res['inserted'], $res['skipped']]);
        $this->assertSame(['a1' => 'Page P1', 'i1' => 'Page p2'], DB::table('ads_manager_reports')->orderBy('ad_id')->pluck('page_name', 'ad_id')->all());
    }

    public function test_S_368b_3_the_hourly_run_of_one_company_keeps_the_other_companys_hourly_rows(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        $this->travelTo(Carbon::parse('2026-10-21 10:10:00', 'Asia/Manila'));
        DB::table('ads_manager_reports')->insert([
            ['day' => self::DAY, 'ad_id' => 'a1', 'page_name' => 'Page P1', 'amount_spent_php' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['day' => self::DAY, 'ad_id' => 'i1', 'page_name' => 'Page I1', 'amount_spent_php' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $hourly = app(HourlySpend::class);
        $row = fn ($ad, $h, $spend) => ['ad_id' => $ad, 'hour' => $h, 'spend' => $spend, 'impressions' => 100, 'messages' => 1];

        Company::as('likha', fn () => $hourly->store(self::DAY, [$row('a1', 9, 10.0)]));
        // Incepxion's run knows a1 only as Likha's ad: it is not its page, so it is not written as "Unknown ad" either.
        Company::as('incepxion', fn () => $hourly->store(self::DAY, [$row('i1', 9, 30.0), $row('a1', 9, 5.0)]));

        $pages = DB::table('cpp_snapshots')->where('snapshot_bucket', 'H09')->orderBy('page_name')->pluck('amount_spent', 'page_name')->map(fn ($v) => (float) $v)->all();
        $this->assertSame(['Page I1' => 30.0, 'Page P1' => 10.0], $pages);

        $timeline = new HourlyTimeline(Carbon::parse('2026-10-21 10:10:00', 'Asia/Manila'));
        $seen = fn (string $co) => array_column(Company::as($co, fn () => $timeline->days([self::DAY]))[self::DAY]['pages'], 'page');
        $this->assertSame(['Page P1'], $seen('likha'));
        $this->assertSame(['Page I1'], $seen('incepxion'));
    }

    public function test_S_368b_3_data_health_counts_only_the_companys_uploads(): void
    {
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        DB::table('ads_manager_reports')->insert([
            ['day' => self::DAY, 'ad_id' => 'a1', 'page_name' => 'Page P1', 'amount_spent_php' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['day' => self::DAY, 'ad_id' => 'i1', 'page_name' => 'Page I1', 'amount_spent_php' => 20, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('ad_campaign_creatives')->insert([['ad_id' => 'a1', 'account_id' => '111', 'page_name' => 'Page P1'], ['ad_id' => 'i1', 'account_id' => '222', 'page_name' => 'Page I1']]);
        $uploads = new \ReflectionMethod(DataHealth::class, 'uploads');

        $this->assertSame(['111'], array_map('strval', array_keys(Company::as('likha', fn () => $uploads->invoke(null, Carbon::parse(self::DAY))))));
        $this->assertSame(['222'], array_map('strval', array_keys(Company::as('incepxion', fn () => $uploads->invoke(null, Carbon::parse(self::DAY))))));
    }

    public function test_S_368b_4_one_company_sync_reads_no_company_row_and_adds_no_company_clause(): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->fakeGraph(insights: ['111' => [self::insight('111', 'a1', self::DAY, 25)]], ads: ['111' => [self::adDetail('a1')]]);

        $sql = $this->sqlOf(fn () => app(Sync::class)->run(Sync::startLog(self::DAY, self::DAY, $ana->id), self::DAY, self::DAY));

        $this->assertNoCompanySql($sql);
        $this->assertSame(['a1'], DB::table('ads_manager_reports')->pluck('ad_id')->all());
    }
}

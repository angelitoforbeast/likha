<?php

namespace Tests\Feature\MetaAds;

require_once __DIR__ . '/../Company/368b/C/TwoCompanies.php';

use App\Models\UploadLog;
use App\Services\MetaAds\Sync;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\C368b\TwoCompanies;

/**
 * Spec 431: the first sync of the Manila day reads the full 7 days; once a full sync of the company is done that day,
 * later syncs read only today and the two days before. A Partial or failed full sync does not count. A run with its own
 * --from/--to is unchanged. The run's log names how many days it read. No real Meta call (fakeGraph).
 */
class MetaAdsSyncDaysTest extends MetaAdsTestCase
{
    use TwoCompanies;

    private const TODAY = '2026-12-19';

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            // The created-ads list (spec 352) runs only once ad_catalog can keep the creation day.
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('09:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time, string $day = self::TODAY): void
    {
        Carbon::setTestNow(Carbon::parse("{$day} {$time}:00", 'Asia/Manila'));
    }

    private function ready(): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->actingAs($ana);
        $this->fakeGraph(insights: ['111' => []]);
    }

    /** The days the insight requests asked since the last call, in order. */
    private function askedDays(): array
    {
        $days = [];
        foreach ($this->graphRequests as $r) {
            if ($r['path'] !== 'act_111/insights') continue;
            $days[] = json_decode((string) ($r['query']['time_range'] ?? ''), true)['since'] ?? null;
        }
        $this->graphRequests = [];

        return $days;
    }

    private function lastLog(): UploadLog
    {
        return UploadLog::where('type', Sync::LOG_TYPE)->orderByDesc('id')->firstOrFail();
    }

    private function syncNow(array $dates = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/ads_manager/meta/sync', $dates)->assertRedirect('/ads_manager/report');
    }

    /** A finished run of today's full range with the given end, as an earlier sync would leave it. */
    private function pastFullRun(string $status): UploadLog
    {
        $log = Sync::startLog('2026-12-13', self::TODAY, null);
        $log->update(['status' => $status, 'started_at' => now(), 'finished_at' => now()]);

        return $log;
    }

    private const FULL = ['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'];
    private const RECENT = ['2026-12-17', '2026-12-18', '2026-12-19'];

    public function test_431_constants(): void
    {
        $this->assertSame([7, 3], [Sync::FULL_DAYS, Sync::RECENT_DAYS]);
    }

    public function test_431_1_the_first_sync_of_the_day_reads_all_seven_days(): void
    {
        $this->ready();

        $this->syncNow()->assertSessionHas('status', fn ($s) => str_contains($s, '7 days: 2026-12-13 to 2026-12-19'));

        $this->assertSame(self::FULL, $this->askedDays());
        $this->assertSame(['done', 'Meta API 7 days: 2026-12-13 to 2026-12-19'], [$this->lastLog()->status, $this->lastLog()->original_name]);
    }

    public function test_431_1_a_scheduled_first_sync_reads_all_seven_days_too(): void
    {
        $this->ready();
        $this->at('10:00'); // a default schedule time

        Artisan::call('meta-ads:sync', ['--scheduled' => true]);

        $this->assertSame(self::FULL, $this->askedDays());
        $this->assertSame('Meta API 7 days: 2026-12-13 to 2026-12-19', $this->lastLog()->original_name);
    }

    public function test_431_2_after_a_done_full_sync_later_syncs_that_day_read_three_days(): void
    {
        $this->ready();
        $this->syncNow();
        $this->assertSame(self::FULL, $this->askedDays());

        $this->at('10:00');
        Artisan::call('meta-ads:sync', ['--scheduled' => true]);
        $this->assertSame(self::RECENT, $this->askedDays(), 'scheduled');
        $this->assertSame(['done', 'Meta API 3 days: 2026-12-17 to 2026-12-19'], [$this->lastLog()->status, $this->lastLog()->original_name]);

        $this->at('11:00');
        $this->syncNow()->assertSessionHas('status', fn ($s) => str_contains($s, '3 days: 2026-12-17 to 2026-12-19'));
        $this->assertSame(self::RECENT, $this->askedDays(), 'Sync now');
    }

    public function test_431_2_the_next_manila_day_starts_with_a_full_sync_again(): void
    {
        $this->ready();
        $this->syncNow();
        $this->at('11:00');
        $this->syncNow();
        $this->askedDays();

        $this->at('00:05', '2026-12-20');
        $this->syncNow();

        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20'], $this->askedDays());
    }

    public function test_431_3_a_partial_or_failed_full_sync_does_not_count_and_the_next_one_reads_seven_days(): void
    {
        $this->ready();
        $this->pastFullRun('partial');
        $this->pastFullRun('failed');
        $this->at('10:00');

        Artisan::call('meta-ads:sync');
        $this->assertSame(self::FULL, $this->askedDays(), 'no full sync done yet today');

        // That full run is done, so the next one reads three days.
        $this->at('11:00');
        Artisan::call('meta-ads:sync');
        $this->assertSame(self::RECENT, $this->askedDays());
    }

    public function test_431_3_a_three_day_run_does_not_count_as_the_days_full_sync(): void
    {
        $this->ready();
        $log = Sync::startLog('2026-12-17', self::TODAY, null);
        $log->update(['status' => 'done', 'finished_at' => now()]);

        $this->assertSame(['2026-12-13', self::TODAY], Sync::syncRange(null, null));
    }

    public function test_431_3_yesterdays_done_full_sync_does_not_count_today(): void
    {
        $this->ready();
        $this->at('22:00', '2026-12-18');
        $log = Sync::startLog('2026-12-12', '2026-12-18', null);
        $log->update(['status' => 'done', 'finished_at' => now()]);
        $this->at('00:01');

        $this->assertSame(['2026-12-13', self::TODAY], Sync::syncRange(null, null));
    }

    public function test_431_4_each_company_decides_on_its_own_runs(): void
    {
        if (!Schema::hasColumn('upload_logs', 'host_scope')) {
            Schema::table('upload_logs', fn (\Illuminate\Database\Schema\Blueprint $t) => $t->string('host_scope', 20)->nullable());
        }
        $this->companyPages(['Page P1' => 'likha', 'Page I1' => 'incepxion']);
        Company::as('likha', fn () => $this->pastFullRun('done'));

        $this->assertSame(['2026-12-17', self::TODAY], Company::as('likha', fn () => Sync::syncRange(null, null)));
        $this->assertSame(['2026-12-13', self::TODAY], Company::as('incepxion', fn () => Sync::syncRange(null, null)),
            'the other company\'s full sync does not count');
    }

    public function test_431_5_the_run_card_and_the_runs_table_say_what_the_run_read(): void
    {
        $this->ready();
        $this->syncNow();
        $this->at('11:00');
        $this->syncNow();

        $this->assertSame('3 days: 2026-12-17 to 2026-12-19', $this->getJson('/ads_manager/meta/sync/status')->assertOk()->json('run.range'));
        $html = $this->get('/ads_manager/report')->assertOk()->getContent();
        $this->assertStringContainsString('3 days: 2026-12-17 to 2026-12-19', $html, 'the last-run card');
        $this->assertStringContainsString('Meta API 7 days: 2026-12-13 to 2026-12-19', $html, 'the runs table keeps the full run');
    }

    public function test_431_6_a_run_with_its_own_dates_is_unchanged(): void
    {
        $this->ready();
        $this->pastFullRun('done');

        Artisan::call('meta-ads:sync', ['--from' => '2026-12-01', '--to' => '2026-12-05']);
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'], $this->askedDays());
        $this->assertSame('Meta API 5 days: 2026-12-01 to 2026-12-05', $this->lastLog()->original_name);

        $this->at('11:00');
        $this->syncNow(['from' => '2026-12-10', 'to' => '2026-12-19']);
        $this->assertCount(10, $this->askedDays(), 'Sync now with dates reads them all');
    }

    public function test_431_7_the_created_ads_list_asks_only_the_runs_days_and_the_account_read_has_no_dates(): void
    {
        $this->ready();
        $this->pastFullRun('done');
        $this->at('10:00');

        Artisan::call('meta-ads:sync', ['--scheduled' => true]);

        $created = array_values(array_filter($this->graphRequests, fn ($r) => $r['path'] === 'act_111/ads'
            && str_contains((string) ($r['query']['filtering'] ?? ''), 'ad.created_time')));
        $this->assertCount(1, $created);
        $filter = json_decode($created[0]['query']['filtering'], true);
        $this->assertSame([Carbon::parse('2026-12-17 00:00:00', 'Asia/Manila')->getTimestamp() - 1, Carbon::parse('2026-12-20 00:00:00', 'Asia/Manila')->getTimestamp()],
            [$filter[0]['value'], $filter[1]['value']], 'created from Dec 17 through Dec 19, the run\'s days');
        $health = array_values(array_filter($this->graphRequests, fn ($r) => $r['path'] === 'me/adaccounts'));
        $this->assertNotEmpty($health, 'the account read ran after the scheduled sync');
        foreach ($health as $r) $this->assertArrayNotHasKey('time_range', $r['query'], 'balance and spend cap have no day range');
        $this->assertSame(self::RECENT, $this->askedDays());
    }
}

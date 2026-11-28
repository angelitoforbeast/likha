<?php

namespace Tests\Feature\MetaAds;

use App\Services\MetaAds\AccountHealth;
use App\Services\MetaAds\Sync;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 323: the scheduled sync runs one interval (meta_ads.interval_minutes) after the last sync's start, manual or
 * automatic; empty or 0 keeps the exact-time schedule. "The last sync" is the newest upload_logs ads_manager_api row
 * by created_at. The command is run as the scheduler runs it, on a frozen Manila clock.
 */
class MetaAdsSyncIntervalTest extends MetaAdsTestCase
{
    private const DATE = '2026-11-29';

    protected function setUp(): void
    {
        parent::setUp();
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fakeGraph(insights: ['111' => []]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A sync row as startLog writes it: created_at is its start (Manila wall clock). user null = scheduled. */
    private function lastSync(string $createdAt, string $status = 'done', ?int $userId = null, ?string $finishedAt = null): int
    {
        return DB::table('upload_logs')->insertGetId([
            'type' => 'ads_manager_api', 'disk' => 'api', 'path' => 'meta', 'original_name' => 'Meta API 2026-11-23 to 2026-11-29',
            'status' => $status, 'user_id' => $userId,
            'started_at' => self::DATE . ' ' . $createdAt,
            'finished_at' => in_array($status, ['queued', 'processing'], true) ? null : self::DATE . ' ' . ($finishedAt ?? $createdAt),
            'error_message' => $status === 'partial' ? 'act_111: rate limited, skipped' : ($status === 'failed' ? 'Stopped: did not finish' : null),
            'created_at' => self::DATE . ' ' . $createdAt, 'updated_at' => self::DATE . ' ' . $createdAt,
        ]);
    }

    /** One scheduler tick at $at (Manila, 'H:i' or 'H:i:s'). @return int how many sync rows it started */
    private function tick(string $at): int
    {
        Carbon::setTestNow(Carbon::parse(self::DATE . ' ' . $at, 'Asia/Manila'));
        $before = $this->syncRows();
        $this->artisan('meta-ads:sync', ['--scheduled' => true])->assertSuccessful();

        return $this->syncRows() - $before;
    }

    private function syncRows(): int
    {
        return DB::table('upload_logs')->where('type', 'ads_manager_api')->count();
    }

    public function test_S_323_1_1_the_sync_starts_one_interval_after_the_last_start_not_a_minute_before(): void
    {
        Sync::setInterval(60);
        $this->lastSync('05:05:00');

        $this->assertSame(0, $this->tick('05:06'));
        $this->assertSame(0, $this->tick('06:04'));
        $this->assertSame([], $this->graphCalls, 'Meta is not asked before the interval');
        $this->assertSame(1, $this->tick('06:05'));
        $this->assertSame(0, $this->tick('06:06'), 'the 06:05 run is now the last sync');
        $this->assertSame(1, DB::table('upload_logs')->where('type', 'ads_manager_api')->where('created_at', '2026-11-29 06:05:00')->whereNull('user_id')->count());
    }

    public function test_S_323_1_2_a_sync_now_moves_the_next_automatic_sync(): void
    {
        Sync::setInterval(60);
        $this->lastSync('05:05:00');
        $this->lastSync('05:40:00', 'done', $this->user('Marketing - OIC', 'oic@example.test')->id); // Sync now

        $this->assertSame(0, $this->tick('06:05'));
        $this->assertSame(0, $this->tick('06:39'));
        $this->assertSame(1, $this->tick('06:40'));
    }

    public function test_S_323_1_3_without_any_sync_row_the_first_tick_starts_one(): void
    {
        Sync::setInterval(60);

        $this->assertSame(1, $this->tick('05:05'));
        $this->assertSame(0, $this->tick('05:06'));
    }

    public static function stillRunning(): array
    {
        return [
            'scheduled run processing'  => ['processing', null],
            'sync now still queued'     => ['queued', 'manual'],
        ];
    }

    #[DataProvider('stillRunning')]
    public function test_S_323_1_4_a_sync_still_running_inside_the_overlap_window_blocks_a_second_one(string $status, ?string $who): void
    {
        Sync::setInterval(15);
        $this->lastSync('05:00:00', $status, $who ? $this->user('Marketing - OIC', 'oic@example.test')->id : null);

        // 15 minutes are long past, but the run has not finished and is younger than 120 minutes.
        $this->assertSame(0, $this->tick('05:20'));
        $this->assertSame(0, $this->tick('06:59'));
        $this->assertSame([], $this->graphCalls);
        // Older than the withoutOverlapping window (120 min): treated as dead, the next sync starts.
        $this->assertSame(1, $this->tick('07:01'));
    }

    public static function notOk(): array
    {
        return ['failed' => ['failed'], 'rate limited (partial)' => ['partial']];
    }

    #[DataProvider('notOk')]
    public function test_S_323_1_5_a_failed_or_rate_limited_sync_still_waits_the_interval_from_its_start(string $status): void
    {
        Sync::setInterval(60);
        $this->lastSync('05:05:00', $status, null, '05:05:30');

        foreach (['05:06', '05:30', '06:04'] as $t) $this->assertSame(0, $this->tick($t), "no retry at {$t}");
        $this->assertSame([], $this->graphCalls);
        $this->assertSame(1, $this->tick('06:05'));
    }

    public function test_S_323_1_6_write_mode_off_or_no_account_checked_runs_nothing(): void
    {
        Sync::setInterval(60);

        Sync::setWriteMode(false);
        $this->assertSame(0, $this->tick('05:05'));

        Sync::setWriteMode(true);
        Sync::setAccounts([]);
        $this->assertSame(0, $this->tick('05:06'));
        $this->assertSame([], $this->graphCalls);
    }

    public static function intervalOff(): array
    {
        return ['empty' => [null], 'zero' => [0]];
    }

    #[DataProvider('intervalOff')]
    public function test_S_323_1_7_interval_empty_or_zero_keeps_the_exact_time_schedule(?int $interval): void
    {
        Sync::setSchedule('10:00,15:00');
        Sync::setInterval($interval);
        $this->lastSync('08:00:00');

        $this->assertNull(Sync::interval());
        $this->assertSame(0, $this->tick('09:00'), 'an hour after the last sync is not a schedule time');
        $this->assertSame(0, $this->tick('09:59'));
        $this->assertSame(1, $this->tick('10:00'));
        $this->assertSame(0, $this->tick('10:01'));
        $this->assertSame(1, $this->tick('15:00'));
    }

    public function test_S_323_1_7_an_empty_or_zero_setting_reads_as_off(): void
    {
        foreach (['', '0', ' 0 '] as $raw) {
            \App\Models\AppSetting::set(Sync::INTERVAL, $raw);
            $this->assertNull(Sync::interval(), "'{$raw}' is off");
        }
        \App\Models\AppSetting::set(Sync::INTERVAL, '60');
        $this->assertSame(60, Sync::interval());
    }

    public static function badIntervals(): array
    {
        return [
            'text'      => ['abc'],
            'decimal'   => ['60.5'],
            'negative'  => ['-5'],
            'under 15'  => ['14'],
            'over 1440' => ['1441'],
        ];
    }

    #[DataProvider('badIntervals')]
    public function test_S_323_1_8_an_invalid_interval_is_refused_with_a_message_and_the_old_value_kept(string $bad): void
    {
        Sync::setInterval(30);
        $this->actingAs($this->user('CEO', 'ceo@example.test'));

        $res = $this->from('/ads_manager/report')->post('/ads_manager/meta/write-mode', ['write_mode' => 'off', 'schedule' => '10:00', 'interval_minutes' => $bad]);

        $res->assertRedirect('/ads_manager/report')->assertSessionHasErrors('interval_minutes');
        $this->assertSame(30, Sync::interval());
        $this->assertTrue(Sync::writeMode(), 'nothing of the refused form is saved');
        $this->followRedirects($res)->assertSee('Interval: whole minutes from 15 to 1440 (empty or 0 = use the schedule times).');
    }

    public function test_S_323_1_8_a_valid_interval_is_saved_and_empty_or_zero_turns_it_off(): void
    {
        $this->actingAs($this->user('CEO', 'ceo@example.test'));

        foreach (['15' => 15, ' 60 ' => 60, '1440' => 1440, '' => null, '0' => null] as $in => $saved) {
            $this->post('/ads_manager/meta/write-mode', ['write_mode' => 'on', 'interval_minutes' => $in])->assertSessionHasNoErrors();
            $this->assertSame($saved, Sync::interval(), "input '{$in}'");
        }
        // A form without the field (an older page) leaves the interval as it is.
        Sync::setInterval(45);
        $this->post('/ads_manager/meta/write-mode', ['write_mode' => 'on'])->assertSessionHasNoErrors();
        $this->assertSame(45, Sync::interval());

        $this->actingAs($this->user('Marketing - OIC', 'oic@example.test'));
        $this->post('/ads_manager/meta/write-mode', ['write_mode' => 'on', 'interval_minutes' => '90'])->assertForbidden();
        $this->assertSame(45, Sync::interval());
    }

    public function test_S_323_1_9_a_long_sync_is_counted_from_its_start_so_the_gap_between_starts_is_the_interval(): void
    {
        Sync::setInterval(60);
        // Started a few seconds into 05:05 (as the scheduler starts it) and took 3 minutes.
        $this->lastSync('05:05:12', 'done', null, '05:08:12');

        $this->assertSame(0, $this->tick('06:04:00'));
        $this->assertSame(1, $this->tick('06:05:00'), 'not 06:08 (its end), and not 06:06 (the seconds of its start)');
    }

    public function test_S_323_1_10_the_account_read_still_follows_each_interval_sync(): void
    {
        Sync::setInterval(60);

        $this->assertSame(1, $this->tick('05:05'));
        $this->assertSame(1, count(array_keys($this->graphCalls, 'me/adaccounts', true)));
        $this->assertSame(1, $this->tick('06:05'));
        $this->assertSame(2, count(array_keys($this->graphCalls, 'me/adaccounts', true)), 'one account read after each sync');
        $this->assertArrayHasKey('111', AccountHealth::stored()['rows']);
    }

    public function test_S_323_2_1_the_report_page_shows_the_interval_and_the_next_automatic_time(): void
    {
        Sync::setInterval(60);
        $this->lastSync('05:05:00');
        $this->lastSync('05:40:00', 'done', $this->user('Marketing - OIC', 'oic@example.test')->id);
        Carbon::setTestNow(Carbon::parse(self::DATE . ' 06:10', 'Asia/Manila'));

        $this->actingAs($this->user('CEO', 'ceo@example.test'));
        $this->get('/ads_manager/report')->assertOk()
            ->assertSee('Every 60 min from the last sync')
            ->assertSee('next ~06:40')
            ->assertSee('name="interval_minutes" value="60"', false);

        $this->actingAs($this->user('Marketing', 'm@example.test'));
        $this->get('/ads_manager/report')->assertOk()
            ->assertSee('Every 60 min from the last sync')->assertSee('next ~06:40')
            ->assertDontSee('name="interval_minutes"', false);
    }

    public function test_S_323_2_1_without_an_interval_the_page_shows_the_times_as_today(): void
    {
        Sync::setSchedule('10:00,15:00');
        $this->actingAs($this->user('Marketing', 'm@example.test'));

        $this->get('/ads_manager/report')->assertOk()
            ->assertSee('Schedule (kapag naka-on ang write mode): 10:00, 15:00 Manila.')
            ->assertDontSee('from the last sync');
    }

    public function test_S_323_2_2_the_last_sync_box_says_scheduled_or_who_pressed_sync_now(): void
    {
        $this->actingAs($this->user('CEO', 'ceo@example.test'));

        $this->lastSync('05:05:00');
        $this->get('/ads_manager/report')->assertOk()->assertSee('2026-11-23 to 2026-11-29 · scheduled');

        $this->lastSync('05:40:00', 'done', $this->user('Marketing - OIC', 'oic@example.test')->id);
        $this->get('/ads_manager/report')->assertOk()->assertSee('2026-11-23 to 2026-11-29 · Marketing - OIC User');
    }
}

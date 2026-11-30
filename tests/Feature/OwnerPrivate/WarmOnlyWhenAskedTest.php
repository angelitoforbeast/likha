<?php

namespace Tests\Feature\OwnerPrivate;

use App\Console\Commands\OwnerPrivateWarm;
use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 332, S-332.1: owner-private:warm reads only the ranges a page asked for in the last wanted_minutes; with none it
 * reads nothing. An open of item-summary that finds a missing or old day asks for its range; a complete, fresh one does
 * not. The numbers are compared with the spec 326 fixtures (SummaryDaysTestCase).
 */
class WarmOnlyWhenAskedTest extends SummaryDaysTestCase
{
    private const HEAVY = ['macro_output', 'ads_manager_reports', 'from_jnts', 'page_sender_mappings'];
    private const DEFAULT_LABEL = self::START . '|' . self::END;

    /** The queries $fn makes on the heavy tables: [[sql, bindings], ...]. */
    private function heavy(callable $fn): array
    {
        $seen = [];
        $on = true;
        DB::listen(function ($q) use (&$seen, &$on) {
            if ($on && preg_match('/["`\s](' . implode('|', self::HEAVY) . ')["`\s]/', ' ' . $q->sql . ' ')) $seen[] = [$q->sql, $q->bindings];
        });
        $fn();
        $on = false;

        return $seen;
    }

    /** Runs the warm; returns its log lines. */
    private function warm(int $exit = 0): array
    {
        $lines = [];
        $on = true;
        Event::listen(MessageLogged::class, function ($e) use (&$lines, &$on) {
            if ($on && str_starts_with($e->message, 'owner-private:warm')) $lines[] = $e->message;
        });
        $this->assertSame($exit, Artisan::call('owner-private:warm'));
        $on = false;

        return $lines;
    }

    /** The day has no numbers any more (since spec 334 a changed day still has its saved ones). */
    private function forget(string $part, string $day): void
    {
        $this->assertTrue(Cache::forget("owner_private:day:v2:$part:$day"), "$part $day was saved");
    }

    private function later(int $minutes, int $seconds = 0): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes)->addSeconds($seconds));
    }

    private function open(array $query, string $role = 'CEO'): \Illuminate\Testing\TestResponse
    {
        return $this->summary($role, $query + ['async' => 1]);
    }

    /** Every day of the default range ready and fresh, and nothing asked for. */
    private function ready(): array
    {
        $this->seedDataset();
        $query = self::views()['ceo-30'][1];
        $this->summary('CEO', $query)->assertOk();
        Cache::forget('owner_private:days:wanted');
        $this->assertSame([], SummaryDays::wanted());

        return $query;
    }

    public function test_S_332_1_1_with_nothing_asked_for_the_warm_reads_nothing_and_says_so(): void
    {
        $this->seedDataset();
        $lines = null;
        $heavy = $this->heavy(function () use (&$lines) { $lines = $this->warm(); });

        $this->assertSame([], $heavy, 'nothing is read from macro_output, ads_manager_reports, from_jnts or page_sender_mappings');
        $this->assertCount(1, $lines, 'one log line per run');
        $this->assertStringContainsString('nothing to do', $lines[0]);
        $this->assertStringContainsString('nothing to do', Artisan::output());
    }

    public function test_S_332_1_2_the_warm_reads_the_default_range_after_the_page_asks_and_stops_after_wanted_minutes(): void
    {
        config(['owner_private.inline_seconds' => 0]);   // nothing is read on the request
        $this->seedDataset();
        [, $query] = self::views()['ceo-30'];

        $this->open($query)->assertStatus(202);
        $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()));
        $lines = null;
        $this->assertNotEmpty($this->heavy(function () use (&$lines) { $lines = $this->warm(); }));
        $this->assertMatchesRegularExpression('/' . preg_quote(self::DEFAULT_LABEL, '/') . ': [1-9]\d* read, 0 missing/', $lines[0]);

        $res = $this->open($query)->assertOk();
        $this->assertSame('hit', $res->json('_cache'));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()));

        // Wanted_minutes after the request the range leaves the list. The days are then older than fresh_minutes, so
        // a run that still took the range would read them.
        $this->later((int) config('owner_private.wanted_minutes'), 1);
        $this->assertSame([], SummaryDays::wanted());
        $this->later((int) config('owner_private.fresh_minutes'));
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame([], $this->heavy(function () use (&$lines) { $lines = $this->warm(); }));
            $this->assertStringContainsString('nothing to do', $lines[0]);
            $this->later(1);
        }
    }

    public function test_S_332_1_3_a_complete_fresh_open_asks_for_nothing(): void
    {
        $query = $this->ready();

        $this->assertSame('hit', $this->open($query)->assertOk()->json('_cache'));
        $this->assertSame([], SummaryDays::wanted());
        // At fresh_minutes exactly the days are still fresh.
        $this->later((int) config('owner_private.fresh_minutes'));
        $this->open($query)->assertOk();
        $this->summary('CEO', $query)->assertOk();
        $this->assertSame([], SummaryDays::wanted());
    }

    public function test_S_332_1_3_an_open_with_one_missing_day_asks_for_its_range_even_when_it_reads_the_day_itself(): void
    {
        $query = $this->ready();

        foreach (['/owner/private' => ['async' => 1], 'the /item pages' => []] as $who => $extra) {
            $this->forget('ads', '2026-11-20');
            $this->assertSame('miss', $this->summary('CEO', $query + $extra)->assertOk()->json('_cache'), $who);
            $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()), $who);
            Cache::forget('owner_private:days:wanted');
        }

        // Not read on the request: the answer is 202 and the range is asked for too.
        config(['owner_private.inline_seconds' => 0]);
        $this->forget('ads', '2026-11-20');
        $this->open($query)->assertStatus(202);
        $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()));
    }

    public function test_S_332_1_3_an_open_with_one_day_older_than_fresh_minutes_asks_for_its_range(): void
    {
        $query = $this->ready();
        // Every day but one is read again later, so only Nov 20's ad spend is old.
        $this->later((int) config('owner_private.fresh_minutes'), 1);
        foreach (SummaryDays::need(self::START, self::END) as $part => $days) {
            foreach ($days as $d) if ($part !== 'ads' || $d !== '2026-11-20') $this->forget($part, $d);
        }
        $this->summary('CEO', $query)->assertOk();

        foreach (['/owner/private' => ['async' => 1], 'the /item pages' => []] as $who => $extra) {
            Cache::forget('owner_private:days:wanted');
            $this->assertSame('hit', $this->summary('CEO', $query + $extra)->assertOk()->json('_cache'), "$who: the old day is shown");
            $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()), $who);
        }
        // The warm reads that one day, and the next open asks for nothing.
        $this->assertStringContainsString(self::DEFAULT_LABEL . ': 1 read, 0 missing', $this->warm()[0]);
        Cache::forget('owner_private:days:wanted');
        $this->open($query)->assertOk();
        $this->assertSame([], SummaryDays::wanted());
    }

    public function test_S_332_1_3_today_asks_by_age_since_spec_334_and_the_days_before_recheck_days_do_not(): void
    {
        // Today was read on the request itself when older than today_seconds. Now its saved numbers show and it is
        // asked for, like any other old day.
        $this->seedDataset();
        [, $today] = self::views()['ceo-30-today'];
        $this->summary('CEO', $today)->assertOk();
        Cache::forget('owner_private:days:wanted');
        $this->later(3);
        $this->assertSame('hit', $this->open($today)->assertOk()->json('_cache'));
        $this->assertSame([self::DEFAULT_LABEL . '|' . self::TODAY], array_keys(SummaryDays::wanted()));

        // A range whose days are all before recheck_days is kept until touched.
        $old = ['start_date' => '2026-08-01', 'end_date' => '2026-08-03'];
        $this->summary('CEO', $old)->assertOk();
        Cache::forget('owner_private:days:wanted');
        $this->later(24 * 60);
        $this->assertSame('hit', $this->open($old)->assertOk()->json('_cache'));
        $this->assertSame([], SummaryDays::wanted());
    }

    public function test_S_332_1_4_several_open_ranges_are_read_newest_first(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $this->seedDataset();
        foreach (['ceo-30', 'ceo-7', 'ceo-1'] as $name) {
            $this->open(self::views()[$name][1])->assertStatus(202);
            $this->later(0, 5);
        }

        $line = $this->warm()[0];
        $at = array_map(fn ($label) => strpos($line, $label . ': '), ['2026-11-28|2026-11-28', '2026-11-22|2026-11-28', self::DEFAULT_LABEL]);
        $this->assertNotContains(false, $at, $line);
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, $line);
        foreach (['ceo-30', 'ceo-7', 'ceo-1'] as $name) {
            $this->assertEquals(self::fixture($name), self::normal($this->open(self::views()[$name][1])->assertOk()->json()), $name);
        }
    }

    public function test_S_332_1_4_a_failed_computation_is_retried_and_keeps_nothing(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $this->seedDataset();
        [, $query] = self::views()['ceo-7'];
        $this->open($query)->assertStatus(202);

        // A part the page cannot do without: the run fails, its locks are released, the next run does the work.
        Schema::rename('ads_manager_reports', 'ads_manager_reports_away');
        $this->assertStringContainsString('owner-private:warm failed', $this->warm(1)[0]);
        Schema::rename('ads_manager_reports_away', 'ads_manager_reports');

        // The J&T part only leaves its columns empty: the run goes on, keeps none of its days, and a later run reads them.
        Schema::table('page_sender_mappings', fn ($t) => $t->renameColumn('PAGE', 'PAGE_AWAY'));
        $this->warm();
        $this->open($query)->assertStatus(202);
        Schema::table('page_sender_mappings', fn ($t) => $t->renameColumn('PAGE_AWAY', 'PAGE'));
        $this->warm();
        $this->assertEquals(self::fixture('ceo-7'), self::normal($this->open($query)->assertOk()->json()));
    }

    public function test_S_332_1_4_a_jnt_read_that_fails_on_the_open_is_read_by_the_next_run(): void
    {
        $this->seedDataset();
        config(['owner_private.inline_seconds' => 600]);
        [, $query] = self::views()['ceo-7'];
        Schema::table('page_sender_mappings', fn ($t) => $t->renameColumn('PAGE', 'PAGE_AWAY'));
        $this->open($query)->assertOk();   // the J&T columns are empty on this answer, as before
        Schema::table('page_sender_mappings', fn ($t) => $t->renameColumn('PAGE_AWAY', 'PAGE'));

        $this->assertArrayHasKey('2026-11-22|2026-11-28', SummaryDays::wanted());
        $this->warm();
        $res = $this->open($query)->assertOk();
        $this->assertSame('hit', $res->json('_cache'));
        $this->assertEquals(self::fixture('ceo-7'), self::normal($res->json()));
    }

    public function test_S_332_1_4_an_overlapping_run_is_skipped(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $this->seedDataset();
        [, $query] = self::views()['ceo-7'];
        $this->open($query)->assertStatus(202);

        $held = Cache::lock(OwnerPrivateWarm::LOCK, 60);
        $this->assertTrue($held->get());
        $lines = null;
        $this->assertSame([], $this->heavy(function () use (&$lines) { $lines = $this->warm(); }));
        $this->assertStringContainsString('skipped: the previous run is still going', $lines[0]);
        $held->release();

        $this->assertStringContainsString('0 missing', $this->warm()[0]);
        $this->open($query)->assertOk();
    }

    public function test_S_332_1_5_without_any_background_run_the_pages_own_asking_completes_the_range_in_bounded_steps(): void
    {
        $this->seedDataset();
        [, $query] = self::views()['ceo-7'];
        // Each read takes longer than the budget, so a request starts at most one run of days.
        config(['owner_private.inline_seconds' => 0.1]);
        $slow = true;
        DB::listen(function ($q) use (&$slow) {
            if ($slow && preg_match('/["`\s](macro_output|ads_manager_reports|from_jnts)["`\s]/', ' ' . $q->sql . ' ') && $q->bindings) usleep(120_000);
        });

        $ready = -1;
        $polls = 0;
        do {
            $res = null;
            $heavy = $this->heavy(function () use (&$res, $query) { $res = $this->open($query); });
            $polls++;
            $days = [];
            foreach ($heavy as [, $bindings]) {
                foreach ($bindings as $b) if (is_string($b) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $b)) $days[$b] = true;
            }
            // A run is at most 7 days (and the day after, the open end of its range).
            if ($days) $this->assertLessThanOrEqual(7, (strtotime(max(array_keys($days))) - strtotime(min(array_keys($days)))) / 86400, "request $polls");
            if ($res->getStatusCode() === 202) {
                $this->assertGreaterThanOrEqual($ready, $res->json('ready'), "request $polls keeps what the earlier ones read");
                $ready = $res->json('ready');
            }
        } while ($res->getStatusCode() === 202 && $polls < 60);
        $slow = false;

        $res->assertOk();
        $this->assertGreaterThan(5, $polls, 'in several steps');
        $this->assertEquals(self::fixture('ceo-7'), self::normal($res->json()));
    }
}

<?php

namespace Tests\Feature\OwnerPrivate;

use App\Console\Commands\OwnerPrivateFill;
use App\Console\Commands\OwnerPrivateWarm;
use App\Services\OwnerPrivate\QueryLimit;
use App\Services\OwnerPrivate\QuietCheck;
use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/**
 * Spec 334, S-334.4: owner-private:fill computes the days of the page's default range that have no saved numbers, in
 * small steps with pauses, and gives way to everything else.
 */
class OwnerPrivateFillTest extends SavedDaysTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->quiet();
    }

    /** The system is quiet for the next $steps checks, then busy (null = always quiet). */
    private function quiet(?int $steps = null): void
    {
        $this->app->bind(QuietCheck::class, fn () => new class($steps) extends QuietCheck {
            public function __construct(public ?int $steps)
            {
            }

            public function busy(): ?string
            {
                return $this->steps !== null && --$this->steps < 0 ? 'the test says so' : null;
            }
        });
    }

    /** Runs the fill; returns its line. */
    private function fill(array $options = [], int $exit = 0): string
    {
        $this->assertSame($exit, Artisan::call('owner-private:fill', $options));

        return trim(Artisan::output());
    }

    private function missing(): int
    {
        return array_sum(array_map('count', (new SummaryDays())->load(SummaryDays::need(self::START, self::END), 0.0)['missing']));
    }

    public function test_S_334_4_1_it_fills_only_the_days_without_numbers_in_steps_and_continues_where_it_stopped(): void
    {
        $query = $this->ready();
        // Changed and old days have numbers: the fill leaves them to an open page. Only these have none:
        $gone = ['orders' => ['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-28'], 'ads' => ['2026-11-28'], 'jnt' => ['2026-09-29', '2026-11-27'], 'projection' => ['2026-11-27', '2026-11-28']];
        foreach ($gone as $part => $days) foreach ($days as $d) Cache::forget(self::entryKey($part, $d));
        $this->later(20);
        SummaryDays::touchAll(['orders', 'ads']);
        $kept = Cache::get(self::entryKey('orders', '2026-11-10'));
        $this->assertSame(10, $this->missing());

        $this->quiet(2);
        $heavy = $this->heavy(function () use (&$line) { $line = $this->fill(); });
        $this->assertStringContainsString('stopped (the test says so)', $line);
        $this->assertSame(6, $this->missing(), 'two steps: 3 days and 1 day of the orders');
        $this->assertSame(['2026-11-01', '2026-11-03', '2026-11-04', '2026-11-05'], self::dates($heavy), 'the ends of the two ranges');
        foreach ($heavy as [$sql]) $this->assertStringContainsString('macro_output', $sql);

        $this->quiet();
        $heavy = $this->heavy(function () use (&$line) { $line = $this->fill(); });
        $this->assertStringContainsString('6 read, 0 left', $line);
        $this->assertNotContains('2026-11-01', self::dates($heavy), 'it goes on from there');
        $this->assertSame(0, $this->missing());
        $this->assertSame($kept, Cache::get(self::entryKey('orders', '2026-11-10')), 'days with numbers are not read again');
        Sleep::assertSleptTimes(1 + 6 - 1 + 1);

        $this->assertSame([], $this->heavy(function () use (&$line) { $line = $this->fill(); }));
        $this->assertStringContainsString('nothing to do', $line);
        Cache::forget('owner_private:days:wanted');
        $this->assertEquals(self::fixture('ceo-30'), self::normal($this->open($query)->assertOk()->json()));
    }

    public function test_S_334_4_1_from_nothing_it_prepares_the_default_range_in_small_steps(): void
    {
        $this->seedDataset();
        $this->assertSame([self::START, self::END], SummaryDays::defaultRange());
        $this->assertSame(150, $this->missing());

        $longest = 0;
        DB::listen(function ($q) use (&$longest) {
            $d = self::dates([[$q->sql, $q->bindings]]);
            if ($d && self::names($q->sql, self::HEAVY)) $longest = max($longest, (strtotime(end($d)) - strtotime($d[0])) / 86400);
        });
        $this->assertStringContainsString('150 read, 0 left', $this->fill());
        $this->assertLessThanOrEqual(3, $longest, 'days per query');

        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res) { $res = $this->open(self::views()['ceo-30'][1]); }));
        $this->assertSame('fresh', $res->assertOk()->json('update.state'));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()));
    }

    public function test_S_334_4_1_a_day_saved_only_in_its_file_has_numbers(): void
    {
        Storage::fake('local');
        config(['owner_private.files' => true]);
        $this->ready();
        Cache::flush();

        $line = null;
        $this->assertSame([], $this->heavy(function () use (&$line) { $line = $this->fill(); }));
        $this->assertStringContainsString('nothing to do', $line);
    }

    public function test_S_334_4_2_it_reads_nothing_when_busy_out_of_time_or_when_something_else_has_the_lock(): void
    {
        $this->seedDataset();
        $label = self::DEFAULT_LABEL;
        $held = fn ($lock) => [fn () => $this->assertTrue($lock->get()), fn () => $lock->release()];
        $cases = [
            'the test says so' => [fn () => $this->quiet(0), fn () => $this->quiet()],
            'time is up' => [fn () => null, fn () => null, ['--seconds' => 0]],
            'another fill' => $held(Cache::lock(OwnerPrivateFill::LOCK, 60)),
            'owner-private:warm is running' => $held(Cache::lock(OwnerPrivateWarm::LOCK, 60)),
            'a page is reading this range' => $held(SummaryDays::lock($label)),
            'a page asked for a range' => [fn () => SummaryDays::want('x', []), fn () => Cache::forget('owner_private:days:wanted')],
        ];
        foreach ($cases as $why => $case) {
            [$on, $off] = $case;
            $on();
            $line = null;
            $this->assertSame([], $this->heavy(function () use (&$line, $case) { $line = $this->fill($case[2] ?? []); }), $why);
            $this->assertStringContainsString($why, $line);
            $off();
        }
        $this->assertSame(150, $this->missing());
        // Every lock was given back.
        $this->assertStringContainsString('0 left', $this->fill());
    }

    public function test_S_334_4_2_it_never_starts_a_second_heavy_read(): void
    {
        // A page of another range is reading: the fill starts nothing.
        $this->seedDataset();
        $line = null;
        $inside = null;
        $this->after('ads_manager_reports', function () use (&$line, &$inside) {
            $inside = $this->heavy(function () use (&$line) { $line = $this->fill(); });
        });
        $this->summary('CEO', ['start_date' => '2026-11-05', 'end_date' => '2026-11-06'])->assertOk();
        $this->assertSame([], $inside);
        $this->assertStringContainsString('another read is going on', $line);

        // A page opens during a step: the fill ends after that step and the warm takes over.
        Cache::forget('owner_private:days:wanted');
        config(['owner_private.inline_seconds' => 0]);
        // (The step has its locks. Its transaction, which only its own connection has, is not open yet.)
        $inside = null;
        Event::listen(KeyWritten::class, function ($e) use (&$inside) {
            if ($inside !== null || $e->key !== 'owner_private:days:reading') return;
            $inside = $this->heavy(fn () => $this->open(self::views()['ceo-30'][1])->assertStatus(202));
        });
        $line = $this->fill();
        $this->assertSame([], $inside, 'the page starts no read of the same range');
        $this->assertStringContainsString('stopped (a page asked for a range)', $line);
        $this->assertStringContainsString('3 read', $line);
        $this->assertStringContainsString('0 missing', $this->warm()[0]);
    }

    public function test_S_334_4_2_the_list_of_reads_forgets_a_read_that_died(): void
    {
        $this->seedDataset();
        Cache::forever('owner_private:days:reading', ['dead' => now()->timestamp - 901]);
        $this->assertStringContainsString('151 read, 0 left', $this->fill());
        Cache::flush();
        Cache::forever('owner_private:days:reading', ['alive' => now()->timestamp - 60]);
        $this->assertStringContainsString('another read is going on', $this->fill());
    }

    public function test_S_334_4_2_a_failed_step_ends_the_run_and_keeps_nothing(): void
    {
        $this->seedDataset();
        $down = ['ads_manager_reports' => false, 'from_jnts' => false];
        foreach (['ads_manager_reports' => 120, 'from_jnts' => 90] as $table => $left) {
            $this->failing($table, $down[$table]);
            $down[$table] = true;
            $this->assertStringContainsString('failed', $this->fill([], 1));
            $down[$table] = false;
            $this->assertSame($left, $this->missing(), $table);
        }
        $this->assertStringContainsString('0 left', $this->fill());
    }

    public function test_S_334_4_2_a_step_that_cannot_be_saved_ends_the_run_instead_of_being_read_again(): void
    {
        $this->seedDataset();
        config(['owner_private.save_wait' => 0]);
        $lock = Cache::lock('owner_private:days:save:orders', 60);
        $this->assertTrue($lock->get());
        $line = null;
        $heavy = $this->heavy(function () use (&$line) { $line = $this->fill(['--seconds' => 20], 1); });
        $this->assertStringContainsString('failed: the orders days could not be saved', $line);
        $this->assertSame(['2026-10-30', '2026-11-01', '2026-11-02'], self::dates($heavy), 'one step');
        $this->assertSame(150, $this->missing());
        $lock->release();
        $this->assertStringContainsString('150 read, 0 left', $this->fill());
    }

    public function test_S_334_4_2_what_counts_as_busy(): void
    {
        config(['owner_private.fill_max_queries' => 6, 'owner_private.fill_max_jobs' => 5]);
        $check = function (?int $queries, int|string $jobs): ?string {
            $q = new class($jobs) {
                public function __construct(private int|string $jobs)
                {
                }

                public function pendingSize($queue = null): int
                {
                    if (!is_int($this->jobs)) throw new \RuntimeException('down');

                    return ['chatbot-high' => min(1, $this->jobs), 'chatbot' => max(0, $this->jobs - 1)][$queue];
                }
            };
            Queue::swap(new class($q) {
                public function __construct(private object $q)
                {
                }

                public function connection(string $name): object
                {
                    return $name === config('queue.chatbot_connection') ? $this->q : throw new \RuntimeException($name);
                }
            });

            return (new class($queries) extends QuietCheck {
                public function __construct(private ?int $queries)
                {
                }

                protected function runningQueries(): int
                {
                    return $this->queries ?? throw new \RuntimeException('down');
                }
            })->busy();
        };

        $this->assertNull($check(6, 5), 'at the limits it is quiet');
        $this->assertStringContainsString('7 queries', $check(7, 0));
        $this->assertStringContainsString('6 jobs', $check(1, 6));
        // What can't be read counts as busy.
        $this->assertStringContainsString('could not be read', $check(null, 0));
        $this->assertStringContainsString('could not be read', $check(1, 'down'));
    }

    /** The fill's events after routes/console.php is read again, as every schedule:run does. */
    private function scheduled(): array
    {
        $this->app->forgetInstance(Schedule::class);
        ScheduleFacade::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        return array_values(array_filter($this->app->make(Schedule::class)->events(), fn ($e) => str_contains((string) $e->command, 'owner-private:fill')));
    }

    public function test_S_334_4_3_the_nightly_run_is_off_until_one_config_value_is_on(): void
    {
        $config = require base_path('config/owner_private.php');
        $this->assertFalse($config['fill_enabled']);
        $this->assertSame('03:15', $config['fill_time']);
        $this->assertSame([], $this->scheduled());

        config(['owner_private.fill_enabled' => true]);
        [$event] = $events = $this->scheduled();
        $this->assertCount(1, $events);
        $this->assertSame('15 3 * * *', $event->expression);
        $this->assertSame('Asia/Manila', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->runInBackground);
        $this->assertGreaterThan((int) config('owner_private.fill_seconds'), $event->expiresAt * 60);

        config(['owner_private.fill_time' => '04:05']);
        $this->assertSame('5 4 * * *', $this->scheduled()[0]->expression);
        config(['owner_private.fill_time' => 'at night']);
        $this->assertSame('15 3 * * *', $this->scheduled()[0]->expression, 'a wrong time is the default one');
    }

    public function test_S_334_4_4_every_select_of_a_step_has_a_time_limit_that_is_put_back(): void
    {
        $this->assertLessThanOrEqual(120, (int) config('owner_private.fill_query_seconds'));
        $this->assertLessThanOrEqual(450, (int) config('owner_private.fill_step_seconds') + (int) config('owner_private.fill_query_seconds'), 'a step, also with a last query that reaches its limit, is well below the 900 s of the locks');

        $this->seedDataset();
        $limits = new class {
            public array $log = [];
        };
        $this->app->bind(QueryLimit::class, fn () => new class($limits) extends QueryLimit {
            public function __construct(private object $limits)
            {
            }

            protected function set(int $ms): mixed
            {
                $this->limits->log[] = ['set', $ms, DB::transactionLevel()];

                return 'the old limit';
            }

            protected function restore(mixed $old): void
            {
                $this->limits->log[] = ['restore', $old, DB::transactionLevel()];
            }
        });
        $seen = [];
        DB::listen(function ($q) use (&$seen, $limits) {
            if (self::names($q->sql, self::HEAVY) && $q->bindings && !str_contains($q->sql, 'sqlite_master')) $seen[] = [end($limits->log)[0] ?? 'none', DB::transactionLevel()];
        });
        $this->assertStringContainsString('0 left', $this->fill());
        $this->assertNotEmpty($seen);
        foreach ($seen as [$state, $level]) {
            $this->assertSame('set', $state, 'every heavy SELECT of the fill runs under the limit');
            $this->assertSame(1, $level, 'in a transaction: after a lost connection it is never run again without the limit');
        }
        $this->assertSame('restore', end($limits->log)[0], 'and the old limit is back');
        $this->assertSame(array_fill(0, count($limits->log) / 2, ['set', 1000 * config('owner_private.fill_query_seconds'), 1]), array_values(array_filter($limits->log, fn ($l) => $l[0] === 'set')));
        foreach (array_filter($limits->log, fn ($l) => $l[0] === 'restore') as $l) $this->assertSame('the old limit', $l[1]);

        // No other read is limited.
        $limits->log = [];
        SummaryDays::touchAll(SummaryDays::PARTS);
        $this->open(self::views()['ceo-30'][1]);
        $this->warm();
        Cache::flush();
        $this->summary('CEO', self::views()['ceo-7'][1])->assertOk();
        $this->assertSame([], $limits->log);
    }

    public function test_S_334_4_4_the_limits_of_each_database(): void
    {
        // MySQL counts in ms and MariaDB in s. Postgres' limit ends with the transaction, so there is nothing to put back.
        $sql = fn (string $driver) => QueryLimit::statements($driver, 60_000);
        $this->assertSame(['SELECT @@SESSION.max_execution_time AS v', 'SET SESSION max_execution_time = ', 60_000], $sql('mysql'));
        $this->assertSame(['SELECT @@SESSION.max_statement_time AS v', 'SET SESSION max_statement_time = ', 60], $sql('mariadb'));
        $this->assertSame([null, 'SET LOCAL statement_timeout = ', 60_000], $sql('pgsql'));
        $this->assertNull($sql('sqlite'));

        // The errors with which they end a query.
        foreach (['3024' => 'Query execution was interrupted, maximum statement execution time exceeded', '1969' => 'Query execution was interrupted (max_statement_time exceeded)', '7' => 'canceling statement due to statement timeout'] as $code => $text) {
            $pdo = new \PDOException("SQLSTATE[HY000]: $text");
            $pdo->errorInfo = ['HY000', (int) $code, $text];
            $this->assertTrue(QueryLimit::reached(new \Illuminate\Database\QueryException('mysql', 'select 1', [], $pdo)), $text);
        }
        $this->assertFalse(QueryLimit::reached(new \RuntimeException('Deadlock found when trying to get lock')));
    }

    /** While $on, each query on $table (whose run has $day, if given) reaches its limit, as MySQL's error 3024. */
    private function slow(string $table, bool &$on, int &$count, ?string $day = null): void
    {
        DB::connection()->beforeExecuting(function ($sql, $bindings) use ($table, &$on, &$count, $day) {
            if (!$on || !$bindings || !self::names($sql, [$table]) || str_contains($sql, 'sqlite_master')) return;
            $dates = self::dates([[$sql, $bindings]]);
            if ($day !== null && !($dates[0] <= $day && $day < end($dates))) return;   // the last date is the day after the run
            $count++;
            throw new \RuntimeException('Query execution was interrupted, maximum statement execution time exceeded');
        });
    }

    /** Runs the fill, which warns about nothing; returns its line, and its lines about skipped days. */
    private function fillAndSkips(): array
    {
        $skips = [];
        $on = true;
        Event::listen(MessageLogged::class, function ($e) use (&$skips, &$on) {
            if ($on && str_contains($e->message, ' skips ')) $skips[] = $e->message;
        });
        $line = null;
        $this->assertSame([], $this->warnings(function () use (&$line) { $line = $this->fill(); }), 'a limit is not an error');
        $on = false;

        return [$line, $skips];
    }

    private function at(int $hours): void
    {
        Carbon::setTestNow(Carbon::parse(self::NOW, 'Asia/Manila')->addHours($hours));
    }

    public function test_S_334_4_6_after_a_limit_it_reads_one_day_at_a_time_and_skips_only_the_day_that_reaches_it_again(): void
    {
        $this->seedDataset();
        $on = true;
        $count = 0;
        $this->slow('ads_manager_reports', $on, $count, '2026-11-10');
        $days = [];
        DB::listen(function ($q) use (&$days) {
            if (!$q->bindings || !self::names($q->sql, ['ads_manager_reports']) || str_contains($q->sql, 'sqlite_master')) return;
            $d = self::dates([[$q->sql, $q->bindings]]);
            $days[] = (int) round((strtotime(end($d)) - strtotime($d[0])) / 86400);
        });
        $skipped = ['owner-private:fill skips ads 2026-11-10 for 23 hours: its read reached its time limit'];
        [$line, $skips] = $this->fillAndSkips();
        $this->assertStringContainsString('150 read, 0 left, 1 skipped after a time limit', $line);
        $this->assertSame($skipped, $skips);
        $this->assertSame(2, $count, 'the read with other days, then the day alone, once');
        $this->assertSame([3, 3, 3, 1], array_slice($days, 0, 4));
        $this->assertSame([1], array_values(array_unique(array_slice($days, 3))), 'one day at a time after the limit');
        $this->assertSame(1, $this->missing());

        // 13 hours later (the same range), the next run doesn't try it, and doesn't say that every day has numbers.
        $this->at(13);
        [$line, $skips] = $this->fillAndSkips();
        $this->assertSame([2, []], [$count, $skips]);
        $this->assertStringContainsString('every other day has numbers, 1 skipped after a time limit', $line);

        // A day that failed at 03:16 is tried again in the next run at 03:15, 23 hours and 59 minutes later. (It failed
        // at 10:00 here, and a new day is missing the next day, too.)
        Carbon::setTestNow(Carbon::parse(self::NOW, 'Asia/Manila')->addHours(22)->addMinutes(59));
        $this->assertSame([2, []], [$count, $this->fillAndSkips()[1]]);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'Asia/Manila')->addHours(23)->addMinutes(59));
        [$line, $skips] = $this->fillAndSkips();
        $this->assertSame([3, $skipped], [$count, $skips]);
        $this->assertStringContainsString('every other day has numbers, 1 skipped after a time limit', $line);
        $this->at(50);
        $on = false;
        [$line] = $this->fillAndSkips();
        $this->assertStringContainsString('0 left in', $line);
        $this->assertNotNull(Cache::get(self::entryKey('ads', '2026-11-10')));
    }

    public function test_S_334_4_6_a_day_stays_skipped_in_its_run_also_when_the_cache_forgets_it(): void
    {
        $this->seedDataset();
        $on = true;
        $count = 0;
        $this->slow('ads_manager_reports', $on, $count, '2026-11-10');
        Event::listen(KeyWritten::class, function ($e) {
            if (str_starts_with($e->key, 'owner_private:days:skip:')) Cache::forget($e->key);
        });
        [$line] = $this->fillAndSkips();
        $this->assertStringContainsString('150 read, 0 left, 1 skipped', $line);
        $this->assertSame(2, $count);
    }

    public function test_S_334_4_6_after_two_days_that_reach_the_limit_alone_the_run_ends_and_says_how_many_are_left(): void
    {
        $this->seedDataset();
        $on = true;
        $count = 0;
        $this->slow('macro_output', $on, $count);
        [$line, $skips] = $this->fillAndSkips();
        $this->assertStringContainsString('stopped (two days reached their time limit alone): 0 read, 149 left, 2 skipped after a time limit', $line);
        $this->assertSame([3, 2], [$count, count($skips)], '3 days, then 1 day twice');
        $this->assertSame(150, $this->missing());
        $this->assertStringContainsString('the time is up', $this->fill(['--seconds' => 0]));
        $this->assertSame(3, $count);
        // The other limits count too: here the system gets busy after one step.
        $this->quiet(1);
        [$line, $skips] = $this->fillAndSkips();
        $this->assertStringContainsString('stopped (the test says so): 0 read, 148 left, 2 skipped', $line);
        $this->assertSame([4, []], [$count, $skips]);
        $this->quiet();

        // The next run tries two others, also of another part.
        [$line, $skips] = $this->fillAndSkips();
        $this->assertStringContainsString('0 read, 146 left, 4 skipped', $line);
        $this->assertCount(2, $skips);
        $on = false;

        // Every query is short, but the step as a whole is too long: the same.
        Cache::flush();
        config(['owner_private.fill_step_seconds' => 0]);
        $this->quiet(2);
        [$line, $skips] = $this->fillAndSkips();
        $this->assertStringContainsString('stopped (the test says so): 0 read, 150 left, 1 skipped', $line);
        $this->assertSame(['owner-private:fill skips orders ' . self::START . ' for 23 hours: its read reached its time limit'], $skips);
    }

    public function test_S_334_4_4_without_a_limit_there_is_no_read(): void
    {
        $this->seedDataset();
        $this->app->bind(QueryLimit::class, fn () => new class extends QueryLimit {
            protected function set(int $ms): mixed
            {
                throw new \RuntimeException('not allowed');
            }
        });
        $line = null;
        $this->assertSame([], array_filter($this->heavy(function () use (&$line) { $line = $this->fill([], 1); }), fn ($q) => $q[1]));
        $this->assertStringContainsString('failed', $line);
    }

    public function test_S_334_4_5_only_a_real_yes_turns_the_fill_on_and_a_wrong_value_leaves_the_files_on(): void
    {
        $read = function (string $name, ?string $value): array {
            $old = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
            if ($value !== null) $_ENV[$name] = $_SERVER[$name] = $value;
            try {
                return require base_path('config/owner_private.php');
            } finally {
                unset($_ENV[$name], $_SERVER[$name]);
                if ($old[0] !== null) $_ENV[$name] = $old[0];
                if ($old[1] !== null) $_SERVER[$name] = $old[1];
                if ($old[2] !== false) putenv("$name=$old[2]");
            }
        };
        foreach (['true', '(true)', '1', 'on', 'yes', 'YES', 'On'] as $v) {
            $this->assertTrue($read('OWNER_PRIVATE_FILL', $v)['fill_enabled'], $v);
            $this->assertTrue($read('OWNER_PRIVATE_FILES', $v)['files'], $v);
        }
        foreach (['false', '0', 'off', 'no', 'NO', 'Off'] as $v) {
            $this->assertFalse($read('OWNER_PRIVATE_FILL', $v)['fill_enabled'], $v);
            $this->assertFalse($read('OWNER_PRIVATE_FILES', $v)['files'], $v);
        }
        foreach ([null, 'nope', 'disabled', 'tru', '2', 'enabled'] as $v) {
            $this->assertFalse($read('OWNER_PRIVATE_FILL', $v)['fill_enabled'], var_export($v, true));
            $this->assertTrue($read('OWNER_PRIVATE_FILES', $v)['files'], var_export($v, true));
        }
    }
}

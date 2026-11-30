<?php

namespace Tests\Feature\OwnerPrivate;

use App\Console\Commands\OwnerPrivateFill;
use App\Console\Commands\OwnerPrivateWarm;
use App\Services\OwnerPrivate\QuietCheck;
use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        // A page of another range (or /item, which takes no lock) is reading: the fill starts nothing.
        $this->seedDataset();
        $line = null;
        $inside = null;
        $this->after('macro_output', function () use (&$line, &$inside) {
            $inside = $this->heavy(function () use (&$line) { $line = $this->fill(); });
        });
        $this->summary('CEO', ['start_date' => '2026-11-05', 'end_date' => '2026-11-06'])->assertOk();
        $this->assertSame([], $inside);
        $this->assertStringContainsString('another read is going on', $line);

        // A page opens during a step: the fill ends after that step and the warm takes over.
        Cache::forget('owner_private:days:wanted');
        config(['owner_private.inline_seconds' => 0]);
        $this->after('macro_output', function () use (&$inside) {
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
        $this->assertStringContainsString('150 read, 0 left', $this->fill());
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
}

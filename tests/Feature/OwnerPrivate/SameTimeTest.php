<?php

namespace Tests\Feature\OwnerPrivate;

use App\Jobs\RecomputePrimaryItemsForAliases;
use App\Services\DailyPrimaryItemService;
use App\Services\ItemAliasResolver;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334, S-334.7: a saved day holds its main items, its orders and the aliases they were grouped by, all from one
 * time, so an answer never combines them with newer ones. The changes are made with the app's real steps: the orders
 * or aliases, then the recompute of daily_page_primary_item, then the marks.
 */
class SameTimeTest extends SavedDaysTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedDataset();
        // The stored main items are the ones the real recompute gives.
        app(DailyPrimaryItemService::class)->recomputeRange(self::FIRST_DAY, self::TODAY);
    }

    private function orders(string $page, string $item, string $day, int $n, int $cod = 599): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('macro_output')->insert(['PAGE' => $page, 'ITEM_NAME' => $item, 'STATUS' => 'Proceed', 'COD' => (string) $cod, 'waybill' => null, 'ts_date' => $day]);
        }
    }

    private function recompute(string ...$days): void
    {
        app(DailyPrimaryItemService::class)->recomputeDates($days);
    }

    private function alias(string $item, string $type): void
    {
        DB::table('item_type_mappings')->updateOrInsert(['item_name' => $item], ['item_type' => $type, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The complete answer before a change. */
    private function complete(array $query): array
    {
        $res = $this->summary('CEO', $query + ['saved' => 1])->assertOk();
        Cache::forget('owner_private:days:wanted');
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
        $this->later(1);

        return self::normal($res->json());
    }

    /**
     * After each step of a change the open still gives the earlier complete answer, at the end it is "updating", and
     * once updated the answer is a full calculation. Returns the two answers' rows by page.
     */
    private function assertOldThenFull(array $query, callable ...$steps): array
    {
        $before = $this->complete($query);
        foreach ($steps as $i => $step) {
            $step();
            $res = null;
            $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }), "step $i: nothing heavy");
            $this->assertEquals($before, self::normal($res->assertOk()->json()), "step $i: the earlier complete answer");
        }
        $this->assertSame('updating', $res->json('update.state'));
        $this->warm();
        $new = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $new->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($new->json()), 'a full calculation');
        $this->assertNotEquals($before, self::normal($new->json()), 'the change changes the answer');

        return [array_column($before['rows'], null, 'page_key'), array_column($new->json('rows'), null, 'page_key')];
    }

    public function test_S_334_7_1_a_page_with_new_orders_and_no_saved_ones_shows_only_with_its_own_numbers(): void
    {
        [$old, $new] = $this->assertOldThenFull(
            self::views()['ceo-30'][1],
            fn () => $this->orders('Pahina Bago', '1 x New Thing', self::END, 9, 450),
            fn () => $this->recompute(self::END),
            fn () => SummaryDays::ordersChanged([self::END]),
        );
        $this->assertArrayNotHasKey('pahina bago', $old);
        $this->assertSame([9, 9], [$new['pahina bago']['orders'], $new['pahina bago']['proceed_orders']]);
    }

    public function test_S_334_7_1_a_changed_main_item_stays_the_old_one_with_the_old_numbers(): void
    {
        [$old, $new] = $this->assertOldThenFull(
            self::views()['ceo-30'][1],
            fn () => $this->orders('Pahina Beta', '1 x Zorblat Lamp', self::END, 40),
            fn () => $this->recompute(self::END),
            fn () => SummaryDays::ordersChanged([self::END]),
        );
        $this->assertSame(['2 x Quillex Fan', '1 x Zorblat Lamp'], [$old['pahina beta']['item_name'], $new['pahina beta']['item_name']]);
        $this->assertSame(40, $new['pahina beta']['orders']);
    }

    public function test_S_334_7_1_a_changed_cod_keeps_the_old_price_and_the_old_dates(): void
    {
        [$old, $new] = $this->assertOldThenFull(
            self::views()['ceo-30'][1],
            fn () => DB::table('macro_output')->where('ts_date', self::END)->where('ITEM_NAME', '1 x Zorblat Lamp')->where('PAGE', 'like', '%lpha%')->update(['COD' => '699']),
            fn () => $this->recompute(self::END),
            fn () => SummaryDays::ordersChanged([self::END]),
        );
        $this->assertEquals([599, 699], [$old['pahina alpha']['price'], $new['pahina alpha']['price']]);
        $this->assertSame(1, $new['pahina alpha']['included_days']);
    }

    public function test_S_334_7_1_every_changed_day_shows_its_own_time(): void
    {
        // The recompute changes two days, and only one of them is read again: each day has its own orders and main item.
        $query = self::views()['ceo-7'][1];
        $this->complete($query);
        foreach (['2026-11-26', self::END] as $d) $this->orders('Pahina Beta', '2 x Quillex Fan', $d, 10, 1499);
        $this->recompute('2026-11-26', self::END);
        $days = (new SummaryDays())->load(['orders' => ['2026-11-26']], 60.0, PHP_INT_MAX)['parts']['orders'];
        $saved = (new SummaryDays())->load(['orders' => [self::END]], 0.0)['parts']['orders'];
        $count = fn (array $day) => [
            array_sum(array_map(fn ($r) => $r[0] === 'pahina beta' && $r[1] === '2 x Quillex Fan' ? (int) $r[2] : 0, $day['o'])),
            (int) array_column($day['p'], null, 0)['pahina beta'][4],
        ];
        [$new, $main] = $count($days['2026-11-26']);
        $this->assertSame($new, $main);
        [$old, $main] = $count($saved[self::END]);
        $this->assertSame($old, $main, 'the old orders with the old main item, not the recomputed one');
    }

    public function test_S_334_7_1_the_orders_and_the_main_items_are_one_read_of_the_database(): void
    {
        $seen = [];
        DB::listen(function ($q) use (&$seen) {
            foreach (['macro_output', 'daily_page_primary_item', 'item_type_mappings'] as $t) {
                if (self::names($q->sql, [$t]) && !str_contains($q->sql, 'sqlite_master') && !str_contains($q->sql, 'pragma')) $seen[$t][] = DB::transactionLevel();
            }
        });
        (new SummaryDays())->load(['orders' => [self::END]], 60.0);
        $this->assertSame([[1], [1]], [$seen['macro_output'], $seen['daily_page_primary_item']]);
        $this->assertContains(1, $seen['item_type_mappings'], 'and the aliases they are grouped by');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_S_334_7_2_a_changed_alias_keeps_the_old_groups_until_all_days_have_the_new_ones(): void
    {
        DB::table('cogs')->insert(['item_name' => 'Lamp Family', 'date' => '2026-11-01', 'unit_cost' => 222]);
        DB::table('cogs_ceo')->insert(['item_name' => 'Lamp Family', 'date' => '2026-11-01', 'unit_cost' => 223]);
        $this->orders('Pahina Alpha', '1 x Zorblat Lamp Pro', self::END, 3);
        $this->recompute(self::END);
        $names = ['1 x Zorblat Lamp', '1 x Zorblat Lamp Pro'];

        [$old, $new] = $this->assertOldThenFull(
            self::views()['ceo-30'][1],
            function () use ($names) { foreach ($names as $n) $this->alias($n, 'Lamp Family'); },
            fn () => (new RecomputePrimaryItemsForAliases($names))->handle(app(DailyPrimaryItemService::class)),
        );
        $this->assertNull($old['pahina alpha']['item_alias']);
        $this->assertSame('Lamp Family', $new['pahina alpha']['item_alias']);
        $this->assertGreaterThan($old['pahina alpha']['orders'], $new['pahina alpha']['orders'], 'both names count');
        $this->assertNotNull($new['pahina alpha']['jnt_total']);
    }

    public function test_S_334_7_2_an_alias_change_is_an_update_before_its_recompute_and_where_the_recompute_never_comes(): void
    {
        // The recompute job comes later, and only for the last 90 days. No mark says that these days have changed.
        $query = self::views()['ceo-30'][1];
        $before = $this->complete($query);
        $this->alias('1 x Zorblat Lamp', 'Lamp Family');
        $res = $this->open($query)->assertOk();
        $this->assertEquals($before, self::normal($res->json()));
        $this->assertSame(['updating', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);
        $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()));
        $this->warm();
        $new = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $new->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($new->json()));
    }

    public function test_S_334_7_2_days_grouped_by_different_aliases_are_never_combined(): void
    {
        $query = self::views()['ceo-30'][1];
        $this->complete($query);
        config(['owner_private.inline_seconds' => 0]);
        $this->alias('1 x Zorblat Lamp', 'Lamp Family');
        app(DailyPrimaryItemService::class)->recomputeForItemNames(['1 x Zorblat Lamp']);

        // One day is read again with the new aliases: there is no complete set any more, so no totals are shown.
        (new SummaryDays())->load(['orders' => [self::END]], 60.0, PHP_INT_MAX);
        $res = $this->open($query)->assertStatus(202);
        $this->assertSame('calculating', $res->json('status'));
        $this->assertNull($res->json('rows'));
        $this->warm();
        $res = $this->open($query)->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
    }

    public function test_S_334_7_2_an_alias_that_changes_none_of_the_days_names_reads_nothing_again(): void
    {
        $query = self::views()['ceo-30'][1];
        $this->complete($query);
        $this->alias('1 x Something Nobody Ordered', 'Something');
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertSame('fresh', $res->assertOk()->json('update.state'));
        $this->assertSame([], SummaryDays::wanted());

        // A new name of a shown item's family has a newer cost: no saved day changes, and the answer is still a full calculation.
        $this->alias('1 x Zorblat Lamp', '1 x Zorblat Lamp');
        $this->alias('Lamp Old Name', '1 x Zorblat Lamp');
        DB::table('cogs')->insert(['item_name' => 'Lamp Old Name', 'date' => '2026-11-27', 'unit_cost' => 301]);
        $res = $this->open($query)->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
        $this->assertEquals(301, array_column($res->json('rows'), null, 'page_key')['pahina alpha']['item_value']);
    }

    public function test_S_334_7_3_a_streak_that_crosses_the_start_keeps_its_old_first_date(): void
    {
        // Beta's fan began on 2026-11-10. On 2026-11-18, before the 7-day range, the main item becomes another one.
        [$old, $new] = $this->assertOldThenFull(
            self::views()['ceo-7'][1],
            fn () => $this->orders('Pahina Beta', '1 x Zorblat Lamp', '2026-11-18', 40),
            fn () => $this->recompute('2026-11-18'),
            fn () => SummaryDays::ordersChanged(['2026-11-18']),
        );
        $this->assertSame(['2026-11-10', '2026-11-19'], [$old['pahina beta']['anchor_first_date'], $new['pahina beta']['anchor_first_date']]);
        $this->assertSame($old['pahina beta']['orders'], $new['pahina beta']['orders']);
    }

    public function test_S_334_7_3_a_streak_that_ends_inside_the_range_uses_the_saved_days(): void
    {
        [$old, $new] = $this->assertOldThenFull(
            self::views()['ceo-7'][1],
            fn () => $this->orders('Pahina Beta', '1 x Zorblat Lamp', '2026-11-25', 40),
            fn () => $this->recompute('2026-11-25'),
            fn () => SummaryDays::ordersChanged(['2026-11-25']),
        );
        $this->assertSame(['2026-11-10', '2026-11-26'], [$old['pahina beta']['anchor_first_date'], $new['pahina beta']['anchor_first_date']]);
        $this->assertSame([7, 3], [$old['pahina beta']['included_days'], $new['pahina beta']['included_days']]);
    }

    /** @return array<string, array{array<string, array{0: ?string, 1?: float|null}>, string, int}> main items by day (null = no row), anchor, days back */
    public static function streaks(): array
    {
        $days = fn (string $from, string $to, ?float $cod, string $item = 'lamp') => array_fill_keys(SummaryDays::span($from, $to), [$item, $cod]);
        $alternating = [];
        foreach (SummaryDays::span('2026-10-01', self::END) as $i => $d) $alternating[$d] = ['lamp', 349.0 + $i % 3];

        return [
            'no days before the range'      => [$days('2026-11-22', self::END, 599.0)],
            'gaps'                          => [$days('2026-10-20', '2026-10-25', 599.0) + $days('2026-11-05', '2026-11-12', 599.0) + $days('2026-11-25', self::END, 599.0)],
            'another item before the range' => [$days('2026-10-01', '2026-11-15', 599.0) + $days('2026-11-17', self::END, 599.0) + ['2026-11-16' => ['fan', 599.0]]],
            'a price step before the range' => [$days('2026-10-01', '2026-11-10', 590.0) + $days('2026-11-11', self::END, 599.0)],
            'one peso up and down'          => [$alternating],
            'days without a price'          => [$days('2026-10-01', '2026-11-18', null) + $days('2026-11-19', self::END, 599.0)],
            'a half peso'                   => [$days('2026-10-01', '2026-11-18', 600.5) + $days('2026-11-19', self::END, 599.5)],
            'over 400 days'                 => [$days('2025-09-01', self::END, 599.0)],
            'over 400 days with gaps'       => [$days('2025-09-01', '2025-10-20', 599.0) + $days('2025-10-28', '2025-12-01', 599.0) + $days('2026-03-01', self::END, 599.0)],
        ];
    }

    #[DataProvider('streaks')]
    public function test_S_334_7_3_the_first_date_is_the_one_of_the_old_streak_check(array $days): void
    {
        DB::table('daily_page_primary_item')->delete();
        foreach (array_chunk($days, 100, true) as $chunk) {
            DB::table('daily_page_primary_item')->insert(array_map(fn ($d, $x) => [
                'ts_date' => $d, 'page_label' => 'Pahina Alpha', 'page_key' => 'pahina alpha', 'primary_item' => '1 x ' . $x[0], 'primary_item_key' => $x[0],
                'primary_orders' => 3, 'total_orders_all' => 3, 'primary_mode_cod' => $x[1],
            ], array_keys($chunk), $chunk));
        }
        // The check of the code before this change, day by day.
        $old = function (string $end) use ($days): string {
            $cod = $days[$end][1] === null ? null : (int) round($days[$end][1]);
            $start = $end;
            for ($d = date('Y-m-d', strtotime("$end -1 day")); $d >= date('Y-m-d', strtotime("$end -400 days")); $d = date('Y-m-d', strtotime("$d -1 day"))) {
                if (!isset($days[$d])) continue;
                [$item, $c] = $days[$d];
                if ($item !== $days[$end][0] || ($cod !== null && $c !== null && abs((int) round($c) - $cod) > 1)) break;
                $start = $d;
            }

            return $start;
        };
        foreach ([['2026-11-22', self::END], [self::END, self::END], [self::START, self::END], ['2026-11-26', '2026-11-27'], ['2025-09-05', self::END]] as [$from, $to]) {
            if (!isset($days[$to])) continue;
            $rows = $this->summary('CEO', ['start_date' => $from, 'end_date' => $to])->assertOk()->json('rows');
            $this->assertSame($old($to), $rows[0]['anchor_first_date'], "$from to $to");
        }
    }

    public function test_S_334_7_3_a_new_start_of_saved_days_needs_only_a_light_read(): void
    {
        $this->complete(self::views()['ceo-30'][1]);
        // The J&T days are those of the same end. Only the main items before the new start have not been saved.
        $query = ['start_date' => '2026-11-14', 'end_date' => self::END];
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertSame(['fresh', 'hit'], [$res->assertOk()->json('update.state'), $res->json('_cache')]);
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
        $this->assertSame([], SummaryDays::wanted());
    }

    /** The days of the part that aren't current. */
    private function changed(string $part = 'orders'): array
    {
        return (new SummaryDays())->load([$part => SummaryDays::span(self::START, self::TODAY)], 0.0)['stale'][$part] ?? [];
    }

    public function test_S_334_7_4_every_recompute_marks_the_days_it_changed_and_no_others(): void
    {
        $days = new SummaryDays();
        $need = ['orders' => SummaryDays::span(self::START, self::TODAY)];
        $days->load($need, null);
        $this->assertSame([], $this->changed());

        $n = 0;
        $writers = [
            'recomputeDates (the imports, a macro_output edit, a live order)' => fn () => $this->recompute('2026-11-20', '2026-11-25'),
            'supply:refresh-primary-items'  => fn () => Artisan::call('supply:refresh-primary-items', ['--last' => 14]),
            'the Primary Items button'      => fn () => $this->postJson('/owner/private/refresh-primary-items', [])->assertOk(),
            'RecomputePrimaryItemsForAliases' => fn () => (new RecomputePrimaryItemsForAliases(['1 x Quillex Fan']))->handle(app(DailyPrimaryItemService::class)),
        ];
        $this->actingAs($this->user('CEO', 'writer@example.test'));
        foreach ($writers as $what => $write) {
            $write();
            $this->assertSame([], $this->changed(), "$what: the same rows mark nothing");
            $this->orders('Pahina Alpha', '1 x Quillex Fan', '2026-11-25', 30 + 60 * $n++, 799 + $n);
            $write();
            $this->assertSame(['2026-11-25'], $this->changed(), $what);
            $days->load($need, null, PHP_INT_MAX);
        }
        // A day whose rows are all gone is changed as well.
        DB::table('macro_output')->where('ts_date', '2026-11-20')->delete();
        $this->recompute('2026-11-20');
        $this->assertSame(['2026-11-20'], $this->changed());
    }

    public function test_S_334_7_4_marks_wait_for_the_commit(): void
    {
        (new SummaryDays())->load(['orders' => [self::END]], null);
        $key = 'owner_private:daytok:orders:' . self::END;
        $mark = Cache::get($key);
        $this->assertNotNull($mark);
        $inside = null;
        DB::transaction(function () use ($key, &$inside) {
            $this->orders('Pahina Alpha', '1 x Quillex Fan', self::END, 50, 799);
            $this->recompute(self::END);
            SummaryDays::ordersChanged([self::END]);
            $inside = Cache::get($key);
            $this->assertStringStartsWith('open:', $inside, 'a read that starts now still reads the old rows: it proves nothing');
        });
        $this->assertNotSame($mark, Cache::get($key));
        $this->assertNotSame($inside, Cache::get($key));
        $this->assertStringStartsNotWith('open:', Cache::get($key));
    }

    public function test_S_334_7_7_a_commit_with_an_unknown_result_marks_the_whole_range(): void
    {
        $need = ['orders' => SummaryDays::span(self::START, self::TODAY)];
        (new SummaryDays())->load($need, null);
        $this->assertSame([], $this->changed());
        // The database commits, and then the connection is lost before its answer.
        $real = DB::connection()->getPdo();
        $fail = true;
        DB::connection()->setPdo(new class($real, $fail) extends \PDO {
            public function __construct(private \PDO $pdo, private bool &$fail)
            {
            }

            public function commit(): bool
            {
                $this->pdo->commit();
                if ($this->fail) throw new \PDOException('SQLSTATE[HY000]: General error: the answer to the commit was lost');

                return true;
            }

            public function beginTransaction(): bool
            {
                return $this->pdo->beginTransaction();
            }

            public function rollBack(): bool
            {
                return $this->pdo->rollBack();
            }

            public function inTransaction(): bool
            {
                return $this->pdo->inTransaction();
            }

            public function exec(string $statement): int|false
            {
                return $this->pdo->exec($statement);
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                return $this->pdo->prepare($query, $options);
            }

            public function lastInsertId(?string $name = null): string|false
            {
                return $this->pdo->lastInsertId($name);
            }

            public function getAttribute(int $attribute): mixed
            {
                return $this->pdo->getAttribute($attribute);
            }
        });
        try {
            $this->orders('Pahina Beta', '1 x Zorblat Lamp', '2026-11-20', 60);
            $thrown = null;
            try {
                $this->recompute('2026-11-20', '2026-11-25');
            } catch (\PDOException $e) {
                $thrown = $e->getMessage();
            }
            $this->assertStringContainsString('the answer to the commit was lost', (string) $thrown, 'the caller still sees the error');
            $this->assertSame('1 x Zorblat Lamp', DB::table('daily_page_primary_item')->where('ts_date', '2026-11-20')->where('page_key', 'pahina beta')->value('primary_item'), 'it was committed');
            $this->assertSame(0, DB::transactionLevel());
            $fail = false;
            $this->assertSame(['2026-11-20', '2026-11-25'], $this->changed(), 'both days, and no others');

            // The database may still be busy with that commit: a read that starts now doesn't make them current.
            (new SummaryDays())->load($need, null, PHP_INT_MAX);
            $this->assertSame(['2026-11-20', '2026-11-25'], $this->changed());
            $this->later(6);
            (new SummaryDays())->load($need, null, PHP_INT_MAX);
            $this->assertSame([], $this->changed());
            $fail = true;
            try {
                app(DailyPrimaryItemService::class)->recomputeRange('2026-11-03', '2026-11-06');
            } catch (\PDOException) {
            }
            $fail = false;
            $this->assertSame(SummaryDays::span('2026-11-03', '2026-11-06'), $this->changed(), 'the whole range');
        } finally {
            DB::connection()->setPdo($real);
        }
    }

    public function test_S_334_7_7_when_the_process_ends_at_the_commit_the_changed_days_are_not_current(): void
    {
        $need = ['orders' => SummaryDays::span(self::START, self::TODAY)];
        (new SummaryDays())->load($need, null);
        $mark = fn (string $d) => Cache::get('owner_private:daytok:orders:' . $d);
        $other = $mark('2026-11-25');
        $this->orders('Pahina Beta', '1 x Zorblat Lamp', '2026-11-20', 60);

        // Right before the real commit, only the day that changes has an open mark.
        $seen = null;
        Event::listen(TransactionCommitting::class, function () use (&$seen, $mark) {
            $seen ??= [$mark('2026-11-20'), $mark('2026-11-25')];
        });
        $this->recompute('2026-11-20', '2026-11-25');
        $this->assertStringStartsWith('open:', $seen[0]);
        $this->assertSame($other, $seen[1], 'a day with the same rows keeps its mark');
        $this->assertStringStartsNotWith('open:', $mark('2026-11-20'));
        $this->assertSame($other, $mark('2026-11-25'));
        (new SummaryDays())->load($need, null, PHP_INT_MAX);
        $this->assertSame([], $this->changed());

        // Now the process ends there: the new rows are committed, and nothing marks the day again.
        SummaryDays::beforeCommit(['orders'], ['2026-11-20']);
        $this->assertSame(['2026-11-20'], $this->changed(), 'the numbers from before are not current');
        (new SummaryDays())->load($need, null, PHP_INT_MAX);   // this read could still see the old rows
        DB::table('daily_page_primary_item')->where('ts_date', '2026-11-20')->update(['primary_orders' => 777]);
        $this->assertSame(['2026-11-20'], $this->changed(), 'nor are those of a read before the commit');
        $this->later(4);
        (new SummaryDays())->load($need, null, PHP_INT_MAX);
        $this->assertContains('2026-11-20', $this->changed());
        // When no commit can be going on any more, one read makes the day current again.
        $this->later(2);
        $rows = (new SummaryDays())->load($need, null, PHP_INT_MAX)['parts']['orders']['2026-11-20']['p'];
        $this->assertNotContains('2026-11-20', $this->changed());
        $this->assertSame(['777'], array_values(array_unique(array_map('strval', array_column($rows, 4)))));
    }

    public function test_S_334_7_7_a_recompute_that_is_rolled_back_only_causes_another_read(): void
    {
        $need = ['orders' => SummaryDays::span(self::START, self::TODAY)];
        (new SummaryDays())->load($need, null);
        $this->orders('Pahina Beta', '1 x Zorblat Lamp', '2026-11-20', 60);
        try {
            DB::transaction(function () {
                $this->recompute('2026-11-20');
                throw new \RuntimeException('the import failed later');
            });
        } catch (\RuntimeException) {
        }
        $this->later(6);
        $days = (new SummaryDays())->load($need, null, PHP_INT_MAX);
        $this->assertSame([], $this->changed());
        $this->assertSame('2 x Quillex Fan', array_column($days['parts']['orders']['2026-11-20']['p'], 2, 0)['pahina beta']);
    }

    public function test_S_334_7_4_a_live_order_marks_its_day_also_when_the_recompute_fails(): void
    {
        (new SummaryDays())->load(['orders' => [self::END], 'projection' => [self::END]], null);
        $this->app->bind(DailyPrimaryItemService::class, fn () => new class extends DailyPrimaryItemService {
            public function recomputeDates(array $dates): array
            {
                throw new \RuntimeException('deadlock');
            }
        });
        (new \ReflectionMethod(LiveOrder::class, 'afterImport'))->invoke((new \ReflectionClass(LiveOrder::class))->newInstanceWithoutConstructor(), '10:00 28-11-2026');
        $this->assertSame(
            ['orders' => [self::END], 'projection' => [self::END]],
            (new SummaryDays())->load(['orders' => [self::END], 'projection' => [self::END]], 0.0)['stale']
        );
    }

    public function test_S_334_7_5_a_day_is_final_only_when_it_was_read_after_it_left_the_recheck_days(): void
    {
        // 2026-09-30 is the first of the last 60 days. It is read now, together with newer days.
        $query = ['start_date' => '2026-09-30', 'end_date' => '2026-10-05'];
        $this->summary('CEO', $query)->assertOk();
        Cache::forget('owner_private:days:wanted');
        DB::table('ads_manager_reports')->insert(['day' => '2026-09-30', 'page_name' => 'Pahina Alpha', 'amount_spent_php' => '7000']);   // nobody marks it

        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'Asia/Manila'));   // the last 60 days begin on 2026-10-03
        $res = $this->open($query)->assertOk();
        $this->assertSame(['updating', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);
        $heavy = $this->heavy(fn () => $this->warm());
        $this->assertContains('2026-09-30', self::dates($heavy), 'read once more');
        $this->assertNotContains('2026-09-15', self::dates($heavy), 'a day that had already left when it was read is final');
        $res = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));

        // From now on it is final. The newer days still become old.
        $this->later(20);
        Cache::forget('owner_private:days:wanted');
        $stale = (new SummaryDays())->load(['ads' => SummaryDays::span('2026-09-30', '2026-10-05')], 0.0)['stale']['ads'];
        $this->assertSame(['2026-10-03', '2026-10-04', '2026-10-05'], $stale);
    }

    public function test_S_334_7_6_known_problem_an_order_that_gets_a_second_day_later_counts_twice_in_the_projection(): void
    {
        // Before this spec too: a day's projection knows only the other days of its waybills that existed when it was
        // read. The day that has the order already isn't marked when another day gets it as well.
        $query = self::views()['ceo-7'][1];
        $this->complete($query);
        $sum = fn (array $payload) => array_sum(array_column($payload['rows'], 'projected_rts_orders'));
        $first = DB::table('macro_output')->where('ts_date', '2026-11-24')->where('PAGE', 'like', '%beta%')->where('waybill', 'like', 'WB%')
            ->whereIn('waybill', DB::table('from_jnts')->select('waybill_number'))->first();
        $this->assertNotNull($first);
        DB::table('macro_output')->insert(['PAGE' => $first->PAGE, 'ITEM_NAME' => $first->ITEM_NAME, 'STATUS' => 'Proceed', 'COD' => $first->COD, 'waybill' => $first->waybill, 'ts_date' => '2026-11-26']);
        SummaryDays::ordersChanged(['2026-11-26']);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->warm();
        $updated = $this->poll($query, $since)->assertOk()->json();
        $this->assertSame($sum($this->fullCompute($query)) + 1, $sum($updated), 'when this is fixed, both are the same');

        // A recent day is read again after fresh_minutes, and then the numbers are right.
        $this->later(16);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->warm();
        $this->assertSame($sum($this->fullCompute($query)), $sum($this->poll($query, $since)->assertOk()->json()));
    }
}

<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\DailyPrimaryItemService;
use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334, S-334.8: an answer has the numbers of every day it needs, or no rows at all, for every caller. The
 * requests are the real ones: /item's before it asked with async (and any other caller without it), and the one that
 * /owner/private, /item and /item/photo send.
 */
class WholeAnswerTest extends SavedDaysTestCase
{
    private const OLD_ITEM = ['saved' => 1];
    private const NEW_ITEM = ['saved' => 1, 'async' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedDataset();
        app(DailyPrimaryItemService::class)->recomputeRange(self::FIRST_DAY, self::TODAY);
    }

    /** @return array<string, array{array}> */
    public static function requests(): array
    {
        return ['without async' => [self::OLD_ITEM], 'with async' => [self::NEW_ITEM]];
    }

    /** Two items that are the main items of several saved days get a new family, with the real recompute. */
    private function changeAliases(): void
    {
        foreach (['1 x Zorblat Lamp' => 'Lamp Family', '1 x Quillex Fan' => 'Fan Family', '2 x Quillex Fan' => 'Fan Family'] as $item => $type) {
            DB::table('item_type_mappings')->updateOrInsert(['item_name' => $item], ['item_type' => $type, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(DailyPrimaryItemService::class)->recomputeForItemNames(['1 x Zorblat Lamp', '1 x Quillex Fan', '2 x Quillex Fan']);
    }

    /** Either every number of a full calculation, or no rows. Returns whether it had rows. */
    private function assertWholeOrNone(TestResponse $res, array $request, array $full, string $what): bool
    {
        if ($res->getStatusCode() === 200) {
            $this->assertEquals($full, self::normal($res->json()), $what);

            return true;
        }
        $this->assertNoRows($res, $request, $what);

        return false;
    }

    private function assertNoRows(TestResponse $res, array $request, string $what): void
    {
        if (isset($request['async'])) {
            $this->assertSame([202, 'calculating'], [$res->getStatusCode(), $res->json('status')], $what);
            $this->assertNull($res->json('rows'), $what);
            $this->assertNotSame('fresh', $res->json('update.state'), $what);

            return;
        }
        // Not JSON: an /item tab from before spec 334 takes any JSON as an answer, and would show its items with zeros.
        $this->assertSame(503, $res->getStatusCode(), $what);
        $this->assertStringStartsWith('text/plain', (string) $res->headers->get('Content-Type'), $what);
        $this->assertSame('The numbers are not ready yet. Reload the page in a minute.', $res->getContent(), $what);
        $this->assertNotEmpty($res->headers->get('Retry-After'), $what);
    }

    #[DataProvider('requests')]
    public function test_S_334_8_1_after_an_alias_change_a_longer_range_gives_all_totals_or_none(array $request): void
    {
        $short = ['start_date' => '2026-11-10', 'end_date' => '2026-11-27'];
        $long = ['start_date' => '2026-11-10', 'end_date' => self::END];
        foreach (['no time' => 0, 'time for a little' => 0.02, 'enough time' => 60] as $what => $inline) {
            Cache::flush();
            DB::table('item_type_mappings')->delete();
            app(DailyPrimaryItemService::class)->recomputeRange(self::FIRST_DAY, self::TODAY);
            config(['owner_private.inline_seconds' => 60]);
            $this->open($short)->assertOk();
            Cache::forget('owner_private:days:wanted');

            $this->changeAliases();
            $full = $this->fullCompute($long);
            $this->assertNotEmpty($full['rows']);
            config(['owner_private.inline_seconds' => $inline]);
            $done = $this->assertWholeOrNone($this->summary('CEO', $long + $request), $request, $full, $what);
            if ($inline === 60) $this->assertTrue($done, 'the days that became missing are read too, while there is time');
            if ($inline === 0) $this->assertFalse($done);
            if ($done) continue;

            // The page (or the person) asks again, and the background reads the rest.
            $this->assertSame(['2026-11-10|' . self::END], array_keys(SummaryDays::wanted()), $what);
            for ($i = 0; $i < 3; $i++) $this->assertWholeOrNone($this->summary('CEO', $long + $request), $request, $full, "$what, again");
            $this->warm();
            $res = $this->summary('CEO', $long + $request);
            $this->assertTrue($this->assertWholeOrNone($res, $request, $full, "$what, after the background"), $what);
            $this->assertSame('fresh', $res->json('update.state'));
        }
    }

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return ['after the orders' => ['macro_output'], 'after the main items' => ['daily_page_primary_item'], 'after the ads' => ['ads_manager_reports'], 'after J&T' => ['from_jnts']];
    }

    #[DataProvider('tables')]
    public function test_S_334_8_10_an_alias_that_changes_between_two_reads_gives_all_totals_or_none(string $table): void
    {
        // In the middle of the first calculation, and of an update.
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        foreach ([self::NEW_ITEM, self::OLD_ITEM] as $request) {
            foreach ([60, 0.02] as $inline) {
                Cache::flush();
                DB::table('item_type_mappings')->delete();
                app(DailyPrimaryItemService::class)->recomputeRange(self::FIRST_DAY, self::TODAY);
                $before = $this->fullCompute($query);
                config(['owner_private.inline_seconds' => $inline]);
                $alias = ['item_name' => '1 x Zorblat Lamp', 'item_type' => 'Lamp Family', 'created_at' => now(), 'updated_at' => now()];
                $during = true;
                $this->after($table, function () use (&$during, $alias) { if ($during) DB::table('item_type_mappings')->insert($alias); });
                $res = $this->summary('CEO', $query + $request);
                $during = false;
                if ($inline === 60) $this->assertSame(1, DB::table('item_type_mappings')->count(), 'it changed in the middle');
                $after = $this->fullCompute($query);
                if ($res->getStatusCode() === 200) $this->assertContains(json_encode(self::normal($res->json())), [json_encode($before), json_encode($after)], "$table, $inline");
                else $this->assertNoRows($res, $request, "$table, $inline");
                DB::table('item_type_mappings')->delete();
                DB::table('item_type_mappings')->insert($alias);
                $this->summary('CEO', $query + $request);
                $this->warm();
                $this->assertTrue($this->assertWholeOrNone($this->summary('CEO', $query + $request), $request, $this->fullCompute($query), "$table, afterwards"));
            }
        }
    }

    #[DataProvider('requests')]
    public function test_S_334_8_10_an_alias_that_changes_after_the_last_check_changes_nothing_in_the_answer(array $request): void
    {
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $this->open($query)->assertOk();
        $full = $this->fullCompute($query);
        foreach (['cogs', 'cogs_ceo', 'page_item_settings', 'supply_excluded_pages'] as $table) {
            // These are read while the rows are built.
            $changed = false;
            $on = true;
            DB::listen(function ($q) use (&$changed, &$on, $table) {
                if (!$on || $changed || !str_starts_with($q->sql, 'select') || !self::names($q->sql, [$table]) || str_contains($q->sql, 'sqlite_master')) return;
                $changed = true;
                $this->changeAliases();
            });
            $res = $this->summary('CEO', $query + $request)->assertOk();
            $on = false;
            $this->assertTrue($changed, $table);
            $this->assertEquals($full, self::normal($res->json()), "$table: the numbers of before the change");

            // The next answer knows it, and has all totals or none.
            $next = $this->summary('CEO', $query + $request)->assertOk();
            $this->assertSame(['updating', null], [$next->json('update.state'), $next->json('update.snapshot')]);
            DB::table('item_type_mappings')->delete();
            app(DailyPrimaryItemService::class)->recomputeRange(self::FIRST_DAY, self::TODAY);
            $this->open($query);
            $this->warm();
            $this->assertEquals($full, self::normal($this->open($query)->assertOk()->json()));
        }
    }

    /** @return array<string, array{string, int}> */
    public static function itemDays(): array
    {
        return ['29 days' => ['2026-03-01', 29], '60 days, with the data' => [self::TODAY, 60], '62 days' => ['2026-08-31', 62]];
    }

    #[DataProvider('itemDays')]
    public function test_S_334_8_11_items_real_default_range_works_from_nothing_to_a_snapshot(string $today, int $days): void
    {
        Carbon::setTestNow(Carbon::parse("$today 10:00", 'Asia/Manila'));
        // As the page sets it: the first day of last month to today.
        $query = ['start_date' => Carbon::parse($today)->startOfMonth()->subMonth()->toDateString(), 'end_date' => $today];
        $need = SummaryDays::need($query['start_date'], $query['end_date']);
        $this->assertSame([$days, $days, 60, $days, 1], array_map('count', [$need['orders'], $need['ads'], $need['jnt'], $need['projection'], $need['before']]));
        config(['owner_private.inline_seconds' => 0]);
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->summary('CEO', $query + self::NEW_ITEM); }));
        $this->assertNoRows($res, self::NEW_ITEM, 'nothing is saved');
        $asked = $res->json('update.since');
        $this->assertLessThan(100, strlen($asked), 'the id fits in an address');
        $this->warm();
        $res = $this->summary('CEO', $query + self::NEW_ITEM + ['asked' => $asked])->assertOk();
        $this->assertSame([$days, 'fresh'], [$res->json('range_days'), $res->json('update.state')]);
        $this->assertNotNull($res->json('update.snapshot'));
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
        $this->assertSame($today === self::TODAY, $res->json('rows') !== []);

        // Changed, updated, and read from an update that has more days than the 30 of /owner/private.
        SummaryDays::touchAll(SummaryDays::PARTS);
        $since = $this->summary('CEO', $query + self::NEW_ITEM)->assertOk()->json('update.since');
        $line = $this->warm()[0];
        $this->assertStringContainsString(': ' . ($days * 3 + 61) . ' read, 0 missing', $line);
        $this->assertSame('fresh', $this->poll($query, $since)->assertOk()->json('update.state'));
    }

    #[DataProvider('requests')]
    public function test_S_334_8_1_old_groups_never_become_empty_columns_when_their_read_fails(array $request): void
    {
        $short = ['start_date' => '2026-11-10', 'end_date' => '2026-11-27'];
        $long = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $this->open($short)->assertOk();
        $this->changeAliases();
        // The new last day is read, so the old groups can't be used, and then the projection can't be read again.
        (new SummaryDays())->load(['projection' => [self::END], 'jnt' => [self::END, '2026-11-27']], 60.0);
        $down = true;
        $this->failing('from_jnts', $down);
        $this->assertNoRows($this->summary('CEO', $long + $request), $request, 'old projection days are not replaced by empty ones');
        $down = false;
        $this->assertWholeOrNone($this->summary('CEO', $long + $request), $request, $this->fullCompute($long), 'afterwards');
    }

    /** @return array<string, array{array}> Requests without saved=1. */
    public static function oldTabs(): array
    {
        return ['/item, /item/photo' => [[]], '/owner/private' => [['async' => 1]]];
    }

    #[DataProvider('oldTabs')]
    public function test_S_334_8_2_without_saved_a_day_that_changes_during_its_read_still_counts(array $request): void
    {
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $this->open($query)->assertOk();
        $ads = '2026-11-20';
        $middle = '2026-11-18';
        foreach ([$middle, self::END] as $d) SummaryDays::ordersChanged([$d]);
        SummaryDays::adsChanged([$ads]);
        $full = $this->fullCompute($query);

        // Each of the three days changes after its own query. (The new orders have no proceed order and no waybill, so
        // the projection, which is read later, counts the same.)
        $changed = [];
        DB::listen(function ($q) use (&$changed, $ads, $middle) {
            if (str_contains($q->sql, 'sqlite_master') || !$q->bindings || !str_starts_with($q->sql, 'select')) return;
            $has = fn (string $day) => in_array($day, array_map(fn ($b) => substr((string) $b, 0, 10), $q->bindings), true);
            if (!isset($changed['ads']) && self::names($q->sql, ['ads_manager_reports']) && $has($ads)) {
                $changed['ads'] = true;
                DB::table('ads_manager_reports')->insert(['day' => $ads, 'page_name' => 'Pahina Beta', 'amount_spent_php' => '4000']);
                SummaryDays::adsChanged([$ads]);
            }
            foreach ([$middle, self::END] as $day) {
                if (isset($changed[$day]) || !self::names($q->sql, ['macro_output']) || !$has($day) || str_contains($q->sql, 'from_jnts')) continue;
                $changed[$day] = true;
                DB::table('macro_output')->insert(['PAGE' => 'Pahina Beta', 'ITEM_NAME' => '2 x Quillex Fan', 'STATUS' => 'Pending', 'COD' => '1499', 'waybill' => null, 'ts_date' => $day]);
                SummaryDays::touch(['orders'], [$day]);
            }
        });
        $res = $this->summary('CEO', $query + $request)->assertOk();
        ksort($changed);
        $this->assertSame([$middle, self::END, 'ads'], array_keys($changed));
        $this->assertEquals($full, self::normal($res->json()), 'every total, with the numbers as they were read');
        $this->assertSame('updating', $res->json('update.state'), 'never called up to date');
        $left = (new SummaryDays())->load(SummaryDays::need($query['start_date'], $query['end_date']), 0.0)['stale'];
        $this->assertEqualsCanonicalizing([$middle, self::END], $left['orders']);
        $this->assertSame([$ads], $left['ads']);

        // They are read by the next load, and the answer has them all.
        $res = $this->summary('CEO', $query + $request)->assertOk();
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
        $this->assertNotEquals($full, self::normal($res->json()));
        $this->assertSame('fresh', $res->json('update.state'));
    }

    #[DataProvider('oldTabs')]
    public function test_S_334_8_2_without_saved_a_day_whose_save_failed_still_counts(array $request): void
    {
        config(['owner_private.save_wait' => 0]);
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $this->open($query)->assertOk();
        SummaryDays::adsChanged(['2026-11-20']);
        DB::table('ads_manager_reports')->insert(['day' => '2026-11-20', 'page_name' => 'Pahina Beta', 'amount_spent_php' => '4000']);
        $full = $this->fullCompute($query);
        $held = Cache::lock('owner_private:days:save:ads', 60);
        $this->assertTrue($held->get());
        $res = $this->summary('CEO', $query + $request)->assertOk();
        $held->release();
        $this->assertEquals($full, self::normal($res->json()));
        $this->assertSame('updating', $res->json('update.state'));
    }

    #[DataProvider('oldTabs')]
    public function test_S_334_8_2_an_old_tab_gets_its_numbers_while_today_keeps_changing(array $request): void
    {
        $query = self::views()['ceo-30-today'][1];
        $this->open($query)->assertOk();
        $full = $this->fullCompute($query);
        // Every query on today takes longer than all the time there is, and changes today again.
        config(['owner_private.inline_seconds' => 0.2]);
        DB::listen(function ($q) {
            if (!$q->bindings || !self::names($q->sql, ['macro_output', 'ads_manager_reports']) || !in_array(self::TODAY, self::dates([[$q->sql, $q->bindings]]), true)) return;
            usleep(250_000);
            SummaryDays::touch(['orders', 'ads', 'projection'], [self::TODAY]);
        });
        // A past day was changed too: it is read first, so that all of the time of a later request is for today.
        SummaryDays::touch(['orders', 'ads', 'projection'], [self::END, self::TODAY]);
        for ($i = 0; $i < 4; $i++) {
            $res = $this->summary('CEO', $query + $request);
            if ($res->getStatusCode() === 200) break;
            $this->assertNoRows($res, $request, "request $i");
        }
        $this->assertSame(200, $res->getStatusCode());
        $this->assertEquals($full, self::normal($res->json()));
        $this->assertNotSame('fresh', $res->json('update.state'));
    }

    #[DataProvider('requests')]
    public function test_S_334_8_3_two_requests_for_a_range_start_one_heavy_read(array $request): void
    {
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $second = null;
        $during = null;
        $this->after('ads_manager_reports', function () use (&$second, &$during, $query, $request) {
            // The first request is reading. The second one comes from another tab (or from /item's second load).
            $during = $this->heavy(function () use (&$second, $query, $request) { $second = $this->summary('CEO', $query + $request); });
        });
        $first = $this->summary('CEO', $query + $request)->assertOk();
        $this->assertSame([], $during, 'it starts no heavy read');
        $this->assertNoRows($second, $request, 'it has no rows');
        $this->assertEquals($this->fullCompute($query), self::normal($first->json()));
    }

    #[DataProvider('requests')]
    public function test_S_334_8_3_every_request_has_the_same_time_and_the_background_does_the_rest(array $request): void
    {
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        config(['owner_private.inline_seconds' => 0]);
        foreach ([$request, array_diff_key($request, ['saved' => 1])] as $r) {
            Cache::flush();
            $res = null;
            $this->assertSame([], $this->heavy(function () use (&$res, $query, $r) { $res = $this->summary('CEO', $query + $r); }));
            $this->assertNoRows($res, $r, 'nothing is ready');
            $this->assertSame(['2026-11-10|' . self::END], array_keys(SummaryDays::wanted()));
            $this->warm();
            $this->assertEquals($this->fullCompute($query), self::normal($this->summary('CEO', $query + $r)->assertOk()->json()));
        }
    }

    #[DataProvider('requests')]
    public function test_S_334_8_3_a_request_starts_no_more_reads_after_its_time(array $request): void
    {
        config(['owner_private.inline_seconds' => 0.1]);
        DB::listen(function ($q) {
            if ($q->bindings && self::names($q->sql, self::HEAVY) && !str_contains($q->sql, 'sqlite_master')) usleep(110_000);
        });
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        foreach ([$request, array_diff_key($request, ['saved' => 1])] as $r) {
            Cache::flush();
            $res = null;
            $heavy = $this->heavy(function () use (&$res, $query, $r) { $res = $this->summary('CEO', $query + $r); });
            $this->assertCount(1, array_filter($heavy, fn ($q) => $q[1]), 'only the run of days that it had begun');
            $this->assertNoRows($res, $r, 'not ready');
        }
    }

    public function test_S_334_8_4_a_fresh_answer_has_the_id_of_its_own_rows(): void
    {
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $highest = fn () => (new SummaryDays())->load(SummaryDays::need($query['start_date'], $query['end_date']), 0.0)['highest'];
        $this->open($query)->assertOk();
        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);
        $asked = $this->open($query)->assertOk()->json('update.since');
        $this->assertSame($asked, $this->poll($query, $asked)->assertStatus(202)->json('update.since'), 'updating keeps the id');
        $this->warm();
        $u = $this->poll($query, $asked)->assertOk()->json('update');
        $this->assertSame('fresh', $u['state']);
        $this->assertNotSame($asked, $u['since']);
        $this->assertGreaterThanOrEqual($highest(), SummaryDays::ticketOf($u['since']));
        $this->assertGreaterThan(SummaryDays::ticketOf($asked), SummaryDays::ticketOf($u['since']));

        // "newer" keeps it too.
        SummaryDays::ordersChanged([self::END]);
        $asked = $this->open($query)->assertOk()->json('update.since');
        $this->warm();
        SummaryDays::ordersChanged([self::END]);
        $u = $this->poll($query, $asked)->assertOk()->json('update');
        $this->assertSame(['newer', $asked], [$u['state'], $u['since']]);

        // After "Calculating…".
        Cache::flush();
        config(['owner_private.inline_seconds' => 0]);
        $asked = $this->open($query)->assertStatus(202)->json('update.since');
        $this->warm();
        $u = $this->open($query + ['asked' => $asked])->assertOk()->json('update');
        $this->assertSame('fresh', $u['state']);
        $this->assertGreaterThanOrEqual($highest(), SummaryDays::ticketOf($u['since']));
    }

    public function test_S_334_8_5_nothing_is_read_or_saved_inside_an_open_transaction(): void
    {
        $query = ['start_date' => '2026-11-10', 'end_date' => self::END];
        $label = SummaryDays::label($query['start_date'], $query['end_date'], null);
        $need = SummaryDays::need($query['start_date'], $query['end_date']);
        DB::beginTransaction();
        try {
            $refused = 0;
            $heavy = $this->heavy(function () use (&$refused, $query, $need, $label) {
                foreach ([fn () => (new SummaryDays())->load($need, 0.0), fn () => (new SummaryDays())->load($need, 60.0), fn () => (new SummaryDays())->fillStep($label, $need)] as $read) {
                    try {
                        $read();
                    } catch (\LogicException $e) {
                        $this->assertStringContainsString('open transaction', $e->getMessage());
                        $refused++;
                    }
                }
                foreach ([self::OLD_ITEM, self::NEW_ITEM, [], ['async' => 1], self::NEW_ITEM + ['refresh' => 1]] as $request) {
                    $res = $this->summary('CEO', $query + $request);
                    $this->assertSame(503, $res->getStatusCode());
                    $this->assertStringStartsWith('text/plain', (string) $res->headers->get('Content-Type'));
                }
            });
            $this->assertSame(3, $refused);
            $this->assertSame([], $heavy);
            $this->assertSame([], SummaryDays::wanted());
            $this->assertNull(Cache::get(self::entryKey('orders', self::END)));
            $this->assertSame(1, DB::transactionLevel(), 'the caller\'s transaction is left as it was');
        } finally {
            DB::rollBack();
        }
        $this->assertEquals($this->fullCompute($query), self::normal($this->open($query)->assertOk()->json()));

        // The reads' own transaction is not one of those.
        $levels = [];
        DB::listen(function ($q) use (&$levels) {
            if ($q->bindings && self::names($q->sql, ['macro_output']) && !str_contains($q->sql, 'sqlite_master')) $levels[DB::transactionLevel()] = true;
        });
        Cache::forget(self::entryKey('orders', self::END));
        $this->assertSame(1, (new SummaryDays())->fillStep($label, $need)['read']);
        $this->assertSame([1], array_keys($levels));
    }
}

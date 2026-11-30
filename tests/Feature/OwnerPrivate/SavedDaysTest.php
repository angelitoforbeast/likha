<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334, S-334.1: item-summary answers from the saved numbers of every day at once, says whether they are
 * updating and since when, and never shows old numbers as up to date. The numbers are compared with the spec 326
 * fixtures and with a full new computation.
 */
class SavedDaysTest extends SavedDaysTestCase
{
    public function test_S_334_1_1_saved_numbers_show_at_once_and_the_warm_reads_only_the_changed_day(): void
    {
        $query = $this->ready();
        $this->later(2);
        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);

        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }), 'no heavy query');
        $res->assertOk();
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()), 'the saved numbers');
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertSame('2026-11-29 10:00', $res->json('update.as_of'));
        $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()));
        $since = $res->json('update.since');

        // Until the warm has read the day, the page's asking gets a small answer without rows.
        $this->assertSame([], $this->heavy(function () use (&$res, $query, $since) { $res = $this->poll($query, $since); }));
        $res->assertStatus(202);
        $this->assertSame('updating', $res->json('status'));
        $this->assertSame('2026-11-29 10:00', $res->json('update.as_of'));
        $this->assertNull($res->json('rows'));
        $this->assertSame([self::START, self::END], [$res->json('start_date'), $res->json('end_date')]);
        $this->assertSame($res->json('total') - 2, $res->json('ready'), 'the orders and the projection of Nov 28 are to be read');

        $lines = null;
        $heavy = $this->heavy(function () use (&$lines) { $lines = $this->warm(); });
        $this->assertStringContainsString(self::DEFAULT_LABEL . ': 2 read, 0 missing', $lines[0]);
        $this->assertSame([], array_values(array_diff(self::dates($heavy), [self::END, self::TODAY])), 'only Nov 28 (and the open end of its range)');
        foreach ($heavy as [$sql]) $this->assertStringNotContainsString('ads_manager_reports', $sql);

        $res = $this->poll($query, $since)->assertOk();
        $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($res->json()), 'the new numbers');
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertSame('2026-11-29 10:00', $res->json('update.updated_at'), 'the other days are of 10:00');
    }

    public function test_S_334_1_2_a_fresh_open_is_one_request_that_reads_and_asks_for_nothing(): void
    {
        $query = $this->ready();
        $this->later(5);

        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $res->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->assertSame('2026-11-29 10:00', $res->json('update.updated_at'));
        $this->assertNull($res->json('update.as_of'));
        $this->assertSame('hit', $res->json('_cache'));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()));
        $this->assertSame([], SummaryDays::wanted());
    }

    public function test_S_334_1_3_todays_saved_numbers_show_first_and_are_updated_afterwards(): void
    {
        $query = $this->ready('ceo-30-today');
        $this->addTodayOrders();

        // Within today_seconds they are up to date.
        $this->later(2);
        $this->assertSame('fresh', $this->open($query)->assertOk()->json('update.state'));
        $this->assertSame([], SummaryDays::wanted());

        $this->later(1);
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertEquals(self::fixture('ceo-30-today'), self::normal($res->assertOk()->json()));
        $this->assertSame(['updating', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);

        $heavy = $this->heavy(fn () => $this->warm());
        $this->assertSame([], array_values(array_diff(self::dates($heavy), [self::TODAY, '2026-11-30'])), 'only today is read');
        $res = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertEquals(self::fixture('ceo-30-today-later'), self::normal($res->json()));
        $this->assertSame(['fresh', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.updated_at')]);
    }

    public function test_S_334_1_3_today_without_saved_numbers_is_calculated_under_the_range_lock(): void
    {
        $query = $this->ready('ceo-30-today');
        foreach (['orders', 'ads'] as $part) Cache::forget(self::entryKey($part, self::TODAY));

        // Another request holds the range: this one starts no second read.
        $lock = SummaryDays::lock(self::DEFAULT_LABEL . '|' . self::TODAY);
        $this->assertTrue($lock->get());
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertSame('calculating', $res->assertStatus(202)->json('status'));
        $lock->release();

        $this->assertEquals(self::fixture('ceo-30-today'), self::normal($this->open($query)->assertOk()->json()));
    }

    public function test_S_334_1_4_one_day_that_never_had_numbers_shows_calculating_and_no_totals(): void
    {
        $query = $this->ready();
        config(['owner_private.inline_seconds' => 0]);

        foreach (['orders' => '2026-11-03', 'ads' => self::END, 'jnt' => '2026-10-05', 'projection' => self::START] as $part => $day) {
            Cache::forget(self::entryKey($part, $day));
            SummaryDays::ordersChanged(['2026-11-20']);   // a changed day doesn't make it ready either
            $res = $this->open($query)->assertStatus(202);
            $this->assertSame('calculating', $res->json('status'), $part);
            $this->assertNull($res->json('rows'), $part);
            $this->assertSame($res->json('total') - 1, $res->json('ready'), "$part: only the day without numbers counts");
            $this->assertSame('calculating', $this->poll($query, '1')->assertStatus(202)->json('status'), "$part: also while the page asks");
            $this->warm();
            $this->assertEquals(self::fixture('ceo-30'), self::normal($this->open($query)->assertOk()->json()), $part);
        }
    }

    public function test_S_334_1_5_after_a_mapping_change_the_old_jnt_numbers_show_as_updating_never_as_up_to_date(): void
    {
        $query = $this->ready();
        DB::table('page_sender_mappings')->insert(['PAGE' => 'Pahina Beta', 'SENDER_NAME' => 'Beta Sender']);   // an exact duplicate: counted twice

        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->assertOk()->json()));
        $this->assertSame(['updating', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);

        $this->assertStringContainsString(': 60 read, 0 missing', $this->warm()[0], 'the J&T days only');
        $new = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertSame('fresh', $new->json('update.state'));
        $this->assertNotEquals(self::fixture('ceo-30'), self::normal($new->json()));
        $this->assertEquals($this->fullCompute($query), self::normal($new->json()));
    }

    public function test_S_334_1_5_mappings_that_cannot_be_read_never_prove_that_the_jnt_numbers_are_current(): void
    {
        $query = $this->ready();
        $down = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$down) {
            if ($down && str_contains($sql, 'page_sender_mappings') && str_contains($sql, 'order by')) throw new \RuntimeException('busy');
        });

        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()));
        // What was read while they couldn't be read isn't current later either, even when it is unreadable again.
        $this->warm();
        $this->assertSame('updating', $this->open($query)->assertOk()->json('update.state'));
        $down = false;
        $this->assertSame('updating', $this->open($query)->assertOk()->json('update.state'));
        $this->warm();
        $this->assertSame('fresh', $this->open($query)->assertOk()->json('update.state'));
    }

    public function test_S_334_1_6_several_ranges_and_two_tabs_each_get_their_own_new_numbers_from_one_read(): void
    {
        $this->ready();
        $thirty = self::views()['ceo-30'][1];
        $seven = self::views()['ceo-7'][1];
        $this->summary('CEO', $seven)->assertOk();
        Cache::forget('owner_private:days:wanted');
        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);

        $tabs = [
            'first tab'  => [$thirty, $this->open($thirty)->assertOk()->json('update.since')],
            'second tab' => [$thirty, $this->open($thirty)->assertOk()->json('update.since')],
            'seven days' => [$seven, $this->open($seven)->assertOk()->json('update.since')],
        ];
        $this->assertCount(2, SummaryDays::wanted(), 'one entry per range');
        $line = $this->warm()[0];
        $this->assertStringContainsString('2 read', $line);
        $this->assertStringContainsString('0 read', $line, 'the second range finds the day already read');

        foreach ($tabs as $tab => [$query, $since]) {
            $res = $this->poll($query, $since)->assertOk();
            $this->assertSame([$query['start_date'], $query['end_date']], [$res->json('start_date'), $res->json('end_date')], $tab);
            $this->assertSame('fresh', $res->json('update.state'), $tab);
            $this->assertEquals($this->fullCompute($query), self::normal($res->json()), $tab);
        }
    }

    public function test_S_334_1_6_a_day_marked_again_does_not_hold_back_the_new_numbers_of_the_update(): void
    {
        $query = $this->ready();
        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->later(1);
        $this->warm();
        SummaryDays::ordersChanged([self::END]);   // changed again before the page asks

        $res = $this->poll($query, $since)->assertOk();
        $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($res->json()), 'the complete new numbers');
        $this->assertSame(['newer', '2026-11-29 10:01'], [$res->json('update.state'), $res->json('update.as_of')], 'but not as up to date');
        $this->assertSame([], SummaryDays::wanted(), 'and nothing more is read for this open');

        // The next open starts one new update.
        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->assertGreaterThan((int) explode('.', $since)[0], (int) explode('.', $res->json('update.since'))[0]);
        $this->poll($query, $res->json('update.since'))->assertStatus(202);
        $this->warm();
        $this->assertSame('fresh', $this->poll($query, $res->json('update.since'))->assertOk()->json('update.state'));
    }

    public function test_S_334_1_6_the_time_is_the_oldest_of_the_days_that_need_an_update(): void
    {
        $query = $this->ready();
        $this->later(4);
        SummaryDays::adsChanged(['2026-11-20']);
        $this->open($query)->assertOk();
        $this->warm();                                  // Nov 20's ad spend is of 10:04, the rest of 10:00
        $this->later(4);
        $this->assertSame('2026-11-29 10:00', $this->open($query)->assertOk()->json('update.updated_at'), 'not newer than the oldest');

        SummaryDays::adsChanged(['2026-11-20']);
        $res = $this->open($query)->assertOk();
        $this->assertSame(['updating', '2026-11-29 10:04'], [$res->json('update.state'), $res->json('update.as_of')]);
        SummaryDays::adsChanged(['2026-11-21']);
        $this->assertSame('2026-11-29 10:00', $this->open($query)->assertOk()->json('update.as_of'));
    }

    /** @return array<string, array{string, string, int}> the table that fails, the part that reads it, the warm's exit code */
    public static function failingReads(): array
    {
        return [
            'J&T counts (the warm goes on)' => ['from_jnts', 'jnt', 0],
            'ad spend (the warm stops)'     => ['ads_manager_reports', 'ads', 1],
        ];
    }

    #[DataProvider('failingReads')]
    public function test_S_334_1_7_a_failed_read_keeps_the_old_numbers_and_says_so_until_it_is_tried_again(string $table, string $part, int $exit): void
    {
        $query = $this->ready('ceo-7');
        $down = false;
        $this->failing($table, $down);
        SummaryDays::touch([$part], ['2026-11-25']);
        $first = $this->open($query)->assertOk();

        $down = true;
        $this->warm($exit);
        $down = false;
        $failed = $this->poll($query, $first->json('update.since'))->assertStatus(202);
        $this->assertSame('failed', $failed->json('status'));
        $this->assertSame('2026-11-29 10:00', $failed->json('update.as_of'));
        $this->assertNull($failed->json('rows'));

        // "Try again": the old numbers, updating again, and the earlier failure no longer counts.
        $again = $this->open($query)->assertOk();
        $this->assertSame('updating', $again->json('update.state'));
        $this->assertEquals(self::fixture('ceo-7'), self::normal($again->json()));
        $this->assertSame('updating', $this->poll($query, $again->json('update.since'))->assertStatus(202)->json('status'));
        $this->warm();
        $this->assertSame('fresh', $this->poll($query, $again->json('update.since'))->assertOk()->json('update.state'));
    }

    public function test_S_334_1_7_todays_numbers_are_never_new_after_a_failed_read(): void
    {
        $query = $this->ready('ceo-30-today');
        $this->addTodayOrders();
        $this->later(3);
        $down = true;
        $this->failing('macro_output', $down);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->warm(1);

        $this->assertSame('failed', $this->poll($query, $since)->assertStatus(202)->json('status'));
        $res = $this->open($query)->assertOk();
        $this->assertSame(['updating', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);
        $this->assertEquals(self::fixture('ceo-30-today'), self::normal($res->json()));
    }

    public function test_S_334_1_7_a_failed_jnt_or_projection_read_uses_the_saved_numbers_and_saves_no_empty_ones(): void
    {
        $query = $this->ready('ceo-7');
        $down = true;
        $this->failing('from_jnts', $down);   // the J&T counts and the projection both read it
        SummaryDays::touch(['jnt', 'projection'], ['2026-11-25']);
        $this->open($query)->assertOk();
        $this->assertNotEmpty($this->warnings(fn () => $this->warm()));

        // Neither the background nor any caller replaces or hides the saved columns.
        foreach ([['async' => 1], []] as $extra) {
            $res = $this->summary('CEO', $query + $extra + ['saved' => 1])->assertOk();
            $this->assertEquals(self::fixture('ceo-7'), self::normal($res->json()));
            $this->assertSame('updating', $res->json('update.state'));
        }
    }

    public function test_S_334_1_7_without_saved_numbers_a_failed_jnt_read_leaves_the_whole_columns_empty_and_is_not_new(): void
    {
        $query = $this->ready('ceo-7');
        $down = false;
        $this->failing('from_jnts', $down);
        // Every J&T day but one is saved: the sum of the others would look like a total.
        Cache::forget(self::entryKey('jnt', '2026-11-10'));
        $down = true;

        foreach (['/owner/private' => ['async' => 1], 'the /item pages' => []] as $who => $extra) {
            $res = $this->summary('CEO', $query + $extra + ['saved' => 1])->assertOk();
            $this->assertNotEmpty($res->json('rows'), $who);
            foreach ($res->json('rows') as $row) $this->assertNull($row['jnt_total'], "$who: {$row['page_key']}");
            $this->assertSame(['failed', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')], $who);
            $this->assertArrayHasKey('2026-11-22|2026-11-28', SummaryDays::wanted(), $who);
            $this->assertNull(Cache::get(self::entryKey('jnt', '2026-11-10')), "$who: nothing empty is kept");
        }

        $down = false;
        $this->assertEquals(self::fixture('ceo-7'), self::normal($this->open($query)->assertOk()->json()));
    }

    public function test_S_334_1_10_jnt_days_with_two_sender_mappings_are_named_only_when_they_really_differ(): void
    {
        Storage::fake('local');
        config(['owner_private.files' => true]);
        $query = $this->ready();
        $mixed = function (string $state, bool $is, string $what) use ($query) {
            $res = $this->open($query)->assertOk();
            $this->assertSame([$state, $is], [$res->json('update.state'), $res->json('update.mixed_mappings')], $what);
            if ($is) $this->assertNull($res->json('update.snapshot'));
        };
        $mixed('fresh', false, 'before');
        SummaryDays::touch(['jnt'], ['2026-11-20']);
        $mixed('updating', false, 'a changed day, the same mapping');

        DB::table('page_sender_mappings')->insert(['PAGE' => 'Pahina Beta', 'SENDER_NAME' => 'Beta Sender']);
        $mixed('updating', false, 'all days still have the old mapping');
        (new SummaryDays())->load(['jnt' => ['2026-11-20', '2026-11-21']], 60.0, PHP_INT_MAX);
        $mixed('updating', true, 'two days have the new one');
        foreach (SummaryDays::need(self::START, self::END) as $p => $days) {
            foreach ($days as $d) Cache::forget(self::entryKey($p, $d));
        }
        $mixed('updating', true, 'also from the files');

        // The update fails after some days: it stays named until all days have the new mapping.
        $since = $this->open($query)->json('update.since');
        $down = true;
        $this->failing('from_jnts', $down);
        $this->warm();
        $failed = $this->poll($query, $since)->assertStatus(202);
        $this->assertSame(['failed', true], [$failed->json('status'), $failed->json('update.mixed_mappings')]);
        $down = false;
        $mixed('updating', true, 'opened again after the failure');
        $this->warm();
        $mixed('fresh', false, 'afterwards');
    }

    public function test_S_334_1_10_a_mapping_that_changes_before_the_query_of_a_read_counts_as_another_one(): void
    {
        $query = $this->ready();
        SummaryDays::touch(['jnt'], ['2026-11-20']);
        // The read has looked at the mappings, and they change before its query: its rows have the new ones.
        $done = false;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$done) {
            if ($done || !$bindings || !self::names($sql, ['from_jnts']) || str_contains($sql, 'sqlite_master')) return;
            $done = true;
            DB::table('page_sender_mappings')->insert(['PAGE' => 'Pahina Beta', 'SENDER_NAME' => 'Beta Sender']);
        });
        (new SummaryDays())->load(['jnt' => ['2026-11-20']], 60.0, PHP_INT_MAX);
        $this->assertTrue($done);
        $res = $this->open($query)->assertOk();
        $this->assertSame(['updating', true], [$res->json('update.state'), $res->json('update.mixed_mappings')]);
        // Also when the mapping is as before again: what the query saw isn't known, so the day is read again.
        DB::table('page_sender_mappings')->orderByDesc('id')->limit(1)->delete();
        $res = $this->open($query)->assertOk();
        $this->assertSame(['updating', true], [$res->json('update.state'), $res->json('update.mixed_mappings')]);
        $this->warm();
        $res = $this->open($query)->assertOk();
        $this->assertSame(['fresh', false], [$res->json('update.state'), $res->json('update.mixed_mappings')]);
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
    }

    public function test_S_334_1_11_an_answer_names_its_empty_parts_and_its_time_does_not_cover_them(): void
    {
        $query = $this->ready('ceo-7');
        $need = SummaryDays::need($query['start_date'], $query['end_date']);
        $this->assertSame([], $this->open($query)->json('update.empty'));
        // Ten minutes later, orders, ads and the days before are read again. J&T and the projection are from 10:00.
        $this->later(10);
        SummaryDays::touchAll(['orders', 'ads', 'before']);
        (new SummaryDays())->load(array_intersect_key($need, array_flip(['orders', 'ads', 'before'])), 60.0, PHP_INT_MAX);
        $this->assertSame('2026-11-29 10:00', $this->open($query)->json('update.updated_at'), 'the case: without a failure, 10:00 is the time');

        $fail = [];
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$fail) {
            if (!$bindings || str_contains($sql, 'sqlite_master') || !self::names($sql, ['from_jnts'])) return;
            $part = self::names($sql, ['page_sender_mappings']) ? 'jnt' : 'projection';
            if (in_array($part, $fail, true)) throw new \RuntimeException("$part is not answering");
        });
        foreach ([['jnt'], ['projection'], ['jnt', 'projection']] as $parts) {
            foreach ($parts as $p) Cache::forget(self::entryKey($p, '2026-11-25'));
            $fail = $parts;
            $res = $this->open($query)->assertOk();
            $fail = [];
            $what = implode(' and ', $parts);
            $this->assertSame(['failed', $parts, null, false], [$res->json('update.state'), $res->json('update.empty'), $res->json('update.snapshot'), $res->json('update.mixed_mappings')], $what);
            $this->assertNotEmpty($res->json('rows'));
            foreach ($res->json('rows') as $row) {
                foreach (['jnt' => ['jnt_total', 'jnt_rts_cnt', 'jnt_rts_pct', 'jnt_del_cnt', 'jnt_transit_cnt'], 'projection' => ['mira_rts_pct', 'projected_rts_pct', 'projected_profit_mira', 'projected_profit_last_day_mira']] as $p => $columns) {
                    if (in_array($p, $parts, true)) foreach ($columns as $c) $this->assertNull($row[$c], "$what: $c");
                }
            }
            $this->assertSame(count($parts) === 2 ? '2026-11-29 10:10' : '2026-11-29 10:00', $res->json('update.as_of'), "$what: the time of what is shown");
            $this->assertSame([], $this->open($query)->assertOk()->json('update.empty'), "$what: read again");
        }
    }

    public function test_S_334_5_4_the_item_pages_answer_from_the_saved_numbers_and_ask_for_the_update(): void
    {
        $query = $this->ready();
        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);

        // The requests of /item and /item/photo, also the forced refresh of /item, and those without async.
        foreach (['open' => ['saved' => 1, 'async' => 1], 'forced refresh' => ['refresh' => 1, 'saved' => 1, 'async' => 1], 'without async' => ['saved' => 1]] as $what => $extra) {
            Cache::forget('owner_private:days:wanted');
            $res = null;
            $this->assertSame([], $this->heavy(function () use (&$res, $query, $extra) { $res = $this->summary('CEO', $query + $extra); }), $what);
            $res->assertOk();
            $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()), $what);
            $this->assertSame('updating', $res->json('update.state'), $what);
            $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()), $what);
        }
        // Only fields outside the rows were added.
        $this->assertSame(
            ['update'],
            array_values(array_diff(array_keys($res->json()), array_keys(self::fixture('ceo-30')), ['cached_at', '_cache']))
        );

        // A day without numbers: read on the request while there is time, else there are no rows.
        $this->warm();
        foreach (['with async' => ['saved' => 1, 'async' => 1], 'without' => ['saved' => 1]] as $what => $extra) {
            Cache::forget(self::entryKey('ads', '2026-11-20'));
            config(['owner_private.inline_seconds' => 0]);
            $res = null;
            $this->assertSame([], $this->heavy(function () use (&$res, $query, $extra) { $res = $this->summary('CEO', $query + $extra); }), $what);
            $this->assertSame($what === 'without' ? 503 : 202, $res->getStatusCode());
            config(['owner_private.inline_seconds' => 5]);
            $res = $this->summary('CEO', $query + $extra)->assertOk();
            $this->assertSame('miss', $res->json('_cache'), $what);
            $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($res->json()), $what);
        }
    }

    public function test_S_334_1_8_constant_changes_give_one_update_per_open_and_no_more_reads(): void
    {
        $query = $this->ready('ceo-30-today');
        $label = self::DEFAULT_LABEL . '|' . self::TODAY;
        SummaryDays::ordersChanged([self::END, self::TODAY]);
        $res = $this->open($query)->assertOk();
        $since = $res->json('update.since');

        // Days change before, during and after every run, for 20 minutes. The tab stays open.
        $during = fn () => SummaryDays::touch(SummaryDays::PARTS, [self::END, self::TODAY]);
        DB::listen(function ($q) use (&$during) {
            if ($during && $q->bindings && self::names($q->sql, ['macro_output']) && !str_contains($q->sql, 'sqlite_master')) $during();
        });
        $reads = [];
        $answers = [];
        for ($minute = 0; $minute < 20; $minute++) {
            $lines = [];
            $heavy = count($this->heavy(function () use (&$lines) { $lines = $this->warm(); }));
            $reads[] = [$heavy > 0, preg_match('/: (\d+) read/', $lines[0], $m) ? (int) $m[1] : 0];
            if ($since !== null) {
                $res = $this->poll($query, $since);
                if ($res->getStatusCode() === 200) {
                    $answers[] = [$res->json('update.state'), $res->json('update.as_of')];
                    $since = null;   // the page stops asking
                }
            }
            SummaryDays::adsChanged([self::END]);
            $this->later(1);
        }
        $this->assertSame([[true, 4]], array_slice($reads, 0, 1), 'once each: the three part-days that were changed at the open, and today\'s ad spend, which gets too old during an update');
        $this->assertSame(array_fill(0, 19, [false, 0]), array_slice($reads, 1), 'nothing is read after that');
        $this->assertSame([['newer', '2026-11-29 10:00']], $answers, 'one complete new answer');
        $this->assertSame([], SummaryDays::wanted());

        // The next open, Refresh or reload after a save starts exactly one new update.
        foreach ([[], ['refresh' => 1], []] as $extra) {
            $since = $this->open($query + $extra)->assertOk()->json('update.since');
            $this->assertSame([$label], array_keys(SummaryDays::wanted()));
            $counts = [];
            for ($i = 0; $i < 3; $i++) {
                $counts[] = count($this->heavy(fn () => $this->warm())) > 0;
                $this->later(1);
            }
            $this->assertSame([true, false, false], $counts);
            $this->assertSame('newer', $this->poll($query, $since)->assertOk()->json('update.state'));
            $this->assertSame([], SummaryDays::wanted(), 'the page\'s last question asks for nothing');
        }
        $during = null;
    }

    public function test_S_334_1_8_a_day_that_changes_after_the_update_began_is_not_part_of_it(): void
    {
        $query = $this->ready('ceo-7');
        SummaryDays::adsChanged(['2026-11-25']);
        $since = $this->open($query)->assertOk()->json('update.since');
        SummaryDays::adsChanged(['2026-11-26']);
        $this->assertStringContainsString(': 1 read', $this->warm()[0]);
        $res = $this->poll($query, $since)->assertOk();
        $this->assertSame(['newer', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);
        $this->assertSame([], SummaryDays::wanted());
        $this->assertStringContainsString('nothing to do', $this->warm()[0]);

        // A second tab: its update has the days of its own time, and the first tab's one isn't read for longer.
        $second = $this->open($query)->assertOk()->json('update.since');
        $this->assertStringContainsString(': 1 read', $this->warm()[0]);
        $this->assertSame('fresh', $this->poll($query, $second)->assertOk()->json('update.state'));
        $this->assertSame('fresh', $this->poll($query, $since)->assertOk()->json('update.state'));
    }

    public function test_S_334_1_8_two_tabs_one_after_the_other_both_get_their_new_numbers(): void
    {
        $query = $this->ready('ceo-7');
        SummaryDays::adsChanged(['2026-11-25']);
        $first = $this->open($query)->assertOk()->json('update.since');
        SummaryDays::adsChanged(['2026-11-26']);
        $second = $this->open($query)->assertOk()->json('update.since');
        $this->poll($query, $first)->assertStatus(202);   // the older question doesn't replace the newer update
        $this->assertSame($second, array_values(SummaryDays::wanted())[0]['since']);
        $this->assertStringContainsString(': 2 read', $this->warm()[0]);
        foreach ([$first, $second] as $since) $this->assertSame('fresh', $this->poll($query, $since)->assertOk()->json('update.state'));

        // At the same ticket, with different days: both are read, in whichever order they ask.
        $ids = [];
        foreach (['2026-11-23', '2026-11-24'] as $d) {
            SummaryDays::adsChanged([$d]);
            $id = $this->open($query)->assertOk()->json('update.since');
            $ids[] = $id;
        }
        $this->assertSame(...array_map(fn ($id) => explode('.', $id)[0], $ids));
        $need = SummaryDays::need($query['start_date'], $query['end_date']);
        foreach ([$ids, array_reverse($ids)] as $order) {
            Cache::forget('owner_private:days:wanted');
            foreach ($order as $id) SummaryDays::want('2026-11-22|2026-11-28', $need, $id);
            $this->assertSame($ids[1], array_values(SummaryDays::wanted())[0]['since'], 'the second one has both days');
        }
        // An update that was asked for while the warm was reading another one stays on the list.
        $this->after('ads_manager_reports', fn () => SummaryDays::want('2026-11-22|2026-11-28', $need, '999999999999999999'));
        $this->assertStringContainsString(': 2 read', $this->warm()[0]);
        $this->assertSame('999999999999999999', array_values(SummaryDays::wanted())[0]['since']);
    }

    public function test_S_334_1_8_days_that_get_too_old_during_an_update_are_part_of_it(): void
    {
        // Half of the days were read 5 minutes after the others, so they are too old only a little later.
        $query = $this->ready('ceo-7');
        $this->later(4);
        $need = SummaryDays::need($query['start_date'], $query['end_date']);
        SummaryDays::touchAll(['ads', 'jnt']);
        (new SummaryDays())->load(['ads' => $need['ads'], 'jnt' => $need['jnt']], 60.0, PHP_INT_MAX);
        $this->later(12);
        $res = $this->open($query)->assertOk();
        $this->assertSame('updating', $res->json('update.state'));
        $this->warm();
        $this->later(4);
        $this->assertSame('fresh', $this->poll($query, $res->json('update.since'))->assertOk()->json('update.state'), 'no "newer changes" only because of the age');
    }

    public function test_S_334_1_8_a_wrong_update_number_never_hides_numbers_or_fails(): void
    {
        $query = $this->ready('ceo-7');
        SummaryDays::adsChanged(['2026-11-25']);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->assertMatchesRegularExpression('/^\d+\.[A-Za-z0-9_-]+$/', $since);
        [$ticket] = explode('.', $since);
        // Without the days, or with days of another range, every day that needs it counts.
        foreach ([$ticket, $ticket . '.', $ticket . '.AA'] as $odd) $this->poll($query, $odd)->assertStatus(202);
        // Anything else is a normal open.
        foreach (['x', '-5', $ticket . '.a b', $ticket . '.a.b', str_repeat('9', 40)] as $wrong) {
            $this->assertSame('updating', $this->poll($query, $wrong)->assertOk()->json('update.state'), $wrong);
        }
        $this->getJson('/owner/private/item-summary?async=1&saved=1&since[]=1&asked[]=2&' . http_build_query($query))->assertOk();
    }

    public function test_S_334_1_8_an_update_in_several_runs_reads_each_day_once(): void
    {
        $query = $this->ready('ceo-7');
        SummaryDays::touchAll(['orders', 'ads']);
        $since = $this->open($query)->assertOk()->json('update.since');
        // The first run ends after one part. A day of it changes again before the second run.
        $need = SummaryDays::need($query['start_date'], $query['end_date']);
        (new SummaryDays())->load(['orders' => $need['orders']], 60.0, (int) explode('.', $since)[0]);
        SummaryDays::touch(['orders'], [self::END]);
        $heavy = $this->heavy(fn () => $this->warm());
        foreach ($heavy as [$sql]) $this->assertStringNotContainsString('macro_output', $sql, 'the orders were already read for this update');
        $this->assertNotEmpty($heavy);
        $this->assertSame('newer', $this->poll($query, $since)->assertOk()->json('update.state'));
        $this->assertSame([], SummaryDays::wanted());
    }

    public function test_S_334_1_8_calculating_and_its_update_are_one_update(): void
    {
        $query = $this->ready('ceo-7');
        config(['owner_private.inline_seconds' => 0]);
        Cache::forget(self::entryKey('ads', self::END));
        SummaryDays::ordersChanged(['2026-11-25']);
        $first = $this->open($query)->assertStatus(202);
        $asked = $first->json('update.since');
        $this->assertNotNull($asked);
        $this->open($query + ['asked' => $asked])->assertStatus(202);
        $this->assertSame($asked, SummaryDays::wanted()['2026-11-22|2026-11-28']['since'], 'it doesn\'t start another one');
        (new SummaryDays())->load(['ads' => [self::END]], 60.0);

        // Numbers for every day: they show at once, and the same update goes on with the day that was changed at first.
        $res = $this->open($query + ['asked' => $asked])->assertOk();
        $this->assertSame(['updating', $asked], [$res->json('update.state'), $res->json('update.since')]);
        $this->warm();
        SummaryDays::ordersChanged(['2026-11-25']);
        $this->assertSame('newer', $this->poll($query, $asked)->assertOk()->json('update.state'));
        $this->assertSame('newer', $this->open($query + ['asked' => $asked])->assertOk()->json('update.state'));
        $this->assertSame([], SummaryDays::wanted());
    }

    public function test_S_334_1_9_a_tab_from_before_the_release_never_gets_changed_numbers_as_new_ones(): void
    {
        // It can't say that its numbers are updating, so its requests (without saved=1) work as before: Refresh waits
        // for a full new read, at most inline_seconds per request, and the rest is read in the background.
        $query = $this->ready();
        config(['owner_private.inline_seconds' => 0]);
        $this->changeNov28Orders();
        $old = ['async' => 1];
        $res = $this->summary('CEO', $query + $old + ['refresh' => 1])->assertStatus(202);
        $this->assertSame('calculating', $res->json('status'));
        $this->assertNull($res->json('rows'));
        for ($i = 0; $i < 2; $i++) $this->summary('CEO', $query + $old)->assertStatus(202);   // its "Calculating..." asking
        $this->warm();
        $res = $this->summary('CEO', $query + $old)->assertOk();
        $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($res->json()));

        // A normal load of the old tab after a change, and today.
        SummaryDays::adsChanged(['2026-11-20']);
        $this->summary('CEO', $query + $old)->assertStatus(202);
        // Old /item tabs get no rows until every day is read, in the background or on their request, also after Refresh.
        DB::table('ads_manager_reports')->insert(['day' => '2026-11-21', 'page_name' => 'Pahina Beta', 'amount_spent_php' => '4000']);
        $this->assertSame(503, $this->summary('CEO', $query + ['refresh' => 1])->getStatusCode());
        $this->warm();
        $this->assertEquals($this->fullCompute($query), self::normal($this->summary('CEO', $query)->assertOk()->json()));
        config(['owner_private.inline_seconds' => 600]);
        $res = $this->summary('CEO', $query + ['refresh' => 1])->assertOk();
        $this->assertSame(['fresh', 'refresh'], [$res->json('update.state'), $res->json('_cache')]);
        $this->assertEquals($this->fullCompute($query), self::normal($res->json()));
    }
}

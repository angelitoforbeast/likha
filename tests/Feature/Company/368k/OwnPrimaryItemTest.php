<?php

namespace Tests\Feature\Company\S368k;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Services\DailyPrimaryItemService;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368k: with two companies each view works out the primary item, its price (mode COD), the second item, the tie flag
 * and the end-date anchor from its own orders only. "TELE 1" is a channel name likha tagged; incepxion's orders use it too
 * (told apart by order id). Nov 30 to Dec 3, every day likha sells Item A at 100 four times on TELE 1, so the stored
 * roster (every order on the name) says Item A. incepxion's own orders on TELE 1: Nov 30 Item C at 200 three times; Dec 1
 * and Dec 2 Item B at 150 twice and Item C at 200 once; Dec 3 Item B twice and Item C twice, a tie its own Dec 2 pick
 * (Item B) decides (Item C's higher price would win without it). So incepxion's anchor on Dec 3 is Item B at 150, a tie,
 * second Item C (2), its streak from Dec 1.
 */
class OwnPrimaryItemTest extends SliceCTestCase
{
    private const DAY = ['start_date' => '2026-12-03', 'end_date' => '2026-12-03'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Manila'));
        $n = 0;
        $order = function (string $day, string $item, string $cod, ?string $co) use (&$n) {
            $id = $this->macro('TELE 1', ['ITEM_NAME' => $item, 'ts_date' => $day, 'COD' => $cod, 'waybill' => 'W' . (++$n), 'fb_name' => 'Buyer ' . $n]);
            if ($co !== null) $this->stamp($id, $co);
        };
        foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03'] as $d) {
            for ($i = 0; $i < 4; $i++) $order($d, 'Item A', '100', null);
        }
        for ($i = 0; $i < 3; $i++) $order('2026-11-30', 'Item C', '200', 'incepxion');
        foreach (['2026-12-01' => 1, '2026-12-02' => 1, '2026-12-03' => 2] as $d => $c) {
            for ($i = 0; $i < 2; $i++) $order($d, 'Item B', '150', 'incepxion');
            for ($i = 0; $i < $c; $i++) $order($d, 'Item C', '200', 'incepxion');
        }
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // Spec 368l (i): item settings are per company (host_scope): each company has its own rows.
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['Item A', 100], ['Item B', 150]] as [$item, $cod]) {
                DB::table('page_item_settings')->insert(['page_name' => 'TELE 1', 'item_name' => $item, 'effective_date' => '2026-11-01',
                    'rts_pct' => 10, 'mode_cod_int' => $cod, 'created_at' => now(), 'updated_at' => now()] + Company::hostColumns($host));
            }
        }
        // The stored roster, as the 03:50 recompute writes it for the server's company: every order on its page names.
        Company::as('likha', fn () => (new DailyPrimaryItemService())->recomputeRange('2026-11-30', '2026-12-03'));
        $this->assertSame('itema', DB::table('daily_page_primary_item')->where('ts_date', '2026-12-03')->where('page_key', 'tele 1')->value('primary_item_key'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actAs(string $co, string $role = 'CEO'): void
    {
        $this->signIn($co, $role);
        Company::flush();
        Cache::flush();
    }

    private function summaryRow(array $range = self::DAY): array
    {
        $row = collect($this->getJson('/owner/private/item-summary?' . http_build_query($range + ['refresh' => 1]))->assertOk()->json('rows'))
            ->firstWhere('page_key', 'tele 1');
        $this->assertNotNull($row, 'TELE 1 is on the item summary');

        return $row;
    }

    public function test_k1_item_summary_uses_the_view_s_own_primary_item_price_tie_and_streak(): void
    {
        foreach ([['incepxion', 'CEO'], ['incepxion', 'Marketing']] as [$co, $role]) {
            $this->actAs($co, $role);
            $r = $this->summaryRow();
            $this->assertSame(['Item B', true, 150, '2026-12-01', 2], [$r['item_name'], $r['item_is_tie'], (int) $r['price'], $r['anchor_first_date'], $r['orders']],
                "$co $role: its own primary item, price, tie and streak");
        }

        foreach ([['likha', 'CEO'], ['likha', 'Marketing - OIC']] as [$co, $role]) {
            $this->actAs($co, $role);
            $r = $this->summaryRow();
            $this->assertSame(['Item A', false, 100, '2026-11-30', 4], [$r['item_name'], $r['item_is_tie'], (int) $r['price'], $r['anchor_first_date'], $r['orders']],
                "$co $role (the owner too): likha's own");
        }
    }

    public function test_k2_breakdown_matrix_uses_the_view_s_own_roster(): void
    {
        $range = ['start_date' => '2026-12-01', 'end_date' => '2026-12-03'];
        $page = function () use ($range) {
            $pages = $this->get('/owner/private/breakdown?' . http_build_query($range))->assertOk()->viewData('pages');
            $p = collect($pages)->firstWhere('page_key', 'tele 1');
            $this->assertNotNull($p);

            return [$p['anchor_item'], $p['anchor_first_date'], array_map(fn ($c) => [$c['item_key'], $c['mode_cod'], $c['is_tie'], $c['orders']], $p['cells'])];
        };

        $this->actAs('incepxion');
        $this->assertEquals(['Item B', '2026-12-01', [
            '2026-12-01' => ['itemb', 150, false, 2], '2026-12-02' => ['itemb', 150, false, 2], '2026-12-03' => ['itemb', 150, true, 2],
        ]], $page(), "incepxion's own roster");

        $this->actAs('likha');
        $this->assertEquals(['Item A', '2026-11-30', [
            '2026-12-01' => ['itema', 100, false, 4], '2026-12-02' => ['itema', 100, false, 4], '2026-12-03' => ['itema', 100, false, 4],
        ]], $page(), "the owner: likha's own");
    }

    public function test_k3_page_range_uses_the_view_s_own_anchor_and_rows(): void
    {
        $range = fn () => $this->getJson('/owner/private/page-range-breakdown?' . http_build_query(['page_key' => 'tele 1',
            'start_date' => '2026-12-02', 'end_date' => '2026-12-03']))->assertOk()->json();
        $pick = fn (array $j) => [$j['anchor_item'], array_map(fn ($r) => [$r['date'], $r['primary_item'], $r['mode_cod'], $r['is_tie'],
            $r['second_item'], $r['second_orders'], $r['primary_orders'], $r['total_orders']], $j['rows'])];

        $this->actAs('incepxion');
        $this->assertEquals(['Item B', [
            ['2026-12-02', 'Item B', 150, false, 'Item C', 1, 2, 3],
            ['2026-12-03', 'Item B', 150, true, 'Item C', 2, 2, 4],
        ]], $pick($range()), "incepxion's own anchor, price, second item and tie");

        $this->actAs('likha', 'Marketing');
        $this->assertEquals(['Item A', [
            ['2026-12-02', 'Item A', 100, false, null, null, 4, 4],
            ['2026-12-03', 'Item A', 100, false, null, null, 4, 4],
        ]], $pick($range()), "likha's staff: likha's own");
    }

    public function test_k4_daily_projection_prices_the_view_s_own_primary_item(): void
    {
        $gross = function () {
            $rows = $this->getJson('/owner/private/daily/data?' . http_build_query(self::DAY))->assertOk()->json('rows');

            return (float) (collect($rows)->firstWhere('date', '2026-12-03')['proj_gross'] ?? 0);
        };

        $this->actAs('incepxion');
        // Item B at 150, 2 proceed, RTS 10%: 2 x 150 x 0.9.
        $this->assertEqualsWithDelta(270.0, $gross(), 0.001, "incepxion: its own primary item and price");

        $this->actAs('likha');
        // Item A at 100, 4 proceed: 4 x 100 x 0.9.
        $this->assertEqualsWithDelta(360.0, $gross(), 0.001, "the owner: likha's own");
    }

    public function test_k5_one_company_reads_the_stored_roster_and_keeps_no_roster_entry(): void
    {
        DB::table('macro_output_pages')->where('host_scope', 'incepxion')->delete();
        \App\Models\PageSetting::query()->where('value', 'incepxion')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        $this->actAs('likha');
        $this->assertTrue(Company::single());

        $r = $this->summaryRow();
        $this->assertSame(['Item A', 4], [$r['item_name'], $r['orders']], 'the stored roster (every order is the one company\'s)');
        $keys = array_keys((new \ReflectionProperty($s = Cache::store()->getStore(), 'storage'))->getValue($s));
        $this->assertSame([], array_values(array_filter($keys, fn ($k) => str_contains($k, 'roster'))), 'no roster entry or token with one company');
    }

    public function test_k6_an_order_change_renews_the_own_roster(): void
    {
        $this->actAs('incepxion');
        $this->assertSame('Item B', $this->summaryRow()['item_name']);

        // Three more Item C orders on Dec 3 for incepxion, as an import would write them.
        foreach ([1, 2, 3] as $i) {
            $id = $this->macro('TELE 1', ['ITEM_NAME' => 'Item C', 'ts_date' => '2026-12-03', 'COD' => '200', 'waybill' => 'WX' . $i, 'fb_name' => 'New ' . $i]);
            $this->stamp($id, 'incepxion');
        }
        \App\Services\OwnerPrivate\SummaryDays::ordersChanged(['2026-12-03']);
        $r = collect($this->getJson('/owner/private/item-summary?' . http_build_query(self::DAY))->assertOk()->json('rows'))->firstWhere('page_key', 'tele 1');
        $this->assertSame(['Item C', 200], [$r['item_name'], (int) $r['price']], 'read again from its own orders');
    }

    public function test_k7_the_streak_walk_reads_back_in_31_day_chunks_to_the_first_break(): void
    {
        // Shop I (incepxion): Item S at 90 every day from Oct 20 to Dec 3 (45 days, two chunks back), Item T on Oct 19.
        $id = $this->macro('Shop I', ['ITEM_NAME' => 'Item T', 'ts_date' => '2026-10-19', 'COD' => '90', 'waybill' => 'WS0', 'fb_name' => 'S0']);
        $this->stamp($id, 'incepxion');
        for ($t = strtotime('2026-10-20'), $i = 1; $t <= strtotime('2026-12-03'); $t += 86400, $i++) {
            $id = $this->macro('Shop I', ['ITEM_NAME' => 'Item S', 'ts_date' => date('Y-m-d', $t), 'COD' => '90', 'waybill' => 'WS' . $i, 'fb_name' => 'S' . $i]);
            $this->stamp($id, 'incepxion');
        }
        $this->actAs('incepxion');
        $rows = collect($this->getJson('/owner/private/item-summary?' . http_build_query(self::DAY + ['refresh' => 1]))->assertOk()->json('rows'));
        $this->assertSame(['Item S', '2026-10-20'], [$rows->firstWhere('page_key', 'shop i')['item_name'], $rows->firstWhere('page_key', 'shop i')['anchor_first_date']]);
        $this->assertSame('2026-12-01', $rows->firstWhere('page_key', 'tele 1')['anchor_first_date'], 'a short streak stops at its break');

        // The walk kept the days it read, in chunks: Dec 3 back to Oct 3 (two chunks), not the whole 400 days.
        $keys = array_keys((new \ReflectionProperty($s = Cache::store()->getStore(), 'storage'))->getValue($s));
        $days = array_map(fn ($k) => substr($k, -10), array_values(array_filter($keys, fn ($k) => str_contains($k, ':day:v1:incepxion:roster:'))));
        sort($days);
        $this->assertSame(['2026-10-03', '2026-12-03'], [$days[0], end($days)]);
    }

    public function test_k8_each_view_is_priced_with_its_own_company_s_costs_and_fees(): void
    {
        foreach ([['Item A', 40, 'likha'], ['Item B', 99, 'likha'], ['Item B', 60, 'incepxion']] as [$item, $cost, $host]) {
            DB::table('cogs')->insert(['item_name' => $item, 'date' => '2026-11-01', 'unit_cost' => $cost, 'host_scope' => $host]);
        }
        DB::table('fee_settings')->where('host_scope', 'incepxion')->where('setting_key', 'shipping_fee_per_order')->update(['setting_value' => 45]);
        $pick = fn () => [(float) $this->summaryRow()['item_value'], (float) $this->summaryRow()['shipping_fee']];

        $this->actAs('incepxion');
        $this->assertSame([60.0, 45.0], $pick(), "incepxion: its own cost of its own primary item, its own shipping fee");
        $this->actAs('likha');
        $this->assertSame([40.0, 33.0], $pick(), "the owner: likha's own");
    }

    /** Spec 368k review: incepxion's own orders on 20 more pages, Item S at 90 every day from Oct 20 to Dec 3. */
    private function longStreaks(int $pages = 20): void
    {
        $n = 0;
        for ($p = 1; $p <= $pages; $p++) {
            for ($t = strtotime('2026-10-20'); $t <= strtotime('2026-12-03'); $t += 86400) {
                $id = $this->macro('Page ' . $p, ['ITEM_NAME' => 'Item S', 'ts_date' => date('Y-m-d', $t), 'COD' => '90', 'waybill' => 'WP' . (++$n), 'fb_name' => 'P' . $n]);
                $this->stamp($id, 'incepxion');
            }
        }
    }

    /** The roster reads (DailyPrimaryItemService::sliceRows) among the statements $work sends. */
    private function rosterReads(callable $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        return count(array_filter(DB::getQueryLog(), fn ($l) => str_contains($l['query'], 'AS item_label')));
    }

    public function test_k9_a_request_builds_each_roster_day_once_and_the_final_async_open_reads_no_roster(): void
    {
        $this->longStreaks();
        $this->actAs('incepxion');
        // An async open with no inline budget: the days outside the load range are left to the warm ("calculating"), and
        // the open that answers reads no roster from the orders.
        config(['owner_private.inline_seconds' => 0]);
        $q = '/owner/private/item-summary?' . http_build_query(['start_date' => '2026-12-02', 'end_date' => '2026-12-03', 'async' => 1]);
        $status = null;
        for ($i = 0; $i < 8 && $status !== 200; $i++) {
            $reads = $this->rosterReads(function () use ($q, &$status) {
                $status = $this->getJson($q)->status();
            });
            if ($status === 202) {
                $this->assertSame(0, $reads, 'an async open with no budget left computes no roster day');
                \Illuminate\Support\Facades\Artisan::call('owner-private:warm');
            }
        }
        $this->assertSame(200, $status, 'the warm took the streak days');
        $this->assertSame(0, $reads, 'the final open read no roster from the orders');
        $row = collect($this->getJson($q)->json('rows'))->firstWhere('page_key', 'page 1');
        $this->assertSame('2026-10-20', $row['anchor_first_date']);

        $this->actAs('incepxion');
        config(['owner_private.inline_seconds' => 5]);
        // A waiting open (cache emptied): the 20 pages have no break before Oct 20 (a day with no row is passed over), so
        // they walk the 400 days back, in 31-day chunks. Each chunk is read once for all pages and each roster row built once.
        \App\Services\OwnerPrivate\SummaryDays::$rosterRowsBuilt = 0;
        $reads = $this->rosterReads(fn () => $this->summaryRow(self::DAY));
        $this->assertLessThanOrEqual(14, $reads, 'one read per chunk of 31 days (400 days) and the load range, not per page');
        // The roster has 20 x 45 rows of Item S, 4 of TELE 1: each built for the index, the load range's once more.
        $this->assertLessThanOrEqual(20 * 45 + 4 + 21, \App\Services\OwnerPrivate\SummaryDays::$rosterRowsBuilt, 'each row built once per request');
    }

    public function test_k10_a_stale_kept_entry_of_the_day_before_is_not_the_previous_pick(): void
    {
        $this->actAs('incepxion');
        $this->summaryRow(['start_date' => '2026-12-02', 'end_date' => '2026-12-03']); // Dec 2 kept with Item B (2 to 1)

        // Two more Item C orders on Dec 2: Dec 2 is now Item C (3 to 2), so Dec 3's tie (B 2, C 2) goes to Item C.
        foreach ([1, 2] as $i) {
            $id = $this->macro('TELE 1', ['ITEM_NAME' => 'Item C', 'ts_date' => '2026-12-02', 'COD' => '200', 'waybill' => 'WC' . $i, 'fb_name' => 'C' . $i]);
            $this->stamp($id, 'incepxion');
        }
        \App\Services\OwnerPrivate\SummaryDays::ordersChanged(['2026-12-02']);
        $r = collect($this->getJson('/owner/private/item-summary?' . http_build_query(self::DAY))->assertOk()->json('rows'))->firstWhere('page_key', 'tele 1');
        $this->assertSame(['Item C', true, '2026-12-02'], [$r['item_name'], $r['item_is_tie'], $r['anchor_first_date']]);
    }

    public function test_k11_back_to_one_company_the_renewal_writes_no_roster_key(): void
    {
        DB::table('macro_output_pages')->where('host_scope', 'incepxion')->delete();
        \App\Models\PageSetting::query()->where('value', 'incepxion')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        Company::flush();
        Cache::flush();
        $this->assertTrue(Company::single());

        $this->assertTrue(\App\Services\OwnerPrivate\SummaryDays::renewForCompanies());
        $this->assertNotNull(Cache::get('owner_private:daygen:orders'));
        $this->assertNull(Cache::get('owner_private:daygen:roster'), 'the roster is kept only with two or more companies');
    }

    public function test_k12_page_range_own_rows_go_by_date_as_the_stored_ones(): void
    {
        // incepxion's Dec 2 orders name the page in small letters: the label of the range is its first day's, as stored.
        $ids = DB::table('macro_output_pages')->where('host_scope', 'incepxion')->pluck('macro_output_id');
        DB::table('macro_output')->whereIn('id', $ids)->where('ts_date', '2026-12-02')->update(['PAGE' => 'tele 1']);
        $this->actAs('incepxion');
        $j = $this->getJson('/owner/private/page-range-breakdown?' . http_build_query(['page_key' => 'tele 1',
            'start_date' => '2026-12-02', 'end_date' => '2026-12-03']))->assertOk()->json();
        $this->assertSame(['tele 1', ['2026-12-02', '2026-12-03']], [$j['page_label'], array_column($j['rows'], 'date')]);
    }
    /** [anchor_first_date, anchor_included_days, streak_computing] of "Page 1" on the matrix of $range. */
    private function matrixStreak(array $range): array
    {
        $res = $this->get('/owner/private/breakdown?' . http_build_query($range))->assertOk();
        $p = collect($res->viewData('pages'))->firstWhere('page_key', 'page 1');
        $this->assertNotNull($p, 'Page 1 is on the matrix');

        return [$p['anchor_first_date'], $p['anchor_included_days'], $p['streak_computing'] ?? null];
    }

    public function test_k13_a_matrix_open_whose_budget_runs_out_mid_walk_walks_the_days_read_and_says_it_is_computing(): void
    {
        $this->longStreaks(2);
        $this->actAs('incepxion');
        config(['owner_private.inline_seconds' => 0]);
        // The range's days are read; the walk stops at Nov 30, the first day not computed: the start reached so far.
        $this->assertSame(['2026-12-01', 3, true], $this->matrixStreak(['start_date' => '2026-12-01', 'end_date' => '2026-12-03']));
        $this->get('/owner/private/breakdown?start_date=2026-12-01&end_date=2026-12-03')->assertSee('Streak still computing');
        // A range over 31 days: the walk goes through every range day (two chunks), not only the first chunk's.
        $this->assertSame(['2026-11-01', 33, true], $this->matrixStreak(['start_date' => '2026-11-01', 'end_date' => '2026-12-03']));

        // The warm computes the days asked for: the streak is final.
        \Illuminate\Support\Facades\Artisan::call('owner-private:warm');
        $this->assertSame(['2026-10-20', 3, false], $this->matrixStreak(['start_date' => '2026-12-01', 'end_date' => '2026-12-03']));
        $this->get('/owner/private/breakdown?start_date=2026-12-01&end_date=2026-12-03')->assertDontSee('Streak still computing');
    }

    public function test_k14_an_item_summary_open_whose_budget_runs_out_mid_walk_reports_a_stable_total_and_then_the_streak(): void
    {
        $this->longStreaks(2);
        $this->actAs('incepxion');
        config(['owner_private.inline_seconds' => 0]);
        $q = '/owner/private/item-summary?' . http_build_query(['start_date' => '2026-12-02', 'end_date' => '2026-12-03', 'async' => 1]);
        $compute = fn (array $need) => Company::as('incepxion', fn () => (new \App\Services\OwnerPrivate\SummaryDays('incepxion'))->load($need, null));
        // The range's own days computed (as the warm does first): the walk is what runs out of budget.
        $compute(\App\Services\OwnerPrivate\SummaryDays::need('2026-12-02', '2026-12-03', null, true));
        $first = $this->getJson($q)->assertStatus(202);
        // Some streak days computed meanwhile (November): the total stays, ready grows.
        $compute(['roster' => \App\Services\OwnerPrivate\SummaryDays::span('2026-11-01', '2026-11-30')]);
        $second = $this->getJson($q)->assertStatus(202);
        $this->assertSame($first->json('total'), $second->json('total'), 'the total does not shrink as days are computed');
        $this->assertGreaterThan($first->json('ready'), $second->json('ready'));
        $this->assertLessThan($second->json('total'), $second->json('ready'));

        for ($i = 0; $i < 4 && $this->getJson($q)->status() === 202; $i++) \Illuminate\Support\Facades\Artisan::call('owner-private:warm');
        $row = collect($this->getJson($q)->assertOk()->json('rows'))->firstWhere('page_key', 'page 1');
        $this->assertSame('2026-10-20', $row['anchor_first_date']);
    }
}

<?php

namespace Tests\Feature\SummaryOverall;

use Illuminate\Support\Facades\DB;

/**
 * Spec 461: /summary/overall/data?view=date, All Pages with one row per date. Fees: COD 1.5%, its VAT 12%, shipping 33 per
 * order (the projection only). The expected numbers of the first test are worked out by hand in its comments.
 */
class PerDateTest extends SummaryOverallTestCase
{
    private const FROM = '2026-10-01';

    private int $n = 0;

    /** An order of $page on $day; with $jnt = [status, submitted, shipping cost] it has a waybill and its J&T row. */
    private function order(string $day, string $page, string $item, string $cod, ?array $jnt = null, string $status = 'Proceed', ?string $wb = null): string
    {
        $new = $wb === null;
        $wb ??= $jnt ? 'PD' . ++$this->n : '';
        DB::table('macro_output')->insert(['PAGE' => $page, 'ITEM_NAME' => $item, 'STATUS' => $status, 'COD' => $cod, 'waybill' => $wb ?: null,
            'ts_date' => $day, 'created_at' => $day . ' 10:00:00', 'updated_at' => $day . ' 10:00:00']);
        if ($jnt && $new) {
            DB::table('from_jnts')->insert(['waybill_number' => $wb, 'status' => $jnt[0], 'submission_time' => $jnt[1] . ' 09:00:00',
                'total_shipping_cost' => $jnt[2], 'created_at' => '2026-10-20 08:00:00', 'updated_at' => '2026-10-20 08:00:00']);
        }

        return $wb;
    }

    private function spend(string $day, string $page, string $amount): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'amount_spent_php' => $amount]);
    }

    private function cost(string $item, string $from, float $cost): void
    {
        DB::table('cogs_ceo')->insert(['item_name' => $item, 'date' => $from, 'unit_cost' => $cost]);
    }

    /** Red has ad spend on Oct 1 only and orders on Oct 1, 2 and 4; Blue spend on Oct 2 and 3 and orders on Oct 1 and 2. */
    private function seedTwoPages(): void
    {
        $this->cost('Item A', '2026-09-01', 100);
        $this->cost('Item A', '2026-10-02', 120);
        $this->cost('Item B', '2026-09-01', 50);

        $this->spend('2026-10-01', 'Red', '100');
        $this->spend('2026-10-02', 'Blue', '50');
        $this->spend('2026-10-03', 'Blue', '20');

        $this->order('2026-10-01', 'Red', 'Item A', '500', ['Delivered', '2026-10-02', 40]);
        $this->order('2026-10-01', 'Red', 'Item A', '500', ['Returned to sender', '2026-10-03', 45]);
        $this->order('2026-10-01', 'Red', 'Item A', '500', null, 'Cannot Proceed');
        $this->order('2026-10-01', 'Blue', 'Item B', '300', ['Delivered', '2026-10-02', 30]);

        $this->order('2026-10-02', 'Red', 'Item A', '600', ['Delivered', '2026-10-03', 40]);
        $this->order('2026-10-02', ' blue', 'Item B', '300', ['In Transit', '2026-10-04', 30]);
        $this->order('2026-10-02', 'Blue', 'Item B', '₱1,300.50');
        $this->order('2026-10-02', 'Blue', 'Item B', '300', null, 'ODZ');

        $this->order('2026-10-04', 'Red', 'Item A', '500', ['For Return', '2026-10-05', 35]);

        // Green has no ad spend in the range: Per page leaves it out, so Per date does too.
        $this->order('2026-10-02', 'Green', 'Item A', '9999', ['Delivered', '2026-10-03', 99]);
        $this->spend('2026-09-30', 'Green', '777');
    }

    /** @return array<string, array> the rows by date ('Total' the last one) */
    private function perDate(string $to, string $from = self::FROM): array
    {
        [$json] = $this->fetchData(['start_date' => $from, 'end_date' => $to, 'page_name' => 'all', 'view' => 'date']);

        return array_column($json['ads_daily'], null, 'date');
    }

    private function total(string $view, string $to, string $from = self::FROM): array
    {
        [$json] = $this->fetchData(['start_date' => $from, 'end_date' => $to, 'page_name' => 'all'] + ($view === 'date' ? ['view' => 'date'] : []));
        $total = end($json['ads_daily']);
        $this->assertTrue($total['is_total']);

        return $total;
    }

    private function assertRow(array $expected, array $row, string $what): void
    {
        foreach ($expected as $field => $value) {
            $this->assertArrayHasKey($field, $row, $what);
            if (!is_int($value) && !is_float($value)) {
                $this->assertSame($value, $row[$field], "$what $field");
                continue;
            }
            $this->assertIsNumeric($row[$field], "$what $field");
            $this->assertEqualsWithDelta($value, $row[$field], 1e-6, "$what $field");
        }
    }

    public function test_case_1_every_column_of_a_date_equals_the_hand_computed_numbers(): void
    {
        $this->seedTwoPages();
        $rows = $this->perDate('2026-10-03');
        $this->assertSame(['2026-10-03', '2026-10-02', '2026-10-01', 'Total'], array_keys($rows), 'newest first, the total last');

        // Estimated RTS: Red's settled days (Oct 1: 1 delivered, 1 returned; Oct 2: 1 delivered) 1/3; Blue's (Oct 1) 0.
        $base = ['page' => 'All Pages', 'items_display' => null, 'unit_costs' => [], 'items_with_costs' => [], 'is_total' => false];

        // Oct 1: gross 500 + 300; shipping 40 + 45 + 30; COD fee 800 x 1.5%; VAT 12 x 12%; COGS 100 + 50.
        // Net 800 - 100 - 115 - 12 - 1.44 - 150 = 421.56, over the shipped COD 1,300.
        // Expected: Red 1,000 x 2/3 + Blue 300; fee 19.5, VAT 2.34; COGS 200 x 2/3 + 50; shipping 3 x 33.
        $gross = 1000 * 2 / 3 + 300;
        $np = $gross - 100 - 19.5 - 2.34 - (200 * 2 / 3 + 50) - 99;
        $this->assertRow($base + ['adspent' => 100, 'orders' => 4, 'proceed' => 3, 'cannot_proceed' => 1, 'odz' => 0, 'shipped' => 3,
            'delivered' => 2, 'returned' => 1, 'for_return' => 0, 'in_transit' => 0, 'hold' => 0,
            'avg_delay_days' => 4 / 3, 'gross_sales' => 800, 'all_cod' => 1300, 'shipping_fee' => 115, 'cod_fee' => 12, 'cod_fee_vat' => 1.44, 'cogs' => 150,
            'net_profit' => 421.56, 'net_profit_pct' => 42156 / 1300, 'cpp' => 25, 'proceed_cpp' => 100 / 3, 'rts_pct' => 100 / 3, 'in_transit_pct' => 0,
            'tcpr' => 25, 'proceed_cod_sum' => 1300, 'proceed_unit_cost_sum' => 250, 'actual_rts_pct' => (1 - $gross / 1300) * 100,
            'projected_net_profit' => $np, 'projected_net_profit_pct' => $np / 1300 * 100, 'realized_net_profit' => 421.56, 'expected_net_profit' => $np,
            'pending_net_profit' => $np - 421.56, 'settled_pct' => 100, 'is_final' => true], $rows['2026-10-01'], 'Oct 1');

        // Oct 2: Red has no spend that day and is counted. Item A costs 120 from this day.
        // Net 600 - 50 - 70 - 9 - 1.08 - 120 = 349.92, over 900.
        $gross = 600 * 2 / 3 + 1600.5;
        $np = $gross - 50 - 33.0075 - 3.9609 - (120 * 2 / 3 + 100) - 99;
        $this->assertRow($base + ['adspent' => 50, 'orders' => 4, 'proceed' => 3, 'cannot_proceed' => 0, 'odz' => 1, 'shipped' => 2,
            'delivered' => 1, 'returned' => 0, 'for_return' => 0, 'in_transit' => 1, 'hold' => 1,
            'avg_delay_days' => 1.5, 'gross_sales' => 600, 'all_cod' => 900, 'shipping_fee' => 70, 'cod_fee' => 9, 'cod_fee_vat' => 1.08, 'cogs' => 120,
            'net_profit' => 349.92, 'net_profit_pct' => 38.88, 'cpp' => 12.5, 'proceed_cpp' => 50 / 3, 'rts_pct' => 0, 'in_transit_pct' => 50,
            'tcpr' => 25, 'proceed_cod_sum' => 2200.5, 'proceed_unit_cost_sum' => 220, 'actual_rts_pct' => (1 - $gross / 2200.5) * 100,
            'projected_net_profit' => $np, 'projected_net_profit_pct' => $np / 2200.5 * 100, 'realized_net_profit' => 349.92, 'expected_net_profit' => $np,
            'pending_net_profit' => $np - 349.92, 'settled_pct' => 100 / 3, 'is_final' => false], $rows['2026-10-02'], 'Oct 2');

        // Oct 3: ad spend only.
        $this->assertRow($base + ['adspent' => 20, 'orders' => 0, 'proceed' => 0, 'shipped' => 0, 'delivered' => 0, 'hold' => 0, 'avg_delay_days' => null,
            'gross_sales' => 0, 'shipping_fee' => 0, 'cogs' => 0, 'net_profit' => -20, 'net_profit_pct' => null, 'cpp' => null, 'proceed_cpp' => null,
            'rts_pct' => null, 'in_transit_pct' => null, 'tcpr' => null, 'actual_rts_pct' => null, 'projected_net_profit' => -20,
            'projected_net_profit_pct' => null, 'pending_net_profit' => 0, 'settled_pct' => null], $rows['2026-10-03'], 'Oct 3');

        // Total: 421.56 + 349.92 - 20.
        $expected = $rows['2026-10-01']['expected_net_profit'] + $rows['2026-10-02']['expected_net_profit'] - 20;
        $this->assertRow(['page' => 'All Pages', 'is_total' => true, 'adspent' => 170, 'orders' => 8, 'proceed' => 6, 'cannot_proceed' => 1, 'odz' => 1,
            'shipped' => 5, 'delivered' => 3, 'returned' => 1, 'in_transit' => 1, 'hold' => 1, 'gross_sales' => 1400, 'shipping_fee' => 185,
            'cod_fee' => 21, 'cod_fee_vat' => 2.52, 'cogs' => 270, 'net_profit' => 751.48, 'net_profit_pct' => 75148 / 2200, 'avg_delay_days' => 1.4,
            'expected_net_profit' => $expected, 'projected_net_profit_pct' => $expected / 3500.5 * 100, 'settled_pct' => 400 / 6], $rows['Total'], 'Total');
    }

    private const SAME = ['adspent', 'orders', 'proceed', 'cannot_proceed', 'odz', 'shipped', 'delivered', 'returned', 'for_return', 'in_transit', 'hold',
        'gross_sales', 'shipping_fee', 'cod_fee', 'cod_fee_vat', 'avg_delay_days', 'cpp', 'proceed_cpp', 'rts_pct', 'in_transit_pct', 'tcpr', 'settled_pct'];
    private const COSTED = ['cogs', 'net_profit', 'net_profit_pct', 'realized_net_profit', 'expected_net_profit', 'pending_net_profit', 'projected_net_profit_pct'];

    /** One waybill on two days (with another COD), one on two pages, one with two items, and a returned one on two days. */
    private function seedRepeatedWaybills(): void
    {
        $wb = $this->order('2026-10-01', 'Page Alpha', 'Item One', '700', ['Delivered', '2026-10-03', 61.25]);
        $this->order('2026-10-02', 'Page Alpha', 'Item One', '1,450.75', null, 'Proceed', $wb);
        $this->order('2026-10-02', 'Page Beta', 'Item One', '650', null, 'Proceed', $wb);
        $this->order('2026-10-02', 'Page Alpha', 'Item Two', '650', null, 'Proceed', $wb);
        $back = $this->order('2026-10-01', 'Page Beta', 'Item Two', '333.33', ['Returned to sender', '2026-10-04', 52.4]);
        $this->order('2026-10-02', 'Page Beta', 'Item Two', '444.44', null, 'Proceed', $back);
    }

    public function test_case_2_the_totals_of_per_date_and_per_page_are_equal_when_unit_costs_stay(): void
    {
        $this->seedFixture();
        $this->seedRepeatedWaybills();
        DB::table('cogs_ceo')->where('date', '2026-10-02')->delete(); // Item One: 400 all through

        $page = $this->total('page', self::END);
        $date = $this->total('date', self::END);
        foreach ([...self::SAME, ...self::COSTED] as $field) {
            $this->assertEqualsWithDelta($page[$field], $date[$field], 1e-6, $field);
        }
        $this->assertGreaterThan(0, $date['cogs']);
        $this->assertSame(2, $this->perDate(self::END)['2026-10-01']['returned'], 'the returned waybill on its first day');
        $this->assertSame(0, $this->perDate(self::END)['2026-10-02']['returned'], 'and not again on the next');
    }

    public function test_case_2_when_a_unit_cost_changes_the_difference_is_only_that_change(): void
    {
        $this->seedFixture(); // Item One: 400, and 420 from Oct 2
        $page = $this->total('page', self::END);
        $date = $this->total('date', self::END);

        foreach (self::SAME as $field) $this->assertEqualsWithDelta($page[$field], $date[$field], 1e-6, $field);
        // Page Alpha delivered Item One once on Oct 1 (WB01) and once on Oct 2 (WB05): Per page costs both at Oct 2's 420, Per
        // date WB01 at Oct 1's 400. Page Beta's two are both of Oct 1: 400 in both views.
        $this->assertEqualsWithDelta(20.0, $page['cogs'] - $date['cogs'], 1e-6);
        $this->assertEqualsWithDelta(20.0, $date['net_profit'] - $page['net_profit'], 1e-6);
    }

    public function test_case_3_a_page_with_spend_on_one_date_and_deliveries_on_another_keeps_both(): void
    {
        $this->cost('Item A', '2026-09-01', 100);
        $this->spend('2026-10-01', 'Red', '100');
        $this->order('2026-10-02', 'Red', 'Item A', '1000', ['Delivered', '2026-10-03', 40]);
        $rows = $this->perDate('2026-10-02');

        $this->assertRow(['adspent' => 100, 'gross_sales' => 0, 'net_profit' => -100], $rows['2026-10-01'], 'the spend');
        // 1,000 - 40 - 15 - 1.80 - 100
        $this->assertRow(['adspent' => 0, 'gross_sales' => 1000, 'delivered' => 1, 'net_profit' => 843.2], $rows['2026-10-02'], 'the delivery');
        $this->assertRow(['adspent' => 100, 'gross_sales' => 1000, 'net_profit' => 743.2], $rows['Total'], 'both');
    }

    public function test_case_4_a_date_shows_with_orders_or_spend_and_is_left_out_with_neither(): void
    {
        $this->seedTwoPages();
        $rows = $this->perDate('2026-10-06');

        $this->assertSame(['2026-10-04', '2026-10-03', '2026-10-02', '2026-10-01', 'Total'], array_keys($rows), 'Oct 5 and 6 have nothing');
        $this->assertRow(['adspent' => 20, 'orders' => 0, 'net_profit' => -20], $rows['2026-10-03'], 'spend, no orders');
        // The returned parcel costs its shipping.
        $this->assertRow(['adspent' => 0, 'orders' => 1, 'for_return' => 1, 'shipping_fee' => 35, 'cpp' => 0, 'net_profit' => -35, 'net_profit_pct' => -7],
            $rows['2026-10-04'], 'orders, no spend');
        $this->assertSame([], $this->perDate('2026-10-06', '2026-10-05'), 'a range with nothing has no row');
    }

    public function test_case_5_other_values_of_view_and_a_single_page_answer_as_before(): void
    {
        $this->seedFixture();
        $range = ['start_date' => self::START, 'end_date' => self::END];
        foreach ([['all', 'page'], ['all', 'nonsense'], ['Page Alpha', 'date']] as [$page, $view]) {
            [$plain] = $this->fetchData($range + ['page_name' => $page]);
            [$with] = $this->fetchData($range + ['page_name' => $page, 'view' => $view, 'fresh' => 1]);
            $this->assertSame($plain, $with, "$page, $view");
        }
        [$array] = $this->fetchData($range + ['page_name' => 'all', 'view' => ['date']]);
        $this->assertSame('Page Alpha', $array['ads_daily'][0]['page'], 'a list as the view: the default view');
    }
}

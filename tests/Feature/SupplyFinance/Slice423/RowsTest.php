<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Spec 423 S-A1: one row per order item line, as the owner's sheet. Made-up data only. */
class RowsTest extends Slice423TestCase
{
    public function test_S_A1_1_a_two_line_order_gives_two_rows(): void
    {
        $sid = $this->supplier(['name' => 'Sample Supplier A']);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 10, 50, null], ['Test Item Two', 4, 25, null]]);

        $res = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk();
        $rows = $this->rows($res);

        $this->assertCount(2, $rows);
        $this->assertSame(['line', 'line'], array_column($rows, 'kind'));
        $this->assertSame([$oid, $oid], array_column($rows, 'order_id'));
        $this->assertSame(['Test Item One', 'Test Item Two'], array_column($rows, 'item'));
        $this->assertSame([10, 4], array_column($rows, 'qty'));
        $this->assertSame([50.0, 25.0], array_column($rows, 'price'));
        $this->assertSame([500.0, 100.0], array_column($rows, 'total'));
        $this->assertSame(2, substr_count($res->getContent(), 'data-line="line"'));
        $res->assertDontSee('2 items');
    }

    public function test_S_A1_2_a_row_opens_the_order_detail_and_the_supplier_link_works(): void
    {
        $sid = $this->supplier(['name' => 'Sample Supplier A']);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 10, 50, null], ['Test Item Two', 4, 25, null]], ['order_no' => 'PO-ROWS-1']);

        $html = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk()->getContent();

        // Both lines sit in the order's group, each opens the group's one detail.
        $group = $this->between($html, 'id="tx-order-' . $oid . '"', 'data-detail');
        $this->assertSame(2, substr_count($group, '@click="open = !open"'));
        $this->assertStringContainsString('x-data="{ open: location.hash === \'#tx-order-' . $oid . '\'', $html);
        $this->assertSame(1, substr_count($html, 'data-detail'));
        $this->assertStringContainsString('PO-ROWS-1', $html);
        // The supplier link goes to the supplier page and does not toggle the detail.
        $this->assertSame(2, substr_count($group, 'href="' . route('finance.supply.show', $sid) . '" @click.stop'));
        $this->actingAs($this->granted('view'))->get(route('finance.supply.show', $sid))->assertOk()->assertSee('Test Item Two');
    }

    public function test_S_A1_3_pcs_per_box_and_boxes_are_blank_when_unset(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'delivered', [['Test Item One', 30, 5, null]]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $row = $this->rows($res)[0];

        $this->assertNull($row['pcs_per_box']);
        $this->assertNull($row['boxes']);
        $this->assertMatchesRegularExpression('#data-boxes></div>#', $res->getContent());
        $this->assertMatchesRegularExpression('#data-pcs></div>#', $res->getContent());
    }

    public function test_S_A1_4_thirty_pieces_at_twelve_a_box_is_two_and_a_half_boxes(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'delivered', [['Test Item One', 30, 5, null], ['Test Item Two', 24, 5, null], ['Test Item Three', 10, 5, null]]);
        $this->pcs('Test Item One', 12);
        $this->pcs('Test Item Two', 12);
        $this->pcs('Test Item Three', 3);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $rows = $this->rows($res);

        $this->assertSame([12, 12, 3], array_column($rows, 'pcs_per_box'));
        $this->assertSame([2.5, 2.0, 3.33], array_column($rows, 'boxes'));
        $html = $res->getContent();
        $this->assertMatchesRegularExpression('#data-boxes><span class="xl:hidden">· Boxes</span> 2\.5</div>#', $html);
        $this->assertMatchesRegularExpression('#data-boxes><span class="xl:hidden">· Boxes</span> 2</div>#', $html);
        $this->assertMatchesRegularExpression('#data-boxes><span class="xl:hidden">· Boxes</span> 3\.33</div>#', $html);
    }

    public function test_S_A1_5_a_discount_line_shows_its_negative_price_and_total(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'delivered', [['Test Item One', 10, 100, null], ['Discount', 1, -500, null]]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $disc = collect($this->rows($res))->firstWhere('item', 'Discount');

        $this->assertSame([1, -500.0, -500.0], [$disc['qty'], $disc['price'], $disc['total']]);
        $this->assertSame(4, substr_count($res->getContent(), '−₱500.00'), 'price and total on the row and in the detail');
        $res->assertDontSee('₱-500.00');
    }

    public function test_S_A1_6_an_order_with_no_lines_shows_one_no_items_row(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'ordered', []);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $rows = $this->rows($res);

        $this->assertCount(1, $rows);
        $this->assertSame(['no_items', $oid, null, 0.0], [$rows[0]['kind'], $rows[0]['order_id'], $rows[0]['item'], $rows[0]['total']]);
        $res->assertSee('(no items)');
    }

    public function test_S_A1_7_a_counted_line_keeps_received_over_ordered_and_its_variance(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'counted', [['Test Item One', 30, 5, 26], ['Test Item Two', 10, 5, 10]]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();
        $rows = $this->rows($res);

        $this->assertSame([[26, -4], [10, 0]], array_map(fn ($r) => [$r['received'], $r['variance']], $rows));
        $res->assertSee('26 / 30')->assertSee('10 / 10');
        $this->assertStringContainsString('data-variance>−4</span>', $res->getContent());
    }

    public function test_S_A1_8_names_are_escaped_and_long_names_are_shown_whole(): void
    {
        $long = 'Test Item ' . str_repeat('Very Long Name ', 12) . 'End';
        $sid = $this->supplier(['name' => '<b>Sample & Co</b>']);
        $this->order($sid, 'delivered', [['<script>alert(1)</script>', 1, 5, null], [$long, 2, 5, null]]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();

        $res->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $res->assertDontSee('<b>Sample & Co</b>', false)->assertSee('&lt;b&gt;Sample &amp; Co&lt;/b&gt;', false);
        $res->assertSee($long);
        $this->assertStringContainsString('<span class="break-words font-medium text-gray-900">' . $long . '</span>', $res->getContent());
    }

    public function test_S_A1_9_a_page_holds_50_orders_and_never_splits_an_orders_lines(): void
    {
        $sid = $this->supplier();
        for ($i = 0; $i < 60; $i++) {
            $this->order($sid, 'delivered', [['Test Item One', 1, 1, null], ['Test Item Two', 1, 1, null]],
                ['order_date' => Carbon::parse('2026-01-01')->addDays($i)->toDateString()]);
        }
        $ceo = $this->ceo();

        $p1 = $this->rows($this->actingAs($ceo)->get('/finance/supply?type=orders')->assertOk());
        $p2 = $this->rows($this->actingAs($ceo)->get('/finance/supply?type=orders&page=2')->assertOk());

        $this->assertCount(100, $p1);
        $this->assertCount(20, $p2);
        $this->assertCount(50, array_unique(array_column($p1, 'order_id')));
        $this->assertCount(10, array_unique(array_column($p2, 'order_id')));
        $this->assertSame([], array_intersect(array_column($p1, 'order_id'), array_column($p2, 'order_id')));
        foreach (array_count_values(array_column(array_merge($p1, $p2), 'order_id')) as $n) $this->assertSame(2, $n);
    }

    public function test_S_A1_10_a_december_31_filter_keeps_the_last_day_of_the_year(): void
    {
        $sid = $this->supplier();
        $last = $this->order($sid, 'delivered', [['Test Item One', 1, 1, null]], ['order_date' => '2026-12-31']);
        $this->order($sid, 'delivered', [['Test Item Two', 1, 1, null]], ['order_date' => '2027-01-01']);
        $this->order($sid, 'delivered', [['Test Item Three', 1, 1, null]], ['order_date' => '2026-12-30']);
        $pay = $this->payment($sid, 5, '2026-12-31');

        $res = $this->actingAs($this->ceo())->get('/finance/supply?from=2026-12-31&to=2026-12-31')->assertOk();

        $this->assertSame(["payment-$pay", "order-$last"], array_column($this->rows($res), 'record'));
    }

    private function between(string $html, string $from, string $to): string
    {
        $a = strpos($html, $from);
        $this->assertNotFalse($a, $from);

        return substr($html, $a, strpos($html, $to, $a) - $a);
    }
}

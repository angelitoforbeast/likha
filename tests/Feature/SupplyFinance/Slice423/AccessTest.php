<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Facades\DB;

/** Spec 423 S-A6: who sees and does what on the new list (SupplyAccess levels unchanged). Made-up data only. */
class AccessTest extends Slice423TestCase
{
    private int $sid;
    private int $ordered;
    private int $delivered;
    private int $counted;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sid = $this->supplier();
        $this->ordered = $this->order($this->sid, 'ordered', [['Test Item One', 2, 5, null]]);
        $this->delivered = $this->order($this->sid, 'delivered', [['Test Item Two', 2, 5, null]]);
        $this->counted = $this->order($this->sid, 'counted', [['Test Item Three', 2, 5, 2]]);
        $this->payment($this->sid, 3);
    }

    public function test_S_A6_1_view_sees_the_rows_and_no_action(): void
    {
        foreach (['/finance/supply', "/finance/supply/{$this->sid}"] as $url) {
            $html = $this->actingAs($this->granted('view'))->get($url)->assertOk()->getContent();
            $this->assertSame(4, substr_count($html, 'data-line='), $url);
            $this->assertStringNotContainsString('data-action=', $html);
            $this->assertStringNotContainsString('name="pcs_per_box"', $html);
            $this->assertStringNotContainsString('name="delivered_on"', $html);
            $this->assertDoesNotMatchRegularExpression('#<form method="POST" action="[^"]*/finance/supply#', $html);
        }
    }

    public function test_S_A6_2_encode_can_deliver_with_a_date_count_set_pcs_and_edit(): void
    {
        $html = $this->actingAs($this->granted('encode'))->get('/finance/supply')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-action="deliver"'));
        $this->assertSame(1, substr_count($html, 'data-action="count"'));
        $this->assertStringContainsString("/finance/supply/orders/{$this->ordered}/deliver", $html);
        $this->assertSame(1, substr_count($html, 'name="delivered_on" required'));
        $this->assertSame(3, substr_count($html, 'name="pcs_per_box"'));
        $this->assertStringContainsString("/finance/supply/orders/{$this->counted}\"", $html, 'edit order');
        $this->assertStringNotContainsString('name="delivered_on" type="date"', $html, 'no delivered date edit');
        $this->assertStringNotContainsString('name="_method" value="DELETE"', $html);
    }

    public function test_S_A6_3_full_and_ceo_also_edit_the_delivered_date_and_delete(): void
    {
        foreach (['full', 'ceo'] as $level) {
            $html = $this->actingAs($level === 'ceo' ? $this->ceo() : $this->granted('full'))->get('/finance/supply')->assertOk()->getContent();
            $this->assertSame(2, substr_count($html, 'name="delivered_on" type="date"'), $level . ': delivered and counted orders');
            $this->assertStringContainsString('name="_method" value="DELETE"', $html);
            $this->assertSame(3, substr_count($html, 'name="pcs_per_box"'), $level);
            $this->assertSame(1, substr_count($html, 'data-action="deliver"'), $level);
        }
    }

    public function test_S_A6_4_no_grant_gives_404(): void
    {
        foreach (['/finance/supply', "/finance/supply/{$this->sid}", '/finance/supply?type=payments'] as $url) {
            $this->actingAs($this->granted(null))->get($url)->assertNotFound();
        }
    }

    public function test_S_A6_5_view_posts_are_refused(): void
    {
        $view = $this->granted('view');
        $item = (int) DB::table('supply_order_items')->where('supply_order_id', $this->delivered)->value('id');

        $this->actingAs($view)->post("/finance/supply/orders/{$this->ordered}/deliver", ['delivered_on' => '2026-11-03'])->assertForbidden();
        $this->actingAs($view)->post('/finance/supply/items/pcs-per-box', ['item_id' => $item, 'pcs_per_box' => '6'])->assertForbidden();
        $this->actingAs($view)->put("/finance/supply/orders/{$this->delivered}", ['order_date' => '2026-11-02', 'delivered_on' => '2026-11-01',
            'items' => [['id' => $item, 'item_name' => 'Test Item Two', 'ordered_qty' => 2, 'unit_cost' => 5]]])->assertForbidden();

        $this->assertSame('ordered', DB::table('supply_orders')->where('id', $this->ordered)->value('status'));
        $this->assertSame(0, DB::table('supply_item_settings')->count());
        $this->assertSame(0, $this->logRows()->count());
    }
}

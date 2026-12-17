<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Spec 423 S-A7: "Mark delivered" asks for the date; Full and CEO can edit it. Made-up data only. */
class DeliveredDateTest extends Slice423TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 15:30:00', 'Asia/Manila'));
    }

    private function deliveredAt(int $oid): ?string
    {
        $v = DB::table('supply_orders')->where('id', $oid)->value('delivered_at');

        return $v === null ? null : Carbon::parse($v)->format('Y-m-d H:i');
    }

    public function test_S_A7_1_a_past_date_is_stored(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'ordered');

        $this->actingAs($this->granted('encode'))->post("/finance/supply/orders/$oid/deliver", ['delivered_on' => '2026-12-03'])
            ->assertRedirect()->assertSessionHas('success', 'Marked as delivered on Dec 3, 2026.');

        $this->assertSame('delivered', DB::table('supply_orders')->where('id', $oid)->value('status'));
        $this->assertSame('2026-12-03 12:00', $this->deliveredAt($oid));
        $log = $this->logRows(['action' => 'order_delivered', 'entity_id' => $oid])->keyBy('field');
        $this->assertSame(['ordered', 'delivered'], [$log['status']->old_value, $log['status']->new_value]);
        $this->assertSame('2026-12-03', $log['delivered_at']->new_value);
        // The detail shows it.
        $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk()->assertSee('Delivered</dt>', false)->assertSee('Dec 3, 2026');
    }

    public function test_S_A7_2_the_date_defaults_to_today_in_manila(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'ordered');
        $two = $this->order($sid, 'ordered');
        $user = $this->granted('encode');

        // The form offers today, and nothing later.
        $html = $this->actingAs($user)->get('/finance/supply')->assertOk()->getContent();
        $this->assertStringContainsString('name="delivered_on" required value="2026-12-10" max="2026-12-10"', $html);

        $this->actingAs($user)->post("/finance/supply/orders/$oid/deliver")->assertRedirect();
        $this->actingAs($user)->post("/finance/supply/orders/$two/deliver", ['delivered_on' => '2026-12-10'])->assertRedirect();

        $this->assertSame('2026-12-10 15:30', $this->deliveredAt($oid));
        $this->assertSame('2026-12-10 15:30', $this->deliveredAt($two));
    }

    public function test_S_A7_3_a_future_date_is_refused(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'ordered');

        foreach (['2026-12-11', '2027-01-01', 'yesterday', '2026-02-30'] as $bad) {
            $this->actingAs($this->granted('encode'))->from('/finance/supply')->post("/finance/supply/orders/$oid/deliver", ['delivered_on' => $bad])
                ->assertRedirect('/finance/supply')->assertSessionHasErrors('delivered_on');
        }

        $this->assertSame('ordered', DB::table('supply_orders')->where('id', $oid)->value('status'));
        $this->assertNull($this->deliveredAt($oid));
        $this->assertSame(0, $this->logRows(['action' => 'order_delivered'])->count());
    }

    public function test_S_A7_4_full_can_edit_the_delivered_date_and_encode_cannot(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'delivered', [['Test Item One', 2, 10, null]], ['delivered_at' => '2026-12-08 09:00:00']);
        $item = DB::table('supply_order_items')->where('supply_order_id', $oid)->value('id');
        $form = fn (array $extra = []) => ['order_date' => '2026-11-02', 'items' => [['id' => $item, 'item_name' => 'Test Item One', 'ordered_qty' => 2, 'unit_cost' => 10]]] + $extra;

        // Only Full and CEO see the field.
        $this->actingAs($this->granted('encode'))->get('/finance/supply')->assertOk()->assertDontSee('name="delivered_on" type="date"', false);
        $this->actingAs($this->granted('full'))->get('/finance/supply')->assertOk()->assertSee('name="delivered_on" type="date" value="2026-12-08"', false);

        $this->actingAs($this->granted('encode'))->put("/finance/supply/orders/$oid", $form(['delivered_on' => '2026-12-01']))->assertForbidden();
        $this->assertSame('2026-12-08 09:00', $this->deliveredAt($oid));
        // Encode's own form (no such field) still saves.
        $this->actingAs($this->granted('encode'))->put("/finance/supply/orders/$oid", $form())->assertRedirect();
        $this->assertSame('2026-12-08 09:00', $this->deliveredAt($oid));

        $this->actingAs($this->granted('full'))->put("/finance/supply/orders/$oid", $form(['delivered_on' => '2026-12-05']))->assertRedirect();
        $this->assertSame('2026-12-05 12:00', $this->deliveredAt($oid));
        $log = $this->logRows(['action' => 'order_updated', 'entity_id' => $oid, 'field' => 'delivered_at'])->first();
        $this->assertSame(['2026-12-08', '2026-12-05'], [$log->old_value, $log->new_value]);

        $this->actingAs($this->ceo())->from('/finance/supply')->put("/finance/supply/orders/$oid", $form(['delivered_on' => '2026-12-12']))
            ->assertSessionHasErrors('delivered_on');
        $this->assertSame('2026-12-05 12:00', $this->deliveredAt($oid));
    }

    public function test_S_A7_5_last_delivery_on_the_suppliers_tab_uses_it(): void
    {
        $sid = $this->supplier(['name' => 'Sample Supplier A']);
        $oid = $this->order($sid, 'ordered', [['Test Item One', 1, 10, null]], ['order_date' => '2026-12-09']);

        $this->actingAs($this->granted('encode'))->post("/finance/supply/orders/$oid/deliver", ['delivered_on' => '2026-11-20']);

        $res = $this->actingAs($this->ceo())->get('/finance/supply/suppliers')->assertOk();
        $row = $res->viewData('rows')->firstWhere('id', $sid);
        $this->assertSame('2026-11-20', $row['last_delivery']->toDateString());
        $res->assertSee('Nov 20, 2026');
    }
}

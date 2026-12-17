<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Facades\DB;

/** Spec 423 S-A3: each order's payment state, per supplier, from all of the supplier's live rows. Made-up data only. */
class PaymentStateTest extends Slice423TestCase
{
    private function tag(int $paymentId, int $orderId): void
    {
        DB::table('supply_payments')->where('id', $paymentId)->update(['supply_order_id' => $orderId]);
    }

    public function test_S_A3_1_one_untagged_payment_pays_oldest_first(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $a = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-11-01']);
        $b = $this->order($sid, 'counted', [['Test Item Two', 1, 200, 1]], ['order_date' => '2026-11-02']);
        $c = $this->order($sid, 'delivered', [['Test Item Three', 1, 300, null]], ['order_date' => '2026-11-03']);
        $this->payment($sid, 250, '2026-11-10');

        $res = $this->actingAs($this->granted('view'))->get('/finance/supply')->assertOk();

        $this->assertSame([$a => 'Paid', $b => 'Partial ₱50.00 left', $c => 'Unpaid'], array_intersect_key($this->labels($res), [$a => 1, $b => 1, $c => 1]));
        $html = $res->getContent();
        $this->assertStringContainsString('data-payment="paid"', $html);
        $this->assertStringContainsString('bg-emerald-100 text-emerald-800">Paid</span>', $html);
        $this->assertStringContainsString('bg-amber-100 text-amber-800">Partial ₱50.00 left</span>', $html);
        $this->assertStringContainsString('bg-red-100 text-red-700">Unpaid</span>', $html);
    }

    public function test_S_A3_2_every_line_shows_its_orders_state(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $this->order($sid, 'delivered', [['Test Item One', 1, 100, null], ['Test Item Two', 1, 100, null], ['Test Item Three', 1, 100, null]]);
        $this->payment($sid, 120);

        $rows = $this->rows($this->actingAs($this->ceo())->get('/finance/supply?type=orders')->assertOk());

        $this->assertSame(array_fill(0, 3, 'Partial ₱180.00 left'), array_column($rows, 'payment_label'));
        $this->assertSame(array_fill(0, 3, 'partial'), array_column($rows, 'payment_state'));
    }

    public function test_S_A3_3_a_tagged_payment_pays_its_own_order_first(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $old = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-11-01']);
        $new = $this->order($sid, 'delivered', [['Test Item Two', 1, 200, null]], ['order_date' => '2026-11-05']);
        $this->tag($this->payment($sid, 200), $new);

        $labels = $this->labels($this->actingAs($this->ceo())->get('/finance/supply')->assertOk());

        $this->assertSame('Unpaid', $labels[$old]);
        $this->assertSame('Paid', $labels[$new]);
    }

    public function test_S_A3_4_a_tagged_payments_excess_goes_to_the_pool(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $old = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-11-01']);
        $new = $this->order($sid, 'delivered', [['Test Item Two', 1, 200, null]], ['order_date' => '2026-11-05']);
        $this->tag($this->payment($sid, 250), $new);

        $labels = $this->labels($this->actingAs($this->ceo())->get('/finance/supply')->assertOk());

        $this->assertSame(['Partial ₱50.00 left', 'Paid'], [$labels[$old], $labels[$new]]);
    }

    public function test_S_A3_5_extra_money_shows_as_credit_on_the_supplier_page(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]]);
        $this->payment($sid, 150);

        $res = $this->actingAs($this->ceo())->get("/finance/supply/$sid")->assertOk();

        $this->assertSame('Paid', $this->labelOf($res, $oid));
        $this->assertSame(50.0, $res->viewData('supplierState')['credit']);
        $this->assertStringContainsString('data-credit>Credit ₱50.00</', $res->getContent());
        $res->assertDontSee('data-opening-left', false);
    }

    public function test_S_A3_6_the_opening_balance_is_paid_first_and_the_states_add_up_to_the_suppliers_balance(): void
    {
        $sid = $this->supplier(['opening_balance' => 1000]);
        $a = $this->order($sid, 'delivered', [['Test Item One', 1, 300, null]], ['order_date' => '2026-11-01']);
        $b = $this->order($sid, 'counted', [['Test Item Two', 1, 200, 1]], ['order_date' => '2026-11-02']);
        $this->payment($sid, 1100);

        $res = $this->actingAs($this->ceo())->get("/finance/supply/$sid")->assertOk();
        $this->assertSame(['Partial ₱200.00 left', 'Unpaid'], [$this->labelOf($res, $a), $this->labelOf($res, $b)]);
        $this->assertSame(0.0, $res->viewData('supplierState')['opening_left']);

        // Several suppliers with every kind of row: opening left + Σ left − credit − prepaid = the Suppliers balance.
        $mixed = [
            $sid,
            $this->supplier(['name' => 'Sample Supplier B', 'opening_balance' => 500]),
            $this->supplier(['name' => 'Sample Supplier C', 'opening_balance' => -80]),
            $this->supplier(['name' => 'Sample Supplier D', 'opening_balance' => 0]),
        ];
        $this->order($mixed[1], 'delivered', [['Test Item One', 3, 99.99, null], ['Discount', 1, -20.5, null]]);
        $ord = $this->order($mixed[1], 'ordered', [['Test Item Two', 2, 40, null]]);
        $this->tag($this->payment($mixed[1], 50), $ord);
        $this->payment($mixed[1], 120.25);
        $this->order($mixed[2], 'counted', [['Test Item One', 1, 30, 1]]);
        $this->order($mixed[2], 'delivered', [['Discount', 1, -15, null]]);
        $this->payment($mixed[3], 75);
        $this->order($mixed[3], 'ordered', [['Test Item Two', 1, 60, null]]);

        $bal = app(\App\Services\SupplyFinance\SupplyLedger::class)->balanceMap();
        $states = \App\Services\SupplyFinance\PaymentStates::forSuppliers($mixed);
        foreach ($mixed as $s) {
            $left = 0.0;
            foreach (DB::table('supply_orders')->where('supplier_id', $s)->whereIn('status', ['delivered', 'counted'])->pluck('id') as $oid) {
                $left += $states->order((int) $oid)['left'];
            }
            $st = $states->supplier($s);
            $this->assertEqualsWithDelta($bal[$s]['balance'], $st['opening_left'] + $left - $st['credit'] - $st['prepaid'], 0.001, "supplier $s");
        }
        // The Suppliers tab shows the same balance.
        $sup = $this->actingAs($this->ceo())->get('/finance/supply/suppliers')->assertOk();
        $this->assertEqualsWithDelta(array_sum(array_column($bal, 'balance')), $sup->viewData('totalPayable'), 0.001);
    }

    public function test_S_A3_7_an_order_not_delivered_yet_takes_only_tagged_money(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $plain = $this->order($sid, 'ordered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-11-01']);
        $tagged = $this->order($sid, 'ordered', [['Test Item Two', 1, 100, null]], ['order_date' => '2026-11-02']);
        $this->payment($sid, 500);
        $this->tag($this->payment($sid, 40), $tagged);

        $res = $this->actingAs($this->ceo())->get("/finance/supply/$sid")->assertOk();

        $this->assertSame(['Not due yet', 'Partial ₱60.00 left'], [$this->labelOf($res, $plain), $this->labelOf($res, $tagged)]);
        $this->assertStringContainsString('bg-gray-100 text-gray-600">Not due yet</span>', $res->getContent());
        $this->assertSame(500.0, $res->viewData('supplierState')['credit']);
    }

    public function test_S_A3_8_a_deleted_payment_pays_nothing(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]]);
        $gone = $this->payment($sid, 100);
        DB::table('supply_payments')->where('id', $gone)->update(['deleted_at' => now()]);

        $this->assertSame('Unpaid', $this->labelOf($this->actingAs($this->ceo())->get('/finance/supply')->assertOk(), $oid));
    }

    public function test_S_A3_9_a_deleted_order_is_not_owed_and_its_tagged_money_goes_to_the_pool(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $live = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-11-02']);
        $gone = $this->order($sid, 'delivered', [['Test Item Two', 1, 100, null]], ['order_date' => '2026-11-01', 'deleted_at' => now()]);
        $this->tag($this->payment($sid, 100), $gone);

        $this->assertSame('Paid', $this->labelOf($this->actingAs($this->ceo())->get('/finance/supply')->assertOk(), $live));
    }

    public function test_S_A3_10_show_deleted_gives_a_dash_for_a_deleted_order(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $gone = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['deleted_at' => now()]);

        $res = $this->actingAs($this->ceo())->get('/finance/supply?deleted=1')->assertOk();

        $this->assertSame('—', $this->labelOf($res, $gone));
        $this->assertStringContainsString('data-payment="none"', $res->getContent());
    }

    public function test_S_A3_11_money_is_compared_at_two_decimals(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 3, 0.1, null]]);   // 0.30
        $this->payment($sid, 0.1);
        $this->payment($sid, 0.2);

        $res = $this->actingAs($this->ceo())->get("/finance/supply/$sid")->assertOk();

        $this->assertSame('Paid', $this->labelOf($res, $oid));
        $this->assertSame(0.0, $res->viewData('supplierState')['credit']);
    }

    public function test_S_A3_12_no_payment_is_unpaid_and_an_early_payment_still_pays(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $other = $this->supplier(['name' => 'Sample Supplier B', 'opening_balance' => 0]);
        $unpaid = $this->order($other, 'delivered', [['Test Item One', 1, 100, null]]);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-11-20']);
        $this->payment($sid, 100, '2026-10-01');

        $labels = $this->labels($this->actingAs($this->ceo())->get('/finance/supply')->assertOk());

        $this->assertSame(['Unpaid', 'Paid'], [$labels[$unpaid], $labels[$oid]]);
    }

    public function test_S_A3_13_the_state_follows_changes_on_reload(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $oid = $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]]);
        $ceo = $this->ceo();
        $this->assertSame('Unpaid', $this->labelOf($this->actingAs($ceo)->get('/finance/supply'), $oid));

        $this->actingAs($ceo)->post('/finance/supply/payments', ['supplier_id' => $sid, 'amount' => 100, 'paid_date' => '2026-11-05'])->assertRedirect();
        $this->assertSame('Paid', $this->labelOf($this->actingAs($ceo)->get('/finance/supply'), $oid));

        $pid = (int) DB::table('supply_payments')->value('id');
        $this->actingAs($ceo)->put("/finance/supply/payments/$pid", ['amount' => 30, 'paid_date' => '2026-11-05'])->assertRedirect();
        $this->assertSame('Partial ₱70.00 left', $this->labelOf($this->actingAs($ceo)->get('/finance/supply'), $oid));

        $this->actingAs($ceo)->delete("/finance/supply/payments/$pid")->assertRedirect();
        $this->assertSame('Unpaid', $this->labelOf($this->actingAs($ceo)->get('/finance/supply'), $oid));
    }

    public function test_S_A3_14_filters_do_not_change_the_state(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]], ['order_date' => '2026-10-01']);
        $new = $this->order($sid, 'delivered', [['Test Item Two', 1, 100, null]], ['order_date' => '2026-11-15']);
        $this->payment($sid, 150, '2026-10-02');
        $ceo = $this->ceo();

        foreach (['/finance/supply', '/finance/supply?from=2026-11-01', '/finance/supply?type=orders&from=2026-11-10&to=2026-11-20',
                  "/finance/supply?supplier=$sid&type=uncounted", "/finance/supply/$sid?from=2026-11-15"] as $url) {
            $this->assertSame('Partial ₱50.00 left', $this->labelOf($this->actingAs($ceo)->get($url)->assertOk(), $new), $url);
        }
    }

    public function test_S_A3_15_money_is_never_shared_between_suppliers(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A', 'opening_balance' => 0]);
        $b = $this->supplier(['name' => 'Sample Supplier B', 'opening_balance' => 0]);
        $oa = $this->order($a, 'delivered', [['Test Item One', 1, 100, null]]);
        $ob = $this->order($b, 'delivered', [['Test Item One', 1, 100, null]]);
        $pid = $this->payment($a, 1000);
        // A tag to another supplier's order counts as untagged money of the payment's own supplier.
        $this->tag($pid, $ob);

        $labels = $this->labels($this->actingAs($this->ceo())->get('/finance/supply')->assertOk());

        $this->assertSame(['Paid', 'Unpaid'], [$labels[$oa], $labels[$ob]]);
    }
}

<?php

namespace Tests\Feature\SupplyFinance;

use App\Services\ItemStockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * SA6 edge: every number stays as base 329ff5b5 computes it (balance = opening + delivered/counted − paid; ordered =
 * all orders; paid this month), except that soft-deleted rows are left out. The expected numbers are worked out here
 * with the base formulas, on a made-up fixture.
 */
class TotalsUnchangedTest extends SupplyFinanceTestCase
{
    private function fixture(): array
    {
        $month = Carbon::now('Asia/Manila')->startOfMonth();
        $a = $this->supplier(['name' => 'Sample Supplier A', 'opening_balance' => 1250.50]);
        $b = $this->supplier(['name' => 'Sample Supplier B', 'opening_balance' => 0]);

        $this->order($a, 'ordered', [['Test Item One', 10, 12.5, null]]);                         // 125 (pipeline only)
        $this->order($a, 'delivered', [['Test Item One', 20, 12.5, null], ['Discount', 1, -50, null]]); // 200
        $this->order($a, 'counted', [['Test Item Two', 8, 30, 7]]);                                // 240
        $this->order($b, 'counted', [['Test Item Two', 5, 30, 5]]);                                // 150
        $this->order($b, 'delivered', [['Test Item Three', 3, 99.99, null]]);                       // 299.97
        $this->payment($a, 100, $month->copy()->addDays(1)->toDateString());
        $this->payment($a, 60.25, $month->copy()->subDays(3)->toDateString());
        $this->payment($b, 400, $month->copy()->addDays(2)->toDateString());

        // Deleted rows: none of these may count anywhere.
        $this->order($a, 'counted', [['Test Item Two', 100, 1000, 100]], ['deleted_at' => now()]);
        $this->order($b, 'ordered', [['Test Item One', 100, 1000, null]], ['deleted_at' => now()]);
        $gone = $this->payment($b, 9999, $month->copy()->addDays(1)->toDateString());
        DB::table('supply_payments')->where('id', $gone)->update(['deleted_at' => now()]);

        return [$a, $b];
    }

    public function test_index_totals_match_the_base_formulas(): void
    {
        [$a, $b] = $this->fixture();
        $res = $this->actingAs($this->ceo())->get('/finance/supply')->assertOk();

        // A: opening 1250.50, ordered 125+200+240 = 565, delivered 200+240 = 440, paid 160.25 → 1530.25
        // B: opening 0, ordered 150+299.97 = 449.97, delivered 449.97, paid 400 → 49.97
        $this->assertEqualsWithDelta(1530.25 + 49.97, $res->viewData('totalPayable'), 0.001);
        $this->assertEqualsWithDelta(565 + 449.97, $res->viewData('totalOrdered'), 0.001);
        $this->assertEqualsWithDelta(440 + 449.97, $res->viewData('totalDelivered'), 0.001);
        $this->assertEqualsWithDelta(1250.50, $res->viewData('totalOpening'), 0.001);
        $this->assertEqualsWithDelta(500, $res->viewData('paidThisMonth'), 0.001);

        $rows = collect($res->viewData('rows'))->keyBy('id');
        $this->assertEqualsWithDelta(1530.25, $rows[$a]['balance'], 0.001);
        $this->assertEqualsWithDelta(49.97, $rows[$b]['balance'], 0.001);
        $this->assertEqualsWithDelta(160.25, $rows[$a]['paid'], 0.001);
    }

    public function test_supplier_page_numbers_match_the_base_formulas(): void
    {
        [$a] = $this->fixture();
        $res = $this->actingAs($this->ceo())->get("/finance/supply/$a")->assertOk();

        $bal = $res->viewData('bal');
        $this->assertEqualsWithDelta(1250.50, $bal['opening'], 0.001);
        $this->assertEqualsWithDelta(565, $bal['ordered'], 0.001);
        $this->assertEqualsWithDelta(440, $bal['delivered'], 0.001);
        $this->assertEqualsWithDelta(160.25, $bal['paid'], 0.001);
        $this->assertEqualsWithDelta(1530.25, $bal['balance'], 0.001);

        $stock = $res->viewData('stockIn');
        $this->assertCount(1, $stock);
        $this->assertSame(7, (int) $stock[0]->units);
        $this->assertEqualsWithDelta(240, (float) $stock[0]->cost, 0.001);
    }

    public function test_item_stock_reads_leave_deleted_orders_out(): void
    {
        $sid = $this->supplier();
        $this->order($sid, 'counted', [['Test Item Two', 8, 30, 7]], ['counted_at' => '2026-11-03 10:00:00']);
        $this->order($sid, 'counted', [['Test Item Two', 100, 30, 100]], ['counted_at' => '2026-11-03 10:00:00', 'deleted_at' => now()]);
        $this->order($sid, 'ordered', [['Test Item Three', 4, 10, null]]);
        $this->order($sid, 'ordered', [['Test Item Three', 50, 10, null]], ['deleted_at' => now()]);

        $svc = app(ItemStockService::class);
        $received = (new \ReflectionMethod($svc, 'receivedByKey'))->invoke($svc, '2026-11-01');
        $incoming = (new \ReflectionMethod($svc, 'incomingByKey'))->invoke($svc);

        $this->assertSame(7, array_sum($received));
        $this->assertSame(4, array_sum($incoming));
    }

    public function test_item_supplier_prices_leave_deleted_orders_out(): void
    {
        $sid = $this->supplier(['name' => 'Sample Supplier A']);
        $this->order($sid, 'delivered', [['Test Item Two', 8, 30, null]], ['order_date' => '2026-11-01']);
        $this->order($sid, 'delivered', [['Test Item Two', 8, 45, null]], ['order_date' => '2026-11-20', 'deleted_at' => now()]);

        $json = $this->actingAs($this->ceo())->getJson('/item/suppliers')->assertOk()->json('suppliers');

        $this->assertSame(30.0, (float) $json['test item two'][0]['unit_cost']);
    }
}

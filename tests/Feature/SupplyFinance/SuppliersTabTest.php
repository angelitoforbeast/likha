<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Facades\DB;

/**
 * Spec 365 R3: the Suppliers tab (one row per supplier, highest balance first, idle ones last and muted, Pay for
 * Full and CEO) and the supplier page (its numbers, the balance formula, its own transactions). Made-up data.
 */
class SuppliersTabTest extends SupplyFinanceTestCase
{
    public function test_rows_are_sorted_by_balance_with_idle_suppliers_last(): void
    {
        $low = $this->supplier(['name' => 'Sample Supplier Low', 'opening_balance' => 0]);
        $high = $this->supplier(['name' => 'Sample Supplier High', 'opening_balance' => 0]);
        $paid = $this->supplier(['name' => 'Sample Supplier Paid', 'opening_balance' => 0]);
        $idle = $this->supplier(['name' => 'Sample Supplier Idle', 'opening_balance' => 5000]);
        $this->order($low, 'delivered', [['Test Item One', 1, 100, null]]);
        $this->order($high, 'counted', [['Test Item One', 10, 100, 10]], ['delivered_at' => '2026-11-20 02:00:00']);
        $this->order($paid, 'delivered', [['Test Item One', 2, 100, null]]);
        $this->payment($paid, 200);

        $res = $this->actingAs($this->granted('view'))->get('/finance/supply/suppliers')->assertOk();

        $this->assertSame([$high, $low, $paid, $idle], $res->viewData('rows')->pluck('id')->all());
        $res->assertSeeInOrder(['Sample Supplier High', 'Sample Supplier Low', 'Sample Supplier Paid', 'Sample Supplier Idle']);
        $html = $res->getContent();
        $this->assertMatchesRegularExpression('#data-supplier-row="' . $idle . '"\s+data-idle#', $html);
        $this->assertDoesNotMatchRegularExpression('#data-supplier-row="' . $high . '"\s+data-idle#', $html);
    }

    public function test_a_row_shows_balance_paid_share_last_delivery_and_order_count(): void
    {
        $sid = $this->supplier(['name' => 'Sample Supplier A', 'opening_balance' => 200, 'contact' => '0000-TEST-A', 'terms' => '15 days']);
        $this->order($sid, 'counted', [['Test Item One', 4, 100, 4]], ['order_date' => '2026-11-01', 'delivered_at' => '2026-11-03 01:00:00']);
        $this->order($sid, 'ordered', [['Test Item One', 1, 999, null]], ['order_date' => '2026-11-25']);
        $this->order($sid, 'counted', [['Test Item One', 1, 1, 1]], ['order_date' => '2026-11-28', 'deleted_at' => now()]);
        $this->payment($sid, 150);

        $res = $this->actingAs($this->ceo())->get('/finance/supply/suppliers')->assertOk();
        $row = $res->viewData('rows')->firstWhere('id', $sid);

        // Balance = 200 + 400 − 150 = 450; paid share = 150 / (400 + 200) = 25%.
        $this->assertEqualsWithDelta(450, $row['balance'], 0.001);
        $this->assertEqualsWithDelta(0.25, $row['paid_share'], 0.0001);
        $this->assertSame(2, $row['orders'], 'the deleted order is not counted');
        $this->assertSame('2026-11-03', $row['last_delivery']->toDateString());
        $res->assertSee('₱450.00')->assertSee('25%')->assertSee('Nov 3, 2026')->assertSee('0000-TEST-A')->assertSee('15 days');
    }

    public function test_a_settled_supplier_shows_a_check(): void
    {
        $sid = $this->supplier(['opening_balance' => 0]);
        $this->order($sid, 'delivered', [['Test Item One', 1, 100, null]]);
        $this->payment($sid, 100);

        $html = $this->actingAs($this->ceo())->get('/finance/supply/suppliers')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-balance>\s*<span[^>]*text-emerald-700[^>]*><i class="fa-solid fa-circle-check"></i> ₱0.00#', $html);
    }

    public function test_pay_is_for_full_and_ceo(): void
    {
        $sid = $this->supplier();
        foreach (['view' => false, 'encode' => false, 'full' => true, 'ceo' => true] as $level => $shown) {
            $user = $level === 'ceo' ? $this->ceo() : $this->granted($level);
            $res = $this->actingAs($user)->get('/finance/supply/suppliers')->assertOk();
            $shown ? $res->assertSee('data-pay="' . $sid . '"', false) : $res->assertDontSee('data-pay="' . $sid . '"', false);
        }
    }

    public function test_the_supplier_page_shows_its_numbers_formula_and_only_its_transactions(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A', 'opening_balance' => 1000]);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        $this->order($a, 'delivered', [['Test Item One', 5, 100, null]], ['order_no' => 'PO-OF-A']);
        $this->order($a, 'ordered', [['Test Item One', 1, 70, null]], ['order_no' => 'PO-OF-A-PENDING']);
        $this->order($b, 'delivered', [['Test Item One', 5, 100, null]], ['order_no' => 'PO-OF-B']);
        $pa = $this->payment($a, 300);
        DB::table('supply_payments')->where('id', $pa)->update(['reference_no' => 'REF-OF-A']);

        $res = $this->actingAs($this->granted('view'))->get("/finance/supply/$a")->assertOk();

        $res->assertSee('PO-OF-A')->assertSee('REF-OF-A')->assertDontSee('PO-OF-B');
        $this->assertSame([$a], $res->viewData('tx')->getCollection()->pluck('model.supplier_id')->unique()->values()->all());
        $res->assertSee('Opening balance')->assertSee('₱1,000.00')->assertSee('₱500.00')->assertSee('₱300.00')->assertSee('₱1,200.00');
        $res->assertSee('Balance ₱1,200.00 = opening ₱1,000.00 + delivered ₱500.00 − paid ₱300.00.')
            ->assertSee('Orders not delivered yet (₱70.00) are not in the balance.');
        // The supplier filter is the page itself: no supplier picker in its filters.
        $this->assertStringNotContainsString('<option value="">All suppliers</option>', $res->getContent());
    }

    public function test_edit_and_pay_on_the_supplier_page_are_full_only(): void
    {
        $sid = $this->supplier();
        $this->actingAs($this->granted('encode'))->get("/finance/supply/$sid")->assertOk()
            ->assertDontSee('Edit supplier')->assertDontSee('data-pay=', false)
            ->assertDontSee(route('finance.supply.suppliers.update', $sid), false);
        $this->actingAs($this->granted('full'))->get("/finance/supply/$sid")->assertOk()
            ->assertSee('Edit supplier')->assertSee('data-pay="' . $sid . '"', false)
            ->assertSee(route('finance.supply.suppliers.update', $sid), false);
    }

    public function test_the_supplier_page_marks_suppliers_and_preselects_the_supplier_in_new_forms(): void
    {
        $sid = $this->supplier();
        $html = $this->actingAs($this->ceo())->get("/finance/supply/$sid")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-tab-link="suppliers"\s+aria-current="page"#', $html);
        $this->assertStringContainsString("supplier: '$sid'", $html);
    }

    public function test_an_empty_list_says_so_in_english(): void
    {
        $this->actingAs($this->ceo())->get('/finance/supply/suppliers')->assertOk()->assertSee('No suppliers yet.');
    }
}

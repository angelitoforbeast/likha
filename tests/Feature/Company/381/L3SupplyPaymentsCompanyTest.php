<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L3: supplier payments have no company of their own; they are the company's through their supplier. The
 * Supply Finance transactions, the supplier list's payment counts and the supplier page list only the viewer's.
 */
class L3SupplyPaymentsCompanyTest extends JntCompanyTestCase
{
    /** @return array{0: int, 1: int} the likha and incepxion supplier ids */
    private function suppliersWithPayments(): array
    {
        $ids = [];
        foreach (['likha' => [null, 111], 'incepxion' => ['incepxion', 222]] as $co => [$host, $amount]) {
            $id = DB::table('suppliers')->insertGetId(['name' => 'Supplier ' . $co, 'opening_balance' => 0, 'host_scope' => $host,
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('supply_payments')->insert(['supplier_id' => $id, 'amount' => $amount, 'paid_date' => now('Asia/Manila')->toDateString(),
                'created_at' => now(), 'updated_at' => now()]);
            $ids[] = $id;
        }

        return $ids;
    }

    public function test_S_381_1_L3_supply_finance_lists_only_own_payments(): void
    {
        $this->twoCompanies();
        [$l, $i] = $this->suppliersWithPayments();

        foreach (['likha' => [$l, 111.0], 'incepxion' => [$i, 222.0]] as $co => [$own, $amount]) {
            $this->signIn($co);
            $tx = $this->get('/finance/supply')->assertOk()->viewData('tx')->getCollection();
            $this->assertSame([[$own, $amount]], $tx->where('kind', 'payment')->map(fn ($t) => [(int) $t->model->supplier_id, (float) $t->model->amount])->values()->all(), $co);
            $this->assertSame([$amount], $this->get('/finance/supply?type=payments')->assertOk()->viewData('tx')->getCollection()->map(fn ($t) => (float) $t->model->amount)->all(), $co);
            $rows = $this->get('/finance/supply/suppliers')->assertOk()->viewData('rows');
            $this->assertSame([[$own, 1, $amount]], $rows->map(fn ($r) => [(int) $r['id'], $r['payments'], (float) $r['paid']])->values()->all(), $co);
        }
    }

    public function test_S_381_3_L3_one_company_sees_every_payment(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->suppliersWithPayments();
        DB::table('suppliers')->update(['host_scope' => null]);
        $this->signIn('likha');
        $this->assertCount(2, $this->get('/finance/supply?type=payments')->assertOk()->viewData('tx')->getCollection());
    }
}

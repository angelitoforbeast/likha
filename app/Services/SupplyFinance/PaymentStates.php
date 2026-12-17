<?php

namespace App\Services\SupplyFinance;

use App\Models\Supplier;
use App\Models\SupplyOrder;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 423: whether each order is paid, worked out per supplier from ALL of the supplier's live rows (not the page
 * shown, not the filters). Deleted orders and payments are left out exactly as balanceMap() leaves them out.
 *
 * In cents, so every compare is at 2 decimals:
 * 1. A payment tagged to a live order of the same supplier pays that order first, up to what it still owes; the excess
 *    goes to the pool. A tag to a deleted order, or to another supplier's or company's order, counts as untagged.
 * 2. The pool (untagged money, tagged excess, and credits: a negative opening balance or a negative delivered order
 *    total) pays the opening balance first, then delivered/counted orders oldest first (order_date, then id).
 * 3. An order still "ordered" takes only tagged money; with none it is not due yet.
 *
 * Per supplier: opening left + Σ left of delivered/counted orders − credit − prepaid = balanceMap() balance, where
 * credit is the pool left over and prepaid is tagged money on orders still "ordered".
 */
class PaymentStates
{
    public const PAID = 'paid';
    public const PARTIAL = 'partial';
    public const UNPAID = 'unpaid';
    public const NOT_DUE = 'not_due';
    public const NONE = 'none';

    /** @var array<int, array{state: string, left: float, paid: float}> order id => state */
    private array $orders = [];

    /** @var array<int, array{opening: float, opening_left: float, credit: float, prepaid: float}> supplier id => numbers */
    private array $suppliers = [];

    /** The states of every live order of these suppliers (the signed-in company's only). Three statements for any number. */
    public static function forSuppliers(iterable $supplierIds): self
    {
        $ids = collect($supplierIds)->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        $out = new self();
        if ($ids === []) return $out;

        $suppliers = Supplier::query()->whereIn('id', $ids)->get(['id', 'opening_balance']);
        $own = $suppliers->pluck('id')->map(fn ($v) => (int) $v)->all();
        if ($own === []) return $out;
        $orders = SupplyOrder::query()->whereIn('supplier_id', $own)
            ->orderBy('order_date')->orderBy('id')
            ->get(['id', 'supplier_id', 'status', 'order_date', 'total_cost']);
        // Payments have no company of their own: the company's through its suppliers (spec 381 L3).
        $payments = DB::table('supply_payments')->whereNull('deleted_at')->whereIn('supplier_id', $own)
            ->whereIn('supplier_id', Company::table('suppliers')->select('id'))
            ->orderBy('paid_date')->orderBy('id')
            ->get(['id', 'supplier_id', 'supply_order_id', 'amount']);

        $ordersBy = $orders->groupBy('supplier_id');
        $paymentsBy = $payments->groupBy('supplier_id');
        foreach ($suppliers as $s) {
            $out->allocate((int) $s->id, self::cents($s->opening_balance), $ordersBy->get($s->id, collect()), $paymentsBy->get($s->id, collect()));
        }

        return $out;
    }

    private static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    private function allocate(int $supplierId, int $opening, $orders, $payments): void
    {
        $due = [];       // order id => cents owed (>= 0)
        $paid = [];      // order id => cents paid
        $status = [];    // order id => status
        $pool = 0;
        foreach ($orders as $o) {
            $id = (int) $o->id;
            $total = self::cents($o->total_cost);
            $status[$id] = (string) $o->status;
            $paid[$id] = 0;
            $due[$id] = max(0, $total);
            // A negative total (a discount order) on a delivered/counted order is a credit, as balanceMap() counts it.
            if ($total < 0 && $o->status !== 'ordered') $pool += -$total;
        }
        $openingLeft = max(0, $opening);
        if ($opening < 0) $pool += -$opening;

        // 1. Tagged money pays its own order first.
        $prepaid = 0;
        foreach ($payments as $p) {
            $amount = self::cents($p->amount);
            $tag = $p->supply_order_id === null ? null : (int) $p->supply_order_id;
            if ($tag !== null && isset($due[$tag])) {
                $take = max(0, min($amount, $due[$tag] - $paid[$tag]));
                $paid[$tag] += $take;
                if ($status[$tag] === 'ordered') $prepaid += $take;
                $pool += $amount - $take;
            } else {
                $pool += $amount;
            }
        }

        // 2. The pool: the opening balance first, then delivered/counted orders oldest first (the orders come sorted).
        $take = min($pool, $openingLeft);
        $openingLeft -= $take;
        $pool -= $take;
        foreach ($due as $id => $owed) {
            if ($status[$id] === 'ordered') continue;
            $take = max(0, min($pool, $owed - $paid[$id]));
            $paid[$id] += $take;
            $pool -= $take;
        }

        foreach ($due as $id => $owed) {
            $left = $owed - $paid[$id];
            if ($status[$id] === 'ordered' && $paid[$id] === 0) {
                $state = self::NOT_DUE;
            } elseif ($left <= 0) {
                $state = self::PAID;
            } elseif ($paid[$id] > 0) {
                $state = self::PARTIAL;
            } else {
                $state = self::UNPAID;
            }
            $this->orders[$id] = ['state' => $state, 'left' => $left / 100.0, 'paid' => $paid[$id] / 100.0, 'supplier_id' => $supplierId];
        }
        $this->suppliers[$supplierId] = [
            'opening'      => $opening / 100.0,
            'opening_left' => $openingLeft / 100.0,
            'credit'       => $pool / 100.0,
            'prepaid'      => $prepaid / 100.0,
        ];
    }

    /** An order's state; a deleted order (or one of no supplier loaded here) has none. */
    public function order(int $orderId): array
    {
        return $this->orders[$orderId] ?? ['state' => self::NONE, 'left' => 0.0, 'paid' => 0.0, 'supplier_id' => null];
    }

    /** A supplier's opening left, credit and prepaid money. */
    public function supplier(int $supplierId): array
    {
        return $this->suppliers[$supplierId] ?? ['opening' => 0.0, 'opening_left' => 0.0, 'credit' => 0.0, 'prepaid' => 0.0];
    }

    /** The label the page and the read show: Paid, Partial "₱x left", Unpaid, Not due yet, or "—". */
    public static function label(array $s): string
    {
        return match ($s['state']) {
            self::PAID    => 'Paid',
            self::PARTIAL => 'Partial ₱' . number_format($s['left'], 2) . ' left',
            self::UNPAID  => 'Unpaid',
            self::NOT_DUE => 'Not due yet',
            default       => '—',
        };
    }
}

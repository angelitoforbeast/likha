<?php

namespace App\Services\SupplyFinance;

use App\Models\Supplier;
use App\Models\SupplyOrder;
use App\Models\SupplyPayment;
use App\Models\User;
use App\Support\Company;
use App\Support\ItemBaseKey;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 423: the Transactions list of /finance/supply, for the site page and for the bot's read (finance-supply), so
 * both show the same rows, states and numbers. Moved here from SupplyFinanceController (spec 365's list and
 * balanceMap(), unchanged), with the line rows, the payment states and pcs/box added.
 */
class SupplyLedger
{
    public const PER_PAGE = 50;
    public const TYPES = ['all', 'orders', 'payments', 'uncounted'];

    /**
     * The list's filters from query values, junk ignored: type all|orders|payments|uncounted, supplier, from, to (order
     * date / paid date, whole days) and deleted (Full and CEO only).
     */
    public function filters(array $query, array $can, ?int $supplierId = null): array
    {
        $type = $query['type'] ?? null;

        return [
            'type'     => is_string($type) && in_array($type, self::TYPES, true) && $type !== 'all' ? $type : 'all',
            'supplier' => $supplierId ?? self::intValue($query['supplier'] ?? null),
            'from'     => self::dateValue($query['from'] ?? null),
            'to'       => self::dateValue($query['to'] ?? null),
            'deleted'  => $can['full'] && filter_var($query['deleted'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function dateValue(mixed $v): ?string
    {
        $s = is_string($v) ? $v : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return null;

        return checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4)) ? $s : null;
    }

    public static function intValue(mixed $v): ?int
    {
        $s = is_scalar($v) ? (string) $v : '';

        return $s !== '' && ctype_digit($s) ? (int) $s : null;
    }

    /**
     * One page of the list: orders and payments merged in SQL (UNION ALL over one column set, each side filtered first)
     * and paged there, 50 records a page (an order is one record, so its lines are never split across pages); only the
     * page's ids are then loaded with what the rows show. A page costs the same few statements at any size.
     *
     * @return array{tx: LengthAwarePaginator, txFilters: array, txHistory: \Illuminate\Support\Collection, fileNames: array,
     *               names: array, txStates: PaymentStates, txRows: list<array>}
     */
    public function page(array $filters, array $can, ?int $page = null): array
    {
        $type = $filters['type'];
        // "to" is a whole day: compare with the next day, so a date stored with a time still falls inside.
        $before = $filters['to'] ? Carbon::parse($filters['to'])->addDay()->toDateString() : null;

        $orders = Company::table('supply_orders')
            ->selectRaw("'order' as kind, id, supplier_id, order_date as tx_date, created_at")
            ->when(!$filters['deleted'], fn ($q) => $q->whereNull('deleted_at'))
            ->when($filters['supplier'], fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($filters['from'], fn ($q, $v) => $q->where('order_date', '>=', $v))
            ->when($before, fn ($q, $v) => $q->where('order_date', '<', $v))
            ->when($type === 'uncounted', fn ($q) => $q->where('status', 'delivered'));
        $payments = $this->ownPayments(DB::table('supply_payments'))
            ->selectRaw("'payment' as kind, id, supplier_id, paid_date as tx_date, created_at")
            ->when(!$filters['deleted'], fn ($q) => $q->whereNull('deleted_at'))
            ->when($filters['supplier'], fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($filters['from'], fn ($q, $v) => $q->where('paid_date', '>=', $v))
            ->when($before, fn ($q, $v) => $q->where('paid_date', '<', $v));

        $source = match ($type) {
            'orders', 'uncounted' => $orders,
            'payments'            => $payments,
            default               => $orders->unionAll($payments),
        };
        $paged = DB::query()->fromSub($source, 'tx')
            ->orderByDesc('tx_date')->orderByDesc('created_at')->orderByDesc('kind')->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        $keys = collect($paged->items());
        $orderIds = $keys->where('kind', 'order')->pluck('id')->map(fn ($v) => (int) $v)->values();
        $paymentIds = $keys->where('kind', 'payment')->pluck('id')->map(fn ($v) => (int) $v)->values();

        $orderModels = $orderIds->isEmpty() ? collect() : SupplyOrder::withTrashed()
            ->with(['supplier:id,name', 'items', 'reports'])->whereIn('id', $orderIds)->get()->keyBy('id');
        $paymentModels = $paymentIds->isEmpty() ? collect() : SupplyPayment::withTrashed()
            ->with(['supplier:id,name', 'receipts'])->whereIn('id', $paymentIds)
            ->whereIn('supplier_id', Company::table('suppliers')->select('id'))->get()->keyBy('id'); // spec 381 L3: the company's suppliers' payments

        $paged->setCollection($keys->map(function ($k) use ($orderModels, $paymentModels) {
            $model = $k->kind === 'order' ? $orderModels->get((int) $k->id) : $paymentModels->get((int) $k->id);

            return $model ? (object) ['kind' => $k->kind, 'model' => $model] : null;
        })->filter()->values());

        // Each record's history (Full, CEO), and the names files were added under (untrusted text, shown escaped).
        $history = collect();
        if ($can['full'] && ($orderIds->isNotEmpty() || $paymentIds->isNotEmpty())) {
            $history = Company::table('supply_finance_logs')
                ->where(function ($q) use ($orderIds, $paymentIds) {
                    $q->where(fn ($w) => $w->where('entity', 'order')->whereIn('entity_id', $orderIds->all() ?: [0]))
                      ->orWhere(fn ($w) => $w->where('entity', 'payment')->whereIn('entity_id', $paymentIds->all() ?: [0]));
                })
                ->orderByDesc('created_at')->orderByDesc('id')->limit(2000)->get()
                ->groupBy(fn ($r) => $r->entity . ':' . $r->entity_id);
        }
        $fileIds = $orderModels->flatMap->reports->pluck('id')->merge($paymentModels->flatMap->receipts->pluck('id'));
        $fileNames = $fileIds->isEmpty() ? [] : Company::table('supply_finance_logs')
            ->where('action', 'file_added')->whereIn('field', $fileIds->map(fn ($id) => 'file:' . $id)->all())
            ->orderBy('id')->pluck('new_value', 'field')->all();

        $names = $this->userNames(
            $orderModels->pluck('created_by')
                ->merge($orderModels->pluck('deleted_by'))
                ->merge($paymentModels->pluck('paid_by'))
                ->merge($paymentModels->pluck('deleted_by'))
                ->merge($history->flatten(1)->pluck('user_id'))
        );

        // Spec 423: the payment state of every order of the page's suppliers (from all their rows), and pcs/box.
        $states = PaymentStates::forSuppliers($orderModels->pluck('supplier_id')->merge($paymentModels->pluck('supplier_id')));
        $rows = SupplyLines::rows($paged->getCollection(), $states, self::pcsByKey(), $fileNames);

        return [
            'tx'        => $paged,
            'txFilters' => $filters,
            'txHistory' => $history,
            'fileNames' => $fileNames,
            'names'     => $names,
            'txStates'  => $states,
            'txRows'    => $rows,
        ];
    }

    /**
     * Spec 423: pcs/box per item key (ItemBaseKey::key of supply_item_settings.item_name, the key /item and /jnt/supply
     * use), the company's rows only; the lowest id wins when two rows share a key. Empty before the migration.
     *
     * @return array<string, int>
     */
    public static function pcsByKey(): array
    {
        if (!Schema::hasTable('supply_item_settings') || !Schema::hasColumn('supply_item_settings', 'pcs_per_box')) return [];
        $out = [];
        foreach (Company::table('supply_item_settings')->whereNotNull('pcs_per_box')->orderBy('id')->get(['item_name', 'pcs_per_box']) as $s) {
            $k = ItemBaseKey::key((string) $s->item_name);
            if ($k === '' || isset($out[$k]) || (int) $s->pcs_per_box < 1) continue;
            $out[$k] = (int) $s->pcs_per_box;
        }

        return $out;
    }

    /** Per-supplier rollup: [supplier_id => ['opening','ordered','delivered','paid','balance']]. Deleted rows are left out. */
    public function balanceMap(): array
    {
        // ALL orders (informational — includes "ordered" ones that have not arrived).
        $ordered = SupplyOrder::query()
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COALESCE(SUM(total_cost),0) as t')
            ->pluck('t', 'supplier_id');

        // Only DELIVERED + COUNTED count toward the payable balance. An "ordered"
        // order has not arrived yet, so it is not owed yet.
        $delivered = SupplyOrder::query()
            ->whereIn('status', ['delivered', 'counted'])
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COALESCE(SUM(total_cost),0) as t')
            ->pluck('t', 'supplier_id');

        $paid = $this->ownPayments(SupplyPayment::query())
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COALESCE(SUM(amount),0) as t')
            ->pluck('t', 'supplier_id');

        $map = [];
        foreach (Supplier::query()->get(['id', 'opening_balance']) as $s) {
            $open = (float) $s->opening_balance;
            $ord  = (float) ($ordered[$s->id] ?? 0);
            $del  = (float) ($delivered[$s->id] ?? 0);
            $pay  = (float) ($paid[$s->id] ?? 0);
            $map[$s->id] = [
                'opening'   => $open,
                'ordered'   => $ord,   // every order (pipeline)
                'delivered' => $del,   // counts toward the balance
                'paid'      => $pay,
                'balance'   => $open + $del - $pay,   // balance = opening + delivered − paid
            ];
        }

        return $map;
    }

    /** The summary strip of Transactions (spec 365's formulas): payable now, not counted, paid this month (Manila). */
    public function summary(?array $bal = null): array
    {
        $bal ??= $this->balanceMap();
        $totalPayable = array_sum(array_column($bal, 'balance'));

        // "Payable now" names the supplier when a single one holds the whole balance.
        $holders = array_keys(array_filter($bal, fn ($b) => round($b['balance'], 2) != 0.0));
        $payableHolder = count($holders) === 1 && round($totalPayable, 2) > 0
            ? Supplier::query()->whereKey($holders[0])->value('name') : null;

        // Delivered orders that nobody counted yet.
        $notCounted = SupplyOrder::query()->where('status', 'delivered')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total_cost),0) as t')->first();

        // Paid this month (Manila).
        $monthStart = Carbon::now('Asia/Manila')->startOfMonth()->toDateString();
        $monthEnd   = Carbon::now('Asia/Manila')->endOfMonth()->toDateString();
        // Spec 368b: payments have no company of their own; they are the company's through its suppliers.
        $paidThisMonth = (float) SupplyPayment::query()
            ->whereBetween('paid_date', [$monthStart, $monthEnd])
            ->when(!Company::single(), fn ($q) => $q->whereIn('supplier_id', Company::table('suppliers')->select('id')))
            ->sum('amount');

        return [
            'totalPayable'     => $totalPayable,
            'payableHolder'    => $payableHolder,
            'payableSuppliers' => count($holders),
            'notCountedCount'  => (int) ($notCounted->n ?? 0),
            'notCountedAmount' => (float) ($notCounted->t ?? 0),
            'totalOrdered'     => array_sum(array_column($bal, 'ordered')),
            'totalDelivered'   => array_sum(array_column($bal, 'delivered')),
            'totalOpening'     => array_sum(array_column($bal, 'opening')),
            'paidThisMonth'    => $paidThisMonth,
        ];
    }

    /**
     * Spec 381 L3: payments have no company of their own; they are the company's through their supplier (suppliers.host_scope).
     * One company on the server: the query as it is.
     */
    public function ownPayments($query)
    {
        return $query->when(!Company::single(), fn ($q) => $q->whereIn('supplier_id', Company::table('suppliers')->select('id')));
    }

    /** [user_id => name] for the given ids. */
    public function userNames(iterable $ids): array
    {
        $ids = collect($ids)->filter()->map(fn ($v) => (int) $v)->unique()->values();
        if ($ids->isEmpty()) return [];

        return User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}

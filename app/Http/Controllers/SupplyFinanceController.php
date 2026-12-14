<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use App\Models\Supplier;
use App\Models\SupplyOrder;
use App\Models\SupplyOrderItem;
use App\Models\SupplyPayment;
use App\Models\SupplyPaymentReceipt;
use App\Models\User;
use App\Support\Company;
use App\Support\SupplyAccess;
use App\Support\SupplyFinanceLog as Log;

/**
 * SupplyFinanceController — tracks SUPPLY (from suppliers) and what is owed and paid for it. One flow:
 *
 *   ORDER → DELIVERED → COUNT (= stock-in + checking, with a delivery report) → PAYMENT (partial, with receipts)
 *
 * Supplier balance (payable) = opening_balance + Σ(delivered/counted order totals) − Σ(payments).
 * opening_balance = what was already owed before the system (entered when the supplier is added).
 *
 * Access (spec 364): SupplyAccess — CEO = Full + Access panel; anyone else needs a per-user grant (view / encode / full).
 * Every write: SupplyFinanceLog in the same transaction. Delete = hide (deleted_at), with Restore; no file is
 * removed from storage. Pages (spec 365): Transactions, Suppliers, Stock-in, Settings under one tab bar.
 */
class SupplyFinanceController extends Controller
{
    /** The log actions (for the filter of the Activity log). */
    public const LOG_ACTIONS = [
        'supplier_created', 'supplier_updated',
        'order_created', 'order_updated', 'order_delivered', 'order_counted', 'order_deleted', 'order_restored',
        'payment_created', 'payment_updated', 'payment_deleted', 'payment_restored',
        'file_added', 'file_removed',
        'access_granted', 'access_changed', 'access_removed',
    ];

    private const FILE_RULES = ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:8192'];

    // ───────────────────────── helpers ─────────────────────────

    /** Normalize item label → key (links stock-in to cogs/hold). */
    private function itemKey(string $name): string
    {
        $s = mb_strtolower(trim($name));
        return preg_replace('/\s+/u', ' ', $s) ?? $s;
    }

    /**
     * Distinct BASE item names from macro_output (without the "N x" prefix) —
     * suggestions for the order item input, matching /jnt/hold?group=item.
     */
    private function macroItemNames(): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('macro_output')) return [];
        try {
            $raw = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')->distinct()->pluck('ITEM_NAME'); // spec 368b: the company's pages
        } catch (\Throwable $e) {
            return [];
        }
        $set = [];
        foreach ($raw as $name) {
            $name = trim((string) $name);
            if ($name === '') continue;
            // Clean invalid UTF-8 — macro_output may hold malformed
            // bytes that break json_encode (= empty autocomplete) and the /u regex.
            if (!mb_check_encoding($name, 'UTF-8')) {
                $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
            }
            // Strip "N x" / "N ×" qty prefix → base item (same as /jnt/hold).
            if (preg_match('/^\s*(\d+)\s*[x×]\s*(.+)$/iu', $name, $m)) {
                $base = trim($m[2]);
            } else {
                $base = $name;
            }
            if ($base !== '') $set[$base] = true;
        }
        $names = array_keys($set);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }

    /** Per-supplier rollup: [supplier_id => ['ordered','delivered','paid','balance']]. Deleted rows are left out. */
    private function balanceMap(): array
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

    /**
     * Spec 381 L3: payments have no company of their own; they are the company's through their supplier (suppliers.host_scope).
     * One company on the server: the query as it is.
     */
    private function ownPayments($query)
    {
        return $query->when(!Company::single(), fn ($q) => $q->whereIn('supplier_id', Company::table('suppliers')->select('id')));
    }

    /** [user_id => name] for the given ids. */
    private function userNames(iterable $ids): array
    {
        $ids = collect($ids)->filter()->map(fn ($v) => (int) $v)->unique()->values();
        if ($ids->isEmpty()) return [];

        return User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    private function fileUrl(SupplyPaymentReceipt|string $f): string
    {
        return Storage::disk('public')->url(is_string($f) ? $f : $f->path);
    }

    private function isPdf(string $path): bool
    {
        return str_ends_with(strtolower($path), '.pdf');
    }

    /** A valid Y-m-d from a query param, else null. */
    private function dateParam(Request $request, string $key): ?string
    {
        $s = (string) $request->query($key, '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return null;

        return checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4)) ? $s : null;
    }

    private function intParam(Request $request, string $key): ?int
    {
        $s = (string) $request->query($key, '');

        return ctype_digit($s) ? (int) $s : null;
    }

    /** "qty × cost" of an item line, for the log. */
    private function lineText(int $qty, float $cost): string
    {
        return $qty . ' × ' . Log::money($cost);
    }

    /** Store uploaded files under $dir for a payment or an order; one file_added log row each. */
    private function storeFiles(array $files, string $dir, ?int $paymentId, ?int $orderId, int $supplierId): void
    {
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) continue;
            $path = $file->store($dir, 'public');
            $row = SupplyPaymentReceipt::create([
                'supply_payment_id' => $paymentId,
                'supply_order_id'   => $orderId,
                'path'              => $path,
                'uploaded_by'       => Auth::id(),
            ]);
            // The name the user's file had (untrusted text: stored as text, shown escaped).
            Log::write('file_added', $paymentId ? 'payment' : 'order', $paymentId ?? $orderId, $supplierId, [
                'file:' . $row->id => [null, $file->getClientOriginalName() ?: basename($path)],
            ]);
        }
    }

    /** Unlink a file row (the file itself stays on disk) and log it with the name it was added under. */
    private function unlinkFileRow(SupplyPaymentReceipt $r, int $supplierId): void
    {
        $name = \App\Support\Company::table('supply_finance_logs')
            ->where('action', 'file_added')->where('field', 'file:' . $r->id)
            ->orderByDesc('id')->value('new_value') ?? basename((string) $r->path);
        $isPayment = $r->supply_payment_id !== null;
        $r->delete();
        Log::write('file_removed', $isPayment ? 'payment' : 'order', $isPayment ? (int) $r->supply_payment_id : (int) $r->supply_order_id,
            $supplierId, ['file:' . $r->id => [$name, null]]);
    }

    /**
     * Spec 368b: 404 when a payment's (or a file's) supplier is another company's. Payments and files have no company of
     * their own; they are the company's through the supplier. One company on the server: no check (no query).
     */
    private function ensureOwnSupplier(mixed $supplierId): void
    {
        if (Company::single()) return;
        if (!Supplier::query()->whereKey((int) $supplierId)->exists()) abort(404);
    }

    /** Files of the request under $key, as a plain list. */
    private function uploads(Request $request, string $key): array
    {
        $files = $request->file($key);

        return is_array($files) ? array_values(array_filter($files)) : [];
    }

    // ───────────────────────── pages ─────────────────────────

    /** What every Supply Finance page shows around its tab: the active tab, the user's abilities, the New forms' data. */
    private function shell(string $tab): array
    {
        $can = SupplyAccess::abilities(Auth::user());

        return [
            'tab'             => $tab,
            'can'             => $can,
            'canWrite'        => $can['encode'],
            'supplierOptions' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            // Item suggestions for the order forms; read from macro_output at most every 5 minutes.
            // Spec 368b: one cache per company (the server's own company keeps today's key).
            'itemNames'       => $can['encode'] ? Cache::remember('supply.finance.item-names' . Company::cacheSuffix(), 300, fn () => $this->macroItemNames()) : [],
        ];
    }

    /** One row per supplier with its numbers (balanceMap), in name order. */
    private function supplierRows(array $bal)
    {
        return Supplier::query()->orderBy('name')->get()->map(function ($s) use ($bal) {
            $b = $bal[$s->id] ?? ['opening' => 0, 'ordered' => 0, 'delivered' => 0, 'paid' => 0, 'balance' => 0];

            return [
                'id'        => $s->id,
                'name'      => $s->name,
                'contact'   => $s->contact,
                'terms'     => $s->terms,
                'opening'   => $b['opening'],
                'ordered'   => $b['ordered'],
                'delivered' => $b['delivered'],
                'paid'      => $b['paid'],
                'balance'   => $b['balance'],
            ];
        });
    }

    /**
     * The Transactions list: orders and payments in one list, newest first, 50 a page.
     *
     * The two tables are merged in SQL (UNION ALL over one column set, each side filtered first) and paginated there;
     * only the page's ids are then loaded with what the rows show, so a page costs the same few queries at any size.
     * Filters (all from the query string, junk ignored): type all|orders|payments|uncounted, supplier, from, to
     * (order date / paid date), deleted (Full and CEO only).
     */
    private function transactions(Request $request, array $can, ?int $supplierId = null): array
    {
        $type = in_array($request->query('type'), ['orders', 'payments', 'uncounted'], true) ? $request->query('type') : 'all';
        $filters = [
            'type'     => $type,
            'supplier' => $supplierId ?? $this->intParam($request, 'supplier'),
            'from'     => $this->dateParam($request, 'from'),
            'to'       => $this->dateParam($request, 'to'),
            'deleted'  => $can['full'] && $request->boolean('deleted'),
        ];
        // "to" is a whole day: compare with the next day, so a date stored with a time still falls inside.
        $before = $filters['to'] ? Carbon::parse($filters['to'])->addDay()->toDateString() : null;

        $orders = \App\Support\Company::table('supply_orders')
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
        $page = DB::query()->fromSub($source, 'tx')
            ->orderByDesc('tx_date')->orderByDesc('created_at')->orderByDesc('kind')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $keys = collect($page->items());
        $orderIds = $keys->where('kind', 'order')->pluck('id')->map(fn ($v) => (int) $v)->values();
        $paymentIds = $keys->where('kind', 'payment')->pluck('id')->map(fn ($v) => (int) $v)->values();

        $orderModels = $orderIds->isEmpty() ? collect() : SupplyOrder::withTrashed()
            ->with(['supplier:id,name', 'items', 'reports'])->whereIn('id', $orderIds)->get()->keyBy('id');
        $paymentModels = $paymentIds->isEmpty() ? collect() : SupplyPayment::withTrashed()
            ->with(['supplier:id,name', 'receipts'])->whereIn('id', $paymentIds)
            ->whereIn('supplier_id', \App\Support\Company::table('suppliers')->select('id'))->get()->keyBy('id'); // spec 381 L3: the company's suppliers' payments

        $page->setCollection($keys->map(function ($k) use ($orderModels, $paymentModels) {
            $model = $k->kind === 'order' ? $orderModels->get((int) $k->id) : $paymentModels->get((int) $k->id);

            return $model ? (object) ['kind' => $k->kind, 'model' => $model] : null;
        })->filter()->values());

        // Each record's history (Full, CEO), and the names files were added under (untrusted text, shown escaped).
        $history = collect();
        if ($can['full'] && ($orderIds->isNotEmpty() || $paymentIds->isNotEmpty())) {
            $history = \App\Support\Company::table('supply_finance_logs')
                ->where(function ($q) use ($orderIds, $paymentIds) {
                    $q->where(fn ($w) => $w->where('entity', 'order')->whereIn('entity_id', $orderIds->all() ?: [0]))
                      ->orWhere(fn ($w) => $w->where('entity', 'payment')->whereIn('entity_id', $paymentIds->all() ?: [0]));
                })
                ->orderByDesc('created_at')->orderByDesc('id')->limit(2000)->get()
                ->groupBy(fn ($r) => $r->entity . ':' . $r->entity_id);
        }
        $fileIds = $orderModels->flatMap->reports->pluck('id')->merge($paymentModels->flatMap->receipts->pluck('id'));
        $fileNames = $fileIds->isEmpty() ? [] : \App\Support\Company::table('supply_finance_logs')
            ->where('action', 'file_added')->whereIn('field', $fileIds->map(fn ($id) => 'file:' . $id)->all())
            ->orderBy('id')->pluck('new_value', 'field')->all();

        $names = $this->userNames(
            $orderModels->pluck('created_by')
                ->merge($orderModels->pluck('deleted_by'))
                ->merge($paymentModels->pluck('paid_by'))
                ->merge($paymentModels->pluck('deleted_by'))
                ->merge($history->flatten(1)->pluck('user_id'))
        );

        return [
            'tx'        => $page,
            'txFilters' => $filters,
            'txHistory' => $history,
            'fileNames' => $fileNames,
            'names'     => $names,
        ];
    }

    /** GET /finance/supply — Transactions: the summary strip and every order and payment in one list. */
    public function index(Request $request)
    {
        SupplyAccess::authorize('view', true);
        $shell = $this->shell('transactions');

        $bal = $this->balanceMap();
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

        return view('finance.supply.index', $shell + $this->transactions($request, $shell['can']) + [
            'rows'             => $this->supplierRows($bal),
            'totalPayable'     => $totalPayable,
            'payableHolder'    => $payableHolder,
            'notCountedCount'  => (int) ($notCounted->n ?? 0),
            'notCountedAmount' => (float) ($notCounted->t ?? 0),
            'totalOrdered'     => array_sum(array_column($bal, 'ordered')),
            'totalDelivered'   => array_sum(array_column($bal, 'delivered')),
            'totalOpening'     => array_sum(array_column($bal, 'opening')),
            'paidThisMonth'    => $paidThisMonth,
        ]);
    }

    /** GET /finance/supply/suppliers — one row per supplier, highest balance first; suppliers with no activity last. */
    public function suppliers(Request $request)
    {
        SupplyAccess::authorize('view', true);
        $shell = $this->shell('suppliers');
        $bal = $this->balanceMap();

        $orderStats = SupplyOrder::query()->groupBy('supplier_id')
            ->selectRaw("supplier_id, COUNT(*) as n,
                MAX(CASE WHEN status IN ('delivered','counted') THEN delivered_at END) as last_delivered_at,
                MAX(CASE WHEN status IN ('delivered','counted') THEN order_date END) as last_delivered_order")
            ->get()->keyBy('supplier_id');
        $paymentCounts = $this->ownPayments(SupplyPayment::query())->groupBy('supplier_id')
            ->selectRaw('supplier_id, COUNT(*) as n')->pluck('n', 'supplier_id');

        $rows = $this->supplierRows($bal)->map(function ($r) use ($orderStats, $paymentCounts) {
            $o = $orderStats->get($r['id']);
            $last = null;
            if ($o?->last_delivered_at) {
                $last = Carbon::parse($o->last_delivered_at, config('app.timezone'))->timezone('Asia/Manila');
            } elseif ($o?->last_delivered_order) {
                $last = Carbon::parse($o->last_delivered_order);
            }
            $base = $r['delivered'] + $r['opening'];

            return $r + [
                'orders'        => (int) ($o->n ?? 0),
                'payments'      => (int) ($paymentCounts[$r['id']] ?? 0),
                'last_delivery' => $last,
                'paid_share'    => $base > 0 ? $r['paid'] / $base : null,
            ];
        });
        $active = fn ($r) => $r['orders'] > 0 || $r['payments'] > 0;
        $rows = $rows->filter($active)->sortBy([['balance', 'desc'], ['name', 'asc']])
            ->concat($rows->reject($active)->sortBy('name'))
            ->values();

        return view('finance.supply.suppliers', $shell + [
            'rows'         => $rows,
            'totalPayable' => array_sum(array_column($bal, 'balance')),
        ]);
    }

    /** GET /finance/supply/{supplier} — the supplier's numbers, its transactions, stock-in, and (Full) its history. */
    public function show(Request $request, int $supplier)
    {
        SupplyAccess::authorize('view', true);
        $shell = $this->shell('suppliers');
        $can = $shell['can'];

        $s = Supplier::query()->findOrFail($supplier);
        $tx = $this->transactions($request, $can, $s->id);

        $bal = $this->balanceMap()[$s->id] ?? ['opening' => 0, 'ordered' => 0, 'delivered' => 0, 'paid' => 0, 'balance' => 0];

        // Stock-in per item (counted received_qty) for this supplier — live orders only.
        $stockIn = SupplyOrderItem::query()
            ->whereIn('supply_order_id', SupplyOrder::query()->where('supplier_id', $s->id)->select('id'))
            ->whereNotNull('received_qty')
            ->groupBy('item_key', 'item_name')
            ->selectRaw('item_key, MAX(item_name) as item_name, SUM(received_qty) as units, SUM(line_total) as cost')
            ->orderByDesc(DB::raw('SUM(received_qty)'))
            ->get();

        $history = collect();
        if ($can['full']) {
            $history = \App\Support\Company::table('supply_finance_logs')->where('supplier_id', $s->id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();
        }
        $tx['names'] += $this->userNames($history->pluck('user_id'));

        return view('finance.supply.show', $shell + $tx + [
            'supplier'    => $s,
            'orders'      => $tx['tx']->getCollection()->where('kind', 'order')->pluck('model')->values(),
            'bal'         => $bal,
            'stockIn'     => $stockIn,
            'history'     => $history,
            'showDeleted' => $tx['txFilters']['deleted'],
        ]);
    }

    /** GET /finance/supply/stock-in — every counted line across suppliers, with totals. */
    public function stockIn(Request $request)
    {
        SupplyAccess::authorize('view', true);
        $shell = $this->shell('stock-in');

        $filters = [
            'supplier' => $this->intParam($request, 'supplier'),
            'from'     => $this->dateParam($request, 'from'),
            'to'       => $this->dateParam($request, 'to'),
        ];
        // counted_at is stored in the app timezone; the date filter is a Manila day.
        $tz = config('app.timezone');
        $q = DB::table('supply_order_items as i')
            ->join('supply_orders as o', fn ($j) => \App\Support\Company::scopeHost($j->on('o.id', '=', 'i.supply_order_id'), 'o.host_scope'))
            ->join('suppliers as s', fn ($j) => \App\Support\Company::scopeHost($j->on('s.id', '=', 'o.supplier_id'), 's.host_scope'))
            ->whereNull('o.deleted_at')
            ->whereNotNull('i.received_qty')
            ->when($filters['supplier'], fn ($q, $v) => $q->where('o.supplier_id', $v))
            ->when($filters['from'], fn ($q, $v) => $q->where('o.counted_at', '>=', Carbon::parse($v, 'Asia/Manila')->startOfDay()->setTimezone($tz)))
            ->when($filters['to'], fn ($q, $v) => $q->where('o.counted_at', '<=', Carbon::parse($v, 'Asia/Manila')->endOfDay()->setTimezone($tz)));

        $totals = (clone $q)->selectRaw('COUNT(*) as lines, COALESCE(SUM(i.ordered_qty),0) as ordered, COALESCE(SUM(i.received_qty),0) as received, COALESCE(SUM(i.line_total),0) as total')->first();
        $lines = $q->select([
                'o.id as order_id', 'o.order_no', 'o.order_date', 'o.counted_at', 's.id as supplier_id', 's.name as supplier_name',
                'i.id', 'i.item_name', 'i.ordered_qty', 'i.received_qty', 'i.unit_cost', 'i.line_total',
            ])
            ->orderByDesc('o.counted_at')->orderByDesc('o.id')->orderBy('i.id')
            ->paginate(100)->withQueryString();

        return view('finance.supply.stock-in', $shell + [
            'lines'   => $lines,
            'totals'  => $totals,
            'filters' => $filters,
        ]);
    }

    /** GET /finance/supply/settings — Access (CEO); a Full user lands on the Activity log. */
    public function settings(Request $request)
    {
        SupplyAccess::authorize('full', true);

        return $this->settingsView($request, SupplyAccess::allows(Auth::user(), 'ceo') ? 'access' : 'log');
    }

    /** GET /finance/supply/log — Settings, Activity log: every change, newest first; filters user, supplier, action, dates. */
    public function log(Request $request)
    {
        SupplyAccess::authorize('full', true);

        return $this->settingsView($request, 'log');
    }

    private function settingsView(Request $request, string $section)
    {
        $shell = $this->shell('settings');
        $data = ['section' => $section, 'access' => null];

        if ($section === 'access') {
            // Spec 368b: only the users of the signed-in user's company (a user belongs to one company).
            $mine = fn ($id) => Company::ofUser((int) $id) === Company::current();
            $grants = SupplyAccess::grants()->filter(fn ($l, $id) => $mine($id));
            $profiles = \App\Support\UserCompanies::scope(DB::table('employee_profiles as e'), 'u.id')->join('users as u', 'u.id', '=', 'e.user_id')
                ->orderBy('u.name')->get(['u.id', 'u.name', 'e.role'])->filter(fn ($p) => $mine($p->id))->values();
            $ceos = $profiles->filter(fn ($p) => preg_match('/^ceo$/iu', preg_replace('/\s+/u', ' ', trim((string) $p->role))));
            $ceoIds = $ceos->pluck('id')->map(fn ($v) => (int) $v)->all();
            $byId = $profiles->keyBy('id');
            $data['access'] = [
                'ceos'       => $ceos->values(),
                'grants'     => $grants->reject(fn ($l, $id) => in_array($id, $ceoIds, true))
                    ->map(fn ($level, $id) => ['id' => $id, 'name' => $byId[$id]->name ?? ('User #' . $id), 'role' => $byId[$id]->role ?? null, 'level' => $level])
                    ->values(),
                'candidates' => $profiles->reject(fn ($p) => in_array((int) $p->id, $ceoIds, true) || $grants->has((int) $p->id))->values(),
            ];

            return view('finance.supply.settings', $shell + $data);
        }

        $filters = [
            'user'     => $this->intParam($request, 'user'),
            'supplier' => $this->intParam($request, 'supplier'),
            'action'   => in_array($request->query('action'), self::LOG_ACTIONS, true) ? $request->query('action') : null,
            'from'     => $this->dateParam($request, 'from'),
            'to'       => $this->dateParam($request, 'to'),
        ];

        // created_at is stored in the app timezone; the date filter is a Manila day.
        $tz = config('app.timezone');
        $rows = \App\Support\Company::table('supply_finance_logs')
            ->when($filters['user'], fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['supplier'], fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($filters['action'], fn ($q, $v) => $q->where('action', $v))
            ->when($filters['from'], fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v, 'Asia/Manila')->startOfDay()->setTimezone($tz)))
            ->when($filters['to'], fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v, 'Asia/Manila')->endOfDay()->setTimezone($tz)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $userIds = \App\Support\Company::table('supply_finance_logs')->whereNotNull('user_id')->distinct()->pluck('user_id');
        // Who did it, and the user an access row is about.
        $pageIds = collect($rows->items())->pluck('user_id')
            ->merge(collect($rows->items())->where('entity', 'access')->pluck('entity_id'));

        return view('finance.supply.settings', $shell + $data + [
            'rows'      => $rows,
            'filters'   => $filters,
            'actions'   => self::LOG_ACTIONS,
            'users'     => $this->userNames($userIds),
            'names'     => $this->userNames($pageIds),
            'suppliers' => Supplier::query()->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }

    // ───────────────────────── suppliers ─────────────────────────

    /** Encode may add a supplier; only Full sets an opening balance (or its note). */
    public function storeSupplier(Request $request)
    {
        SupplyAccess::authorize('encode');
        $setsOpening = ($request->filled('opening_balance') && round((float) $request->input('opening_balance'), 2) != 0.0)
            || $request->filled('opening_balance_note');
        if ($setsOpening) SupplyAccess::authorize('full');

        $data = $request->validate([
            'name'                 => ['required', 'string', 'max:191'],
            'contact'              => ['nullable', 'string', 'max:191'],
            'terms'                => ['nullable', 'string', 'max:191'],
            'opening_balance'      => ['nullable', 'numeric'],
            'opening_balance_note' => ['nullable', 'string', 'max:191'],
            'notes'                => ['nullable', 'string'],
        ]);

        $s = DB::transaction(function () use ($data) {
            $s = Supplier::create([
                'name'                 => trim($data['name']),
                'contact'              => $data['contact'] ?? null,
                'terms'                => $data['terms'] ?? null,
                'opening_balance'      => round((float) ($data['opening_balance'] ?? 0), 2),
                'opening_balance_note' => $data['opening_balance_note'] ?? null,
                'notes'                => $data['notes'] ?? null,
                'created_by'           => Auth::id(),
            ]);
            Log::write('supplier_created', 'supplier', $s->id, $s->id, [
                'name'                 => [null, $s->name],
                'contact'              => [null, $s->contact],
                'terms'                => [null, $s->terms],
                'opening_balance'      => [null, Log::money($s->opening_balance)],
                'opening_balance_note' => [null, $s->opening_balance_note],
                'notes'                => [null, $s->notes],
            ]);
            return $s;
        });

        return redirect()->route('finance.supply.show', $s->id)
            ->with('success', "Supplier \"{$s->name}\" added.");
    }

    public function updateSupplier(Request $request, int $supplier)
    {
        SupplyAccess::authorize('full');
        $s = Supplier::query()->findOrFail($supplier);

        $data = $request->validate([
            'name'                 => ['required', 'string', 'max:191'],
            'contact'              => ['nullable', 'string', 'max:191'],
            'terms'                => ['nullable', 'string', 'max:191'],
            'opening_balance'      => ['nullable', 'numeric'],
            'opening_balance_note' => ['nullable', 'string', 'max:191'],
            'notes'                => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($s, $data, $request) {
            $fields = fn () => [
                'name' => $s->name, 'contact' => $s->contact, 'terms' => $s->terms,
                'opening_balance' => Log::money($s->opening_balance), 'opening_balance_note' => $s->opening_balance_note, 'notes' => $s->notes,
            ];
            $before = $fields();
            $s->update([
                'name'                 => trim($data['name']),
                'contact'              => $data['contact'] ?? null,
                'terms'                => $data['terms'] ?? null,
                // A form without these fields keeps them as they are.
                'opening_balance'      => $request->has('opening_balance') ? round((float) ($data['opening_balance'] ?? 0), 2) : $s->opening_balance,
                'opening_balance_note' => $request->has('opening_balance_note') ? ($data['opening_balance_note'] ?? null) : $s->opening_balance_note,
                'notes'                => $request->has('notes') ? ($data['notes'] ?? null) : $s->notes,
            ]);
            $after = $fields();
            Log::write('supplier_updated', 'supplier', $s->id, $s->id, $this->pairs($before, $after));
        });

        return back()->with('success', 'Supplier updated.');
    }

    /** [field => [before, after]] of two arrays with the same keys. */
    private function pairs(array $before, array $after): array
    {
        $out = [];
        foreach ($before as $k => $v) $out[$k] = [$v, $after[$k] ?? null];

        return $out;
    }

    // ───────────────────────── orders (PO) ─────────────────────────

    public function storeOrder(Request $request)
    {
        SupplyAccess::authorize('encode');

        $data = $request->validate([
            // Spec 368b: a supplier of the user's company only.
            'supplier_id'        => ['required', 'integer', \Illuminate\Validation\Rule::exists('suppliers', 'id')->where(fn ($q) => Company::scopeHost($q))],
            'order_date'         => ['required', 'date'],
            'order_no'           => ['nullable', 'string', 'max:191'],
            'expected_delivery'  => ['nullable', 'date'],
            'notes'              => ['nullable', 'string'],
            'items'              => ['required', 'array', 'min:1'],
            'items.*.item_name'  => ['required', 'string', 'max:191'],
            'items.*.ordered_qty' => ['required', 'integer', 'min:0'],
            // unit_cost may be NEGATIVE — for a discount line (e.g. -500).
            'items.*.unit_cost'  => ['required', 'numeric'],
        ]);

        $order = DB::transaction(function () use ($data) {
            $order = SupplyOrder::create([
                'supplier_id'       => $data['supplier_id'],
                'order_no'          => $data['order_no'] ?? null,
                'order_date'        => $data['order_date'],
                'expected_delivery' => $data['expected_delivery'] ?? null,
                'status'            => 'ordered',
                'notes'             => $data['notes'] ?? null,
                'created_by'        => Auth::id(),
                'total_cost'        => 0,
            ]);

            $total = 0.0;
            $lines = [];
            foreach ($data['items'] as $it) {
                $qty  = (int) $it['ordered_qty'];
                $cost = round((float) $it['unit_cost'], 2);
                $line = round($qty * $cost, 2);
                $total += $line;

                $item = SupplyOrderItem::create([
                    'supply_order_id' => $order->id,
                    'item_key'        => $this->itemKey($it['item_name']),
                    'item_name'       => trim($it['item_name']),
                    'ordered_qty'     => $qty,
                    'unit_cost'       => $cost,
                    'received_qty'    => null,
                    'line_total'      => $line,
                ]);
                $lines[$this->itemLabel($lines, $item->item_name, $item->id)] = [null, $this->lineText($qty, $cost)];
            }

            $order->update(['total_cost' => round($total, 2)]);
            Log::write('order_created', 'order', $order->id, (int) $order->supplier_id, [
                'order_date'        => [null, Log::date($order->order_date)],
                'order_no'          => [null, $order->order_no],
                'expected_delivery' => [null, Log::date($order->expected_delivery)],
                'status'            => [null, 'ordered'],
                'notes'             => [null, $order->notes],
                'total_cost'        => [null, Log::money($order->total_cost)],
            ] + $lines);
            return $order;
        });

        return redirect()->route('finance.supply.show', $order->supplier_id)
            ->with('success', "Order added (₱" . number_format($order->total_cost, 2) . ").");
    }

    /** The log field of an item line: "item:<name>", or "item:<name> #<id>" when that name is already used. */
    private function itemLabel(array $used, string $name, int $id, string $suffix = ''): string
    {
        $key = 'item:' . $name;

        return array_key_exists($key . $suffix, $used) ? $key . ' #' . $id : $key;
    }

    /**
     * Edit an existing order (header + line items). Existing items are updated
     * IN PLACE (received_qty kept); new rows are created; removed rows
     * (remove_ids) are deleted. total_cost is recomputed.
     */
    public function updateOrder(Request $request, int $order)
    {
        SupplyAccess::authorize('encode');
        $o = SupplyOrder::query()->with('items')->findOrFail($order);

        $data = $request->validate([
            'order_date'         => ['required', 'date'],
            'order_no'           => ['nullable', 'string', 'max:191'],
            'expected_delivery'  => ['nullable', 'date'],
            'notes'              => ['nullable', 'string'],
            'items'              => ['required', 'array', 'min:1'],
            'items.*.id'         => ['nullable'],
            'items.*.item_name'  => ['required', 'string', 'max:191'],
            'items.*.ordered_qty' => ['required', 'integer', 'min:0'],
            // unit_cost may be NEGATIVE — for a discount line (e.g. -500).
            'items.*.unit_cost'  => ['required', 'numeric'],
            'remove_ids'         => ['nullable', 'array'],
            'remove_ids.*'       => ['integer'],
        ]);

        DB::transaction(function () use ($o, $data) {
            $existing  = $o->items->keyBy('id');
            $removeIds = array_map('intval', $data['remove_ids'] ?? []);
            $header = fn () => [
                'order_date' => Log::date($o->order_date), 'order_no' => $o->order_no,
                'expected_delivery' => Log::date($o->expected_delivery), 'notes' => $o->notes, 'total_cost' => Log::money($o->total_cost),
            ];
            $before = $header();
            $lines = [];

            if (!empty($removeIds)) {
                foreach ($o->items->whereIn('id', $removeIds) as $gone) {
                    $lines[$this->itemLabel($lines, $gone->item_name, $gone->id)] = [$this->lineText((int) $gone->ordered_qty, (float) $gone->unit_cost), null];
                }
                SupplyOrderItem::query()
                    ->where('supply_order_id', $o->id)
                    ->whereIn('id', $removeIds)
                    ->delete();
            }

            $total = 0.0;
            foreach ($data['items'] as $it) {
                $qty  = (int) $it['ordered_qty'];
                $cost = round((float) $it['unit_cost'], 2);
                $line = round($qty * $cost, 2);
                $total += $line;
                $id = (isset($it['id']) && $it['id'] !== null && $it['id'] !== '') ? (int) $it['id'] : null;

                if ($id !== null && $existing->has($id) && !in_array($id, $removeIds, true)) {
                    // Update in place — never touch received_qty.
                    $row = $existing->get($id);
                    $label = $this->itemLabel($lines, $row->item_name, $id, ':ordered_qty');
                    $lines[$label . ':item_name']   = [$row->item_name, trim($it['item_name'])];
                    $lines[$label . ':ordered_qty'] = [(string) (int) $row->ordered_qty, (string) $qty];
                    $lines[$label . ':unit_cost']   = [Log::money($row->unit_cost), Log::money($cost)];
                    $row->update([
                        'item_key'    => $this->itemKey($it['item_name']),
                        'item_name'   => trim($it['item_name']),
                        'ordered_qty' => $qty,
                        'unit_cost'   => $cost,
                        'line_total'  => $line,
                    ]);
                } elseif ($id === null) {
                    $new = SupplyOrderItem::create([
                        'supply_order_id' => $o->id,
                        'item_key'        => $this->itemKey($it['item_name']),
                        'item_name'       => trim($it['item_name']),
                        'ordered_qty'     => $qty,
                        'unit_cost'       => $cost,
                        'received_qty'    => null,
                        'line_total'      => $line,
                    ]);
                    $lines[$this->itemLabel($lines, $new->item_name, $new->id)] = [null, $this->lineText($qty, $cost)];
                }
            }

            $o->update([
                'order_date'        => $data['order_date'],
                'order_no'          => $data['order_no'] ?? null,
                'expected_delivery' => $data['expected_delivery'] ?? null,
                'notes'             => $data['notes'] ?? null,
                'total_cost'        => round($total, 2),
            ]);

            Log::write('order_updated', 'order', $o->id, (int) $o->supplier_id, $this->pairs($before, $header()) + $lines);
        });

        return back()->with('success', 'Order updated.');
    }

    /** Mark an order delivered (not counted yet). */
    public function markDelivered(Request $request, int $order)
    {
        SupplyAccess::authorize('encode');
        $o = SupplyOrder::query()->findOrFail($order);

        if ($o->status === 'ordered') {
            DB::transaction(function () use ($o) {
                $o->update(['status' => 'delivered', 'delivered_at' => now()]);
                Log::write('order_delivered', 'order', $o->id, (int) $o->supplier_id, ['status' => ['ordered', 'delivered']]);
            });
        }

        return back()->with('success', 'Marked as delivered.');
    }

    /** Save received counts (= STOCK-IN + checking). The order must end up with at least one delivery report file. */
    public function saveCount(Request $request, int $order)
    {
        SupplyAccess::authorize('encode');
        $o = SupplyOrder::query()->with('items')->withCount('reports')->findOrFail($order);

        $data = $request->validate([
            'received'   => ['required', 'array'],
            'received.*' => ['nullable', 'integer', 'min:0'],
            'reports'    => ['nullable', 'array'],
            'reports.*'  => self::FILE_RULES,
        ]);
        $files = $this->uploads($request, 'reports');
        if ((int) $o->reports_count === 0 && count($files) === 0) {
            throw ValidationException::withMessages([
                'reports' => 'Attach at least one delivery report file before counting.',
            ]);
        }

        DB::transaction(function () use ($o, $data, $files) {
            $changes = ['status' => [$o->status, 'counted']];
            foreach ($o->items as $item) {
                if (array_key_exists($item->id, $data['received'])) {
                    $rcv = $data['received'][$item->id];
                    $new = $rcv === null ? null : (int) $rcv;
                    $label = $this->itemLabel($changes, $item->item_name, $item->id, ':received_qty');
                    $changes[$label . ':received_qty'] = [
                        $item->received_qty === null ? null : (string) $item->received_qty,
                        $new === null ? null : (string) $new,
                    ];
                    $item->update(['received_qty' => $new]);
                }
            }
            $o->update([
                'status'       => 'counted',
                'counted_at'   => now(),
                'delivered_at' => $o->delivered_at ?? now(),
            ]);
            Log::write('order_counted', 'order', $o->id, (int) $o->supplier_id, $changes);
            $this->storeFiles($files, 'supply_reports', null, $o->id, (int) $o->supplier_id);
        });

        return back()->with('success', 'Count saved (stock-in), checked against the order.');
    }

    /** POST /finance/supply/orders/{order}/files — add delivery report files to an order. */
    public function storeOrderFiles(Request $request, int $order)
    {
        SupplyAccess::authorize('encode');
        $o = SupplyOrder::query()->findOrFail($order);

        $request->validate([
            'reports'   => ['required', 'array', 'min:1'],
            'reports.*' => self::FILE_RULES,
        ]);

        DB::transaction(fn () => $this->storeFiles($this->uploads($request, 'reports'), 'supply_reports', null, $o->id, (int) $o->supplier_id));

        return back()->with('success', 'Delivery report added.');
    }

    /** Delete = hide (deleted_at, deleted_by). Items and files stay. */
    public function deleteOrder(Request $request, int $order)
    {
        SupplyAccess::authorize('full');
        $o = SupplyOrder::query()->findOrFail($order);
        $sid = $o->supplier_id;

        DB::transaction(function () use ($o) {
            $at = now();
            $o->forceFill(['deleted_at' => $at, 'deleted_by' => Auth::id()])->save();
            Log::write('order_deleted', 'order', $o->id, (int) $o->supplier_id, ['deleted_at' => [null, $at->toDateTimeString()]]);
        });

        return redirect()->route('finance.supply.show', $sid)->with('success', 'Order deleted. You can restore it with Show deleted.');
    }

    public function restoreOrder(Request $request, int $order)
    {
        SupplyAccess::authorize('full');
        $o = SupplyOrder::onlyTrashed()->findOrFail($order);

        DB::transaction(function () use ($o) {
            $was = $o->deleted_at?->toDateTimeString();
            $o->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();
            Log::write('order_restored', 'order', $o->id, (int) $o->supplier_id, ['deleted_at' => [$was, null]]);
        });

        return back()->with('success', 'Order restored.');
    }

    // ───────────────────────── payments ─────────────────────────

    public function storePayment(Request $request)
    {
        SupplyAccess::authorize('full');

        $data = $request->validate([
            // Spec 368b: a supplier and an order of the user's company only.
            'supplier_id'     => ['required', 'integer', \Illuminate\Validation\Rule::exists('suppliers', 'id')->where(fn ($q) => Company::scopeHost($q))],
            'supply_order_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('supply_orders', 'id')->where(fn ($q) => Company::scopeHost($q))],
            'amount'          => ['required', 'numeric', 'min:0.01'],
            'paid_date'       => ['required', 'date'],
            'method'          => ['nullable', 'string', 'max:30'],
            'reference_no'    => ['nullable', 'string', 'max:191'],
            'notes'           => ['nullable', 'string'],
            'receipts'        => ['nullable', 'array'],
            'receipts.*'      => self::FILE_RULES,
        ]);

        DB::transaction(function () use ($data, $request) {
            $p = SupplyPayment::create([
                'supplier_id'     => $data['supplier_id'],
                'supply_order_id' => $data['supply_order_id'] ?? null,
                'amount'          => round((float) $data['amount'], 2),
                'paid_date'       => $data['paid_date'],
                'method'          => $data['method'] ?? null,
                'reference_no'    => $data['reference_no'] ?? null,
                'notes'           => $data['notes'] ?? null,
                'paid_by'         => Auth::id(),
            ]);
            Log::write('payment_created', 'payment', $p->id, (int) $p->supplier_id, [
                'amount'          => [null, Log::money($p->amount)],
                'paid_date'       => [null, Log::date($p->paid_date)],
                'method'          => [null, $p->method],
                'reference_no'    => [null, $p->reference_no],
                'notes'           => [null, $p->notes],
                'supply_order_id' => [null, $p->supply_order_id],
            ]);
            $this->storeFiles($this->uploads($request, 'receipts'), 'supply_receipts', $p->id, null, (int) $p->supplier_id);
        });

        return redirect()->route('finance.supply.show', $data['supplier_id'])
            ->with('success', "Payment of ₱" . number_format((float) $data['amount'], 2) . " recorded.");
    }

    /** Edit an existing payment (fields + add/unlink receipts). Unlinked files stay on disk. */
    public function updatePayment(Request $request, int $payment)
    {
        SupplyAccess::authorize('full');
        $p = SupplyPayment::query()->findOrFail($payment);
        $this->ensureOwnSupplier($p->supplier_id);

        $data = $request->validate([
            'amount'               => ['required', 'numeric', 'min:0.01'],
            'paid_date'            => ['required', 'date'],
            'method'               => ['nullable', 'string', 'max:30'],
            'reference_no'         => ['nullable', 'string', 'max:191'],
            'notes'                => ['nullable', 'string'],
            'receipts'             => ['nullable', 'array'],
            'receipts.*'           => self::FILE_RULES,
            'remove_receipt_ids'   => ['nullable', 'array'],
            'remove_receipt_ids.*' => ['integer'],
        ]);

        DB::transaction(function () use ($p, $data, $request) {
            $fields = fn () => [
                'amount' => Log::money($p->amount), 'paid_date' => Log::date($p->paid_date), 'method' => $p->method,
                'reference_no' => $p->reference_no, 'notes' => $p->notes,
            ];
            $before = $fields();
            $p->update([
                'amount'       => round((float) $data['amount'], 2),
                'paid_date'    => $data['paid_date'],
                'method'       => $data['method'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'notes'        => $data['notes'] ?? null,
            ]);
            Log::write('payment_updated', 'payment', $p->id, (int) $p->supplier_id, $this->pairs($before, $fields()));

            // Unlink selected receipts (the row only; the file stays on disk).
            foreach ($data['remove_receipt_ids'] ?? [] as $rid) {
                $r = SupplyPaymentReceipt::query()
                    ->where('supply_payment_id', $p->id)->where('id', (int) $rid)->first();
                if ($r) $this->unlinkFileRow($r, (int) $p->supplier_id);
            }

            $this->storeFiles($this->uploads($request, 'receipts'), 'supply_receipts', $p->id, null, (int) $p->supplier_id);
        });

        return redirect()->route('finance.supply.show', $p->supplier_id)
            ->with('success', 'Payment updated.');
    }

    /** Delete = hide (deleted_at, deleted_by). Receipts and their files stay. */
    public function deletePayment(Request $request, int $payment)
    {
        SupplyAccess::authorize('full');
        $p = SupplyPayment::query()->findOrFail($payment);
        $this->ensureOwnSupplier($p->supplier_id);
        $sid = $p->supplier_id;

        DB::transaction(function () use ($p) {
            $at = now();
            $p->forceFill(['deleted_at' => $at, 'deleted_by' => Auth::id()])->save();
            Log::write('payment_deleted', 'payment', $p->id, (int) $p->supplier_id, ['deleted_at' => [null, $at->toDateTimeString()]]);
        });

        return redirect()->route('finance.supply.show', $sid)->with('success', 'Payment deleted. You can restore it with Show deleted.');
    }

    public function restorePayment(Request $request, int $payment)
    {
        SupplyAccess::authorize('full');
        $p = SupplyPayment::onlyTrashed()->findOrFail($payment);
        $this->ensureOwnSupplier($p->supplier_id);

        DB::transaction(function () use ($p) {
            $was = $p->deleted_at?->toDateTimeString();
            $p->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();
            Log::write('payment_restored', 'payment', $p->id, (int) $p->supplier_id, ['deleted_at' => [$was, null]]);
        });

        return back()->with('success', 'Payment restored.');
    }

    // ───────────────────────── files ─────────────────────────

    /** DELETE /finance/supply/files/{file} — unlink a receipt or a delivery report (the file stays on disk). */
    public function unlinkFile(Request $request, int $file)
    {
        SupplyAccess::authorize('full');
        $r = SupplyPaymentReceipt::query()->findOrFail($file);
        $parent = $r->supply_payment_id !== null ? $r->payment : $r->order;
        if (!$parent) abort(404);
        $this->ensureOwnSupplier($parent->supplier_id);

        DB::transaction(fn () => $this->unlinkFileRow($r, (int) $parent->supplier_id));

        return back()->with('success', 'File removed from the record (the file itself is kept).');
    }

    // ───────────────────────── access (CEO) ─────────────────────────

    /** POST /finance/supply/access — give a user a level, or change it. */
    public function storeAccess(Request $request)
    {
        SupplyAccess::authorize('ceo');

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'level'   => ['required', 'string', 'in:' . implode(',', SupplyAccess::LEVELS)],
        ]);
        $user = User::query()->with('employeeProfile')->findOrFail((int) $data['user_id']);
        if (Company::ofUser($user) !== Company::current()) abort(404); // spec 368b: a user of another company
        if (!$user->employeeProfile) {
            throw ValidationException::withMessages(['user_id' => 'This user has no employee profile.']);
        }
        if (SupplyAccess::isCeo($user)) {
            throw ValidationException::withMessages(['user_id' => 'The CEO always has Full access.']);
        }

        $old = SupplyAccess::grantOf($user->id);
        if ($old !== $data['level']) {
            DB::transaction(function () use ($user, $old, $data) {
                SupplyAccess::grant($user->id, $data['level']);
                Log::write($old === null ? 'access_granted' : 'access_changed', 'access', $user->id, null, ['level' => [$old, $data['level']]]);
            });
        }

        return back()->with('success', 'Access for ' . $user->name . ': ' . ucfirst($data['level']) . '.');
    }

    /** DELETE /finance/supply/access/{user} — take the grant away. */
    public function destroyAccess(Request $request, int $user)
    {
        SupplyAccess::authorize('ceo');
        if (Company::ofUser($user) !== Company::current()) abort(404); // spec 368b: a user of another company

        $old = SupplyAccess::grantOf($user);
        DB::transaction(function () use ($user, $old) {
            // A row with a junk value is removed too; only a real grant is logged.
            SupplyAccess::revoke($user);
            if ($old !== null) Log::write('access_removed', 'access', $user, null, ['level' => [$old, null]]);
        });

        return back()->with('success', 'Access removed.');
    }
}

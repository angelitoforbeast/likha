<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
use App\Support\SupplyAccess;
use App\Support\SupplyFinanceLog as Log;

/**
 * SupplyFinanceController — finance tracking para sa SUPPLY (mula sa supplier)
 * at PAYMENT (utang/bayad). Iisang flow:
 *
 *   ORDER → DELIVERED → COUNT (= stock-in + checking, may delivery report) → PAYMENT (partial, may resibo)
 *
 * Supplier balance (utang) = opening_balance + Σ(delivered/counted order totals) − Σ(payments).
 * opening_balance = existing utang bago pa ang system (na-input pagka-create).
 *
 * Access (spec 364): SupplyAccess — CEO = Full + Access panel; iba = per-user grant (view / encode / full).
 * Bawat write: SupplyFinanceLog sa parehong transaction. Delete = tago (deleted_at), may Restore; walang file na
 * binubura sa storage.
 */
class SupplyFinanceController extends Controller
{
    /** Ang mga action sa log (para sa filter ng /finance/supply/log). */
    public const LOG_ACTIONS = [
        'supplier_created', 'supplier_updated',
        'order_created', 'order_updated', 'order_delivered', 'order_counted', 'order_deleted', 'order_restored',
        'payment_created', 'payment_updated', 'payment_deleted', 'payment_restored',
        'file_added', 'file_removed',
        'access_granted', 'access_changed', 'access_removed',
    ];

    private const FILE_RULES = ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:8192'];

    // ───────────────────────── helpers ─────────────────────────

    /** Normalize item label → key (links stock-in sa cogs/hold). */
    private function itemKey(string $name): string
    {
        $s = mb_strtolower(trim($name));
        return preg_replace('/\s+/u', ' ', $s) ?? $s;
    }

    /**
     * Distinct BASE item names mula sa macro_output (stripped ng "N x" prefix) —
     * para mag-suggest ang order item input, tugma sa /jnt/hold?group=item.
     */
    private function macroItemNames(): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('macro_output')) return [];
        try {
            $raw = DB::table('macro_output')->distinct()->pluck('ITEM_NAME');
        } catch (\Throwable $e) {
            return [];
        }
        $set = [];
        foreach ($raw as $name) {
            $name = trim((string) $name);
            if ($name === '') continue;
            // Linisin ang invalid UTF-8 — ang macro_output ay pwedeng may malformed
            // bytes na sumisira sa json_encode (= blangkong autocomplete) at sa /u regex.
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
        // ALL orders (informational — kasama pa ang "ordered" na di pa dumating).
        $ordered = SupplyOrder::query()
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COALESCE(SUM(total_cost),0) as t')
            ->pluck('t', 'supplier_id');

        // DELIVERED + COUNTED lang ang bumibilang sa UTANG (payable). Ang "ordered"
        // na status = di pa dumating, kaya HINDI pa utang.
        $delivered = SupplyOrder::query()
            ->whereIn('status', ['delivered', 'counted'])
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COALESCE(SUM(total_cost),0) as t')
            ->pluck('t', 'supplier_id');

        $paid = SupplyPayment::query()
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
                'ordered'   => $ord,   // lahat ng order (pipeline)
                'delivered' => $del,   // counts to utang
                'paid'      => $pay,
                'balance'   => $open + $del - $pay,   // utang = opening + delivered − paid
            ];
        }
        return $map;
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
        $name = DB::table('supply_finance_logs')
            ->where('action', 'file_added')->where('field', 'file:' . $r->id)
            ->orderByDesc('id')->value('new_value') ?? basename((string) $r->path);
        $isPayment = $r->supply_payment_id !== null;
        $r->delete();
        Log::write('file_removed', $isPayment ? 'payment' : 'order', $isPayment ? (int) $r->supply_payment_id : (int) $r->supply_order_id,
            $supplierId, ['file:' . $r->id => [$name, null]]);
    }

    /** Files of the request under $key, as a plain list. */
    private function uploads(Request $request, string $key): array
    {
        $files = $request->file($key);

        return is_array($files) ? array_values(array_filter($files)) : [];
    }

    // ───────────────────────── pages ─────────────────────────

    /** GET /finance/supply — totals, all deliveries, suppliers, and (CEO) the Access panel. */
    public function index(Request $request)
    {
        SupplyAccess::authorize('view', true);
        $can = SupplyAccess::abilities(Auth::user());

        $bal       = $this->balanceMap();
        $suppliers = Supplier::query()->orderBy('name')->get();

        $rows = $suppliers->map(function ($s) use ($bal) {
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

        $totalPayable   = array_sum(array_column($bal, 'balance'));
        $totalOrdered   = array_sum(array_column($bal, 'ordered'));
        $totalDelivered = array_sum(array_column($bal, 'delivered'));
        $totalOpening   = array_sum(array_column($bal, 'opening'));

        // Paid this month (PH).
        $monthStart = Carbon::now('Asia/Manila')->startOfMonth()->toDateString();
        $monthEnd   = Carbon::now('Asia/Manila')->endOfMonth()->toDateString();
        $paidThisMonth = (float) SupplyPayment::query()
            ->whereBetween('paid_date', [$monthStart, $monthEnd])
            ->sum('amount');

        // ── Deliveries: every order across suppliers, filtered ──
        $filters = [
            'supplier' => $this->intParam($request, 'supplier'),
            'status'   => in_array($request->query('status'), ['ordered', 'delivered', 'counted'], true) ? $request->query('status') : null,
            'from'     => $this->dateParam($request, 'from'),
            'to'       => $this->dateParam($request, 'to'),
        ];
        $deliveries = SupplyOrder::query()
            ->with(['supplier:id,name', 'items:id,supply_order_id,ordered_qty,received_qty'])
            ->withCount('reports')
            ->when($filters['supplier'], fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($filters['from'], fn ($q, $v) => $q->where('order_date', '>=', $v))
            ->when($filters['to'], fn ($q, $v) => $q->where('order_date', '<=', $v))
            ->orderByDesc('order_date')->orderByDesc('id')
            ->paginate(50, ['*'], 'dpage')->withQueryString();

        $access = null;
        if ($can['manage']) {
            $grants = SupplyAccess::grants();
            $profiles = DB::table('employee_profiles as e')->join('users as u', 'u.id', '=', 'e.user_id')
                ->orderBy('u.name')->get(['u.id', 'u.name', 'e.role']);
            $ceos = $profiles->filter(fn ($p) => preg_match('/^ceo$/iu', preg_replace('/\s+/u', ' ', trim((string) $p->role))));
            $ceoIds = $ceos->pluck('id')->map(fn ($v) => (int) $v)->all();
            $byId = $profiles->keyBy('id');
            $access = [
                'ceos'       => $ceos->values(),
                'grants'     => $grants->reject(fn ($l, $id) => in_array($id, $ceoIds, true))
                    ->map(fn ($level, $id) => ['id' => $id, 'name' => $byId[$id]->name ?? ('User #' . $id), 'role' => $byId[$id]->role ?? null, 'level' => $level])
                    ->values(),
                'candidates' => $profiles->reject(fn ($p) => in_array((int) $p->id, $ceoIds, true) || $grants->has((int) $p->id))->values(),
            ];
        }

        return view('finance.supply.index', [
            'rows'            => $rows,
            'suppliers'       => $suppliers,
            'totalPayable'    => $totalPayable,
            'totalOrdered'    => $totalOrdered,
            'totalDelivered'  => $totalDelivered,
            'totalOpening'    => $totalOpening,
            'paidThisMonth'   => $paidThisMonth,
            'deliveries'      => $deliveries,
            'filters'         => $filters,
            'encoders'        => $this->userNames($deliveries->pluck('created_by')),
            'access'          => $access,
            'can'             => $can,
            'canWrite'        => $can['encode'],
        ]);
    }

    /** GET /finance/supply/{supplier} — orders, payments, stock-in, and (Full) the supplier's history. */
    public function show(Request $request, int $supplier)
    {
        SupplyAccess::authorize('view', true);
        $can = SupplyAccess::abilities(Auth::user());

        $s = Supplier::query()->findOrFail($supplier);
        $showDeleted = $can['full'] && $request->boolean('deleted');

        $orders = SupplyOrder::query()
            ->with(['items', 'reports'])
            ->when($showDeleted, fn ($q) => $q->withTrashed())
            ->where('supplier_id', $s->id)
            ->orderByDesc('order_date')->orderByDesc('id')
            ->get();

        $payments = SupplyPayment::query()
            ->when($showDeleted, fn ($q) => $q->withTrashed())
            ->where('supplier_id', $s->id)
            ->with('receipts')
            ->orderByDesc('paid_date')->orderByDesc('id')
            ->get()
            ->map(function ($p) {
                // Multiple receipts → [{id, url}]. Fallback sa legacy receipt_path.
                $list = $p->receipts->map(fn ($r) => [
                    'id'  => $r->id,
                    'url' => $this->fileUrl($r),
                    'pdf' => $this->isPdf($r->path),
                ])->values();
                if ($list->isEmpty() && $p->receipt_path) {
                    $list = collect([['id' => 0, 'url' => $this->fileUrl($p->receipt_path), 'pdf' => $this->isPdf($p->receipt_path)]]);
                }
                $p->receipt_list = $list->all();
                return $p;
            });

        $bal = $this->balanceMap()[$s->id] ?? ['opening' => 0, 'ordered' => 0, 'delivered' => 0, 'paid' => 0, 'balance' => 0];

        // Stock-in per item (counted received_qty) for this supplier — live orders only.
        $stockIn = SupplyOrderItem::query()
            ->whereIn('supply_order_id', $orders->whereNull('deleted_at')->pluck('id'))
            ->whereNotNull('received_qty')
            ->groupBy('item_key', 'item_name')
            ->selectRaw('item_key, MAX(item_name) as item_name, SUM(received_qty) as units, SUM(line_total) as cost')
            ->orderByDesc(DB::raw('SUM(received_qty)'))
            ->get();

        $history = collect();
        if ($can['full']) {
            $history = DB::table('supply_finance_logs')->where('supplier_id', $s->id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();
        }

        return view('finance.supply.show', [
            'supplier'    => $s,
            'orders'      => $orders,
            'payments'    => $payments,
            'bal'         => $bal,
            'stockIn'     => $stockIn,
            'history'     => $history,
            'names'       => $this->userNames($orders->pluck('created_by')->merge($history->pluck('user_id'))->merge($orders->flatMap->reports->pluck('uploaded_by'))),
            'showDeleted' => $showDeleted,
            'can'         => $can,
            'canWrite'    => $can['encode'],
            'itemNames'   => $can['encode'] ? $this->macroItemNames() : [],
        ]);
    }

    /** GET /finance/supply/log — every change, newest first; filters user, supplier, action, date range. */
    public function log(Request $request)
    {
        SupplyAccess::authorize('full', true);

        $filters = [
            'user'     => $this->intParam($request, 'user'),
            'supplier' => $this->intParam($request, 'supplier'),
            'action'   => in_array($request->query('action'), self::LOG_ACTIONS, true) ? $request->query('action') : null,
            'from'     => $this->dateParam($request, 'from'),
            'to'       => $this->dateParam($request, 'to'),
        ];

        // created_at is stored in the app timezone; the date filter is a Manila day.
        $tz = config('app.timezone');
        $rows = DB::table('supply_finance_logs')
            ->when($filters['user'], fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['supplier'], fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($filters['action'], fn ($q, $v) => $q->where('action', $v))
            ->when($filters['from'], fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v, 'Asia/Manila')->startOfDay()->setTimezone($tz)))
            ->when($filters['to'], fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v, 'Asia/Manila')->endOfDay()->setTimezone($tz)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $userIds = DB::table('supply_finance_logs')->whereNotNull('user_id')->distinct()->pluck('user_id');
        // Who did it, and the user an access row is about.
        $pageIds = collect($rows->items())->pluck('user_id')
            ->merge(collect($rows->items())->where('entity', 'access')->pluck('entity_id'));

        return view('finance.supply.log', [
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
            ->with('success', "Supplier \"{$s->name}\" naidagdag.");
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

        return back()->with('success', 'Supplier na-update.');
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
            'supplier_id'        => ['required', 'integer', 'exists:suppliers,id'],
            'order_date'         => ['required', 'date'],
            'order_no'           => ['nullable', 'string', 'max:191'],
            'expected_delivery'  => ['nullable', 'date'],
            'notes'              => ['nullable', 'string'],
            'items'              => ['required', 'array', 'min:1'],
            'items.*.item_name'  => ['required', 'string', 'max:191'],
            'items.*.ordered_qty' => ['required', 'integer', 'min:0'],
            // unit_cost pwedeng NEGATIVE — para sa discount line (hal. -500).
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
            ->with('success', "Order naidagdag (₱" . number_format($order->total_cost, 2) . ").");
    }

    /** The log field of an item line: "item:<name>", or "item:<name> #<id>" when that name is already used. */
    private function itemLabel(array $used, string $name, int $id, string $suffix = ''): string
    {
        $key = 'item:' . $name;

        return array_key_exists($key . $suffix, $used) ? $key . ' #' . $id : $key;
    }

    /**
     * Edit an existing order (header + line items). Existing items na-update
     * IN PLACE (preserve received_qty); bagong rows ginagawa; tinanggal na rows
     * (remove_ids) dinedelete. Recompute ang total_cost.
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
            // unit_cost pwedeng NEGATIVE — para sa discount line (hal. -500).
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
                    // Update in place — HUWAG galawin ang received_qty.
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

        return back()->with('success', 'Order na-update.');
    }

    /** Mark an order delivered (di pa na-count). */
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

        return back()->with('success', 'Na-mark na delivered.');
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
                'reports' => 'Mag-attach ng kahit isang delivery report (screenshot o PDF) bago i-save ang bilang.',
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

        return back()->with('success', 'Na-save ang bilang (stock-in). Checked vs ordered.');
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

        return back()->with('success', 'Naidagdag ang delivery report.');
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

        return redirect()->route('finance.supply.show', $sid)->with('success', 'Order tinanggal (puwedeng i-restore).');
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

        return back()->with('success', 'Order naibalik.');
    }

    // ───────────────────────── payments ─────────────────────────

    public function storePayment(Request $request)
    {
        SupplyAccess::authorize('full');

        $data = $request->validate([
            'supplier_id'     => ['required', 'integer', 'exists:suppliers,id'],
            'supply_order_id' => ['nullable', 'integer', 'exists:supply_orders,id'],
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
            ->with('success', "Payment ₱" . number_format((float) $data['amount'], 2) . " naitala.");
    }

    /** Edit an existing payment (fields + add/unlink receipts). Unlinked files stay on disk. */
    public function updatePayment(Request $request, int $payment)
    {
        SupplyAccess::authorize('full');
        $p = SupplyPayment::query()->findOrFail($payment);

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
            ->with('success', 'Payment na-update.');
    }

    /** Delete = hide (deleted_at, deleted_by). Receipts and their files stay. */
    public function deletePayment(Request $request, int $payment)
    {
        SupplyAccess::authorize('full');
        $p = SupplyPayment::query()->findOrFail($payment);
        $sid = $p->supplier_id;

        DB::transaction(function () use ($p) {
            $at = now();
            $p->forceFill(['deleted_at' => $at, 'deleted_by' => Auth::id()])->save();
            Log::write('payment_deleted', 'payment', $p->id, (int) $p->supplier_id, ['deleted_at' => [null, $at->toDateTimeString()]]);
        });

        return redirect()->route('finance.supply.show', $sid)->with('success', 'Payment tinanggal (puwedeng i-restore).');
    }

    public function restorePayment(Request $request, int $payment)
    {
        SupplyAccess::authorize('full');
        $p = SupplyPayment::onlyTrashed()->findOrFail($payment);

        DB::transaction(function () use ($p) {
            $was = $p->deleted_at?->toDateTimeString();
            $p->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();
            Log::write('payment_restored', 'payment', $p->id, (int) $p->supplier_id, ['deleted_at' => [$was, null]]);
        });

        return back()->with('success', 'Payment naibalik.');
    }

    // ───────────────────────── files ─────────────────────────

    /** DELETE /finance/supply/files/{file} — unlink a receipt or a delivery report (the file stays on disk). */
    public function unlinkFile(Request $request, int $file)
    {
        SupplyAccess::authorize('full');
        $r = SupplyPaymentReceipt::query()->findOrFail($file);
        $parent = $r->supply_payment_id !== null ? $r->payment : $r->order;
        if (!$parent) abort(404);

        DB::transaction(fn () => $this->unlinkFileRow($r, (int) $parent->supplier_id));

        return back()->with('success', 'Tinanggal ang file sa record (naka-save pa rin ang file).');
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
        if (!$user->employeeProfile) {
            throw ValidationException::withMessages(['user_id' => 'Walang employee profile ang user na ito.']);
        }
        if (SupplyAccess::isCeo($user)) {
            throw ValidationException::withMessages(['user_id' => 'Ang CEO ay laging Full.']);
        }

        $old = SupplyAccess::grantOf($user->id);
        if ($old !== $data['level']) {
            DB::transaction(function () use ($user, $old, $data) {
                SupplyAccess::grant($user->id, $data['level']);
                Log::write($old === null ? 'access_granted' : 'access_changed', 'access', $user->id, null, ['level' => [$old, $data['level']]]);
            });
        }

        return back()->with('success', 'Access ni ' . $user->name . ': ' . ucfirst($data['level']) . '.');
    }

    /** DELETE /finance/supply/access/{user} — take the grant away. */
    public function destroyAccess(Request $request, int $user)
    {
        SupplyAccess::authorize('ceo');

        $old = SupplyAccess::grantOf($user);
        DB::transaction(function () use ($user, $old) {
            // A row with a junk value is removed too; only a real grant is logged.
            SupplyAccess::revoke($user);
            if ($old !== null) Log::write('access_removed', 'access', $user, null, ['level' => [$old, null]]);
        });

        return back()->with('success', 'Tinanggal ang access.');
    }
}

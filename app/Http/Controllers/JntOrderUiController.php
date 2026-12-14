<?php

namespace App\Http\Controllers;

use App\Jobs\CreateJntOrder;
use App\Models\JntBatchRun;
use App\Models\JntShipment;
use App\Models\PageJntMapping;
use App\Services\Jnt\JntClient; // ✅ FIX: correct namespace
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;


class JntOrderUiController extends Controller
{
    /** The page dropdown's "All ready pages" choice (spec 269). */
    public const ALL_PAGES = '__all_ready__';

    public function index(Request $request)
{
    $runId = $request->input('run_id');

    // ✅ Run only if explicitly provided
    $run = $runId ? JntBatchRun::query()->find((int)$runId) : null;
    $co  = Company::current();
    if ($run) $this->ownRun($run, $co); // spec 368b: another company's run is 404

    // ✅ Base date/page from request
    $date = $request->input('date') ?: now('Asia/Manila')->toDateString();
    $page = trim((string) $request->input('page', ''));

    // Spec 269: "All ready pages" shows the date as with no page picked; only Create Batch differs.
    $allPages = $page === self::ALL_PAGES;
    if ($allPages) $page = '';

    // ✅ If opened via ?run_id=123 only, use run->filters for date/page
    if ($run && !$request->filled('date') && !$request->filled('page')) {
        $filters = json_decode((string) $run->filters, true) ?: [];
        $date = $filters['date'] ?? $date;
        $page = $filters['page'] ?? $page;
    }

    // ✅ Date range (index-friendly for DATETIME ts_date)
    if ($page !== '') \App\Services\OrderEncode\OrderPages::ensurePageName($page); // spec 368b/368d: another company's page is 404; one of its own order channels is allowed

    $dayStart = Carbon::parse($date, 'Asia/Manila')->startOfDay();
    $dayEnd   = Carbon::parse($date, 'Asia/Manila')->endOfDay();

    // ✅ Auto-detect latest run for date+page if none given via URL
    if (!$run && $page !== '') {
        $run = JntBatchRun::query()
            ->whereExists(function ($q) use ($dayStart, $dayEnd, $page) {
                $q->select(DB::raw(1))
                    ->from('jnt_shipments as s')
                    ->join('macro_output as m', 'm.id', '=', 's.macro_output_id')
                    ->whereColumn('s.jnt_batch_run_id', 'jnt_batch_runs.id')
                    ->whereBetween('m.ts_date', [$dayStart, $dayEnd])
                    ->where('m.PAGE', $page);
            })
            ->orderByDesc('id')
            ->first();
    }

    // ✅ Sender Preview — respects use_item_sender_mapping toggle per account
    // Spec 368d-C1: per company for every page (a channel name may be mapped by two companies); the server's own: today's key.
    $senderPreview = Cache::remember('jnt_sender_preview:' . ($page !== '' ? $page : 'default') . \App\Support\Company::cacheSuffix(), 60, function () use ($page) {

        // Check if this page's JNT account has item-level mapping enabled
        $useItemMapping = false;
        if ($page !== '') {
            $acctMapping = \App\Models\PageJntMapping::with('account')->where('page', $page)->first();
            if ($acctMapping && $acctMapping->account) {
                $useItemMapping = (bool) $acctMapping->account->use_item_sender_mapping;
            }
        }

        $mappedSenderName = null;
        $variesPerItem    = false;

        $senderNames = []; // distinct sender names when toggle ON

        if ($page !== '' && Schema::hasTable('page_sender_mappings')) {
            if ($useItemMapping) {
                // Toggle ON: list all distinct sender names for this page
                $variesPerItem = true;
                $senderNames = \App\Support\Company::table('page_sender_mappings') // spec 368d-C1: the company's own rows
                    ->where('PAGE', $page)
                    ->whereNotNull('item_name')
                    ->distinct()
                    ->orderBy('SENDER_NAME')
                    ->pluck('SENDER_NAME')
                    ->toArray();
            } else {
                // Toggle OFF: page-level lookup only (item_name IS NULL)
                $mappedSenderName = \App\Support\Company::table('page_sender_mappings') // spec 368d-C1: the company's own rows
                    ->where('PAGE', $page)
                    ->whereNull('item_name')
                    ->orderByDesc('id')
                    ->value('SENDER_NAME');
            }
        }

        // Spec 368c (#10): the latest sender address of the page's company (one company: the latest row, as before).
        $addrRow = \App\Models\SenderAddress::latestForPage($page);

        return (object) [
            'sender_name'      => $mappedSenderName ?? '',
            'varies_per_item'  => $variesPerItem,
            'sender_names'     => $senderNames,
            'sender_phone'     => $addrRow->jnt_sender_phone   ?? '',
            'sender_prov'      => $addrRow->jnt_sender_prov    ?? '',
            'sender_city'      => $addrRow->jnt_sender_city    ?? '',
            'sender_brgy'      => $addrRow->jnt_sender_area    ?? '',
            'sender_address'   => $addrRow->jnt_sender_address ?? '',
            'source_mapping'   => $variesPerItem ? 'item_mappings (varies per item)' : ($mappedSenderName ? 'page_sender_mappings' : 'no_mapping'),
            'source_addr'      => $addrRow ? 'sender_addresses' : 'no_address',
        ];
    });

    // ✅ JNT Account Check (preview only, when page is selected)
    $accountCheck = (object) [
        'ok'      => true,
        'account' => null,
        'message' => null,
    ];

    if ($page !== '') {
        $mapping = PageJntMapping::with('account')->where('page', $page)->first();

        if ($mapping && $mapping->account) {
            $accountCheck->ok      = true;
            $accountCheck->account = $mapping->account;
        } else {
            $accountCheck->ok      = false;
            $accountCheck->message = 'No JNT Account mapped for this page. Go to Page Mapping to assign one.';
        }
    }

    /**
     * ✅ STATUS + PROCEED VALIDATION GATE (preview only)
     */
    $statusGate = (object) [
        'enabled'        => false,
        'ok'             => true,
        'total_all'      => 0,
        'missing_status' => 0,
        'proceed_total'  => 0,
        'invalid_proceed'=> 0,
        'message'        => null,
    ];

    // Gate applies ONLY on preview + if page selected
    if (!$run && $page !== '') {
        $statusGate->enabled = true;

        $gateBase = $this->pageOrders($dayStart, $dayEnd, $page, $co);

        $statusGate->total_all = (int) (clone $gateBase)->count();

        // 1) STATUS must be filled for ALL rows
        $statusGate->missing_status = (int) (clone $gateBase)
            ->where(function ($q) {
                $q->whereNull('STATUS')
                  ->orWhere('STATUS', '=', '');
            })
            ->count();

        // 2) For PROCEED rows, validate_1/validate_2/item_checker must be 1
        $statusGate->proceed_total = (int) (clone $gateBase)
            ->where('STATUS', 'PROCEED')
            ->count();

        $statusGate->invalid_proceed = (int) (clone $gateBase)
            ->where('STATUS', 'PROCEED')
            ->where(function ($q) {
                $q->whereNull('validate_1')->orWhere('validate_1', '!=', 1)
                  ->orWhereNull('validate_2')->orWhere('validate_2', '!=', 1)
                  ->orWhereNull('item_checker')->orWhere('item_checker', '!=', 1);
            })
            ->count();

        $statusGate->ok = ($statusGate->missing_status === 0) && ($statusGate->invalid_proceed === 0);

        if (!$statusGate->ok) {
            if ($statusGate->missing_status > 0) {
                $statusGate->message = "STATUS INCOMPLETE: {$statusGate->missing_status} missing STATUS out of {$statusGate->total_all} rows. Fill STATUS for ALL rows first.";
            } else {
                $statusGate->message = "VALIDATION INCOMPLETE: {$statusGate->invalid_proceed} invalid PROCEED rows out of {$statusGate->proceed_total}. Required: validate_1=1, validate_2=1, item_checker=1 for ALL PROCEED rows.";
            }
        }
    }

    // ✅ Pages dropdown (broad)
    $pages = Cache::remember("jnt_orders_pages_" . $date . Company::cacheSuffix($co), 60, function () use ($dayStart, $dayEnd, $co) {
        return \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)
            ->whereBetween('ts_date', [$dayStart, $dayEnd])
            ->whereNotNull('PAGE')->where('PAGE', '!=', '')
            ->select('PAGE')->distinct()
            ->orderBy('PAGE')
            ->pluck('PAGE')
            ->values()
            ->all();
    });

    // ✅ If gated (preview), block showing rows
    if (!$run && $statusGate->enabled && !$statusGate->ok) {
        $rows = collect([]);   // no data
        $runStats = null;
        $retryFailCount = 0;
        $useItemMappingForPage = false;
        $senderNameMap = [];
        $senderNamesForRows = [];

        return view('jnt.orders.index', compact(
            'date','page','pages','run','rows','runStats','senderPreview','statusGate','accountCheck','retryFailCount',
            'useItemMappingForPage','senderNameMap','senderNamesForRows'
        ));
    }

    /**
     * ✅ Eligibility base:
     * - STATUS = PROCEED
     * - validate_1/validate_2/item_checker = 1
     * - required fields
     */
    $eligibilityBase = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)
        ->whereBetween('ts_date', [$dayStart, $dayEnd])
        ->whereNotNull('PAGE')->where('PAGE', '!=', '')
        ->where('STATUS', 'PROCEED')
        ->where('validate_1', 1)
        ->where('validate_2', 1)
        ->where('item_checker', 1)
        ->whereNotNull('FULL NAME')->where('FULL NAME', '!=', '')
        ->whereNotNull('PHONE NUMBER')->where('PHONE NUMBER', '!=', '')
        ->whereNotNull('ADDRESS')->where('ADDRESS', '!=', '')
        ->whereNotNull('PROVINCE')->where('PROVINCE', '!=', '')
        ->whereNotNull('CITY')->where('CITY', '!=', '')
        ->whereNotNull('BARANGAY')->where('BARANGAY', '!=', '')
        ->whereNotNull('ITEM_NAME')->where('ITEM_NAME', '!=', '')
        ->whereNotNull('COD')->where('COD', '!=', '');

    $macroBase = clone $eligibilityBase;
    if ($page !== '') $macroBase->where('PAGE', $page);

    if ($run) {
        // ✅ Run view: show shipments (no gating here)
        $rows = DB::table('jnt_shipments as s')
            ->join('macro_output as m', 'm.id', '=', 's.macro_output_id')
            ->where('s.jnt_batch_run_id', $run->id)
            ->select([
                's.id as shipment_id',
                'm.id as macro_id',
                'm.ts_date as ts_date',
                'm.PAGE as page',
                DB::raw('`m`.`FULL NAME` as full_name'),
                DB::raw('`m`.`PHONE NUMBER` as phone_number'),
                'm.ADDRESS as address',
                'm.PROVINCE as province',
                'm.CITY as city',
                'm.BARANGAY as barangay',
                'm.ITEM_NAME as item_name',
                'm.COD as cod',
                's.mailno as mailno',
                's.txlogisticid as txlogisticid',
                's.success as success',
                's.reason as reason',
            ])
            ->orderByDesc('s.id')
            ->simplePaginate(50)
            ->withQueryString();

        $runStats = (object) [
            'total'   => (int) ($run->total ?? 0),
            'ok'      => (int) ($run->success_count ?? 0),
            'fail'    => (int) ($run->fail_count ?? 0),
            'pending' => max(0, (int) ($run->total ?? 0) - (int) ($run->processed ?? 0)),
        ];
    } else {
        // ✅ PREVIEW (PROCEED + validations only)
        $rows = $macroBase
            ->select([
                DB::raw('NULL as shipment_id'),
                'id as macro_id',
                'ts_date',
                'PAGE as page',
                DB::raw('`FULL NAME` as full_name'),
                DB::raw('`PHONE NUMBER` as phone_number'),
                'ADDRESS as address',
                'PROVINCE as province',
                'CITY as city',
                'BARANGAY as barangay',
                'ITEM_NAME as item_name',
                'COD as cod',
                DB::raw('NULL as mailno'),
                DB::raw('NULL as txlogisticid'),
                DB::raw('NULL as success'),
                DB::raw('NULL as reason'),
            ])
            ->orderByDesc('id')
            ->simplePaginate(50)
            ->withQueryString();

        $macroIdsOnPage = collect($rows->items())
            ->pluck('macro_id')->filter()->unique()->values()->all();

        if (!empty($macroIdsOnPage)) {
            $latestIds = DB::table('jnt_shipments')
                ->whereIn('macro_output_id', $macroIdsOnPage)
                ->selectRaw('MAX(id) as id')
                ->groupBy('macro_output_id');

            $latestShipments = DB::table('jnt_shipments as s')
                ->joinSub($latestIds, 'mx', 'mx.id', '=', 's.id')
                ->select(['s.id as shipment_id','s.macro_output_id','s.mailno','s.txlogisticid','s.success','s.reason'])
                ->get()
                ->keyBy('macro_output_id');

            $rows->setCollection(
                $rows->getCollection()->map(function ($r) use ($latestShipments) {
                    $mid = data_get($r, 'macro_id');
                    $s = $latestShipments->get($mid);
                    if (!$s) return $r;

                    $r->shipment_id  = $s->shipment_id;
                    $r->mailno       = $s->mailno;
                    $r->txlogisticid = $s->txlogisticid;
                    $r->success      = $s->success;
                    $r->reason       = $s->reason;

                    return $r;
                })
            );
        }

        $runStats = null;
    }

    // ✅ Count actual retryable failed shipments for this date+page
    $retryFailCount = 0;
    if ($page !== '') {
        $retryFailCount = (int) DB::table('jnt_shipments as s')
            ->join('macro_output as m', 'm.id', '=', 's.macro_output_id')
            ->where('s.success', 0)
            ->whereNull('s.mailno')
            ->whereBetween('m.ts_date', [$dayStart, $dayEnd])
            ->where('m.PAGE', $page)
            ->count();
    }

    // ✅ Build sender name map for table rows (Shop Name column)
    $useItemMappingForPage = data_get($senderPreview, 'varies_per_item', false);
    $senderNameMap = []; // item_name => sender_name (only when toggle ON)

    if ($useItemMappingForPage && $page !== '' && Schema::hasTable('page_sender_mappings')) {
        \App\Support\Company::table('page_sender_mappings') // spec 368d-C1: the company's own rows
            ->where('PAGE', $page)
            ->whereNotNull('item_name')
            ->orderByDesc('id')
            ->get(['item_name', 'SENDER_NAME'])
            ->each(function ($m) use (&$senderNameMap) {
                // Latest wins per item_name
                if (!isset($senderNameMap[$m->item_name])) {
                    $senderNameMap[$m->item_name] = $m->SENDER_NAME;
                }
            });
    }

    // ✅ Distinct sender names for items actually in the current rows (for Sender Preview list)
    $senderNamesForRows = [];
    if ($useItemMappingForPage && !empty($senderNameMap)) {
        // $rows is a SimplePaginator — use ->items() to get the actual rows
        $itemNamesInRows = collect($rows->items())->pluck('item_name')->unique()->filter()->values()->toArray();
        $senderNamesForRows = array_values(array_unique(array_filter(
            array_map(fn($item) => $senderNameMap[$item] ?? null, $itemNamesInRows)
        )));
        sort($senderNamesForRows);
    }

    if ($allPages) $page = self::ALL_PAGES;

    return view('jnt.orders.index', compact(
        'date','page','pages','run','rows','runStats','senderPreview','statusGate','accountCheck','retryFailCount',
        'useItemMappingForPage','senderNameMap','senderNamesForRows'
    ));
}


    public function createBatch(Request $request)
{
    $date = $request->input('date') ?: now('Asia/Manila')->toDateString();
    $page = trim((string) $request->input('page', ''));

    if ($page === self::ALL_PAGES) {
        return $this->createBatchAllPages($date);
    }

    if ($page === '') {
        return redirect()->to(url('/jnt/orders') . '?date=' . urlencode($date))
            ->with('error', 'Please select a Page first.');
    }

    $result = $this->batchPage($date, $page);
    $back = redirect()->to(url('/jnt/orders') . '?date=' . urlencode($date) . '&page=' . urlencode($page));

    if (isset($result['error'])) {
        return $back->with('error', $result['error']);
    }

    return $back->with('success', "Batch created. Run #{$result['run']->id} with {$result['total']} shipments queued.");
}

    /**
     * Spec 269: "All ready pages" — every page with rows on the date goes through the same gates as a single page;
     * each ready page gets its own run, the others are listed with the reason.
     */
    private function createBatchAllPages(string $date)
    {
        $dayStart = Carbon::parse($date, 'Asia/Manila')->startOfDay();
        $dayEnd   = Carbon::parse($date, 'Asia/Manila')->endOfDay();

        // Spec 368b: the pages of the user's company only.
        $pages = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')
            ->whereBetween('ts_date', [$dayStart, $dayEnd])
            ->whereNotNull('PAGE')->where('PAGE', '!=', '')
            ->select('PAGE')->distinct()
            ->orderBy('PAGE')
            ->pluck('PAGE')
            ->all();

        $queued = [];
        $skipped = [];
        foreach ($pages as $page) {
            try {
                $result = $this->batchPage($date, (string) $page);
            } catch (\Throwable $e) {
                report($e);
                $result = ['error' => 'Error: ' . $e->getMessage()];
            }

            if (isset($result['error'])) {
                $skipped[] = ['page' => (string) $page, 'reason' => $result['error']];
            } else {
                $queued[] = ['page' => (string) $page, 'run_id' => $result['run']->id, 'total' => $result['total']];
            }
        }

        $orders = array_sum(array_column($queued, 'total'));
        $headline = $queued
            ? 'All ready pages: ' . count($queued) . ' page(s) queued, ' . $orders . ' order(s). ' . count($skipped) . ' page(s) skipped.'
            : 'All ready pages: no page was ready. ' . count($skipped) . ' page(s) skipped.';

        return redirect()->to(url('/jnt/orders') . '?date=' . urlencode($date) . '&page=' . urlencode(self::ALL_PAGES))
            ->with($queued ? 'success' : 'error', $headline)
            ->with('batch_summary', ['queued' => $queued, 'skipped' => $skipped]);
    }

    /**
     * The Create Batch of one page: the account mapping, STATUS and PROCEED gates, the already-shipped skip, then one
     * run and one booking job per new order. One request at a time per date+page, so two clicks never queue the same
     * orders twice.
     *
     * @return array{run?: JntBatchRun, total?: int, error?: string}
     */
    private function batchPage(string $date, string $page): array
    {
    \App\Services\OrderEncode\OrderPages::ensurePageName($page); // spec 368b/368d: another company's page is 404; one of its own order channels is allowed
    // ✅ JNT Account mapping check — hard block if no account mapped
    $mapping = PageJntMapping::with('account')->where('page', $page)->first();
    if (!$mapping || !$mapping->account) {
        return ['error' => 'No JNT Account mapped for "' . $page . '". Go to JNT Accounts → Page Mapping to assign one before creating a batch.'];
    }

    $lock = Cache::lock('jnt-batch:' . md5($date . '|' . $page), 120);
    if (!$lock->get()) {
        return ['error' => 'A batch for "' . $page . '" on ' . $date . ' is being created right now. Refresh in a moment.'];
    }

    try {
    $dayStart = Carbon::parse($date, 'Asia/Manila')->startOfDay();
    $dayEnd   = Carbon::parse($date, 'Asia/Manila')->endOfDay();

    $gateBase = $this->pageOrders($dayStart, $dayEnd, $page, Company::current());

    $totalAll = (int) (clone $gateBase)->count();

    // 1) STATUS completeness gate (ALL rows)
    $missingStatus = (int) (clone $gateBase)
        ->where(function ($q) {
            $q->whereNull('STATUS')
              ->orWhere('STATUS', '=', '');
        })
        ->count();

    if ($missingStatus > 0) {
        return ['error' => "STATUS INCOMPLETE: {$missingStatus} missing STATUS out of {$totalAll} rows. Fill STATUS for ALL rows first."];
    }

    // 2) PROCEED validation gate (PROCEED rows must have validate_1/2/item_checker = 1)
    $proceedTotal = (int) (clone $gateBase)->where('STATUS', 'PROCEED')->count();

    $invalidProceed = (int) (clone $gateBase)
        ->where('STATUS', 'PROCEED')
        ->where(function ($q) {
            $q->whereNull('validate_1')->orWhere('validate_1', '!=', 1)
              ->orWhereNull('validate_2')->orWhere('validate_2', '!=', 1)
              ->orWhereNull('item_checker')->orWhere('item_checker', '!=', 1);
        })
        ->count();

    if ($invalidProceed > 0) {
        return ['error' => "VALIDATION INCOMPLETE: {$invalidProceed} invalid PROCEED rows out of {$proceedTotal}. Required: validate_1=1, validate_2=1, item_checker=1 for ALL PROCEED rows."];
    }

    // ✅ Only PROCEED + validated rows are eligible
    $macroQ = $this->pageOrders($dayStart, $dayEnd, $page, Company::current())
        ->where('STATUS', 'PROCEED')
        ->where('validate_1', 1)
        ->where('validate_2', 1)
        ->where('item_checker', 1)
        ->whereNotNull('FULL NAME')->where('FULL NAME', '!=', '')
        ->whereNotNull('PHONE NUMBER')->where('PHONE NUMBER', '!=', '')
        ->whereNotNull('ADDRESS')->where('ADDRESS', '!=', '')
        ->whereNotNull('PROVINCE')->where('PROVINCE', '!=', '')
        ->whereNotNull('CITY')->where('CITY', '!=', '')
        ->whereNotNull('BARANGAY')->where('BARANGAY', '!=', '')
        ->whereNotNull('ITEM_NAME')->where('ITEM_NAME', '!=', '')
        ->whereNotNull('COD')->where('COD', '!=', '');

    $macroIds = $macroQ->pluck('id')->all();

    // ✅ Exclude macro IDs that already have a shipment record (successful OR failed)
    // Successful → already done, no need to re-batch
    // Failed → use "Retry Failed" button instead
    if (!empty($macroIds)) {
        $alreadyQueued = DB::table('jnt_shipments')
            ->whereIn('macro_output_id', $macroIds)
            ->pluck('macro_output_id')
            ->all();

        $macroIds = array_values(array_diff($macroIds, $alreadyQueued));
    }

    $total = count($macroIds);

    if ($total <= 0) {
        return ['error' => 'No new orders to batch. All PROCEED rows already have shipment records. Use "Retry Failed" for failed ones.'];
    }

    $run = JntBatchRun::query()->create([
        'filters'       => ['date' => $date, 'page' => $page],
        'total'         => $total,
        'processed'     => 0,
        'success_count' => 0,
        'fail_count'    => 0,
        'status'        => 'running',
        'started_at'    => now(),
        'finished_at'   => null,
        'created_by'    => auth()->id(),
    ]);

    foreach (array_chunk($macroIds, 500) as $chunk) {
        $toInsert = [];
        foreach ($chunk as $macroId) {
            $toInsert[] = [
                'jnt_batch_run_id' => $run->id,
                'macro_output_id'  => (int) $macroId,
                'success'          => 0,
                'created_by'       => auth()->id(),
                'created_at'       => now(),
                'updated_at'       => now(),
            ];
        }

        DB::table('jnt_shipments')->insert($toInsert);

        $shipmentIds = JntShipment::query()
            ->where('jnt_batch_run_id', $run->id)
            ->whereIn('macro_output_id', $chunk)
            ->pluck('id')
            ->all();

        foreach ($shipmentIds as $sid) {
            CreateJntOrder::dispatch((int) $sid);
        }
    }

    return ['run' => $run, 'total' => $total];
    } finally {
        $lock->release();
    }
    }

    public function showRun(int $runId)
    {
        return redirect()->to(url('/jnt/orders') . '?run_id=' . $runId);
    }

    /**
     * Retry all failed shipments for a given date+page (across any run).
     * Shows accurate count — not the stale fail_count from the run record.
     */
    public function retryByDatePage(Request $request)
    {
        $date = $request->input('date') ?: now('Asia/Manila')->toDateString();
        $page = trim((string) $request->input('page', ''));

        if ($page === '') {
            return redirect()->back()->with('error', 'Page is required.');
        }
        \App\Services\OrderEncode\OrderPages::ensurePageName($page); // spec 368b/368d: another company's page is 404; one of its own order channels is allowed

        $dayStart = Carbon::parse($date, 'Asia/Manila')->startOfDay();
        $dayEnd   = Carbon::parse($date, 'Asia/Manila')->endOfDay();

        $failedShipments = JntShipment::query()
            ->join('macro_output as m', 'm.id', '=', 'jnt_shipments.macro_output_id')
            ->where('jnt_shipments.success', 0)
            ->whereNull('jnt_shipments.mailno')
            ->whereBetween('m.ts_date', [$dayStart, $dayEnd])
            ->where('m.PAGE', $page)
            ->select('jnt_shipments.id', 'jnt_shipments.jnt_batch_run_id')
            ->get();

        if ($failedShipments->isEmpty()) {
            return redirect()->to(url('/jnt/orders') . '?date=' . urlencode($date) . '&page=' . urlencode($page))
                ->with('error', 'No failed shipments to retry for this date and page.');
        }

        $count = $failedShipments->count();

        // Reset run counters for each affected run so they can re-finish
        $byRun = $failedShipments->groupBy('jnt_batch_run_id');
        foreach ($byRun as $runId => $shipments) {
            if (!$runId) continue;
            $affectedRun = JntBatchRun::query()->find($runId);
            if (!$affectedRun) continue;
            $n = $shipments->count();
            $affectedRun->fail_count  = max(0, (int)$affectedRun->fail_count - $n);
            $affectedRun->processed   = max(0, (int)$affectedRun->processed - $n);
            if (in_array($affectedRun->status, ['finished', 'done', 'stopped'])) {
                $affectedRun->status      = 'running';
                $affectedRun->finished_at = null;
            }
            $affectedRun->save();
        }

        foreach ($failedShipments as $shipment) {
            CreateJntOrder::dispatch((int) $shipment->id);
        }

        return redirect()->to(url('/jnt/orders') . '?date=' . urlencode($date) . '&page=' . urlencode($page))
            ->with('success', "Retrying {$count} failed shipment(s) for {$page} on {$date}.");
    }

    public function retryFailed(int $runId)
    {
        $run = JntBatchRun::query()->findOrFail($runId);
        $this->ownRun($run, Company::current());

        // Get failed shipments only — success=0 and no mailno yet
        $failedIds = JntShipment::query()
            ->where('jnt_batch_run_id', $runId)
            ->where('success', 0)
            ->whereNull('mailno')
            ->pluck('id')
            ->all();

        if (empty($failedIds)) {
            return redirect()->to(url('/jnt/orders') . '?run_id=' . $runId)
                ->with('error', 'No failed shipments to retry.');
        }

        $count = count($failedIds);

        // Reset run counters for retry
        $run->fail_count  = max(0, (int)$run->fail_count - $count);
        $run->processed   = max(0, (int)$run->processed - $count);
        $run->status      = 'running';
        $run->finished_at = null;
        $run->save();

        // Re-dispatch only failed shipments
        foreach ($failedIds as $sid) {
            CreateJntOrder::dispatch((int) $sid);
        }

        return redirect()->to(url('/jnt/orders') . '?run_id=' . $runId)
            ->with('success', "Retrying {$count} failed shipment(s) in Run #{$runId}.");
    }

    public function status(Request $request, int $runId)
{
    $run = JntBatchRun::query()->findOrFail($runId);
    $this->ownRun($run, Company::current());

    $idsRaw = trim((string) $request->query('ids', ''));
    $ids = collect(explode(',', $idsRaw))
        ->map(fn ($v) => (int) trim($v))
        ->filter(fn ($v) => $v > 0)
        ->values()
        ->all();

    // ✅ Use counters from run (fast)
    $total     = (int) ($run->total ?? 0);
    $processed = (int) ($run->processed ?? 0);
    $ok        = (int) ($run->success_count ?? 0);
    $fail      = (int) ($run->fail_count ?? 0);

    // Fallback safety: if processed not maintained
    if ($processed <= 0 && ($ok + $fail) > 0) {
        $processed = $ok + $fail;
    }

    $pending = max(0, $total - $processed);

    // ✅ Auto-finish when done
    if ($pending === 0 && (string) ($run->status ?? '') === 'running') {
        $run->status = 'finished';
        $run->finished_at = now();
        $run->save();
    }

    // ✅ Shipments payload (keep, but light)
    $q = JntShipment::query()
        ->where('jnt_batch_run_id', $runId)
        ->select(['id', 'mailno', 'txlogisticid', 'success', 'reason', 'updated_at']);

    if (!empty($ids)) {
        $q->whereIn('id', $ids);
    } else {
        $q->orderByDesc('updated_at')->limit(200);
    }

    $shipments = $q->get()->values();

    return response()->json([
        'status'    => (string) ($run->status ?? 'running'),
        'total'     => $total,
        'ok'        => $ok,
        'fail'      => $fail,
        'pending'   => $pending,
        'processed' => $processed,

        'run' => [
            'id'     => (int) $run->id,
            'status' => (string) ($run->status ?? 'running'),
        ],
        'stats' => [
            'total'     => $total,
            'ok'        => $ok,
            'fail'      => $fail,
            'pending'   => $pending,
            'processed' => $processed,
        ],
        'shipments' => $shipments,
    ]);
}


    public function stop(int $runId)
    {
        $run = JntBatchRun::query()->findOrFail($runId);
        $this->ownRun($run, Company::current());
        $run->status = 'stopped';
        $run->save();

        return redirect()->to(url('/jnt/orders') . '?run_id=' . $runId)
            ->with('success', "Run #{$runId} stopped.");
    }

    public function debug(int $shipmentId)
    {
        $s = JntShipment::query()->findOrFail($shipmentId);
        $this->ownShipment($s, Company::current());

        return response()->json([
            'id' => (int) $s->id,
            'data_digest' => (string) ($s->data_digest ?? ''),
            'logistics_interface' => (string) ($s->logistics_interface ?? ''),
            'request_payload' => $s->request_payload ?? null,
            'response_raw' => (string) ($s->response_raw ?? ''),
            'response_json' => $s->response_json ?? null,
        ]);
    }

    public function printOne(Request $request)
    {
        $request->validate([
            'shipment_id' => 'required|integer',
        ]);

        $shipment = JntShipment::query()->findOrFail((int) $request->shipment_id);
        $this->ownShipment($shipment, Company::current());

        if (empty($shipment->mailno)) {
            return back()->with('error', 'No mailno yet. Create order first.');
        }

        $client = JntClient::fromConfig();
        $res = $client->printWaybill((string) $shipment->mailno);

        $b64 = data_get($res, 'responseitems.base64Url')
            ?? data_get($res, 'responseitems.0.base64Url');

        if (!$b64) {
            return back()->with('error', 'No base64Url in print response.');
        }

        $pdfBytes = base64_decode(preg_replace('/\s+/', '', (string) $b64), true);
        if ($pdfBytes === false) {
            return back()->with('error', 'Invalid base64 PDF returned.');
        }

        $filename = 'waybill-' . $shipment->mailno . '.pdf';

        return response($pdfBytes, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    /**
     * Spec 380 (A3): the orders of $page on one day that are $co's. ensurePageName() lets a company open one of its
     * own order channels, and a shared channel name can also carry the other company's orders (their macro_output_pages
     * row), so the page name alone is not enough: OrderPages::scope keeps $co's orders (one company: no clause).
     */
    private function pageOrders(Carbon $dayStart, Carbon $dayEnd, string $page, string $co): \Illuminate\Database\Query\Builder
    {
        return \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)
            ->whereBetween('ts_date', [$dayStart, $dayEnd])
            ->where('PAGE', $page);
    }

    /**
     * Spec 368b: 404 unless the run is $co's. A run's company is its page's (filters.page, written by batchPage; else
     * the page of its first shipment). With one company nothing is read.
     */
    private function ownRun(JntBatchRun $run, string $co): void
    {
        if (Company::single()) return;
        $filters = is_array($run->filters) ? $run->filters : (json_decode((string) $run->filters, true) ?: []);
        $page = trim((string) ($filters['page'] ?? ''));
        if ($page !== '') {
            // Spec 368d: a run filtered by a page name: one of $co's pages, or one of its order channels (no page of a company).
            $owner = Company::ofPage($page);
            if ($owner === $co || ($owner === null && \App\Services\OrderEncode\OrderChannels::is($page, $co))) return;
            abort(404);
        }
        // Spec 368d: else the company of the run's first order (its stamped company, else its page's).
        $first = DB::table('jnt_shipments as s')->join('macro_output as m', 'm.id', '=', 's.macro_output_id')
            ->where('s.jnt_batch_run_id', $run->id)->orderBy('s.id')->first(['m.id', 'm.PAGE']);
        if (\App\Services\OrderEncode\OrderPages::companyOf((int) ($first->id ?? 0), (string) ($first->PAGE ?? '')) !== $co) abort(404);
    }

    /** Spec 368b: 404 unless the shipment's order (macro_output row) is a page of $co. With one company nothing is read. */
    private function ownShipment(JntShipment $s, string $co): void
    {
        if (Company::single()) return;
        $page = (string) DB::table('macro_output')->where('id', (int) $s->macro_output_id)->value('PAGE');
        if (\App\Services\OrderEncode\OrderPages::companyOf((int) $s->macro_output_id, $page) !== $co) abort(404); // spec 368d
    }

    // ✅ ZIP print for whole run
    public function printRunZip(Request $request, int $runId)
    {
        set_time_limit(0);

        $run = JntBatchRun::query()->findOrFail($runId);
        $this->ownRun($run, Company::current());

        // must have mailno
        $hasAny = JntShipment::query()
            ->where('jnt_batch_run_id', $runId)
            ->whereNotNull('mailno')->where('mailno', '!=', '')
            ->exists();

        if (!$hasAny) {
            return back()->with('error', 'No mailno yet in this run. Wait for create orders to finish.');
        }

        $client = JntClient::fromConfig();

        $tmpDir = storage_path('app/tmp');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }

        $zipPath = $tmpDir . '/waybills-run-' . $runId . '-' . now()->format('YmdHis') . '.zip';

        $zip = new \ZipArchive();
        $okOpen = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($okOpen !== true) {
            throw new \RuntimeException("Cannot create zip file: {$zipPath}");
        }

        $failLines = [];

        JntShipment::query()
            ->where('jnt_batch_run_id', $runId)
            ->whereNotNull('mailno')->where('mailno', '!=', '')
            ->select(['id', 'mailno'])
            ->orderBy('id')
            ->chunk(30, function ($chunk) use ($client, $zip, &$failLines) {
                foreach ($chunk as $s) {
                    $mailno = (string) $s->mailno;

                    try {
                        $res = $client->printWaybill($mailno);

                        $b64 = data_get($res, 'responseitems.base64Url')
                            ?? data_get($res, 'responseitems.0.base64Url');

                        if (!$b64) {
                            $failLines[] = "{$mailno} | no base64Url";
                            continue;
                        }

                        $pdfBytes = base64_decode(preg_replace('/\s+/', '', (string) $b64), true);
                        if ($pdfBytes === false) {
                            $failLines[] = "{$mailno} | invalid base64";
                            continue;
                        }

                        $zip->addFromString("waybill-{$mailno}.pdf", $pdfBytes);
                    } catch (\Throwable $e) {
                        $failLines[] = "{$mailno} | " . $e->getMessage();
                        continue;
                    }
                }
            });

        if (!empty($failLines)) {
            $zip->addFromString('FAILED.txt', implode("\n", $failLines));
        }

        $zip->close();

        return response()->download($zipPath)->deleteFileAfterSend(true);
    }
}

<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPaymentActivityUpload;
use App\Models\UploadLog;
use App\Services\MetaAds\HourlySpend;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Models\PaymentActivity;
use App\Support\Company;

class PaymentActivityController extends Controller
{
    /** Upload History rows per type (spec 297). */
    public const HISTORY_PAYMENT = 50;
    public const HISTORY_HOURLY_ALL = 24;    // one day of hourly runs, so they never push the payment uploads out
    public const HISTORY_HOURLY_ONLY = 72;   // three days when only "Hourly sync" is shown

    /**
     * Upload form (multi-file).
     * Spec 297: Upload History also lists the Meta hourly sync runs (upload_logs type meta_ads_hourly), newest first,
     * with a filter ?show=all|payment|hourly. Each type has its own count, so 24 runs a day never push the payment
     * uploads out of the list.
     */
    public function create(Request $request)
    {
        $show = in_array($request->query('show'), ['payment', 'hourly'], true) ? $request->query('show') : 'all';

        $payment = $show === 'hourly' ? collect() : UploadLog::where('type', 'payment_activity')
            ->orderBy('created_at', 'desc')
            ->limit(self::HISTORY_PAYMENT)
            ->get();
        $hourly = $show === 'payment' ? collect() : UploadLog::where('type', HourlySpend::LOG_TYPE)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit($show === 'hourly' ? self::HISTORY_HOURLY_ONLY : self::HISTORY_HOURLY_ALL)
            ->get();

        $logs = $payment->concat($hourly)
            ->sortByDesc(fn ($log) => sprintf('%012d.%012d', $log->created_at?->getTimestamp() ?? 0, $log->id))
            ->values();

        return view('ads_manager.payment.upload', [
            'heading' => 'Upload Payment Activity',
            'logs'    => $logs,
            'show'    => $show,
        ]);
    }

    /** Store uploads (multi-file), queue parsing job per file. */
    public function store(Request $request)
    {
        $request->validate([
            'files'   => ['required', 'array', 'min:1'],
            'files.*' => ['file', 'mimes:csv,txt,xlsx', 'max:51200'], // 50MB
        ]);

        $userName = auth()->user()?->name ?? 'system';
        $batchId  = (string) Str::uuid();

        // ✅ Use default filesystem disk (local offline, s3 on heroku)
        $disk = (string) config('filesystems.default', 'local');

        foreach ($request->file('files') as $file) {
            $original = $file->getClientOriginalName();
            $stamp    = now()->format('Ymd_His');

            // safer filename
            $safeOriginal = preg_replace('/[^A-Za-z0-9_\.\-]+/', '_', $original);

            $stored = $file->storeAs(
                'uploads/payment_activity',
                "{$stamp}__{$safeOriginal}",
                $disk
            );

            // Create upload log entry
            $log = UploadLog::create([
                'type'           => 'payment_activity',
                'disk'           => $disk,
                'path'           => $stored,
                'original_name'  => $original,
                'mime_type'      => $file->getMimeType(),
                'size'           => $file->getSize(),
                'status'         => 'queued',
                'processed_rows' => 0,
                'inserted'       => 0,
                'updated'        => 0,
                'skipped'        => 0,
                'error_rows'     => 0,
            ]);

            ProcessPaymentActivityUpload::dispatch(
                storedPath:   $stored,
                originalName: $original,
                batchId:      $batchId,
                uploadedBy:   $userName,
                diskName:     $disk,
                uploadLogId:  $log->id
            )->onQueue('default');
        }

        return redirect()
            ->route('ads_payment.upload')
            ->with('status', 'Files uploaded. Processing in background.');
    }

    /** Paginated records with dropdown filters + ad_account name join. */
    public function records(Request $request)
{
    $perPage = 50;

    // Default date range: last 1 month including today
    $defaultEnd   = Carbon::today()->toDateString();
    $defaultStart = Carbon::today()->subMonth()->toDateString();

    $start = $request->input('start_date', $defaultStart);
    $end   = $request->input('end_date', $defaultEnd);

    $adAccountSel     = trim((string) $request->input('ad_account', ''));
    $paymentMethodSel = trim((string) $request->input('payment_method', ''));

    // Active ad_accounts row lang: ang lumang pangalan ay naiiwan bilang history (hindi dapat dumoble ang payment row).
    $aaActiveOnly = \Schema::hasColumn('ad_accounts', 'active');
    $joinAdAccount = function ($j) use ($aaActiveOnly) {
        $j->on('aa.ad_account_id', '=', 'pa.ad_account');
        if ($aaActiveOnly) $j->where('aa.active', '=', true);
    };

    // Spec 368b: the signed-in company's payment rows only (host_scope; no clause with one company on the server).
    $base = Company::scopeHost(\DB::table('payment_activity_ads_manager as pa'), 'pa.host_scope')
        ->leftJoin('ad_accounts as aa', fn ($j) => \App\Support\Company::scopeHost(tap($j, $joinAdAccount), 'aa.host_scope'));

    $applyFilters = function ($q) use ($start, $end, $adAccountSel, $paymentMethodSel) {
        $q->whereBetween('pa.date', [$start, $end]);

        if ($adAccountSel !== '') {
            $q->where('pa.ad_account', '=', $adAccountSel);
        }

        if ($paymentMethodSel !== '') {
            $q->where('pa.payment_method', '=', $paymentMethodSel);
        }
    };

    // ✅ Rows (include remarks_1 / remarks_2)
    $rowsQuery = (clone $base)->select([
        'pa.id',
        'pa.date',
        'pa.transaction_id',
        'pa.amount',
        'pa.ad_account',
        'pa.payment_method',
        'pa.source_filename',
        'pa.import_batch_id',
        'pa.remarks_1',
        'pa.remarks_2',
        \DB::raw('COALESCE(aa.name, pa.ad_account) as ad_account_name'),
    ]);
    $applyFilters($rowsQuery);

    $rows = $rowsQuery
        ->orderBy('pa.date', 'desc')
        ->paginate($perPage)
        ->withQueryString();

    // ✅ Total amount (same filters)
    $totalQuery = (clone $base)->selectRaw('COALESCE(SUM(pa.amount),0) as total_amount');
    $applyFilters($totalQuery);
    $totalAmount = (float) ($totalQuery->value('total_amount') ?? 0);

    // ✅ Ad Account dropdown options (dependent on payment method + date)
    $adOptionsQuery = Company::scopeHost(\DB::table('payment_activity_ads_manager as pa'), 'pa.host_scope')
        ->leftJoin('ad_accounts as aa', fn ($j) => \App\Support\Company::scopeHost(tap($j, $joinAdAccount), 'aa.host_scope'))
        ->whereBetween('pa.date', [$start, $end]);

    if ($paymentMethodSel !== '') {
        $adOptionsQuery->where('pa.payment_method', '=', $paymentMethodSel);
    }

    $adAccountOptions = $adOptionsQuery
        ->whereNotNull('pa.ad_account')
        ->where('pa.ad_account', '!=', '')
        ->selectRaw('DISTINCT pa.ad_account AS id, COALESCE(aa.name, pa.ad_account) AS name')
        ->orderBy('name', 'asc')
        ->get();

    // ✅ Payment Method dropdown options (dependent on ad account + date)
    $pmOptionsQuery = Company::scopeHost(\DB::table('payment_activity_ads_manager as pa'), 'pa.host_scope')
        ->whereBetween('pa.date', [$start, $end]);

    if ($adAccountSel !== '') {
        $pmOptionsQuery->where('pa.ad_account', '=', $adAccountSel);
    }

    $paymentMethodOptions = $pmOptionsQuery
        ->whereNotNull('pa.payment_method')
        ->where('pa.payment_method', '!=', '')
        ->selectRaw('DISTINCT pa.payment_method AS method')
        ->orderBy('method', 'asc')
        ->get();

    $user = auth()->user();
    $isCEO = $user && \App\Support\AccountRoles::isCeoOrOwner($user->role ?? '');

    return view('ads_manager.payment.records.index', [
        'rows'                 => $rows,
        'start'                => $start,
        'end'                  => $end,
        'totalAmount'          => $totalAmount,
        'adAccountOptions'     => $adAccountOptions,
        'paymentMethodOptions' => $paymentMethodOptions,
        'adAccountSel'         => $adAccountSel,
        'paymentMethodSel'     => $paymentMethodSel,
        'isCEO'                => $isCEO,
    ]);
}


    public function updateRemarks(Request $request)
{
    $data = $request->validate([
        'id' => ['required','integer'],
        'field' => ['required','in:remarks_1,remarks_2'],
        'value' => ['nullable','string','max:5000'],
    ]);

    // Spec 368b: another company's row is not found (404).
    $row = Company::scopeHost(PaymentActivity::query())->findOrFail($data['id']);

    // optional: role/permission gate check here if needed

    $row->{$data['field']} = $data['value'];
    $row->save();

    return response()->json([
        'status' => 'ok',
        'id' => $row->id,
        'field' => $data['field'],
        'value' => $row->{$data['field']},
    ]);
}

    /** Delete a single transaction (CEO only). */
    public function destroy(Request $request)
    {
        $user = auth()->user();
        $isCEO = $user && \App\Support\AccountRoles::isCeoOrOwner($user->role ?? '');

        if (!$isCEO) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'id' => ['required', 'integer'],
        ]);

        // Spec 368b: only the signed-in company's row (another company's id answers "not found").
        $deleted = Company::scopeHost(\DB::table('payment_activity_ads_manager'))->where('id', $data['id'])->delete();

        return response()->json([
            'status'  => $deleted ? 'ok' : 'not_found',
            'message' => $deleted ? 'Transaction deleted.' : 'Transaction not found.',
        ]);
    }

    /** Optional: Delete All */
    public function truncate()
    {
        \App\Support\Company::deleteAll('payment_activity_ads_manager', 'host_scope', 'host'); // spec 368: only the signed-in company's rows

        return redirect()
            ->route('ads_payment.records.index')
            ->with('status', 'All payment activity records deleted.');
    }
}

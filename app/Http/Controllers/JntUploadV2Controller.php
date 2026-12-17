<?php

namespace App\Http\Controllers;

use App\Jobs\ConsolidateAndMergeJntV2Run;
use App\Jobs\ProcessJntUploadV2;
use App\Models\BulkUploadRun;
use App\Models\UploadLogV2;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Options as CsvOptionsV4;
use OpenSpout\Reader\CSV\Reader as CsvReaderV4;
use OpenSpout\Reader\Common\Creator\ReaderEntityFactory;
use OpenSpout\Reader\XLSX\Reader as XlsxReaderV4;
use ZipArchive;

class JntUploadV2Controller extends Controller
{
    /** Headers required for a file to pass precheck. */
    const REQUIRED_HEADERS = ['waybill_number', 'status', 'signingtime'];

    /** Header aliases — same set as v1 for compatibility. */
    const HEADER_ALIASES = [
        'waybill_number' => ['waybill', 'waybill number', 'awb', 'tracking no', 'tracking number'],
        'status'         => ['status', 'order status', 'order_status', 'orderstatus'],
        'item_name'      => ['item name', 'item', 'product', 'product name'],
        'sender'         => ['sender', 'shipper', 'from'],
        'receiver'       => ['receiver', 'consignee', 'to'],
        'receiver_cellphone' => ['receiver cellphone', 'receiver phone', 'consignee phone', 'phone', 'mobile'],
        'cod'            => ['cod', 'c.o.d', 'cod amt', 'cod amount', 'collect on delivery'],
        'submission_time'=> ['submission time', 'pu time', 'pickup time', 'created time'],
        'signingtime'    => ['signingtime', 'signing time', 'delivered time'],
        'remarks'        => ['remarks', 'remark', 'note', 'notes'],
        'province'       => ['province', 'prov'],
        'city'           => ['city', 'municipality', 'city/municipality'],
        'barangay'       => ['barangay', 'brgy', 'barangay name'],
        'total_shipping_cost' => ['total shipping cost', 'shipping cost', 'total freight'],
        'rts_reason'     => ['rts reason', 'rts_reason', 'return reason', 'reason for rts'],
    ];

    /** Allow only Marketing - OIC and CEO. */
    private function checkAccess(): void
    {
        $raw  = Auth::user()?->employeeProfile?->role ?? '';
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        $isCEO  = \App\Support\AccountRoles::isCeoOrOwner($norm);
        // Spec 419-5: the Marketing - OIC checks also let in the Marketing Manager and any "- OIC" role of Marketing.
        $isMOIC = \App\Support\Roles::isMarketingOic($norm);
        if (!($isCEO || $isMOIC)) abort(404);
    }

    /** CEO-only — for nuclear-option global queue clear. */
    private function checkCEO(): void
    {
        $raw  = Auth::user()?->employeeProfile?->role ?? '';
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        if (!\App\Support\AccountRoles::isCeoOrOwner($norm)) abort(404);
    }

    public function index()
    {
        $this->checkAccess();

        // Spec 368b: the runs of the user's company (by uploader; one company: no clause).
        $co = \App\Support\Company::current();
        $recentRuns = $this->madeByCompany(BulkUploadRun::query(), $co)->where('type', 'jnt_v2')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        // Active run (processing or queued) — used to render the cancel banner
        $activeRun = $this->madeByCompany(BulkUploadRun::query(), $co)->where('type', 'jnt_v2')
            ->whereIn('status', ['processing', 'queued', 'precheck'])
            ->orderByDesc('id')
            ->first();

        // System-wide queue depth — covers ALL features that use the Laravel queue
        $queuePending = (int) DB::table('jobs')->count();
        $queueFailed  = (int) DB::table('failed_jobs')->count();

        return view('jnt_upload_v2.index', [
            'recentRuns'   => $recentRuns,
            'activeRun'    => $activeRun,
            'queuePending' => $queuePending,
            'queueFailed'  => $queueFailed,
            'isCEO'        => $this->isCurrentUserCEO(),
        ]);
    }

    private function isCurrentUserCEO(): bool
    {
        $raw  = Auth::user()?->employeeProfile?->role ?? '';
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        return \App\Support\AccountRoles::isCeoOrOwner($norm);
    }

    /**
     * GET /jnt_upload_v2/queue-status — live system-wide queue depth.
     */
    public function queueStatus(Request $request)
    {
        $this->checkAccess();

        return response()->json([
            'pending'    => (int) DB::table('jobs')->count(),
            'failed'     => (int) DB::table('failed_jobs')->count(),
            // Spec 368b: the active run of the user's company (by uploader; one company: no clause).
            'active_run' => $this->madeByCompany(BulkUploadRun::query(), \App\Support\Company::current())->where('type', 'jnt_v2')
                ->whereIn('status', ['processing', 'queued', 'precheck'])
                ->orderByDesc('id')
                ->first(['id', 'status', 'total_files', 'files_done', 'files_failed', 'files_skipped']),
        ]);
    }

    /**
     * POST /jnt_upload_v2/cancel/{runId} — mark a run + its files as cancelled.
     * Workers will skip cancelled rows on pickup; we don't touch the jobs table
     * to avoid breaking other features that share it.
     */
    public function cancelRun(Request $request, int $runId)
    {
        $this->checkAccess();

        $run = BulkUploadRun::findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());

        if (in_array($run->status, ['done', 'partial', 'failed', 'cancelled'], true)) {
            return response()->json([
                'ok'      => false,
                'message' => 'Run is already in terminal state: ' . $run->status,
            ], 422);
        }

        // 1) Mark remaining file logs as cancelled (safety net so kahit may
        //    naunang nakuhang job ng worker, mag-eexit immediately).
        $cancelledFiles = UploadLogV2::where('bulk_run_id', $run->id)
            ->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'cancelled']);

        // 2) Delete ALL V2 pipeline jobs from the queue table — both parser
        //    (ProcessJntUploadV2) at loader (LoadStagingV2). Note: this kills V2
        //    jobs from any concurrent V2 run as well — but safe lang dahil
        //    ginagawa lang ng user one big upload at a time. Other features
        //    (conversation tracker, GPT, etc.) are not affected.
        $deletedJobs = DB::table('jobs')
            ->where(function ($q) {
                $q->where('payload', 'like', '%ProcessJntUploadV2%')
                  ->orWhere('payload', 'like', '%LoadStagingV2%');
            })
            ->delete();

        // 3) Mark the run itself as cancelled
        $run->status      = 'cancelled';
        $run->finished_at = Carbon::now('Asia/Manila');
        $run->message     = trim(($run->message ?: '') . ' [Cancelled by user ' . (Auth::user()?->name ?? 'unknown') . ' at ' . now()->toDateTimeString() . ']');
        $run->save();

        return response()->json([
            'ok'              => true,
            'run_id'          => $run->id,
            'cancelled_files' => $cancelledFiles,
            'deleted_jobs'    => $deletedJobs,
        ]);
    }

    /**
     * POST /jnt_upload_v2/clear-queue — NUCLEAR: truncate the jobs + failed_jobs
     * tables system-wide. Affects ALL features that use the Laravel queue.
     * CEO only.
     */
    public function clearQueue(Request $request)
    {
        $this->checkCEO();

        $request->validate([
            'confirm' => 'required|in:YES_CLEAR_ALL',
        ]);

        // Spec 368: a whole-queue clear of every company, allowed by the owner and logged (queue_manager_logs).
        return \App\Models\QueueManagerLog::clear('jnt_v2_clear_queue', ['jobs', 'failed_jobs'], $request, function () {
        $deleted = ['jobs' => \App\Models\QueueManagerLog::perQueue('jobs'), 'failed_jobs' => \App\Models\QueueManagerLog::perQueue('failed_jobs')];
        $pendingBefore = DB::table('jobs')->count();
        $failedBefore  = DB::table('failed_jobs')->count();

        DB::table('jobs')->truncate();
        DB::table('failed_jobs')->truncate();

        // Mark all in-flight runs (any feature) as cancelled if they're a v2 run.
        $runsAffected = BulkUploadRun::where('type', 'jnt_v2')
            ->whereIn('status', ['processing', 'queued', 'precheck'])
            ->update([
                'status'      => 'cancelled',
                'finished_at' => Carbon::now('Asia/Manila'),
                'message'     => 'Cancelled — global queue clear by user ' . (Auth::user()?->name ?? 'unknown'),
            ]);

        UploadLogV2::whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'cancelled']);

        Log::warning('JntUploadV2: nuclear queue clear by ' . (Auth::user()?->email ?? 'unknown'), [
            'pending_before' => $pendingBefore,
            'failed_before'  => $failedBefore,
            'runs_affected'  => $runsAffected,
        ]);

        return [response()->json([
            'ok'              => true,
            'pending_cleared' => $pendingBefore,
            'failed_cleared'  => $failedBefore,
            'runs_cancelled'  => $runsAffected,
        ]), ['pending_cleared' => $pendingBefore, 'failed_cleared' => $failedBefore, 'runs_cancelled' => $runsAffected, 'deleted' => $deleted]];
        });
    }

    /**
     * STEP 1 — receive files, save to disk, create the bulk run + per-file
     * upload_logs_v2 rows, run header validation, return precheck report.
     */
    public function precheck(Request $request)
    {
        $this->checkAccess();
        // Spec 368b: another company's run is 404 (checked before the try, which turns every error into a 500).
        $this->ownRunId($request->input('run_id'));

        try {
            $request->validate([
                'files'    => 'required|array|min:1',
                'files.*'  => 'file|mimes:zip,csv,xlsx|max:1048576', // 1GB per file
                'batch_at' => 'nullable|string',
                'run_id'   => 'nullable|integer|exists:bulk_upload_runs,id',
            ]);

            $batchAt = $this->parseBatchAt($request->input('batch_at'));

            $userId = Auth::id();
            $disk   = config('filesystems.default') ?: 'local';
            $folder = 'uploads/jnt_v2/' . now()->format('Y-m-d');

            // Reuse existing run kapag may run_id; otherwise create new.
            $runId = $request->input('run_id');
            if ($runId) {
                $run = BulkUploadRun::findOrFail((int) $runId);
                if ($batchAt && empty($run->batch_at)) {
                    $run->batch_at = $batchAt;
                    $run->save();
                }
            } else {
                $run = BulkUploadRun::create([
                    'type'        => 'jnt_v2',
                    'user_id'     => $userId,
                    'status'      => 'precheck',
                    'total_files' => 0,
                    'batch_at'    => $batchAt,
                ]);
            }

            $files = $request->file('files');
            $report = [];

            foreach ($files as $file) {
                if (!$file || !$file->isValid()) continue;

                $original = $file->getClientOriginalName();
                $ext      = strtolower($file->getClientOriginalExtension());
                $basename = Str::slug(pathinfo($original, PATHINFO_FILENAME));
                $stored   = $basename . '__' . now()->format('His') . '_' . Str::random(6) . '.' . $ext;
                $path     = $file->storeAs($folder, $stored, $disk);

                $log = UploadLogV2::create([
                    'bulk_run_id'   => $run->id,
                    'user_id'       => $userId,
                    'type'          => 'jnt_v2',
                    'disk'          => $disk,
                    'path'          => $path,
                    'original_name' => $original,
                    'mime_type'     => $file->getMimeType(),
                    'size'          => $file->getSize(),
                    'status'        => 'queued',
                ]);

                // Filename-based duplicate detection — kung may existing successful
                // upload na same filename, mark as duplicate, skip processing.
                // Simple at fast — uses existing original_name column, no extra storage.
                $duplicate = UploadLogV2::where('original_name', $original)
                    ->where('id', '!=', $log->id)
                    ->where('status', 'done')
                    ->orderByDesc('id')
                    ->first(['id', 'bulk_run_id', 'original_name', 'created_at', 'finished_at']);

                if ($duplicate) {
                    $duplicateMessage = sprintf(
                        'Already imported on %s in run #%d',
                        \Carbon\Carbon::parse($duplicate->finished_at ?: $duplicate->created_at)->format('M j, Y g:i A'),
                        $duplicate->bulk_run_id
                    );

                    $log->precheck_report = [
                        'ok'                  => false,
                        'duplicate'           => true,
                        'issues'              => ['Duplicate of run #' . $duplicate->bulk_run_id],
                        'duplicate_of_run_id' => $duplicate->bulk_run_id,
                        'duplicate_message'   => $duplicateMessage,
                    ];
                    $log->status        = 'precheck_duplicate';
                    $log->error_message = $duplicateMessage;
                    $log->save();

                    $report[] = [
                        'log_id'             => $log->id,
                        'original_name'      => $original,
                        'size'               => $file->getSize(),
                        'ok'                 => false,
                        'duplicate'          => true,
                        'issues'             => [$duplicateMessage],
                        'inner_files'        => null,
                        'detected_headers'   => [],
                    ];
                    continue;
                }

                // Not a duplicate — run normal precheck on this file
                $check = $this->precheckFile($disk, $path, $ext, $original);

                $log->precheck_report = $check;
                $log->status = $check['ok'] ? 'precheck_ok' : 'precheck_failed';
                $log->save();

                $report[] = [
                    'log_id'           => $log->id,
                    'original_name'    => $original,
                    'size'             => $file->getSize(),
                    'ok'               => $check['ok'],
                    'duplicate'        => false,
                    'issues'           => $check['issues'] ?? [],
                    'inner_files'      => $check['inner_files'] ?? null,
                    'detected_headers' => $check['detected_headers'] ?? [],
                ];
            }

            // Recount total files in this run (handles incremental adds)
            $run->total_files = UploadLogV2::where('bulk_run_id', $run->id)->count();
            $run->save();

            return response()->json([
                'run_id'      => $run->id,
                'total_files' => $run->total_files,
                'files'       => $report,
            ]);
        } catch (\Throwable $e) {
            Log::error('JntUploadV2 precheck error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'error'   => true,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * STEP 2 — confirm + dispatch processing for the chosen file IDs.
     */
    public function start(Request $request)
    {
        $this->checkAccess();
        // Spec 368b: another company's run is 404 (checked before the try, which turns every error into a 500).
        $this->ownRunId($request->input('run_id'));

        try {
            $request->validate([
                'run_id'   => 'required|integer|exists:bulk_upload_runs,id',
                'log_ids'  => 'required|array|min:1',
                'log_ids.*'=> 'integer',
            ]);

            // Cleanup orphaned 'processing' files mula sa nakaraang failed runs.
            // Pag may worker na namatay mid-flight (SIGKILL, OOM), naiiwan yung
            // file as 'processing' kahit walang job na talagang nag-pprocess.
            // Mark them as 'failed' kung 30+ mins na walang update.
            UploadLogV2::where('status', 'processing')
                ->where(function ($q) {
                    $q->where('started_at', '<', now()->subMinutes(30))
                      ->orWhereNull('started_at');
                })
                ->update([
                    'status'        => 'failed',
                    'error_message' => 'Orphaned — worker died mid-flight (cleaned up on next run)',
                    'finished_at'   => now(),
                ]);

            $run = BulkUploadRun::findOrFail($request->integer('run_id'));

            $logs = UploadLogV2::where('bulk_run_id', $run->id)
                ->whereIn('id', $request->input('log_ids'))
                ->get();

            if ($logs->isEmpty()) {
                return response()->json(['error' => true, 'message' => 'No files selected'], 422);
            }

            // Mark un-selected files as skipped
            $selectedIds = $logs->pluck('id')->all();
            UploadLogV2::where('bulk_run_id', $run->id)
                ->whereNotIn('id', $selectedIds)
                ->whereIn('status', ['precheck_ok', 'precheck_failed', 'queued'])
                ->update(['status' => 'skipped']);

            // Lock invalid logs out
            $valid = $logs->filter(fn ($l) => $l->status === 'precheck_ok')->values();
            $invalid = $logs->filter(fn ($l) => $l->status !== 'precheck_ok')->values();

            foreach ($invalid as $bad) {
                $bad->status = 'skipped';
                $bad->save();
            }

            if ($valid->isEmpty()) {
                $run->status      = 'failed';
                $run->finished_at = Carbon::now('Asia/Manila');
                $run->message     = 'No valid files to process.';
                $run->save();

                return response()->json([
                    'run_id' => $run->id,
                    'status' => $run->status,
                ], 422);
            }

            $run->status      = 'processing';
            $run->started_at  = Carbon::now('Asia/Manila');
            $run->save();

            foreach ($valid as $log) {
                $log->status = 'queued';
                $log->save();
                ProcessJntUploadV2::dispatch($log->id);
            }

            return response()->json([
                'run_id'    => $run->id,
                'status'    => $run->status,
                'queued'    => $valid->count(),
                'skipped'   => $invalid->count(),
            ]);
        } catch (\Throwable $e) {
            Log::error('JntUploadV2 start error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'error'   => true,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Polling endpoint — returns aggregate run + per-file states.
     */
    public function status(Request $request, int $runId)
    {
        $this->checkAccess();
        $run = BulkUploadRun::findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());

        $files = UploadLogV2::where('bulk_run_id', $run->id)
            ->orderBy('id')
            ->get(['id', 'original_name', 'status', 'size', 'total_rows', 'processed_rows',
                   'inserted', 'updated', 'skipped', 'error_rows', 'errors_path',
                   'started_at', 'finished_at', 'error_message']);

        // Recompute aggregates from current per-file state
        $totals = [
            'files_done'      => $files->where('status', 'done')->count(),
            'files_failed'    => $files->where('status', 'failed')->count(),
            'files_skipped'   => $files->where('status', 'skipped')->count(),
            'total_processed' => (int) $files->sum('processed_rows'),
            'total_inserted'  => (int) $files->sum('inserted'),
            'total_updated'   => (int) $files->sum('updated'),
            'total_skipped'   => (int) $files->sum('skipped'),
            'total_errors'    => (int) $files->sum('error_rows'),
        ];

        // Note: Do NOT auto-finalize 'processing' runs here anymore.
        // The ConsolidateAndMergeJntV2Run job handles finalization after
        // staging rows are merged to from_jnts_2. Status transitions:
        //   processing → consolidating → done/partial/failed
        //
        // If all files are terminal but run is still 'processing' (consolidate
        // hasn't been dispatched yet), leave as-is so the trigger from
        // ProcessJntUploadV2::maybeDispatchConsolidate can fire.

        $run->fill($totals);
        $run->save();

        // Staging stats — only meaningful during processing/consolidating.
        // Cache 30s — yung COUNT queries sa milyon-milyong rows ay mabigat,
        // di pwedeng every-3s polls. Plus yung COUNT(DISTINCT waybill_number)
        // sa malaking table (>1M rows) ay 100+ seconds — skip kapag ganon
        // kalaki para hindi ma-saturate ang MySQL.
        $stagingStats = [
            'total_rows'       => 0,
            'unique_waybills'  => 0,
            'duplicates'       => 0,
            'enabled'          => false,
            'unique_skipped'   => false,
        ];
        if (in_array($run->status, ['processing', 'consolidating', 'queued'], true)) {
            $cacheKey = 'jnt_v2_staging_stats_run_' . $run->id;
            $stagingStats = Cache::remember($cacheKey, 30, function () use ($run) {
                $totalRows = (int) DB::table('from_jnts_2_staging')
                    ->where('bulk_run_id', $run->id)
                    ->count();

                // Skip expensive COUNT(DISTINCT) sa malalaking staging tables.
                // Threshold 1M rows — beyond this, query takes >30 seconds at
                // mag-cause ng thundering herd kapag dami ng concurrent polls.
                $uniqueWaybills = 0;
                $uniqueSkipped  = false;
                if ($totalRows > 0 && $totalRows <= 1_000_000) {
                    $uniqueWaybills = (int) DB::table('from_jnts_2_staging')
                        ->where('bulk_run_id', $run->id)
                        ->distinct('waybill_number')
                        ->count('waybill_number');
                } elseif ($totalRows > 1_000_000) {
                    $uniqueSkipped = true;
                }

                return [
                    'total_rows'      => $totalRows,
                    'unique_waybills' => $uniqueWaybills,
                    'duplicates'      => $uniqueSkipped ? 0 : max(0, $totalRows - $uniqueWaybills),
                    'enabled'         => true,
                    'unique_skipped'  => $uniqueSkipped,
                ];
            });
        }

        // Consolidate progress (for the new per-batch merge approach)
        $consolidateTotal     = (int) ($run->consolidate_total ?? 0);
        $consolidateProcessed = (int) ($run->consolidate_processed ?? 0);
        $consolidatePercent   = $consolidateTotal > 0
            ? min(100, round(($consolidateProcessed / $consolidateTotal) * 100, 1))
            : 0;

        // Elapsed + ETA computation (only meaningful during consolidate phase).
        // Force Asia/Manila timezone interpretation kasi yung consolidate_started_at
        // ay nai-store as local Manila time (legacy quirk ng job timestamps).
        // Using Unix timestamps avoids any timezone-cast confusion.
        $consolidateElapsedSec = null;
        $consolidateEtaSec     = null;
        $consolidateRate       = null;
        if ($run->consolidate_started_at !== null) {
            $startedStr = $run->consolidate_started_at instanceof \Carbon\CarbonInterface
                ? $run->consolidate_started_at->format('Y-m-d H:i:s')
                : (string) $run->consolidate_started_at;
            try {
                $startedTs = Carbon::parse($startedStr, 'Asia/Manila')->timestamp;
                $nowTs     = Carbon::now('Asia/Manila')->timestamp;
                $consolidateElapsedSec = max(0, $nowTs - $startedTs);

                if ($consolidateProcessed > 0 && $consolidateElapsedSec > 0) {
                    $consolidateRate = round($consolidateProcessed / $consolidateElapsedSec, 2);
                    $remaining = max(0, $consolidateTotal - $consolidateProcessed);
                    if ($consolidateRate > 0 && $remaining > 0) {
                        $consolidateEtaSec = (int) round($remaining / $consolidateRate);
                    }
                }
            } catch (\Throwable $e) {
                // Defensive — if timestamp parsing fails, leave as null
                $consolidateElapsedSec = null;
            }
        }

        return response()->json([
            'run' => [
                'id'                    => $run->id,
                'status'                => $run->status,
                'total_files'           => $run->total_files,
                'files_done'            => $run->files_done,
                'files_failed'          => $run->files_failed,
                'files_skipped'         => $run->files_skipped,
                'total_processed'       => $run->total_processed,
                'total_inserted'        => $run->total_inserted,
                'total_updated'         => $run->total_updated,
                'total_skipped'         => $run->total_skipped,
                'total_errors'          => $run->total_errors,
                'consolidate_total'        => $consolidateTotal,
                'consolidate_processed'    => $consolidateProcessed,
                'consolidate_percent'      => $consolidatePercent,
                'consolidate_phase'        => $run->consolidate_phase,
                'consolidate_started_at'   => optional($run->consolidate_started_at)->toDateTimeString(),
                'consolidate_elapsed_sec'  => $consolidateElapsedSec,
                'consolidate_eta_sec'      => $consolidateEtaSec,
                'consolidate_rate'         => $consolidateRate,
                'last_batch_at'            => optional($run->last_batch_at)->toDateTimeString(),
                'last_batch_duration_ms'   => $run->last_batch_duration_ms !== null ? (int) $run->last_batch_duration_ms : null,
                'seconds_since_last_batch' => $run->last_batch_at !== null ? max(0, Carbon::now('Asia/Manila')->timestamp - Carbon::parse($run->last_batch_at->format('Y-m-d H:i:s'), 'Asia/Manila')->timestamp) : null,
                'paused_at'                => optional($run->paused_at)->toDateTimeString(),
                'cancel_requested_at'      => optional($run->cancel_requested_at)->toDateTimeString(),
                'message'               => $run->message,
                'started_at'            => optional($run->started_at)->toDateTimeString(),
                'finished_at'           => optional($run->finished_at)->toDateTimeString(),
            ],
            'staging' => $stagingStats,
            'files' => $files->map(function ($f) {
                return [
                    'id'             => $f->id,
                    'original_name'  => $f->original_name,
                    'status'         => $f->status,
                    'size'           => (int) ($f->size ?? 0),
                    'total_rows'     => $f->total_rows,
                    'processed_rows' => $f->processed_rows,
                    'inserted'       => $f->inserted,
                    'updated'        => $f->updated,
                    'skipped'        => $f->skipped,
                    'error_rows'     => $f->error_rows,
                    'errors_path'    => $f->errors_path,
                    'error_message'  => $f->error_message,
                    'started_at'     => optional($f->started_at)->toDateTimeString(),
                    'finished_at'    => optional($f->finished_at)->toDateTimeString(),
                ];
            }),
        ]);
    }

    public function history(Request $request)
    {
        $this->checkAccess();

        $userFilter   = trim((string) $request->query('user', ''));
        $statusFilter = trim((string) $request->query('status', ''));
        $fromDate     = trim((string) $request->query('from_date', ''));
        $toDate       = trim((string) $request->query('to_date', ''));

        $q = $this->madeByCompany(BulkUploadRun::query(), \App\Support\Company::current(), 'bulk_upload_runs.user_id')
            ->where('type', 'jnt_v2')
            ->leftJoin('users', 'users.id', '=', 'bulk_upload_runs.user_id')
            ->select('bulk_upload_runs.*', 'users.name as user_name', 'users.email as user_email');

        if ($userFilter !== '') {
            $q->where(function ($w) use ($userFilter) {
                $w->where('users.name', 'like', "%{$userFilter}%")
                  ->orWhere('users.email', 'like', "%{$userFilter}%");
            });
        }
        if ($statusFilter !== '') {
            $q->where('bulk_upload_runs.status', $statusFilter);
        }
        if ($fromDate !== '') {
            $q->where('bulk_upload_runs.created_at', '>=', $fromDate . ' 00:00:00');
        }
        if ($toDate !== '') {
            $q->where('bulk_upload_runs.created_at', '<=', $toDate . ' 23:59:59');
        }

        $runs = $q->orderByDesc('bulk_upload_runs.id')
            ->paginate(25)
            ->appends($request->query());

        return view('jnt_upload_v2.history', [
            'runs'         => $runs,
            'userFilter'   => $userFilter,
            'statusFilter' => $statusFilter,
            'fromDate'     => $fromDate,
            'toDate'       => $toDate,
        ]);
    }

    public function historyDetail(Request $request, int $runId)
    {
        $this->checkAccess();

        $run = BulkUploadRun::with('user')->findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());
        $files = UploadLogV2::where('bulk_run_id', $run->id)->orderBy('id')->get();

        $canCancel = !in_array($run->status, ['done', 'partial', 'failed', 'cancelled'], true);

        return view('jnt_upload_v2.history_detail', [
            'run'       => $run,
            'files'     => $files,
            'canCancel' => $canCancel,
        ]);
    }

    /**
     * GET /jnt_upload_v2/coverage — find missing days sa submission_time.
     * Identifies kung anong araw walang J&T pickups (zero entries).
     */
    public function coverageIndex(Request $request)
    {
        $this->checkAccess();

        $currentYear = (int) now('Asia/Manila')->format('Y');
        $year = (int) $request->query('year', $currentYear);

        // Validate year — keep within reasonable range
        $minYear = 2020;
        $maxYear = $currentYear;
        if ($year < $minYear || $year > $maxYear) {
            $year = $currentYear;
        }

        // Determine date range for the selected year
        $startDate = Carbon::create($year, 1, 1, 0, 0, 0, 'Asia/Manila');
        if ($year === $currentYear) {
            $endDate = now('Asia/Manila')->endOfDay();
        } else {
            $endDate = Carbon::create($year, 12, 31, 23, 59, 59, 'Asia/Manila');
        }

        // Get all distinct DATE(submission_time) sa range na may data
        // Spec 368b, 368c amendment 1: the J&T rows of the user's company (by host_scope; one company: no clause).
        $datesWithData = \App\Support\Company::scopeHost(DB::table('from_jnts_2'))
            ->whereNotNull('submission_time')
            ->where('submission_time', '>=', $startDate->format('Y-m-d H:i:s'))
            ->where('submission_time', '<=', $endDate->format('Y-m-d H:i:s'))
            ->selectRaw('DATE(submission_time) AS d, COUNT(*) AS cnt')
            ->groupBy('d')
            ->orderBy('d')
            ->get()
            ->keyBy('d');

        // Generate all dates in range, find missing
        $missing = [];
        $totalDays = 0;
        $daysWithData = 0;

        $cursor = $startDate->copy();
        while ($cursor->lte($endDate)) {
            $dateStr = $cursor->format('Y-m-d');
            $totalDays++;
            if (isset($datesWithData[$dateStr])) {
                $daysWithData++;
            } else {
                $missing[] = [
                    'date'     => $dateStr,
                    'day_name' => $cursor->format('D'),  // Mon, Tue, etc.
                    'is_weekend' => in_array($cursor->dayOfWeek, [0, 6], true),
                ];
            }
            $cursor->addDay();
        }

        return view('jnt_upload_v2.coverage', [
            'year'         => $year,
            'currentYear'  => $currentYear,
            'minYear'      => $minYear,
            'totalDays'    => $totalDays,
            'daysWithData' => $daysWithData,
            'daysMissing'  => count($missing),
            'missing'      => $missing,
        ]);
    }

    /**
     * GET /jnt_upload_v2/data — page shell + distinct values for filter dropdowns.
     */
    public function dataIndex(Request $request)
    {
        $this->checkAccess();

        // Spec 368b, 368c amendment 1: the user's company's values (by host_scope), cached per company (the default company keeps today's key).
        $co = \App\Support\Company::current();
        $distinct = Cache::remember('from_jnts_2.distinct.v1' . \App\Support\Company::cacheSuffix($co), 600, function () use ($co) {
            $distinctOf = function (string $col) use ($co) {
                return \App\Services\Jnt\JntRows::scope(DB::table('from_jnts_2'), '', $co)
                    ->whereNotNull($col)->where($col, '!=', '')
                    ->distinct()->orderBy($col)
                    ->pluck($col)
                    ->filter()
                    ->values()
                    ->all();
            };
            return [
                'statuses'  => $distinctOf('status'),
                'items'     => $distinctOf('item_name'),
                'senders'   => $distinctOf('sender'),
                'provinces' => $distinctOf('province'),
                'cities'    => $distinctOf('city'),
                'barangays' => $distinctOf('barangay'),
            ];
        });

        return view('jnt_upload_v2.data', [
            'distinct' => $distinct,
        ]);
    }

    /**
     * GET /jnt_upload_v2/data/query — filtered/sorted/paginated rows as JSON.
     */
    public function dataQuery(Request $request)
    {
        $this->checkAccess();

        $q = \App\Support\Company::scopeHost(DB::table('from_jnts_2')); // spec 368b: the user's company's rows

        // Global search across waybill + receiver + phone + item_name
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $like = '%' . mb_strtolower($search) . '%';
            $q->where(function ($sub) use ($like) {
                $sub->whereRaw('LOWER(waybill_number) LIKE ?',     [$like])
                    ->orWhereRaw('LOWER(receiver) LIKE ?',         [$like])
                    ->orWhereRaw('LOWER(receiver_cellphone) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(item_name) LIKE ?',        [$like]);
            });
        }

        // Per-column text filters (LIKE %x%)
        $textCols = ['waybill_number', 'receiver', 'receiver_cellphone', 'cod', 'rts_reason'];
        foreach ($textCols as $col) {
            $val = trim((string) $request->input("filter_{$col}", ''));
            if ($val !== '') {
                $q->whereRaw("LOWER({$col}) LIKE ?", ['%' . mb_strtolower($val) . '%']);
            }
        }

        // Per-column multi-select filters (IN list)
        $multiCols = ['status', 'item_name', 'sender', 'province', 'city', 'barangay'];
        foreach ($multiCols as $col) {
            $vals = (array) $request->input("filter_{$col}", []);
            $vals = array_values(array_filter(array_map('trim', $vals), fn($s) => $s !== ''));
            if (!empty($vals)) $q->whereIn($col, $vals);
        }

        // Date range filters
        foreach (['signingtime', 'submission_time'] as $col) {
            $from = trim((string) $request->input("filter_{$col}_from", ''));
            $to   = trim((string) $request->input("filter_{$col}_to",   ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                $q->where($col, '>=', $from . ' 00:00:00');
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                $q->where($col, '<=', $to . ' 23:59:59');
            }
        }

        // Sort — whitelist columns
        $sortableCols = [
            'id', 'waybill_number', 'status', 'item_name', 'sender', 'receiver',
            'receiver_cellphone', 'cod', 'submission_time', 'signingtime',
            'province', 'city', 'barangay', 'total_shipping_cost', 'rts_reason',
            'created_at', 'updated_at',
        ];
        $sortCol = (string) $request->input('sort', 'id');
        if (!in_array($sortCol, $sortableCols, true)) $sortCol = 'id';
        $sortDir = $request->input('dir', 'desc') === 'asc' ? 'asc' : 'desc';
        $q->orderBy($sortCol, $sortDir);

        // Pagination
        $page    = max(1, (int) $request->input('page', 1));
        $perPage = (int) $request->input('per_page', 100);
        if (!in_array($perPage, [50, 100, 250, 500], true)) $perPage = 100;

        $total = (int) $q->count();
        $rows  = $q->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get([
                'id', 'waybill_number', 'status', 'item_name', 'sender',
                'receiver', 'receiver_cellphone', 'cod',
                'submission_time', 'signingtime', 'remarks',
                'province', 'city', 'barangay',
                'total_shipping_cost', 'rts_reason',
                'status_logs', 'last_uploaded_by_user_id', 'last_upload_log_id',
                'created_at', 'updated_at',
            ]);

        // Decode status_logs JSON for each row so frontend doesn't need to parse strings
        $rows = $rows->map(function ($r) {
            $r->status_logs = is_string($r->status_logs)
                ? json_decode($r->status_logs, true)
                : $r->status_logs;
            return $r;
        });

        return response()->json([
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    // ========================
    // Helpers
    // ========================

    /**
     * Spec 368b: keeps the rows made by users of $co ($col = their user id; a row without a user is the server's default
     * company's). An upload's company is its uploader's. With one company no clause is added.
     */
    private function madeByCompany($q, string $co, string $col = 'user_id')
    {
        // Spec 368c: the other companies' tagged users are left out (whereNotIn), not every user id listed.
        return \App\Support\UserCompanies::scope($q, $col, $co);
    }

    /** Spec 368b: 404 when the run with this id (if any) was made by another company's user. One company: nothing read. */
    private function ownRunId($runId): void
    {
        if (\App\Support\Company::single() || !is_numeric($runId)) return;
        $run = BulkUploadRun::find((int) $runId);
        if ($run) $this->ownRun($run, \App\Support\Company::current());
    }

    /** Spec 368b: 404 unless the run was made by a user of $co. With one company nothing is checked. */
    private function ownRun(BulkUploadRun $run, string $co): void
    {
        if (\App\Support\Company::single()) return;
        if (\App\Support\Company::ofUser((int) $run->user_id) !== $co) abort(404);
    }

    private function parseBatchAt(?string $raw): ?string
    {
        if (empty($raw)) return null;
        try {
            return Carbon::createFromFormat('Y-m-d\TH:i', $raw, 'Asia/Manila')->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            try {
                return Carbon::parse($raw, 'Asia/Manila')->format('Y-m-d H:i:s');
            } catch (\Throwable $e2) {
                return null;
            }
        }
    }

    /**
     * Lightweight pre-flight check on a single file.
     * Returns ['ok' => bool, 'issues' => [...], 'detected_headers' => [...], 'inner_files' => [...]]
     */
    private function precheckFile(string $disk, string $path, string $ext, string $original): array
    {
        $issues = [];
        $headers = [];
        $innerFiles = null;

        try {
            [$localPath, $cleanup] = $this->localizeFile($disk, $path, $ext);

            try {
                if ($ext === 'zip') {
                    $innerFiles = [];
                    $zip = new ZipArchive();
                    if ($zip->open($localPath) !== true) {
                        $issues[] = 'Cannot open ZIP archive';
                    } else {
                        $tmpRoot = $this->makeTmpDir('jnt_v2_zip_check_' . uniqid());
                        try {
                            $anyValid = false;
                            for ($i = 0; $i < $zip->numFiles; $i++) {
                                $stat = $zip->statIndex($i);
                                $name = $stat['name'] ?? '';
                                $innerExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                                if (!in_array($innerExt, ['csv', 'xlsx'], true)) continue;

                                $target = $tmpRoot . DIRECTORY_SEPARATOR . basename($name);
                                $stream = $zip->getStream($name);
                                if (!$stream) {
                                    $innerFiles[] = ['name' => $name, 'ok' => false, 'issues' => ['Cannot read entry']];
                                    continue;
                                }
                                $out = fopen($target, 'wb');
                                stream_copy_to_stream($stream, $out);
                                fclose($stream);
                                fclose($out);

                                $sub = $this->precheckSingle($target, $innerExt);
                                $innerFiles[] = ['name' => $name, 'ok' => $sub['ok'], 'issues' => $sub['issues'], 'detected_headers' => $sub['detected_headers']];
                                if ($sub['ok']) $anyValid = true;
                            }
                            if (!$anyValid) {
                                $issues[] = 'No valid CSV/XLSX inside ZIP';
                            }
                        } finally {
                            $zip->close();
                            $this->rrmdir($tmpRoot);
                        }
                    }
                } elseif (in_array($ext, ['csv', 'xlsx'], true)) {
                    $sub = $this->precheckSingle($localPath, $ext);
                    $issues = array_merge($issues, $sub['issues']);
                    $headers = $sub['detected_headers'];
                } else {
                    $issues[] = 'Unsupported file type: ' . $ext;
                }
            } finally {
                if ($cleanup && file_exists($cleanup)) @unlink($cleanup);
            }
        } catch (\Throwable $e) {
            $issues[] = 'Read error: ' . $e->getMessage();
        }

        $ok = empty($issues);
        // for ZIPs: ok kapag may at least one valid inner
        return [
            'ok'               => $ok,
            'issues'           => $issues,
            'detected_headers' => $headers,
            'inner_files'      => $innerFiles,
        ];
    }

    private function precheckSingle(string $absPath, string $ext): array
    {
        $issues = [];
        $headers = [];

        $reader = $this->makeReader($ext);
        if (!$reader) {
            return ['ok' => false, 'issues' => ['No reader available for ' . $ext], 'detected_headers' => []];
        }

        try {
            $reader->open($absPath);
            $foundHeader = false;

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $headers = $row->toArray();
                    $foundHeader = true;
                    break 2;
                }
            }

            if (!$foundHeader || empty($headers)) {
                $issues[] = 'File is empty (no header row)';
            } else {
                $map = $this->buildHeaderMap($headers);
                $missing = [];
                foreach (self::REQUIRED_HEADERS as $req) {
                    if (!isset($map[$req])) {
                        $missing[] = $req;
                    }
                }
                if (!empty($missing)) {
                    $issues[] = 'Missing required column(s): ' . implode(', ', $missing);
                }
            }
        } catch (\Throwable $e) {
            $issues[] = 'Cannot parse file: ' . $e->getMessage();
        } finally {
            try { $reader->close(); } catch (\Throwable $e) {}
        }

        return [
            'ok'               => empty($issues),
            'issues'           => $issues,
            'detected_headers' => array_values(array_filter(array_map(fn ($h) => is_scalar($h) ? (string) $h : '', $headers))),
        ];
    }

    private function makeReader(string $ext)
    {
        if (class_exists(ReaderEntityFactory::class)) {
            if ($ext === 'xlsx') return ReaderEntityFactory::createXLSXReader();
            if ($ext === 'csv') {
                $r = ReaderEntityFactory::createCSVReader();
                $r->setFieldDelimiter(',');
                $r->setFieldEnclosure('"');
                $r->setEndOfLineCharacter("\n");
                $r->setEncoding('UTF-8');
                return $r;
            }
        } else {
            if ($ext === 'xlsx' && class_exists(XlsxReaderV4::class)) return new XlsxReaderV4();
            if ($ext === 'csv' && class_exists(CsvReaderV4::class)) {
                // Spec 374: OpenSpout v4 takes the CSV settings through an Options object (the v3 setters are gone).
                $o = new CsvOptionsV4();
                $o->FIELD_DELIMITER = ',';
                $o->FIELD_ENCLOSURE = '"';
                $o->ENCODING = 'UTF-8';
                return new CsvReaderV4($o);
            }
        }
        return null;
    }

    private function buildHeaderMap(array $headers): array
    {
        $norm = fn ($s) => trim(mb_strtolower((string) $s));
        $map = [];

        foreach ($headers as $idx => $label) {
            $h = $norm($label);
            $tokens = preg_split('/[^a-z0-9]+/u', $h, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach (self::HEADER_ALIASES as $canon => $cands) {
                if (isset($map[$canon])) continue;

                foreach ($cands as $cand) {
                    $c = $norm($cand);
                    $matched = false;

                    if ($h === $c) {
                        $matched = true;
                    } elseif (mb_strpos($c, ' ') !== false) {
                        if (preg_match('/\b' . preg_quote($c, '/') . '\b/u', $h)) $matched = true;
                    } else {
                        if (in_array($c, $tokens, true)) $matched = true;
                    }

                    if ($matched) {
                        if ($canon === 'receiver' && $c === 'to' && $h !== 'to') $matched = false;
                        if ($canon === 'cod' && in_array('code', $tokens, true)) $matched = false;
                        if ($canon === 'receiver_cellphone' && in_array('sender', $tokens, true)) $matched = false;
                    }

                    if ($matched) {
                        $map[$canon] = $idx;
                        break;
                    }
                }
            }
        }

        return $map;
    }

    private function localizeFile(string $disk, string $path, string $ext): array
    {
        if (in_array($disk, ['local', 'public'], true)) {
            return [Storage::disk($disk)->path($path), null];
        }

        $tmp = $this->makeTmpPath('jnt_v2_' . uniqid(), $ext);
        $in  = Storage::disk($disk)->readStream($path);
        if (!$in) throw new \RuntimeException("Cannot read file from disk={$disk}: {$path}");
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        if (is_resource($out)) fclose($out);
        if (is_resource($in)) fclose($in);

        return [$tmp, $tmp];
    }

    private function makeTmpDir(string $name): string
    {
        $root = storage_path('app/tmp');
        if (!is_dir($root)) @mkdir($root, 0777, true);
        $dir = $root . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        return $dir;
    }

    private function makeTmpPath(string $name, string $ext): string
    {
        $root = storage_path('app/tmp');
        if (!is_dir($root)) @mkdir($root, 0777, true);
        $ext = ltrim((string) $ext, '.');
        return $root . DIRECTORY_SEPARATOR . $name . '.' . $ext;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $files = scandir($dir) ?: [];
        foreach ($files as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = $dir . DIRECTORY_SEPARATOR . $f;
            if (is_dir($p)) $this->rrmdir($p);
            else @unlink($p);
        }
        @rmdir($dir);
    }

    // ─────────────────────────────────────────────────────────────────────
    //  CONSOLIDATE / MERGE CONTROLS — manual button + pause/resume/cancel
    // ─────────────────────────────────────────────────────────────────────

    /**
     * POST /jnt_upload_v2/run/{runId}/start-merge
     * Manually dispatch yung consolidate job para sa run.
     * Useful kung:
     *   - Auto-trigger nag-fail at gusto mong i-retry
     *   - Re-run after fixing a bug
     *   - Stuck run that never auto-triggered
     */
    public function startMerge(Request $request, int $runId)
    {
        $this->checkAccess();
        $run = BulkUploadRun::findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());

        if (in_array($run->status, ['done', 'cancelled'], true)) {
            return response()->json([
                'ok'      => false,
                'message' => 'Run is already in terminal state: ' . $run->status,
            ], 422);
        }

        // Para sa retry ng FAILED runs: i-reset yung consolidate state at i-clear
        // yung partial winners. Otherwise yung consolidate job ay mag-eexit early
        // kasi status='failed' siya treated as terminal.
        $isRetryAfterFail = ($run->status === 'failed');
        if ($isRetryAfterFail) {
            $run->status                 = 'processing';
            $run->consolidate_phase      = null;
            $run->consolidate_started_at = null;
            $run->finished_at            = null;
            $run->message                = 'Retry merge requested by user';

            // Defensive: clear any partial winners from previous failed attempt
            DB::table('from_jnts_2_winners')->where('bulk_run_id', $run->id)->delete();
        }

        // Clear pause/cancel flags para fresh start
        $run->paused_at = null;
        $run->cancel_requested_at = null;
        $run->save();

        // Delete any orphaned consolidate jobs for safety (kung may stuck job)
        DB::table('jobs')->where('queue', 'jnt_v2_consolidate')->delete();

        // Dispatch fresh
        ConsolidateAndMergeJntV2Run::dispatch($run->id);

        Log::info("JntV2: manual start-merge by user " . (Auth::id() ?? 'unknown') . " for run #{$run->id} (retry={$isRetryAfterFail})");

        return response()->json([
            'ok'      => true,
            'run_id'  => $run->id,
            'message' => $isRetryAfterFail ? 'Retry merge dispatched (winners cleared)' : 'Merge job dispatched',
        ]);
    }

    /**
     * POST /jnt_upload_v2/run/{runId}/pause
     * Sets paused_at — yung consolidate worker mag-eexit gracefully sa
     * pinakasunod na batch boundary. Pwedeng i-resume.
     */
    public function pauseRun(Request $request, int $runId)
    {
        $this->checkAccess();
        $run = BulkUploadRun::findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());

        if ($run->status !== 'consolidating') {
            return response()->json([
                'ok'      => false,
                'message' => 'Can only pause runs that are currently consolidating. Current: ' . $run->status,
            ], 422);
        }

        $run->paused_at = Carbon::now('Asia/Manila');
        $run->save();

        return response()->json([
            'ok'      => true,
            'run_id'  => $run->id,
            'message' => 'Pause requested — worker will exit at next batch boundary',
        ]);
    }

    /**
     * POST /jnt_upload_v2/run/{runId}/resume
     * Clears paused_at + dispatches a fresh consolidate job.
     * Picks up where it left off (staging is shrunken na, may consolidate_processed).
     */
    public function resumeRun(Request $request, int $runId)
    {
        $this->checkAccess();
        $run = BulkUploadRun::findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());

        if ($run->paused_at === null) {
            return response()->json([
                'ok'      => false,
                'message' => 'Run is not paused',
            ], 422);
        }

        $run->paused_at = null;
        $run->cancel_requested_at = null;
        $run->save();

        ConsolidateAndMergeJntV2Run::dispatch($run->id);

        return response()->json([
            'ok'      => true,
            'run_id'  => $run->id,
            'message' => 'Resumed — merge job dispatched',
        ]);
    }

    /**
     * POST /jnt_upload_v2/run/{runId}/request-cancel
     * Sets cancel_requested_at — worker mag-eexit gracefully + mark cancelled.
     * Iba ito sa cancelRun() na nag-cancel ng entire run before consolidate —
     * ito ay specific sa consolidate phase.
     */
    public function requestCancelMerge(Request $request, int $runId)
    {
        $this->checkAccess();
        $run = BulkUploadRun::findOrFail($runId);
        $this->ownRun($run, \App\Support\Company::current());

        if (in_array($run->status, ['done', 'cancelled', 'failed'], true)) {
            return response()->json([
                'ok'      => false,
                'message' => 'Run is already terminal: ' . $run->status,
            ], 422);
        }

        $run->cancel_requested_at = Carbon::now('Asia/Manila');
        $run->paused_at = null; // override pause kung naka-pause
        $run->save();

        return response()->json([
            'ok'      => true,
            'run_id'  => $run->id,
            'message' => 'Cancel requested — worker will exit at next batch and mark run as cancelled',
        ]);
    }
}

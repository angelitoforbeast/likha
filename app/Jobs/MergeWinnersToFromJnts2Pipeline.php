<?php

namespace App\Jobs;

use Carbon\Carbon;
use App\Services\Jnt\SenderOwner;
use App\Services\Jnt\V2PipelineRuns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pipeline UI Phase 2 — merge WHOLE winners table → from_jnts_2 (no run filter).
 *
 * Batched UPSERT (5000 waybills per batch) with progress tracking sa Cache.
 * Counterpart of MaterializeWinnersV2Pipeline.
 *
 * Spec 368c (#19): the job runs as the company of the user who pressed the button: it merges that company's winners only
 * (V2PipelineRuns) and, as the FromJnt upload does, writes no parcel whose sender is another company's and overwrites no
 * from_jnts_2 row whose stored sender is another company's (counted as skipped). With one company on the server the SQL
 * and the cache key are today's.
 */
class MergeWinnersToFromJnts2Pipeline implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 7200; // 2 hours
    public $tries   = 1;

    const BATCH_SIZE = 5000;

    public function __construct()
    {
        $this->onQueue('jnt_v2_consolidate');
    }

    public function handle(): void
    {
        $startTs       = microtime(true);
        $state         = V2PipelineRuns::stateKey();
        $runs          = V2PipelineRuns::runIds(); // null: one company, every run
        $mine          = SenderOwner::filter();    // null: one company, every sender
        $totalWinners  = (int) V2PipelineRuns::scope(DB::table('from_jnts_2_winners'), $runs)->count();

        if ($totalWinners === 0) {
            Cache::put($state, [
                'phase'      => 'phase2',
                'status'     => 'done',
                'processed'  => 0,
                'total'      => 0,
                'message'    => 'Winners is empty — walang i-pi-process.',
                'started_at' => Carbon::now('Asia/Manila')->toDateTimeString(),
                'finished_at'=> Carbon::now('Asia/Manila')->toDateTimeString(),
            ], 86400);
            return;
        }

        Cache::put($state, [
            'phase'         => 'phase2',
            'status'        => 'running',
            'processed'     => 0,
            'total'         => $totalWinners,
            'pct'           => 0,
            'inserted_count'=> 0,
            'updated_count' => 0,
            'skipped_count' => 0,
            'message'       => "Phase 2 — merging {$totalWinners} winners → from_jnts_2 in batches of " . self::BATCH_SIZE,
            'started_at'    => Carbon::now('Asia/Manila')->toDateTimeString(),
        ], 7200);

        try {
            Log::info("Pipeline Phase 2 START — winners: {$totalWinners}");

            $processed = 0;
            $insertedTotal = 0;
            $updatedTotal  = 0;
            $skippedTotal  = 0;
            $batchNum  = 0;

            while (true) {
                $batch = V2PipelineRuns::scope(DB::table('from_jnts_2_winners'), $runs)
                    ->orderBy('id')
                    ->limit(self::BATCH_SIZE)
                    ->get($mine === null ? ['id', 'waybill_number'] : ['id', 'waybill_number', 'sender']);

                if ($batch->isEmpty()) break;

                $batchNum++;
                $waybills = $batch->pluck('waybill_number')->filter()->all();
                $foreignSkipped = 0;
                if ($mine !== null && !empty($waybills)) {
                    // Spec 368c (#19): another company's parcel (by its sender, or by the sender already stored) is left alone.
                    $kept = $batch->filter(fn ($w) => (string) $w->waybill_number !== '' && $mine($w->sender))->pluck('waybill_number')->all();
                    $stored = empty($kept) ? [] : DB::table('from_jnts_2')->whereIn('waybill_number', $kept)->pluck('sender', 'waybill_number')->all();
                    $kept = array_values(array_filter($kept, fn ($wb) => !array_key_exists($wb, $stored) || $mine($stored[$wb])));
                    $foreignSkipped = count($waybills) - count($kept);
                    $waybills = $kept;
                }

                if (empty($waybills)) {
                    // Skip batch with no valid waybills, but delete the rows to make progress
                    DB::table('from_jnts_2_winners')
                        ->whereIn('id', $batch->pluck('id')->all())
                        ->delete();
                    $processed += $batch->count();
                    $skippedTotal += $foreignSkipped;
                    continue;
                }

                // Pre-batch breakdown — para alam natin per-batch counts ng inserted/updated/skipped.
                // Existing rows na may status='delivered'/'returned' ay i-pre-preserve ng skip rule (skipped).
                // Yung iba existing ay ma-overwrite (updated). Yung walang existing ay magiging new INSERT.
                $existingBreakdown = DB::table('from_jnts_2')
                    ->whereIn('waybill_number', $waybills)
                    ->selectRaw("
                        SUM(CASE WHEN LOWER(status) IN ('delivered','returned') THEN 1 ELSE 0 END) AS skipped_count,
                        SUM(CASE WHEN LOWER(status) NOT IN ('delivered','returned') THEN 1 ELSE 0 END) AS updated_count
                    ")
                    ->first();

                $batchSkipped  = (int) ($existingBreakdown->skipped_count ?? 0) + $foreignSkipped;
                $batchUpdated  = (int) ($existingBreakdown->updated_count ?? 0);
                $batchInserted = count($waybills) - ($batchSkipped - $foreignSkipped) - $batchUpdated; // remainder = new rows

                // UPSERT this batch's waybills to from_jnts_2.
                // Same skip-rule logic as ConsolidateAndMergeJntV2Run Phase 2:
                // - if existing row is delivered/returned, KEEP its status/signingtime
                // - else, OVERWRITE with new values
                // - rts_reason: keep existing if delivered/returned, else COALESCE
                // NULLIF defensive on existing row's date to handle pre-existing bad data.
                $placeholders = implode(',', array_fill(0, count($waybills), '?'));
                $bindings     = array_merge($waybills);

                $sql = "
                    INSERT INTO from_jnts_2 (
                        waybill_number, status, signingtime, sender, cod, item_name,
                        submission_time, receiver, receiver_cellphone, remarks,
                        province, city, barangay, total_shipping_cost, rts_reason,
                        status_logs, created_at, updated_at
                    )
                    SELECT
                        w.waybill_number, w.status, w.signingtime, w.sender, w.cod, w.item_name,
                        w.submission_time, w.receiver, w.receiver_cellphone, w.remarks,
                        w.province, w.city, w.barangay, w.total_shipping_cost, w.rts_reason,
                        JSON_ARRAY(JSON_OBJECT(
                            'batch_at', NOW(),
                            'bulk_run_id', w.bulk_run_id,
                            'from', NULL,
                            'to', w.status
                        )),
                        NOW(), NOW()
                    FROM from_jnts_2_winners w
                    WHERE w.waybill_number IN ({$placeholders})" . V2PipelineRuns::sql($runs, 'w.bulk_run_id') . "
                    ON DUPLICATE KEY UPDATE
                        status = CASE
                            WHEN LOWER(from_jnts_2.status) IN ('delivered', 'returned')
                            THEN from_jnts_2.status
                            ELSE VALUES(status)
                        END,
                        -- IF(YEAR()=0, NULL, ...) instead of NULLIF — strict mode safe
                        signingtime = CASE
                            WHEN LOWER(from_jnts_2.status) IN ('delivered', 'returned')
                            THEN IF(YEAR(from_jnts_2.signingtime) = 0, NULL, from_jnts_2.signingtime)
                            ELSE VALUES(signingtime)
                        END,
                        submission_time = COALESCE(VALUES(submission_time), IF(YEAR(from_jnts_2.submission_time) = 0, NULL, from_jnts_2.submission_time)),
                        rts_reason = CASE
                            WHEN LOWER(from_jnts_2.status) IN ('delivered', 'returned')
                            THEN from_jnts_2.rts_reason
                            ELSE COALESCE(VALUES(rts_reason), from_jnts_2.rts_reason)
                        END,
                        updated_at = NOW()
                ";

                DB::statement($sql, $bindings);

                // Delete processed winners (two companies: this batch's rows by id, so another company's winners stay)
                if ($runs === null) {
                    DB::table('from_jnts_2_winners')
                        ->whereIn('waybill_number', $waybills)
                        ->delete();
                } else {
                    DB::table('from_jnts_2_winners')->whereIn('id', $batch->pluck('id')->all())->delete();
                }

                $processed     += $batch->count();
                $insertedTotal += $batchInserted;
                $updatedTotal  += $batchUpdated;
                $skippedTotal  += $batchSkipped;
                $pct = $totalWinners > 0 ? round($processed / $totalWinners * 100, 1) : 0;

                // Update progress every batch — keep started_at preserved across ticks
                $prev      = Cache::get($state, []);
                $startedAt = $prev['started_at'] ?? Carbon::now('Asia/Manila')->toDateTimeString();

                Cache::put($state, [
                    'phase'          => 'phase2',
                    'status'         => 'running',
                    'processed'      => $processed,
                    'total'          => $totalWinners,
                    'pct'            => $pct,
                    'inserted_count' => $insertedTotal,
                    'updated_count'  => $updatedTotal,
                    'skipped_count'  => $skippedTotal,
                    'current_batch'  => $batchNum,
                    'message'        => "Batch {$batchNum} — {$processed}/{$totalWinners} ({$pct}%)",
                    'started_at'     => $startedAt,
                ], 7200);

                if ($batchNum % 10 === 0) {
                    Log::info("Pipeline Phase 2 progress: batch {$batchNum}, {$processed}/{$totalWinners} (ins={$insertedTotal}, upd={$updatedTotal}, skip={$skippedTotal})");
                }
            }

            $elapsed = round(microtime(true) - $startTs, 1);
            Log::info("Pipeline Phase 2 DONE — processed {$processed} waybills in {$elapsed}s (ins={$insertedTotal}, upd={$updatedTotal}, skip={$skippedTotal})");

            Cache::put($state, [
                'phase'          => 'phase2',
                'status'         => 'done',
                'processed'      => $processed,
                'total'          => $totalWinners,
                'pct'            => 100,
                'inserted_count' => $insertedTotal,
                'updated_count'  => $updatedTotal,
                'skipped_count'  => $skippedTotal,
                'message'        => "Merged {$processed} waybills in {$elapsed}s — ins:{$insertedTotal}, upd:{$updatedTotal}, skip:{$skippedTotal}",
                'finished_at'    => Carbon::now('Asia/Manila')->toDateTimeString(),
                'elapsed_s'      => $elapsed,
            ], 86400);
        } catch (\Throwable $e) {
            Log::error('Pipeline Phase 2 FAILED: ' . $e->getMessage());
            Cache::put($state, [
                'phase'      => 'phase2',
                'status'     => 'failed',
                'message'    => 'Phase 2 failed: ' . mb_substr($e->getMessage(), 0, 400),
                'finished_at'=> Carbon::now('Asia/Manila')->toDateTimeString(),
            ], 86400);
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Cache::put(V2PipelineRuns::stateKey(), [
            'phase'      => 'phase2',
            'status'     => 'failed',
            'message'    => 'Phase 2 job failed: ' . mb_substr($exception->getMessage(), 0, 400),
            'finished_at'=> Carbon::now('Asia/Manila')->toDateTimeString(),
        ], 86400);
    }
}

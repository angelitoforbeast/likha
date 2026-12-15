<?php

namespace App\Services\Checker1;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 394: the AI Checker Logs page's two tables (/encoder/checker_1/ai-checker/logs), moved out of
 * MacroCheckerController::logs so the web page and the signed page read run the same queries: the last 100 batches
 * (grouped by batch_id) with their pages, and the last 200 per-row fixes, of the current company's pages only.
 */
final class AiCheckerLogs
{
    /** The batches' summary query (newest first, at most 100). */
    public static function batchesQuery()
    {
        // Spec 381 L2: the batches, their pages and the single fixes of the viewer's company only.
        return Company::scope(DB::table('ai_checker_logs'), 'page')
            ->whereNotNull('batch_id')
            ->selectRaw("
                batch_id,
                MAX(user_name) AS user_name,
                MAX(batch_total) AS target,
                COUNT(*) AS processed,
                SUM(CASE WHEN outcome = 'fixed'   THEN 1 ELSE 0 END) AS fixed,
                SUM(CASE WHEN outcome = 'partial' THEN 1 ELSE 0 END) AS partial,
                SUM(CASE WHEN outcome = 'failed'  THEN 1 ELSE 0 END) AS failed,
                MIN(created_at) AS started_at,
                MAX(created_at) AS finished_at,
                AVG(duration_ms) AS avg_ms,
                SUM(duration_ms) AS total_ms
            ")
            ->groupBy('batch_id')
            ->orderByDesc(DB::raw('MAX(created_at)'))
            ->limit(100);
    }

    /**
     * Distinct pages per batch (multi-page ang batch kapag walang PAGE filter). Engine-agnostic — hiwalay na query
     * imbes na GROUP_CONCAT/STRING_AGG. Null when there are no batches (no query).
     */
    public static function pagesQuery(array $batchIds)
    {
        if (empty($batchIds)) return null;

        return Company::scope(DB::table('ai_checker_logs'), 'page')
            ->whereIn('batch_id', $batchIds)
            ->whereNotNull('page')->where('page', '<>', '')
            ->select('batch_id', 'page')->distinct();
    }

    /** Sets ->pages on each batch from the rows of pagesQuery(). */
    public static function attachPages(iterable $batches, iterable $pageRows): void
    {
        $pagesByBatch = [];
        foreach ($pageRows as $pr) {
            $pagesByBatch[$pr->batch_id][] = $pr->page;
        }
        foreach ($batches as $b) {
            $b->pages = $pagesByBatch[$b->batch_id] ?? [];
        }
    }

    /** Recent single AI Fix entries (newest first, at most 200). */
    public static function singlesQuery()
    {
        return Company::scope(DB::table('ai_checker_logs'), 'page')
            ->whereNull('batch_id')
            ->orderByDesc('id')
            ->limit(200);
    }
}

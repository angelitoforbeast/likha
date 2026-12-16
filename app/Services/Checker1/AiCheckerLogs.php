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
    /** The batches the page shows: the newest LIMIT. */
    public const LIMIT = 100;

    /** Spec 408: batch ids per summary statement of latestBatches(). */
    public const CHUNK = 200;

    /** The batches' summary query (newest first, at most 100). */
    public static function batchesQuery()
    {
        return self::summaryQuery()
            ->orderByDesc(DB::raw('MAX(created_at)'))
            ->limit(self::LIMIT);
    }

    /**
     * Spec 408: the rows of batchesQuery()->get() (with $since: of its rows since then), in its order, without grouping
     * every log row of the company. batchesQuery() groups all the rows (90 days) by batch_id and sorts the groups, a read
     * of the whole table. Here:
     * 1. each batch's newest time, `SELECT batch_id, MAX(created_at) ... GROUP BY batch_id` with no company filter: two
     *    index columns, which MySQL reads with a loose scan of the (batch_id, created_at) index (one dive per batch;
     *    database/migrations/later/2026_12_16_408000_add_batch_created_index_to_ai_checker_logs.php);
     * 2. the summary (the company filter, the counts) of those batches only, newest first, CHUNK batch ids a statement
     *    through the batch_id index, until LIMIT batches are found and the LIMIT-th finished no earlier than the next
     *    batch's newest time. The company filter only drops rows, so a batch's summary time is never later than its time
     *    in step 1: no batch further down can be among the newest LIMIT. Equal times keep step 1's order (MySQL's order
     *    of equal MAX(created_at) is not defined either).
     * $get runs a statement (default ->get(); the page read passes PageQuery::get).
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function latestBatches(?\DateTimeInterface $since = null, ?callable $get = null): \Illuminate\Support\Collection
    {
        $get ??= fn ($q) => $q->get()->all();
        $newest = DB::table('ai_checker_logs')->whereNotNull('batch_id');
        if ($since !== null) $newest->where('created_at', '>=', $since);
        $candidates = $get($newest->select('batch_id')->selectRaw('MAX(created_at) AS last_at')->groupBy('batch_id'));
        usort($candidates, fn ($a, $b) => strcmp((string) $b->last_at, (string) $a->last_at)); // newest first, NULL last

        $byTime = function (array $rows): array {
            usort($rows, fn ($a, $b) => strcmp((string) $b->finished_at, (string) $a->finished_at)); // stable: ties keep step 1's order

            return $rows;
        };
        $found = [];
        foreach (array_chunk($candidates, self::CHUNK) as $chunk) {
            if (count($found) >= self::LIMIT) {
                $found = $byTime($found);
                if (strcmp((string) $found[self::LIMIT - 1]->finished_at, (string) $chunk[0]->last_at) >= 0) break;
            }
            $summary = self::summaryQuery()->whereIn('batch_id', array_map(fn ($c) => (string) $c->batch_id, $chunk));
            if ($since !== null) $summary->where('created_at', '>=', $since);
            $rows = [];
            foreach ($get($summary) as $r) $rows[(string) $r->batch_id] = $r;
            foreach ($chunk as $c) {
                if (isset($rows[(string) $c->batch_id])) $found[] = $rows[(string) $c->batch_id];
            }
        }

        return collect(array_slice($byTime($found), 0, self::LIMIT));
    }

    /** The batches' summary, grouped by batch_id, of the current company's rows (no order, no limit). */
    private static function summaryQuery()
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
            ->groupBy('batch_id');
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

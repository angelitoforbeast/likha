<?php

namespace App\Services\Jnt;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c (#19): the J&T v2 pipeline buttons (Run phase 1, Run phase 2) work on the pressing user's company's uploads
 * only. An upload run belongs to the company of the user who made it (bulk_upload_runs.user_id; a run without a user,
 * or one no longer listed, is the server's default company's).
 *
 * runIds() lists the runs that have rows in the work tables (staging, winners: both indexed on bulk_run_id, so the
 * DISTINCT reads the index only) and keeps the company's. With one company on the server it is null: no filter, and the
 * pipeline SQL is today's.
 *
 * The pipeline state (progress shown on the page) is per company: the default company keeps today's cache key.
 */
final class V2PipelineRuns
{
    public const STATE = 'jnt_v2_pipeline_state';

    /** The cache key of $co's pipeline state (the default company: today's key). */
    public static function stateKey(?string $co = null): string
    {
        return self::STATE . Company::cacheSuffix($co);
    }

    /** @return array<int, int>|null the bulk run ids of $co in staging and winners; null with one company (no filter) */
    public static function runIds(?string $co = null): ?array
    {
        if (Company::single()) return null;
        $co ??= Company::current();
        $ids = DB::table('from_jnts_2_staging')->distinct()->pluck('bulk_run_id')
            ->merge(DB::table('from_jnts_2_winners')->distinct()->pluck('bulk_run_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) return [];
        $users = DB::table('bulk_upload_runs')->whereIn('id', $ids)->pluck('user_id', 'id')->all();
        $out = [];
        foreach ($ids as $id) {
            $owner = array_key_exists($id, $users) && $users[$id] !== null ? Company::ofUser((int) $users[$id]) : Company::default();
            if ($owner === $co) $out[] = $id;
        }
        sort($out);

        return $out;
    }

    /** " AND <column> IN (…)" for a raw SQL string, '' with no filter, " AND 1 = 0" for no run. Ids are integers. */
    public static function sql(?array $ids, string $column): string
    {
        if ($ids === null) return '';

        return $ids === [] ? ' AND 1 = 0' : ' AND ' . $column . ' IN (' . implode(',', array_map('intval', $ids)) . ')';
    }

    /** Keeps the rows of the listed runs in a query builder (no filter: the query as it is). */
    public static function scope($query, ?array $ids, string $column = 'bulk_run_id')
    {
        if ($ids === null) return $query;

        return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $ids);
    }
}

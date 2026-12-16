<?php

namespace App\Services\SiteReads\Pages;

use App\Services\SiteRead\ReplyRows;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Specs 393/394: one statement of a page read, under the read's time limit (MySQL MAX_EXECUTION_TIME, MariaDB
 * max_statement_time, as ReplyRows and CppRead): its rows, or PageRefused `too_slow`.
 */
final class PageQuery
{
    public const LIMIT_MS = 4000;

    /** @return list<object> */
    public static function get($query, int $ms = self::LIMIT_MS): array
    {
        $base = method_exists($query, 'toBase') ? $query->toBase() : $query;
        try {
            return DB::connection($base->getConnection()->getName())->select(ReplyRows::limited($base->toSql(), $ms), $base->getBindings());
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true)) throw new PageRefused('too_slow');
            throw $e;
        }
    }

    /**
     * Spec 410: the first column of every row, as integers (ids), under the same limit. The rows are read one at a time
     * (cursor), so a long list of ids costs one integer each, not one object per row.
     *
     * @return list<int>
     */
    public static function ids($query, int $ms = self::LIMIT_MS): array
    {
        $base = method_exists($query, 'toBase') ? $query->toBase() : $query;
        $out = [];
        try {
            foreach (DB::connection($base->getConnection()->getName())->cursor(ReplyRows::limited($base->toSql(), $ms), $base->getBindings()) as $row) {
                $out[] = (int) current((array) $row);
            }
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true)) throw new PageRefused('too_slow');
            throw $e;
        }

        return $out;
    }
}

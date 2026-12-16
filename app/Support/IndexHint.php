<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Spec 410: FORCE INDEX for a statement, on MySQL/MariaDB only and only when the index is there (an index of a later/
 * migration may not be built yet, and MySQL refuses a hint naming a missing index). Whether it is there is asked once
 * per database connection and index (information_schema), as OrderPages::hasTable() does for its table.
 */
final class IndexHint
{
    /** @var \WeakMap<\PDO, array<string, bool>>|null exists() per database connection, keyed "table.index". */
    private static ?\WeakMap $known = null;

    /** @template Q of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder @param Q $query @return Q */
    public static function force($query, string $table, string $index)
    {
        if (self::exists($table, $index)) $query->forceIndex($index);

        return $query;
    }

    /** Whether $table has the index $index (MySQL/MariaDB; other drivers: false, no hint). */
    public static function exists(string $table, string $index): bool
    {
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) return false;
        $pdo = DB::connection()->getPdo();
        self::$known ??= new \WeakMap();
        $seen = self::$known[$pdo] ?? [];
        $key = $table . '.' . $index;
        if (!isset($seen[$key])) {
            $seen[$key] = (bool) DB::selectOne(
                'SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
                [$table, $index]
            );
            self::$known[$pdo] = $seen;
        }

        return $seen[$key];
    }

    /** Forgets exists()'s answers (tests, and after a migration in the same process). */
    public static function flush(): void
    {
        self::$known = null;
    }
}

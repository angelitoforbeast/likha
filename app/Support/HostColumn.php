<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 415: whether a table has its company column (host_scope) yet, read once per database connection. The code of a
 * release can run before its migration (a deploy hook that does not migrate): until the column is there, the tables of
 * spec 415 are read as before it (shared), never with a clause on a missing column.
 */
final class HostColumn
{
    /** @var \WeakMap<object, array<string, bool>>|null */
    private static ?\WeakMap $seen = null;

    public static function has(string $table): bool
    {
        $pdo = DB::connection()->getPdo();
        self::$seen ??= new \WeakMap();
        $known = self::$seen[$pdo] ?? [];
        if (!array_key_exists($table, $known)) {
            $known[$table] = Schema::hasColumn($table, 'host_scope');
            self::$seen[$pdo] = $known;
        }

        return $known[$table];
    }

    /** The migration added or dropped a column: read again. */
    public static function forget(): void
    {
        self::$seen = null;
    }
}

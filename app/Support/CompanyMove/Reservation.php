<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;

/**
 * Spec 372 (plan 2.3): the ids a table keeps free for the moved rows, [offset + 1, top]. Before the first moved row lands,
 * the target's AUTO_INCREMENT goes to top + 1, so its live inserts never take an id a later batch needs.
 * top = offset + the source's next id + margin, margin = max(ratio x next id, minimum) (config company_move.headroom_*):
 * room for the rows the source still makes until the switch and during history.
 */
class Reservation
{
    /** The largest id an integer column type can hold (the overflow check of --plan). */
    public const LIMITS = [
        'tinyint' => 127, 'smallint' => 32767, 'mediumint' => 8388607, 'int' => 2147483647, 'integer' => PHP_INT_MAX, 'bigint' => PHP_INT_MAX,
    ];

    public static function top(Context $ctx, string $table): int
    {
        $p = $ctx->progress($table);
        if (isset($p['top'])) return (int) $p['top'];
        $pk = Catalog::pk($table) ?? 'id';
        [, , $ids] = Catalog::get($table);
        if ($pk !== 'id' && isset($ids[$pk])) return self::top($ctx, $ids[$pk]); // its key is another moved table's id
        $next = max((int) $ctx->source()->table($table)->max($pk), self::sequence($ctx->source(), $table));
        $margin = max((int) ceil($next * (float) config('company_move.headroom_ratio', 0.1)), (int) config('company_move.headroom_min', 10000));

        return $ctx->offset + $next + $margin;
    }

    /** The last id the database handed out (it can be above max(id) after deletes). */
    public static function sequence(Connection $db, string $table): int
    {
        try {
            if ($db->getDriverName() === 'mysql') {
                // MySQL 8 caches information_schema table stats (24 h by default): read the current AUTO_INCREMENT
                try {
                    $db->statement('SET SESSION information_schema_stats_expiry = 0');
                } catch (\Throwable) {
                    // before MySQL 8 the stats are not cached
                }

                return (int) ($db->selectOne('SELECT AUTO_INCREMENT AS v FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->v ?? 1) - 1;
            }
            if ($db->getDriverName() === 'sqlite') return (int) $db->table('sqlite_sequence')->where('name', $table)->value('seq');
        } catch (\Throwable) {
        }

        return 0;
    }

    /** The largest value a column can hold, from its type (unsigned doubles it), or null when it is not an integer. */
    public static function limit(array $column): ?int
    {
        $name = strtolower((string) ($column['type_name'] ?? ''));
        if (!isset(self::LIMITS[$name])) return null;
        $max = self::LIMITS[$name];
        if ($max !== PHP_INT_MAX && str_contains(strtolower((string) ($column['type'] ?? '')), 'unsigned')) $max = $max * 2 + 1;

        return $max;
    }
}

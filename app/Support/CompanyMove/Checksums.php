<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;

/**
 * Spec 372 (372j): window checksums, so the freeze is short. Catchup and verify walk a table in id windows; each window
 * is split in blocks of BLOCK source ids, and for every block one aggregate per side is read on the server:
 * COUNT(*), BIT_XOR(CRC32(row)) and SUM(CRC32(row)), where row = every column (sorted by name) as 'v' . value, or 'N'
 * for NULL (so NULL and '' differ), joined with '|'.
 *
 * Each side is compared with ITSELF, not with the other side: a block is skipped when both its source checksum and its
 * target checksum are the ones recorded when this same step last left the block level (catchup: after writing it;
 * verify: after finding it clean). Nothing changed on either side since, so it is still level. The move's remaps (ids
 * + offset, rows mapped to the target's own, JSON ids, suffixed names, host_scope, values encrypted again with another
 * key) never have to be written in SQL, and no column is left out of the checksum: a changed id, page id, user id or
 * encrypted value changes the checksum of its side like any other column, and the block is then read and compared row
 * by row as before. A block without a record (first run, new rows, other window edges) is always read.
 *
 * Records: one JSON file per company, table and step (config company_move.checksum_dir), with a fingerprint of what the
 * mapping depends on outside the rows (offset, block size, shared channel names, stress page ids): another fingerprint
 * drops every record of the file.
 */
final class Checksums
{
    public const VERSION = 1;

    /** Rows per block (source ids). Windows are at least Windows::FLOOR (5,000) ids, so a window holds whole blocks. */
    public static function block(): int
    {
        return max(1, (int) config('company_move.checksum_block', 1000));
    }

    /**
     * Whether a table's blocks may be skipped. Not for small tables (read whole anyway), nor for the ones whose mapped
     * row depends on other target rows that a block checksum does not see: skip_on (a value a target row holds), a
     * suffixed name (names free on the target), insert_only (catchup reads only new rows), the tables Specials writes.
     */
    public static function eligible(string $table): bool
    {
        [$strategy, $size, , $o] = Catalog::get($table);
        if ($strategy === 'skip' || $size === 'S' || Catalog::pk($table) === null) return false;
        if (in_array($table, Specials::OWN, true) || $table === OrderRows::TABLE) return false;

        return empty($o['skip_on']) && !isset($o['differ']) && empty($o['insert_only']) && $table !== 'chatbot_flows';
    }

    /**
     * The blocks of the source window [$a, $b]: block number => [first id, last id] (source ids, clipped to the window).
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public static function blocks(int $a, int $b): array
    {
        $n = self::block();
        $out = [];
        for ($k = intdiv($a, $n); $k * $n <= $b; $k++) $out[$k] = [max($a, $k * $n), min($b, $k * $n + $n - 1)];

        return $out;
    }

    /**
     * Block number => "count:xor:sum" for the rows of $db.$table with $pk in [$a + $shift, $b + $shift] ($shift: the
     * offset on the target, so its blocks are numbered by source id). A block with no row is not in the result.
     *
     * @return array<int, string>
     */
    public static function sums(Connection $db, string $table, string $pk, int $a, int $b, int $shift = 0): array
    {
        $n = self::block();
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        if (!$mysql) self::register($db);
        $q = fn (string $c) => $mysql ? '`' . str_replace('`', '``', $c) . '`' : '"' . str_replace('"', '""', $c) . '"';
        $parts = [];
        foreach (self::columns($db, $table) as $c) {
            $parts[] = $mysql ? "COALESCE(CONCAT('v', {$q($c)}), 'N')" : "COALESCE('v' || {$q($c)}, 'N')";
        }
        $row = $mysql ? "CRC32(CONCAT_WS('|', " . implode(', ', $parts) . '))' : 'crc32(' . implode(" || '|' || ", $parts) . ')';
        $blk = $mysql ? "({$q($pk)} - $shift) DIV $n" : "(({$q($pk)} - $shift) / $n)";
        $sql = "SELECT blk, COUNT(*) AS n, BIT_XOR(c) AS x, SUM(c) AS s FROM (SELECT $blk AS blk, $row AS c FROM {$q($table)}"
            . " WHERE {$q($pk)} BETWEEN ? AND ?) z GROUP BY blk";
        $out = [];
        foreach ($db->select($sql, [$a + $shift, $b + $shift]) as $r) {
            $out[(int) $r->blk] = (int) $r->n . ':' . (string) $r->x . ':' . (string) $r->s;
        }

        return $out;
    }

    // ---- records -------------------------------------------------------------------------------------------------------

    /** @return array<int, array<int, mixed>> block => [first, last, source sum, target sum, ...the step's own counts] */
    public static function load(Context $ctx, string $step, string $table): array
    {
        $file = self::file($ctx, $step, $table);
        if (!is_file($file)) return [];
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || ($data['fp'] ?? null) !== self::fingerprint($ctx)) return [];
        $out = [];
        foreach ($data['blocks'] ?? [] as $k => $v) $out[(int) $k] = $v;

        return $out;
    }

    public static function save(Context $ctx, string $step, string $table, array $blocks): void
    {
        $file = self::file($ctx, $step, $table);
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file . '.tmp', json_encode(['fp' => self::fingerprint($ctx), 'blocks' => (object) $blocks]));
        rename($file . '.tmp', $file);
    }

    public static function forget(Context $ctx): void
    {
        foreach (glob(self::dir() . DIRECTORY_SEPARATOR . $ctx->co . '.*.json') ?: [] as $f) @unlink($f);
    }

    /** Whether a record still holds for a block: same bounds, same checksum on both sides. */
    public static function holds(?array $rec, array $bounds, string $source, string $target): bool
    {
        return $rec !== null && (int) $rec[0] === $bounds[0] && (int) $rec[1] === $bounds[1] && $rec[2] === $source && $rec[3] === $target;
    }

    private static function dir(): string
    {
        return rtrim((string) (config('company_move.checksum_dir') ?: storage_path('app/company-move')), '/\\');
    }

    private static function file(Context $ctx, string $step, string $table): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . $ctx->co . '.' . $table . '.' . $step . '.json';
    }

    private static function fingerprint(Context $ctx): string
    {
        return md5(json_encode([self::VERSION, $ctx->co, $ctx->offset, self::block(), SharedChannels::names($ctx),
            config('company_move.stress_page_ids'), AssignedPages::of($ctx->co)]));
    }

    // ---- columns and SQLite functions ----------------------------------------------------------------------------------

    /** @var array<string, array<int, string>> */
    private static array $columns = [];

    /** The table's columns on that connection, sorted (generated columns left out: they follow the others). */
    private static function columns(Connection $db, string $table): array
    {
        $key = spl_object_id($db) . ':' . $table;

        return self::$columns[$key] ??= collect($db->getSchemaBuilder()->getColumns($table))
            ->filter(fn ($c) => empty($c['generation']))->pluck('name')->sort()->values()->all();
    }

    /** @var \WeakMap<\PDO, true>|null */
    private static ?\WeakMap $registered = null;

    /** CRC32 and BIT_XOR on SQLite (the tests): MySQL has both. */
    private static function register(Connection $db): void
    {
        $pdo = $db->getPdo();
        self::$registered ??= new \WeakMap();
        if (isset(self::$registered[$pdo])) return;
        $crc = fn ($s) => $s === null ? null : crc32((string) $s);
        $step = fn ($acc, $n, $v) => (int) ($acc ?? 0) ^ (int) $v;
        $fin = fn ($acc) => (int) ($acc ?? 0);
        if (class_exists(\Pdo\Sqlite::class) && $pdo instanceof \Pdo\Sqlite) {
            $pdo->createFunction('crc32', $crc, 1);
            $pdo->createAggregate('bit_xor', $step, $fin, 1);
        } else {
            $pdo->sqliteCreateFunction('crc32', $crc, 1);
            $pdo->sqliteCreateAggregate('bit_xor', $step, $fin, 1);
        }
        self::$registered[$pdo] = true;
    }
}

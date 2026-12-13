<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;

/**
 * Spec 372 (372j): window checksums, so the freeze is short. Catchup and verify walk a table in id windows; each window
 * is split in blocks of BLOCK source ids, and for every block one aggregate per side is read on the server:
 * COUNT(*), and the BIT_XOR and SUM of the two 64-bit halves of each row's MD5 over every column (sorted by name), each
 * column as its byte length, ':' and its bytes, or 'N' for NULL (so NULL and '' differ and no value runs into the
 * next; sql()).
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
    /** 2: MD5 row hash, length-prefixed values (372k). */
    public const VERSION = 2;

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
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        if (!$mysql) self::register($db);
        $out = [];
        foreach ($db->select(self::sql($mysql, $table, $pk, self::columns($db, $table), $shift), [$a + $shift, $b + $shift]) as $r) {
            $out[(int) $r->blk] = (int) $r->n . ':' . (string) $r->x . ':' . (string) $r->s;
        }

        return $out;
    }

    /**
     * The checksum query (372k, review D): per row the MD5 of every column, each as its byte length, ':' and its bytes
     * (NULL: 'N'), so no value can run into the next one; per block COUNT(*), the BIT_XOR of the first 64 bits and the
     * SUM (DECIMAL, no overflow) of the last 64 bits. MySQL: CAST(... AS BINARY) so columns of different collations join.
     */
    public static function sql(bool $mysql, string $table, string $pk, array $columns, int $shift): string
    {
        $n = self::block();
        $q = fn (string $c) => $mysql ? '`' . str_replace('`', '``', $c) . '`' : '"' . str_replace('"', '""', $c) . '"';
        $parts = [];
        foreach ($columns as $c) {
            $parts[] = $mysql
                ? "IF({$q($c)} IS NULL, 'N', CONCAT(LENGTH(CAST({$q($c)} AS BINARY)), ':', CAST({$q($c)} AS BINARY)))"
                : "CASE WHEN {$q($c)} IS NULL THEN 'N' ELSE LENGTH(CAST({$q($c)} AS BLOB)) || ':' || {$q($c)} END";
        }
        $row = $mysql ? 'MD5(CONCAT(' . implode(', ', $parts) . '))' : 'md5(' . implode(' || ', $parts) . ')';
        $blk = $mysql ? "({$q($pk)} - $shift) DIV $n" : "(({$q($pk)} - $shift) / $n)";
        $agg = $mysql
            ? 'BIT_XOR(CAST(CONV(SUBSTR(h, 1, 16), 16, 10) AS UNSIGNED)) AS x, SUM(CAST(CONV(SUBSTR(h, 17, 16), 16, 10) AS UNSIGNED)) AS s'
            : 'hxor(h) AS x, hsum(h) AS s';

        return "SELECT blk, COUNT(*) AS n, $agg FROM (SELECT $blk AS blk, $row AS h FROM {$q($table)}"
            . " WHERE {$q($pk)} BETWEEN ? AND ?) z GROUP BY blk";
    }

    // ---- records -------------------------------------------------------------------------------------------------------

    /** @return array<int, array<int, mixed>> block => [first, last, source sum, target sum, ...the step's own counts] */
    public static function load(Context $ctx, string $step, string $table): array
    {
        // the column lists are read again at each table's start (a migration between runs changes the fingerprint)
        self::$columns = [];
        $file = self::file($ctx, $step, $table);
        if (!is_file($file)) return [];
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || ($data['fp'] ?? null) !== self::fingerprint($ctx, $table)) return [];
        $out = [];
        foreach ($data['blocks'] ?? [] as $k => $v) $out[(int) $k] = $v;

        return $out;
    }

    public static function save(Context $ctx, string $step, string $table, array $blocks): void
    {
        $file = self::file($ctx, $step, $table);
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file . '.tmp', json_encode(['fp' => self::fingerprint($ctx, $table), 'blocks' => (object) $blocks]));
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

    /**
     * What a block's level state depends on outside its rows: the code (checksum version, git commit, the catalog, the
     * settings marking), the run (company, offset, block size), the rows the target shares (Mapper's maps), the shared
     * channel names, stress page ids, assigned names, and the table's columns on both sides. Any change drops the records.
     */
    public static function fingerprint(Context $ctx, string $table): string
    {
        $maps = [];
        foreach (array_keys(Catalog::tables()) as $t) {
            if (Catalog::mapped($t)) $maps[$t] = $ctx->map($t);
        }

        return md5(json_encode([self::VERSION, self::commit(), md5(serialize(Catalog::tables())), Settings::classified(),
            $ctx->co, $ctx->offset, self::block(), $maps, SharedChannels::names($ctx), config('company_move.stress_page_ids'),
            AssignedPages::of($ctx->co), self::columns($ctx->source(), $table), self::columns($ctx->target(), $table)]));
    }

    /**
     * The checked-out commit (.git/HEAD, a worktree's gitdir followed); without a .git (a deploy from an archive), a hash
     * of the move's own code: app/Support/CompanyMove/*.php and the two commands. Never ''.
     */
    public static function commit(): string
    {
        $sha = self::gitCommit();
        if ($sha !== '') return $sha;
        $files = glob(app_path('Support/CompanyMove/*.php')) ?: [];
        sort($files);
        $files[] = app_path('Console/Commands/CompanyMove.php');
        $files[] = app_path('Console/Commands/CompanyActivate.php');
        $h = hash_init('sha256');
        foreach ($files as $f) hash_update($h, basename($f) . "\0" . (string) @file_get_contents($f) . "\0");

        return 'files:' . hash_final($h);
    }

    /** Tests: another .git path (a deploy without one). */
    public static ?string $gitPath = null;

    private static function gitCommit(): string
    {
        $git = self::$gitPath ?? base_path('.git');
        if (is_file($git) && preg_match('/^gitdir:\s*(.+)$/m', (string) file_get_contents($git), $m)) $git = trim($m[1]);
        $head = @file_get_contents($git . '/HEAD');
        if (!is_string($head)) return '';
        $head = trim($head);
        if (!str_starts_with($head, 'ref: ')) return $head;
        $ref = substr($head, 5);
        foreach ([$git, is_file($git . '/commondir') ? $git . '/' . trim((string) file_get_contents($git . '/commondir')) : null] as $dir) {
            if ($dir !== null && is_file($dir . '/' . $ref)) return trim((string) file_get_contents($dir . '/' . $ref));
            if ($dir !== null && is_file($dir . '/packed-refs') && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', (string) file_get_contents($dir . '/packed-refs'), $m)) return $m[1];
        }

        return '';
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

    /**
     * MD5 and the two aggregates on SQLite (the tests; MySQL has MD5, CONV, BIT_XOR and SUM): hxor XORs the first 64 bits
     * (as two 32-bit halves, PHP ints are signed), hsum adds the last 64 bits (as two 32-bit sums).
     */
    private static function register(Connection $db): void
    {
        $pdo = $db->getPdo();
        self::$registered ??= new \WeakMap();
        if (isset(self::$registered[$pdo])) return;
        $md5 = fn ($s) => $s === null ? null : md5((string) $s);
        $xs = fn ($acc, $n, $h) => [($acc[0] ?? 0) ^ hexdec(substr($h, 0, 8)), ($acc[1] ?? 0) ^ hexdec(substr($h, 8, 8))];
        $xf = fn ($acc) => sprintf('%08x%08x', $acc[0] ?? 0, $acc[1] ?? 0);
        $ss = fn ($acc, $n, $h) => [($acc[0] ?? 0) + hexdec(substr($h, 16, 8)), ($acc[1] ?? 0) + hexdec(substr($h, 24, 8))];
        $sf = fn ($acc) => ($acc[0] ?? 0) . '.' . ($acc[1] ?? 0);
        if (class_exists(\Pdo\Sqlite::class) && $pdo instanceof \Pdo\Sqlite) {
            $pdo->createFunction('md5', $md5, 1);
            $pdo->createAggregate('hxor', $xs, $xf, 1);
            $pdo->createAggregate('hsum', $ss, $sf, 1);
        } else {
            $pdo->sqliteCreateFunction('md5', $md5, 1);
            $pdo->sqliteCreateAggregate('hxor', $xs, $xf, 1);
            $pdo->sqliteCreateAggregate('hsum', $ss, $sf, 1);
        }
        self::$registered[$pdo] = true;
    }
}

<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;
use Throwable;

/**
 * Spec 372 (372k, review C): the freeze is checked, not trusted. `--freeze-mark` records a sentinel of the source: its
 * `@@GLOBAL.gtid_executed` (any write on that MySQL server moves it; a SELECT-only user may read it) and, per moved table,
 * max(primary key) and, where the table has `updated_at` and it is cheap to read (a small table, or an index on it),
 * max(updated_at). The end of a full catchup and company:activate read it again: anything that moved means the freeze
 * leaked (a worker, the scheduler or a call still wrote to the source), and they refuse. The way out is to stop the
 * writer, mark the freeze again and run catchup again.
 *
 * Also here: the record of the last `--verify --freeze-set` (company:activate needs a clean one after the last catchup).
 */
final class Freeze
{
    public static function key(Context $ctx): string
    {
        return Context::PROGRESS_PREFIX . $ctx->co . '.freeze_sentinel';
    }

    public static function verifyKey(Context $ctx): string
    {
        return Context::PROGRESS_PREFIX . $ctx->co . '.freeze_verify';
    }

    /** @return array{gtid: ?string, tables: array<string, array{0: mixed, 1: mixed}>} */
    public static function sentinel(Context $ctx): array
    {
        $src = $ctx->source();
        $out = ['gtid' => self::gtid($src), 'tables' => []];
        foreach (Phases::all() as $table) {
            if (Catalog::strategy($table) === 'skip' || !$src->getSchemaBuilder()->hasTable($table)) continue;
            $pk = Catalog::pk($table);
            try {
                $top = $pk === null ? $src->table($table)->count() : $src->table($table)->max($pk);
                $upd = self::updatedAt($src, $table) ? $src->table($table)->max('updated_at') : null;
            } catch (Throwable $e) {
                if (!Windows::isTimeout($e)) throw $e;
                $top = $upd = 'timeout'; // past the source read cap: compared as a value (a timeout again matches)
            }
            $out['tables'][$table] = [$top === null ? null : (string) $top, $upd === null ? null : (string) $upd];
        }

        return $out;
    }

    /** The source server's executed GTID set, or null (no GTIDs, or not MySQL). */
    public static function gtid(Connection $db): ?string
    {
        if (!in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) return null;
        try {
            $v = trim((string) ($db->selectOne('SELECT @@GLOBAL.gtid_executed AS v')->v ?? ''));
        } catch (Throwable) {
            return null;
        }

        return $v === '' ? null : $v;
    }

    /** max(updated_at) is read for a small table (S, M) or one with an index starting on updated_at. */
    private static function updatedAt(Connection $db, string $table): bool
    {
        $cols = array_column($db->getSchemaBuilder()->getColumns($table), 'name');
        if (!in_array('updated_at', $cols, true)) return false;
        if (in_array(Catalog::get($table)[1], ['S', 'M'], true)) return true;
        foreach ($db->getSchemaBuilder()->getIndexes($table) as $i) {
            if (($i['columns'][0] ?? null) === 'updated_at') return true;
        }

        return false;
    }

    /**
     * What moved between two sentinels: one line per table (and the GTID set).
     *
     * @return array<int, string>
     */
    public static function leaks(array $before, array $now): array
    {
        $out = [];
        if (($before['gtid'] ?? null) !== null && ($before['gtid'] ?? null) !== ($now['gtid'] ?? null)) {
            $out[] = 'the source server wrote since the freeze mark (gtid_executed moved)';
        }
        foreach ($before['tables'] ?? [] as $table => [$top, $upd]) {
            [$top2, $upd2] = $now['tables'][$table] ?? [null, null];
            // a read past the cap ('timeout') on either side is no evidence either way
            if ($top !== 'timeout' && $top2 !== 'timeout' && (string) $top !== (string) $top2) $out[] = "$table: max id $top, now $top2";
            if ($upd !== 'timeout' && $upd2 !== 'timeout' && (string) $upd !== (string) $upd2) $out[] = "$table: max updated_at $upd, now $upd2";
        }

        return $out;
    }

    public static function record(Context $ctx): void
    {
        (new Writer($ctx))->setting(self::key($ctx), json_encode(self::sentinel($ctx)));
    }

    /** null: the freeze holds; else the refusal. */
    public static function refusal(Context $ctx): ?string
    {
        $raw = $ctx->target()->table('app_settings')->where('key', self::key($ctx))->value('value');
        $before = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($before)) return "no freeze sentinel for {$ctx->co}: run company:move --from={$ctx->co} --freeze-mark again, then --phase=catchup.";
        $leaks = self::leaks($before, self::sentinel($ctx));
        if ($leaks === []) return null;

        return "the freeze of {$ctx->co} leaked, the source changed after the freeze mark: " . implode('; ', array_slice($leaks, 0, 10))
            . (count($leaks) > 10 ? ' (and ' . (count($leaks) - 10) . ' more)' : '')
            . ". Stop what writes there, run --freeze-mark again, then --phase=catchup and --verify --freeze-set.";
    }
}

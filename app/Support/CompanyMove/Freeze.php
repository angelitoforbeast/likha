<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * Spec 372 (372k review C, 372l S1/S2): the freeze is enforced and checked. Before `--freeze-mark`, the RDS admin revokes
 * INSERT, UPDATE and DELETE on the source company's schema from the app user and every other user that writes there
 * (an owner step, docs/specs/372-company-data-move.result.md, 372l). Likha's RDS has performance_schema off and GTIDs
 * off, so no counter can tell a write happened: the move checks that none can happen.
 *
 * - **write access** (deciding, MySQL): SHOW GRANTS FOR CURRENT_USER() must give no INSERT, UPDATE or DELETE (or ALL) on
 *   the schema, globally (less a partial revoke), on the schema, or on one of its tables; and three probes that change
 *   nothing even when allowed (UPDATE … WHERE 1 = 0, INSERT … SELECT … WHERE 1 = 0, DELETE … WHERE 1 = 0) must each be
 *   denied with 1142. Checked at `--freeze-mark` (refused while writable), at the end of a full catchup and at
 *   company:activate. Any other answer ("cannot confirm") refuses too.
 * - **tables** (secondary): per moved table max(primary key), and max(updated_at) where it is cheap (S/M, or an index
 *   starting on it). Any difference refuses; a read past the 15 s cap, at the mark or later, refuses as "cannot confirm".
 * - **gtid** (a warning only, and only when gtid_mode is ON): the GTID_SUBTRACT difference is printed. It covers the
 *   whole server (RDS's heartbeat, other databases), so it never refuses.
 *
 * Also here: the record of the last `--verify --freeze-set` (company:activate needs a clean one after the last catchup).
 */
final class Freeze
{
    /** The probes: each changes no row even when it is allowed. */
    public const PROBES = [
        'UPDATE' => 'UPDATE `users` SET `id` = `id` WHERE 1 = 0',
        'INSERT' => 'INSERT INTO `users` (`id`) SELECT `id` FROM `users` WHERE 1 = 0',
        'DELETE' => 'DELETE FROM `users` WHERE 1 = 0',
    ];

    /** MySQL: "command denied to user" (no privilege for it). */
    public const DENIED = 1142;

    private const WRITES = ['INSERT', 'UPDATE', 'DELETE'];

    /** Tests: replaces writeAccess() (SQLite has no grants). */
    public static ?\Closure $writeAccessReader = null;

    public static function key(Context $ctx): string
    {
        return Context::PROGRESS_PREFIX . $ctx->co . '.freeze_sentinel';
    }

    public static function verifyKey(Context $ctx): string
    {
        return Context::PROGRESS_PREFIX . $ctx->co . '.freeze_verify';
    }

    /**
     * @return array{gtid: ?string, locked: true, tables: array<string, array{0: ?string, 1: ?string}>}
     * @throws RuntimeException the source can still be written, or a reading cannot be trusted
     */
    public static function sentinel(Context $ctx): array
    {
        $src = $ctx->source();
        if (($why = self::access($src)) !== null) {
            throw new RuntimeException("the source user can still write to the {$ctx->co} database: $why. Revoke INSERT, UPDATE and DELETE on it first (the run order's freeze step).");
        }
        $out = ['gtid' => self::gtid($src), 'locked' => true, 'tables' => []];
        foreach (Phases::all() as $table) {
            if (Catalog::strategy($table) === 'skip' || !$src->getSchemaBuilder()->hasTable($table)) continue;
            $pk = Catalog::pk($table);
            try {
                $top = $pk === null ? $src->table($table)->count() : $src->table($table)->max($pk);
                $upd = self::updatedAt($src, $table) ? $src->table($table)->max('updated_at') : null;
            } catch (Throwable $e) {
                if (!Windows::isTimeout($e)) throw $e;
                throw new RuntimeException("cannot confirm the freeze: reading the max id / updated_at of $table ran past the source read cap (MySQL 3024); run it again.", 0, $e);
            }
            $out['tables'][$table] = [$top === null ? null : (string) $top, $upd === null ? null : (string) $upd];
        }

        return $out;
    }

    private static function access(Connection $db): ?string
    {
        return self::$writeAccessReader !== null ? (self::$writeAccessReader)($db) : self::writeAccess($db);
    }

    /** null: the source user cannot write to its schema (or not MySQL); else why it can, or why that cannot be confirmed. */
    public static function writeAccess(Connection $db): ?string
    {
        if (!in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) return null;
        try {
            $schema = (string) ($db->selectOne('SELECT DATABASE() AS d')->d ?? '');
            $lines = array_map(fn ($r) => (string) (array_values((array) $r)[0] ?? ''), $db->select('SHOW GRANTS FOR CURRENT_USER()'));
        } catch (QueryException $e) {
            return 'cannot confirm: SHOW GRANTS failed (' . ($e->errorInfo[1] ?? $e->getCode()) . ')';
        }
        if ($schema === '') return 'cannot confirm: no schema selected';
        $why = self::grantWrites($lines, $schema);
        foreach (self::PROBES as $verb => $sql) {
            try {
                // the session is READ ONLY (Context::prepareSource): for this one statement it is not, so the privilege answers
                $db->statement('SET TRANSACTION READ WRITE');
                $db->statement($sql);
                $why[] = "a $verb went through (the probe, which changes no row)";
            } catch (QueryException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
                if ($code !== self::DENIED) $why[] = "cannot confirm: the $verb probe answered $code, not " . self::DENIED . ' (denied)';
            }
        }

        return $why === [] ? null : implode('; ', $why);
    }

    /**
     * The write privileges SHOW GRANTS gives on $schema, one line each ("INSERT, UPDATE on `likha`.*"); [] when none.
     *
     * @param array<int, string> $lines
     */
    public static function grantWrites(array $lines, string $schema): array
    {
        $global = [];
        $revoked = [];
        $out = [];
        foreach ($lines as $line) {
            if (!preg_match('/^(GRANT|REVOKE)\s+(.+?)\s+ON\s+(?:(TABLE|PROCEDURE|FUNCTION)\s+)?(\S+)\s+(?:TO|FROM)\s/i', trim($line), $m)) continue;
            if (in_array(strtoupper($m[3]), ['PROCEDURE', 'FUNCTION'], true)) continue;
            $privs = self::writePrivs($m[2]);
            if ($privs === []) continue;
            [$db, $table] = self::object($m[4]);
            if ($db === '*') {
                if (strtoupper($m[1]) === 'GRANT') $global = array_unique([...$global, ...$privs]);
                continue;
            }
            if (!self::matches($db, $schema)) continue;
            if (strtoupper($m[1]) === 'REVOKE') {
                if ($table === '*') $revoked = array_unique([...$revoked, ...$privs]);
                continue;
            }
            $out[] = implode(', ', $privs) . ' on ' . $m[4];
        }
        $left = array_values(array_diff($global, $revoked));
        if ($left !== []) array_unshift($out, implode(', ', $left) . ' on *.*');

        return $out;
    }

    /** INSERT, UPDATE, DELETE named in a privilege list (ALL gives all three; column lists count). */
    private static function writePrivs(string $list): array
    {
        $parts = preg_split('/,(?![^(]*\))/', $list) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $name = strtoupper(trim(preg_replace('/\(.*\)/s', '', $p)));
            if ($name === 'ALL' || $name === 'ALL PRIVILEGES') return self::WRITES;
            if (in_array($name, self::WRITES, true)) $out[] = $name;
        }

        return array_values(array_unique($out));
    }

    /** `db`.`table` / `db`.* / *.* → [db pattern, table] (db '*' = global). */
    private static function object(string $o): array
    {
        if ($o === '*' || $o === '*.*') return ['*', '*'];
        if (!preg_match('/^(`(?:[^`]|``)+`|[^.`]+)\.(`(?:[^`]|``)+`|\*|[^.`]+)$/', $o, $m)) return ['*', '*']; // unreadable: as global, so it refuses
        $unq = fn (string $s) => str_starts_with($s, '`') ? str_replace('``', '`', substr($s, 1, -1)) : $s;

        return [$unq($m[1]), $unq($m[2])];
    }

    /** A schema-level grant's name is a LIKE pattern (`%`, `_`; `\_` is a literal underscore). */
    private static function matches(string $pattern, string $schema): bool
    {
        $re = '';
        for ($i = 0, $n = strlen($pattern); $i < $n; $i++) {
            $c = $pattern[$i];
            if ($c === '\\' && $i + 1 < $n) $re .= preg_quote($pattern[++$i], '/');
            elseif ($c === '%') $re .= '.*';
            elseif ($c === '_') $re .= '.';
            else $re .= preg_quote($c, '/');
        }

        return preg_match('/^' . $re . '$/i', $schema) === 1;
    }

    /** The source server's executed GTID set when gtid_mode is ON; else null (Likha's RDS: OFF_PERMISSIVE). */
    public static function gtid(Connection $db): ?string
    {
        if (!in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) return null;
        try {
            $r = $db->selectOne('SELECT @@GLOBAL.gtid_mode AS m, @@GLOBAL.gtid_executed AS v');
        } catch (Throwable) {
            return null;
        }
        if (strtoupper((string) ($r->m ?? '')) !== 'ON') return null;
        $v = trim((string) ($r->v ?? ''));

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
     * What moved between two sentinels, one line each; empty: the freeze holds. A line starting "cannot confirm": no
     * evidence either way, refused all the same.
     *
     * @return array<int, string>
     */
    public static function leaks(array $before, array $now): array
    {
        $out = [];
        if (empty($before['locked'])) $out[] = 'cannot confirm: the freeze mark was taken without the write-access check (before 372l); run --freeze-mark again';
        foreach ($before['tables'] ?? [] as $table => [$top, $upd]) {
            if ($top === 'timeout' || $upd === 'timeout') {
                $out[] = "cannot confirm: $table was not read at the freeze mark (past the read cap)";
                continue;
            }
            if (!array_key_exists($table, $now['tables'] ?? [])) {
                $out[] = "cannot confirm: $table was not read again";
                continue;
            }
            [$top2, $upd2] = $now['tables'][$table];
            if ((string) $top !== (string) $top2) $out[] = "$table: max id $top, now $top2";
            if ((string) $upd !== (string) $upd2) $out[] = "$table: max updated_at $upd, now $upd2";
        }

        return $out;
    }

    /** The GTIDs the source server executed since the mark (a warning: RDS and other databases write there too). */
    public static function gtidWarning(Connection $db, ?string $before, ?string $now): ?string
    {
        if ($before === null || $now === null || $before === $now) return null;
        try {
            $d = (string) ($db->selectOne('SELECT GTID_SUBTRACT(?, ?) AS d', [$now, $before])->d ?? '');
        } catch (Throwable) {
            $d = '(GTID_SUBTRACT unreadable)';
        }

        return $d === '' ? null : "warning: the source server executed transactions since the freeze mark (GTID $d); not refused: "
            . 'they may be RDS\'s own (mysql.rds_heartbeat2) or another database\'s. The revoked write access decides.';
    }

    /** --freeze-mark: the sentinel, or the refusal (writable, or "cannot confirm"). */
    public static function record(Context $ctx): void
    {
        (new Writer($ctx))->setting(self::key($ctx), json_encode(self::sentinel($ctx)));
    }

    /** @return array{refusal: ?string, warnings: array<int, string>} */
    public static function check(Context $ctx): array
    {
        $raw = $ctx->target()->table('app_settings')->where('key', self::key($ctx))->value('value');
        $before = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($before)) {
            return ['refusal' => "no freeze sentinel for {$ctx->co}: run company:move --from={$ctx->co} --freeze-mark again, then --phase=catchup.", 'warnings' => []];
        }
        try {
            $now = self::sentinel($ctx);
        } catch (RuntimeException $e) {
            return ['refusal' => $e->getMessage(), 'warnings' => []];
        }
        $warnings = array_values(array_filter([self::gtidWarning($ctx->source(), $before['gtid'] ?? null, $now['gtid'])]));
        $leaks = self::leaks($before, $now);
        if ($leaks === []) return ['refusal' => null, 'warnings' => $warnings];
        $unsure = array_filter($leaks, fn ($l) => str_starts_with($l, 'cannot confirm')) !== [];
        $head = $unsure ? "the freeze of {$ctx->co} cannot be confirmed: " : "the freeze of {$ctx->co} leaked, the source changed after the freeze mark: ";

        return ['refusal' => $head . implode('; ', array_slice($leaks, 0, 10))
            . (count($leaks) > 10 ? ' (and ' . (count($leaks) - 10) . ' more)' : '')
            . '. Stop what writes there, run --freeze-mark again, then --phase=catchup and --verify --freeze-set.', 'warnings' => $warnings];
    }

    /** null: the freeze holds; else the refusal. */
    public static function refusal(Context $ctx): ?string
    {
        return self::check($ctx)['refusal'];
    }
}

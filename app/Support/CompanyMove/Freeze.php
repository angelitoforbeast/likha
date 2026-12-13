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
 * - **write access** (deciding, MySQL), checked at `--freeze-mark` (refused while writable), at the end of a full catchup
 *   and at company:activate:
 *   - SHOW GRANTS FOR CURRENT_USER() gives none of WRITES (INSERT, UPDATE, DELETE, DROP, ALTER, CREATE, INDEX, CREATE
 *     VIEW, EXECUTE, TRIGGER, EVENT, CREATE ROUTINE, ALTER ROUTINE, LOCK TABLES, CREATE TEMPORARY TABLES, or ALL) on the schema: globally (less a partial revoke), on the schema, on a table or a column.
 *     A grant line this check does not read (a role grant, an unknown form) refuses; so does an active role.
 *   - No other session of this account is open (372m F1): a schema-level REVOKE does not reach a session that is
 *     already open, so one opened before it keeps writing. The admin kills them (mysql.rds_kill).
 *   - No SQL SECURITY DEFINER routine and no enabled event in the schema (F3): they write with their definer's rights;
 *     and @@global.event_scheduler is OFF (or DISABLED): an event in another schema runs with its definer's rights too.
 *   - Three probes that change nothing even when allowed (UPDATE … WHERE 1 = 0, INSERT … SELECT … WHERE 1 = 0,
 *     DELETE … WHERE 1 = 0) are each denied with 1142. Any other answer ("cannot confirm") refuses too.
 * - **tables** (secondary): per moved table max(primary key), and max(updated_at) where it is cheap (S/M, or an index
 *   starting on it). Any difference refuses. A read past the 15 s cap is a warning only (372m F8): the write access
 *   above is confirmed before it is read.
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

    /**
     * The privileges that change the schema's data or what runs there (372m F4; 372n: what ALL PRIVILEGES leaves after
     * a 9-privilege revoke). The freeze leaves SELECT and SHOW VIEW, which read only.
     */
    public const WRITES = ['INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'CREATE', 'INDEX', 'CREATE VIEW', 'EXECUTE',
        'TRIGGER', 'EVENT', 'CREATE ROUTINE', 'ALTER ROUTINE', 'LOCK TABLES', 'CREATE TEMPORARY TABLES'];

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
     * @return array{gtid: ?string, locked: true, tables: array<string, array{0: ?string, 1: ?string}>} a read past the cap: 'timeout'
     * @throws RuntimeException the source can still be written
     */
    public static function sentinel(Context $ctx): array
    {
        $src = $ctx->source();
        if (($why = self::access($src)) !== null) {
            throw new RuntimeException("the source user can still write to the {$ctx->co} database: $why. Follow the freeze step of the run order (docs/specs/372-company-data-move.result.md, the latest \"freeze step\"), then mark again.");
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
                $out['tables'][$table] = ['timeout', 'timeout'];
                continue;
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
        try {
            $role = $db->selectOne('SELECT CURRENT_ROLE() AS r')->r ?? null;
            if ($role !== null && !in_array(strtoupper((string) $role), ['NONE', ''], true)) $why[] = "cannot confirm: a role is active ($role); its grants are not read here";
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1305) $why[] = 'cannot confirm: CURRENT_ROLE() failed (' . ($e->errorInfo[1] ?? $e->getCode()) . ')';
        }
        try {
            // F1: a REVOKE does not reach a session already open; the ids, hosts and commands only, never the SQL text
            $others = $db->select("SELECT ID AS id, HOST AS host, COMMAND AS command FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AND ID <> CONNECTION_ID() ORDER BY ID");
            if ($others !== []) {
                $why[] = count($others) . ' other session(s) of this account are open (opened before the REVOKE they keep writing; kill them with mysql.rds_kill): '
                    . implode(', ', array_map(fn ($p) => "id {$p->id} from {$p->host} ({$p->command})", array_slice($others, 0, 20)))
                    . (count($others) > 20 ? ' and ' . (count($others) - 20) . ' more' : '');
            }
            // F3: what runs with its definer's rights
            $routines = array_map(fn ($r) => $r->n, $db->select("SELECT ROUTINE_NAME AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND SECURITY_TYPE = 'DEFINER' ORDER BY ROUTINE_NAME"));
            if ($routines !== []) $why[] = 'SQL SECURITY DEFINER routine(s) in the schema (they write with their definer\'s rights): ' . implode(', ', $routines);
            $events = array_map(fn ($r) => $r->n, $db->select("SELECT EVENT_NAME AS n FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() AND STATUS = 'ENABLED' ORDER BY EVENT_NAME"));
            if ($events !== []) $why[] = 'enabled event(s) in the schema (disable them in the freeze step): ' . implode(', ', $events);
            // 372n N2: an event in any schema runs as its definer (the admin's rights reach this schema): the scheduler is off
            $sched = strtoupper((string) ($db->selectOne('SELECT @@global.event_scheduler AS e')->e ?? ''));
            if (!in_array($sched, ['OFF', 'DISABLED'], true)) $why[] = 'the event scheduler is ' . ($sched === '' ? 'unreadable' : $sched) . ' (turn event_scheduler OFF in the freeze step)';
        } catch (QueryException $e) {
            $why[] = 'cannot confirm: information_schema failed (' . ($e->errorInfo[1] ?? $e->getCode()) . ')';
        }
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
            if (trim($line) === '') continue;
            if (!preg_match('/^(GRANT|REVOKE)\s+(.+?)\s+ON\s+(?:(TABLE|PROCEDURE|FUNCTION)\s+)?(\S+)\s+(?:TO|FROM)\s/i', trim($line), $m)) {
                // a role grant (GRANT `r`@`%` TO ...) or a form this reading does not know: no evidence, refused (F5)
                $out[] = 'cannot confirm: a grant line this check does not read: ' . trim($line);
                continue;
            }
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

    /** The WRITES named in a privilege list (ALL gives every one; column lists count). */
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
            if (!array_key_exists($table, $now['tables'] ?? [])) {
                $out[] = "cannot confirm: $table was not read again";
                continue;
            }
            [$top2, $upd2] = $now['tables'][$table];
            if (in_array('timeout', [$top, $upd, $top2, $upd2], true)) continue; // F8: a warning (timeouts()), not a leak
            if ((string) $top !== (string) $top2) $out[] = "$table: max id $top, now $top2";
            if ((string) $upd !== (string) $upd2) $out[] = "$table: max updated_at $upd, now $upd2";
        }

        return $out;
    }

    /** F8: the tables whose secondary reading ran past the cap, one warning line each. */
    public static function timeouts(array ...$sentinels): array
    {
        $out = [];
        foreach ($sentinels as $i => $s) {
            foreach ($s['tables'] ?? [] as $table => $v) {
                if (in_array('timeout', $v, true)) $out[$table] = "warning: $table's max id / updated_at ran past the source read cap "
                    . ($i === 0 ? 'at the freeze mark' : 'now') . '; not compared (the revoked write access decides)';
            }
        }

        return array_values($out);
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

    /**
     * --freeze-mark: the sentinel, or the refusal (writable, or "cannot confirm").
     *
     * @return array<int, string> warnings (F8: a table read past the cap)
     */
    public static function record(Context $ctx): array
    {
        $s = self::sentinel($ctx);
        (new Writer($ctx))->setting(self::key($ctx), json_encode($s));

        return self::timeouts($s);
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
        $warnings = [...array_filter([self::gtidWarning($ctx->source(), $before['gtid'] ?? null, $now['gtid'])]), ...self::timeouts($before, $now)];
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

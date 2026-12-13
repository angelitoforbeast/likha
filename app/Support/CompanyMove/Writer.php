<?php

namespace App\Support\CompanyMove;

use App\Support\Company;
use RuntimeException;

/**
 * Spec 372 S-372.F: every write of the move goes through here, and here only. A copied row's id must lie in its table's
 * moved range; an update or delete touches only moved ids; a setting or page row is one of the keys the plan lists.
 * Anything else throws before the database is touched.
 */
class Writer
{
    public function __construct(private Context $ctx)
    {
    }

    /** @param array<int, array<string, mixed>> $rows already mapped */
    public function insert(string $table, array $rows): void
    {
        if ($rows === []) return;
        $pk = Catalog::pk($table);
        if ($pk === null) throw new RuntimeException("Refused: $table has no id to check; it is written by its own rule.");
        foreach ($rows as $r) $this->assertMoved($table, $r[$pk] ?? null);
        $cols = $this->ctx->writable($table);
        $clean = array_map(fn ($r) => array_intersect_key($r, array_flip($cols)), $rows);
        $per = max(1, min(500, intdiv(30000, max(1, count($cols)))));
        foreach (array_chunk($clean, $per) as $chunk) $this->ctx->target()->table($table)->insert($chunk);
    }

    public function update(string $table, int $id, array $values): void
    {
        $this->assertMoved($table, $id);
        $pk = Catalog::pk($table) ?? 'id';
        unset($values[$pk]);
        $values = array_intersect_key($values, array_flip($this->ctx->writable($table)));
        if ($values !== []) $this->ctx->target()->table($table)->where($pk, $id)->update($values);
    }

    /** @param array<int, int> $ids */
    public function delete(string $table, array $ids): int
    {
        foreach ($ids as $id) $this->assertMoved($table, $id);
        $pk = Catalog::pk($table) ?? 'id';
        $n = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $n += $this->ctx->target()->table($table)->whereIn($pk, $chunk)->delete();
            // a moved order that is gone takes its company row with it (spec 368c-5; OrderPages::deleteAll does the same)
            if ($table === 'macro_output') $this->ctx->target()->table(OrderRows::TABLE)->whereIn('macro_output_id', $chunk)->delete();
        }

        return $n;
    }

    /**
     * The macro_output_pages rows of moved orders (OrderRows): only ids in macro_output's moved range, only the moved
     * company. Plain inserts (OrderRows leaves out the orders that already have a row).
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function orderPages(array $rows): void
    {
        foreach ($rows as $r) {
            if (!$this->ctx->inRange('macro_output', $r['macro_output_id'] ?? null) || ($r['host_scope'] ?? null) !== $this->ctx->co) {
                throw new RuntimeException('Refused: a macro_output_pages row that is not of a moved order of ' . $this->ctx->co . '.');
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) $this->ctx->target()->table(OrderRows::TABLE)->insert($chunk);
    }

    /** A pivot row (model_has_roles, model_has_permissions, role_has_permissions) of a moved user or a moved role. */
    public function pivot(string $table, array $row): void
    {
        $ok = match ($table) {
            'model_has_roles', 'model_has_permissions' => $this->ctx->inRange('users', $row['model_id'] ?? null),
            'role_has_permissions' => $this->ctx->inRange('roles', $row['role_id'] ?? null),
            default => false,
        };
        if (!$ok) throw new RuntimeException("Refused: a $table row that is not of a moved user or role.");
        if (!$this->ctx->target()->table($table)->where($row)->exists()) $this->ctx->target()->table($table)->insert($row);
    }

    /**
     * An app_settings value. $mode: `own` (a key of the moved company or of the move: overwritten), `absent` (any key,
     * written only when the target has no such key), `union` (a list setting: ids added, none removed).
     */
    public function setting(string $key, ?string $value, string $mode = 'own'): void
    {
        $t = $this->ctx->target()->table('app_settings');
        if ($mode === 'absent') {
            if (!$t->clone()->where('key', $key)->exists()) $t->insert(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        if ($mode === 'union') {
            if (!in_array($key, Specials::UNION_KEYS, true)) throw new RuntimeException("Refused: $key is not a list setting.");
        } elseif (!$this->ownKey($key)) {
            throw new RuntimeException("Refused: the move does not write app_settings $key.");
        }
        $now = now();
        if ($t->clone()->where('key', $key)->exists()) $t->clone()->where('key', $key)->update(['value' => $value, 'updated_at' => $now]);
        else $t->insert(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
    }

    /**
     * The company row of a moved page (page_settings site/company = the moved company). $retag (a name assigned to the
     * moved company, AssignedPages): an active row of the target's own company, for any spelling of the name, is set to
     * the moved company instead of refused; a row of a third company still refuses.
     */
    public function pageCompany(string $page, bool $retag = false): void
    {
        if ($retag) {
            $rows = $this->ctx->target()->table('page_settings')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)
                ->get(['id', 'page_name', 'value'])->filter(fn ($r) => Company::pageKey($r->page_name) === Company::pageKey($page));
            foreach ($rows as $r) {
                $v = mb_strtolower(trim((string) $r->value));
                if ($v === $this->ctx->co) continue;
                if ($v !== Company::default()) throw new RuntimeException("Refused: page $page belongs to $v, not to " . Company::default() . '.');
                $this->ctx->target()->table('page_settings')->where('id', $r->id)->update(['value' => $this->ctx->co, 'source' => 'company-move', 'updated_at' => now()]);
            }
            if ($rows->isNotEmpty()) return;
        }
        $q = $this->ctx->target()->table('page_settings')->where('page_name', $page)->where('provider', Company::PROVIDER)->where('key', Company::KEY);
        if ($q->clone()->where('active', true)->exists()) {
            if ($q->clone()->where('active', true)->value('value') !== $this->ctx->co) throw new RuntimeException("Refused: page $page already belongs to another company.");

            return;
        }
        $this->ctx->target()->table('page_settings')->insert(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY,
            'value' => $this->ctx->co, 'is_secret' => false, 'active' => true, 'source' => 'company-move', 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Ids from here on start above the moved range (plan 2.3). On MySQL this is DDL (ALTER TABLE), and MySQL commits the
     * open transaction on any DDL: the caller's commit would then fail ("There is no active transaction") with its
     * writes already committed one by one. So it is refused inside a transaction, on every driver.
     */
    public function reserve(string $table, int $top): void
    {
        $db = $this->ctx->target();
        if ($db->transactionLevel() > 0) {
            throw new RuntimeException("Refused: the id reservation of $table is DDL (ALTER TABLE) and must not run inside a transaction.");
        }
        if ($db->getDriverName() === 'mysql') {
            self::reserveMysql($db, $table, $top);

            return;
        }
        if ($db->getDriverName() === 'sqlite') {
            $seq = $db->table('sqlite_sequence')->where('name', $table)->value('seq');
            if ($seq === null) $db->table('sqlite_sequence')->insert(['name' => $table, 'seq' => $top]);
            elseif ((int) $seq < $top) $db->table('sqlite_sequence')->where('name', $table)->update(['seq' => $top]);
        }
    }

    /**
     * Tries of the reservation's ALTER when it waits on a table lock: each waits at most RESERVE_LOCK_WAIT s, so the
     * statements queued behind the ALTER's metadata lock wait at most that long too (372k: 1 s, 8 tries, RESERVE_PAUSE_MS apart).
     */
    public const RESERVE_TRIES = 8;

    public const RESERVE_LOCK_WAIT = 1;

    public const RESERVE_PAUSE_MS = 500;

    /** Set by tests: the pause between tries of the reservation. */
    public static ?\Closure $sleeper = null;

    public static function reserveSql(string $table, int $top): string
    {
        // in place and without a table lock (MySQL 8: AUTO_INCREMENT changes only the table's metadata)
        return 'ALTER TABLE `' . str_replace('`', '``', $table) . '` AUTO_INCREMENT = ' . ($top + 1) . ', ALGORITHM=INPLACE, LOCK=NONE';
    }

    /**
     * MySQL: the ALTER with a short lock_wait_timeout (RESERVE_LOCK_WAIT s) on this session, tried again RESERVE_PAUSE_MS
     * later when it waits on the table's metadata lock (a long read or write holding it), RESERVE_TRIES times in all,
     * then the run stops. The session's own timeout is put back after each try.
     */
    public static function reserveMysql(\Illuminate\Database\Connection $db, string $table, int $top): void
    {
        for ($try = 1; ; $try++) {
            $before = (int) ($db->selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
            $db->statement('SET SESSION lock_wait_timeout = ' . self::RESERVE_LOCK_WAIT);
            try {
                $db->statement(self::reserveSql($table, $top));

                return;
            } catch (\Illuminate\Database\QueryException $e) {
                if (($e->errorInfo[1] ?? null) !== 1205 || $try >= self::RESERVE_TRIES) {
                    throw new RuntimeException("Stopped: the id reservation of $table " . (($e->errorInfo[1] ?? null) === 1205
                        ? 'kept waiting on the table lock (' . self::RESERVE_TRIES . ' tries)' : 'failed (SQLSTATE ' . ($e->errorInfo[0] ?? '?') . ', code ' . ($e->errorInfo[1] ?? '?') . ')')
                        . '; run the same command again later.');
                }
            } finally {
                $db->statement('SET SESSION lock_wait_timeout = ' . $before);
            }
            $pause = self::RESERVE_PAUSE_MS;
            self::$sleeper ? (self::$sleeper)($pause) : usleep($pause * 1000);
        }
    }
    private function assertMoved(string $table, mixed $id): void
    {
        if (!$this->ctx->inRange($table, $id)) throw new RuntimeException("Refused: $table id " . var_export($id, true) . ' is outside the moved range.');
    }

    private function ownKey(string $key): bool
    {
        $co = $this->ctx->co;
        if (str_starts_with($key, Context::PROGRESS_PREFIX . $co . '.')) return true;
        if (str_starts_with($key, 'company.' . $co . '.')) return true;
        foreach ([Company::USER_PREFIX, 'supply.access.user.', 'meta_ads.connection.'] as $p) {
            if (str_starts_with($key, $p) && preg_match('/^(\d+)/', substr($key, strlen($p)), $m)) return $this->ctx->inRange('users', (int) $m[1]);
        }

        return false;
    }
}

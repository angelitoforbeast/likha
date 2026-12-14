<?php

namespace App\Support\CompanyMove;

use App\Support\Company;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Spec 372: one move of company $co from the `source` connection into the default (target) connection.
 * Holds the offset, the per-table progress (app_settings `company_move.<co>.<table>` on the target), the maps of the
 * shared tables and the source app key.
 */
class Context
{
    public const PROGRESS_PREFIX = 'company_move.';

    /** @var array<string, array<int, int>> */
    private array $maps = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $progress = [];

    /** @var array<string, array<int, string>> */
    private array $columns = [];

    public readonly int $offset;

    public function __construct(public readonly string $co, ?int $offset = null)
    {
        $this->startedAt = now()->format(self::STOP_FORMAT);
        $this->offset = $offset ?? (int) config('company_move.offset');
        if ($this->offset < 1) throw new RuntimeException('The offset must be above 0.');
        if (!Company::valid($co)) throw new RuntimeException('Unknown company ' . $co . '.');
        if (Company::isDefault($co)) throw new RuntimeException('Company ' . $co . ' is this server\'s own company: nothing to move.');
    }

    public function source(): Connection
    {
        $db = DB::connection((string) config('company_move.source_connection', 'source'));
        if ($db->getDriverName() === 'mysql') {
            self::$hooked ??= new \WeakMap();
            if (!isset(self::$hooked[$db])) {
                self::$hooked[$db] = true;
                self::hookSource($db);
            }
            self::prepareSource($db);
        }

        return $db;
    }

    /** @var \WeakMap<Connection, true>|null */
    private static ?\WeakMap $hooked = null;

    /**
     * A new source PDO gets the session settings again: before every query (beforeExecuting), and right after a
     * reconnect. Laravel's retry after a lost connection (tryAgainIfCausedByLostConnection) reconnects and runs the query
     * again without the beforeExecuting callbacks, so the reconnector is wrapped too (372k minor).
     */
    public static function hookSource(Connection $db): void
    {
        $db->beforeExecuting(fn () => self::prepareSource($db));
        $previous = (fn () => $this->reconnector)->call($db);
        $db->setReconnector(function (Connection $c) use ($previous) {
            $out = is_callable($previous) ? $previous($c) : null;
            self::prepareSource($c);

            return $out;
        });
    }

    /** @var \WeakMap<\PDO, true>|null the source PDOs that have the session settings */
    private static ?\WeakMap $prepared = null;

    /** Source sessions set up (tests: a reconnect sets the new session up again). */
    public static int $sourceSessions = 0;

    /**
     * Never a write on the source, and no read longer than the cap (bounded reads on a live database), on every source
     * session: per PDO object (a WeakMap, so a new PDO is never taken for an old one with the same object id). Run on the
     * PDO itself, so the beforeExecuting hook does not call itself.
     */
    public static function prepareSource(Connection $db): void
    {
        $pdo = $db->getPdo();
        // after disconnect() there is no PDO until the reconnect, which the wrapped reconnector sets up (372q review)
        if (!$pdo instanceof \PDO) return;
        self::$prepared ??= new \WeakMap();
        if (isset(self::$prepared[$pdo])) return;
        self::$prepared[$pdo] = true;
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->exec('SET SESSION max_execution_time = ' . (int) config('company_move.source_read_ms', 15000));
        self::$sourceSessions++;
    }

    /** A phase run past the guard (--target-is-copy or --confirm-live): only then may a run save its own work keys (scan cache). */
    public bool $writes = false;

    /** Target reads capped like the source's (spec 372 review 5): set by cappedTarget() around a scan. */
    public int $targetCapped = 0;

    /**
     * Runs $fn with the target session's SELECTs capped at the source read cap (MySQL max_execution_time; a 3024 makes
     * Windows read smaller windows), then puts the session's own value back. Only for read-only scans of the target.
     */
    public function cappedTarget(\Closure $fn): mixed
    {
        $db = $this->target();
        $this->targetCapped++;
        if ($db->getDriverName() !== 'mysql') return $fn();
        $before = (int) ($db->selectOne('SELECT @@SESSION.max_execution_time AS v')->v ?? 0);
        $db->statement('SET SESSION max_execution_time = ' . (int) config('company_move.source_read_ms', 15000));
        try {
            return $fn();
        } finally {
            $db->statement('SET SESSION max_execution_time = ' . $before);
        }
    }

    /** @var array<string, int> run locks held in this process (drivers without GET_LOCK): name => the holding Context */
    private static array $localLocks = [];

    /** @var array<int, string> the lock names this run holds (lock()) */
    private array $lockNames = [];

    /** @var array<int, string> the lock names whose being in use refuses this run (the other side) */
    private array $otherLocks = [];

    /** The lock name that refused lock() (in use), for the refusal message. */
    public ?string $busyLock = null;

    /** The company lock, or (372p) a history worker's lock on one table. MySQL lock names are at most 64 characters. */
    public function lockName(?string $table = null): string
    {
        $name = 'company_move.' . $this->co;
        if ($table === null) return $name;
        $name .= '.t.' . $table;

        return strlen($name) <= 64 ? $name : substr($name, 0, 47) . '.' . substr(sha1($table), 0, 16);
    }

    /**
     * One company:move run at a time per company (spec 372 review 12): MySQL GET_LOCK on the target session (released
     * when the session ends, so a killed run never leaves it held); in-process on other drivers (tests).
     *
     * 372p: a history worker (--phase=history --table=...) takes a lock per table (company_move.<co>.t.<table>) and is
     * refused while the company lock is in use; every other run takes the company lock and is refused while any table
     * lock is in use. Each run takes its own lock(s) before it looks at the other side, so of two racing runs at least one
     * sees the other. Refused: the locks taken here are released again, and busyLock names the one in use.
     *
     * @param array<int, string> $tables empty: the company lock; else the table locks of a history worker
     */
    public function lock(array $tables = []): bool
    {
        $this->busyLock = null;
        if ($tables === []) {
            $own = [$this->lockName()];
            $others = array_map(fn ($t) => $this->lockName($t), array_keys(Catalog::tables()));
        } else {
            $own = array_values(array_unique(array_map(fn ($t) => $this->lockName($t), $tables)));
            sort($own);
            $others = [$this->lockName()];
        }
        $taken = [];
        foreach ($own as $name) {
            if (!$this->take($name)) {
                $this->busyLock = $name;
                foreach ($taken as $t) $this->release($t);

                return $this->locked = false;
            }
            $taken[] = $name;
        }
        if (($busy = $this->usedLock($others)) !== null) {
            $this->busyLock = $busy;
            foreach ($taken as $t) $this->release($t);

            return $this->locked = false;
        }
        $this->lockNames = $own;
        $this->otherLocks = $others;

        return $this->locked = true;
    }

    /** Whether this run took the lock (lock() returned true). */
    private bool $locked = false;

    private function take(string $name, ?Connection $db = null): bool
    {
        $db ??= $this->target();
        if ($db->getDriverName() === 'mysql') return (int) ($db->selectOne('SELECT GET_LOCK(?, 0) AS v', [$name])->v ?? 0) === 1;
        if (isset(self::$localLocks[$name])) return false;
        self::$localLocks[$name] = spl_object_id($this);

        return true;
    }

    private function release(string $name): void
    {
        $db = $this->target();
        if ($db->getDriverName() === 'mysql') {
            $db->selectOne('SELECT RELEASE_LOCK(?) AS v', [$name]);

            return;
        }
        if ((self::$localLocks[$name] ?? null) === spl_object_id($this)) unset(self::$localLocks[$name]);
    }

    /**
     * The first of $names that some session holds, or null when all are free. MySQL: one query, IS_FREE_LOCK per name
     * (CONCAT_WS leaves out the NULLs of the free ones).
     *
     * @param array<int, string> $names
     */
    private function usedLock(array $names, ?Connection $db = null): ?string
    {
        if ($names === []) return null;
        $db ??= $this->target();
        if ($db->getDriverName() !== 'mysql') {
            foreach ($names as $n) {
                if (isset(self::$localLocks[$n])) return $n;
            }

            return null;
        }
        $sql = "SELECT CONCAT_WS(',', " . implode(', ', array_fill(0, count($names), 'IF(IS_FREE_LOCK(?) = 1, NULL, ?)')) . ') AS v';
        $bindings = [];
        foreach ($names as $n) array_push($bindings, $n, $n);
        $v = (string) ($db->selectOne($sql, $bindings)->v ?? '');

        return $v === '' ? null : explode(',', $v)[0];
    }

    /**
     * Per batch (Copier::checkStop): the run still holds every lock it took. After a target reconnect the new session does
     * not hold them (GET_LOCK is per session): each is taken again when free, and then the other side is checked again (a
     * run of the other kind may have started in the gap); else the run stops (372k minor, 372p). The same on SQLite.
     */
    public function keepLock(?Connection $db = null): void
    {
        if (!$this->locked) return;
        $db ??= $this->target();
        $mysql = $db->getDriverName() === 'mysql';
        $retaken = false;
        foreach ($this->lockNames as $name) {
            if ($mysql) {
                $r = $db->selectOne('SELECT IS_USED_LOCK(?) AS o, CONNECTION_ID() AS c', [$name]);
                if ($r !== null && $r->o !== null && (string) $r->o === (string) $r->c) continue;
                $free = ($r->o ?? null) === null;
            } else {
                $holder = self::$localLocks[$name] ?? null;
                if ($holder === spl_object_id($this)) continue;
                $free = $holder === null;
            }
            if ($free && $this->take($name, $db)) {
                $retaken = true;
                continue;
            }
            throw new \RuntimeException("Stopped: the run lock $name was lost (target reconnect) and another session holds it.");
        }
        if ($retaken && ($busy = $this->usedLock($this->otherLocks, $db)) !== null) {
            throw new \RuntimeException("Stopped: the run lock was lost (target reconnect) and another company:move run took $busy meanwhile.");
        }
    }

    public function unlock(): void
    {
        $this->locked = false;
        foreach ($this->lockNames as $name) $this->release($name);
        $this->lockNames = $this->otherLocks = [];
    }

    /**
     * 372p: when this run started (microseconds). --stop writes its time; a run stops only for a stop written after its
     * own start, so a worker started after a --stop neither obeys it nor clears it for the workers before it.
     */
    public readonly string $startedAt;

    public const STOP_FORMAT = 'Y-m-d H:i:s.u';

    /** Whether the stop flag (company_move.<co>.stop) asks this run to stop. Older values ('0', '1') ask nothing. */
    public function stopRequested(?string $value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $value)) return false;
        if ($this->ignoredStop !== null && $value === $this->ignoredStop) return false;

        return strcmp($value, $this->startedAt) > 0;
    }

    /** 372p review C2: a stop time later than this run's start clock, found when the run started: ignored by this run. */
    private ?string $ignoredStop = null;

    /**
     * 372p review C2: at the start of a run, a stop time in the future (a host with a fast clock, or edited by hand) would
     * stop every new run; this run ignores that value (a --stop written after it, with a real time, still stops it).
     * Returns the ignored value, or null.
     */
    public function ignoreFutureStop(?string $value): ?string
    {
        if (!$this->stopRequested($value) || strcmp((string) $value, now()->format(self::STOP_FORMAT)) <= 0) return null;

        return $this->ignoredStop = $value;
    }

    public function target(): Connection
    {
        $db = DB::connection();
        if ($this->zeroDates && in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            self::$targetHooked ??= new \WeakMap();
            if (!isset(self::$targetHooked[$db])) {
                self::$targetHooked[$db] = true;
                self::hookTarget($db);
            }
            self::prepareTarget($db);
        }

        return $db;
    }

    /**
     * 372q: the phases that write (CompanyMove::runPhase) copy zero dates exactly: on the target session only, sql_mode is
     * the session's own minus NO_ZERO_DATE and NO_ZERO_IN_DATE (STRICT_* and the rest kept). Set on every target session
     * of this run: before every query (a new PDO is set up once) and right after a reconnect. The global mode and the
     * app's other processes are never touched; the source only reads (zero dates come back as strings).
     */
    public function allowZeroDates(): void
    {
        $this->zeroDates = true;
        $this->target();
    }

    private bool $zeroDates = false;

    /** @var \WeakMap<Connection, true>|null */
    private static ?\WeakMap $targetHooked = null;

    /** @var \WeakMap<\PDO, true>|null the target PDOs whose sql_mode allows zero dates */
    private static ?\WeakMap $targetPrepared = null;

    public static function hookTarget(Connection $db): void
    {
        $db->beforeExecuting(fn () => self::prepareTarget($db));
        $previous = (fn () => $this->reconnector)->call($db);
        $db->setReconnector(function (Connection $c) use ($previous) {
            $out = is_callable($previous) ? $previous($c) : null;
            self::prepareTarget($c);

            return $out;
        });
    }

    /** The modes 372q takes out of the target session's sql_mode. */
    public const ZERO_DATE_MODES = ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE'];

    public static function prepareTarget(Connection $db): void
    {
        $pdo = $db->getPdo();
        // after disconnect() there is no PDO until the reconnect, which the wrapped reconnector sets up (372q review)
        if (!$pdo instanceof \PDO) return;
        self::$targetPrepared ??= new \WeakMap();
        if (isset(self::$targetPrepared[$pdo])) return;
        self::$targetPrepared[$pdo] = true; // first: the two statements below pass through beforeExecuting too
        $mode = (string) ($db->selectOne('SELECT @@SESSION.sql_mode AS m', [], false)->m ?? '');
        $all = array_values(array_filter(array_map('trim', explode(',', $mode)), fn ($m) => $m !== ''));
        $keep = array_values(array_filter($all, fn ($m) => !in_array(strtoupper($m), self::ZERO_DATE_MODES, true)));
        if ($keep !== $all) $db->statement('SET SESSION sql_mode = ?', [implode(',', $keep)]);
    }

    /** True when source and target are the same database (the tool then refuses). */
    public function sameDatabase(): bool
    {
        $s = $this->source()->getConfig();
        $t = $this->target()->getConfig();
        $norm = function (array $c) {
            $db = (string) ($c['database'] ?? '');
            if (($c['driver'] ?? '') === 'sqlite' && $db !== ':memory:' && is_file($db)) $db = (string) realpath($db);

            return [$c['driver'] ?? '', strtolower((string) ($c['host'] ?? '')), (string) ($c['port'] ?? ''), $db];
        };

        return $norm($s) === $norm($t);
    }

    // ---- ids -------------------------------------------------------------------------------------------------------

    /** The target id of a source id of $table: through the map for shared tables, else + offset. 0 and null stay. */
    public function id(string $table, mixed $v): mixed
    {
        if ($v === null || $v === '' || (int) $v === 0) return $v;
        if (Catalog::mapped($table)) return $this->map($table)[(int) $v] ?? ((int) $v + $this->offset);

        return (int) $v + $this->offset;
    }

    /** [source id => target id] of a shared table (computed from both databases; the same on every run). */
    public function map(string $table): array
    {
        return $this->maps[$table] ??= Maps::build($table, $this);
    }

    public function forgetMaps(): void
    {
        $this->maps = [];
    }

    /** The moved ids of $table: [offset + 1, top]. Before the copy reserved them, top = offset + the source's max id. */
    public function range(string $table): array
    {
        $p = $this->progress($table);
        $top = $p['top'] ?? null;
        if ($top === null) {
            $pk = Catalog::pk($table) ?? 'id';
            $top = $this->offset + (int) $this->source()->table($table)->max($pk);
        }

        return [$this->offset + 1, (int) $top];
    }

    public function inRange(string $table, mixed $id): bool
    {
        [$lo, $hi] = $this->range($table);

        return $id !== null && (int) $id >= $lo && (int) $id <= $hi;
    }

    /** A target query on $table without the moved rows (the target's own rows). */
    public function own(string $table): \Illuminate\Database\Query\Builder
    {
        $pk = Catalog::pk($table) ?? 'id';
        [$lo, $hi] = $this->range($table);

        return $this->target()->table($table)->where(fn ($q) => $q->where($pk, '<', $lo)->orWhere($pk, '>', $hi));
    }

    /**
     * The target's highest own id of $table (outside the moved range), 0 when it has none. Two reads from the end of the
     * primary key, not own()->max(): MySQL walks the whole key for a MAX under an OR (the target is live production).
     */
    public function ownMax(string $table): int
    {
        $pk = Catalog::pk($table) ?? 'id';
        [$lo, $hi] = $this->range($table);
        $above = $this->target()->table($table)->where($pk, '>', $hi)->max($pk);

        return (int) ($above ?? $this->target()->table($table)->where($pk, '<', $lo)->max($pk));
    }

    // ---- progress ----------------------------------------------------------------------------------------------------

    /** app_settings key of the freeze mark (company:move --freeze-mark): when the source company's site was frozen. */
    public function frozenKey(): string
    {
        return self::PROGRESS_PREFIX . $this->co . '.frozen_at';
    }

    /** app_settings key of the last full catchup run: {started_at, finished_at}. */
    public function catchupKey(): string
    {
        return self::PROGRESS_PREFIX . $this->co . '.catchup';
    }

    public function frozenAt(): ?string
    {
        $v = $this->target()->table('app_settings')->where('key', $this->frozenKey())->value('value');

        return is_string($v) && $v !== '' ? $v : null;
    }
    public function progressKey(string $table): string
    {
        return self::PROGRESS_PREFIX . $this->co . '.' . $table;
    }

    /** app_settings key that asks a running copy to stop after its batch (company:move --stop). */
    public function stopKey(): string
    {
        return self::PROGRESS_PREFIX . $this->co . '.stop';
    }

    public function progress(string $table): ?array
    {
        if (!array_key_exists($table, $this->progress)) {
            $raw = $this->target()->table('app_settings')->where('key', $this->progressKey($table))->value('value');
            $this->progress[$table] = is_string($raw) ? (json_decode($raw, true) ?: null) : null;
        }

        return $this->progress[$table];
    }

    public function rememberProgress(string $table, array $p): void
    {
        $this->progress[$table] = $p;
    }

    public function forgetProgress(): void
    {
        $this->progress = [];
    }

    // ---- columns -----------------------------------------------------------------------------------------------------

    /** The target columns a row may be written to (generated columns such as host_key left out). */
    public function writable(string $table): array
    {
        if (!isset($this->columns[$table])) {
            $this->columns[$table] = collect($this->target()->getSchemaBuilder()->getColumns($table))
                ->filter(fn ($c) => empty($c['generation']))->pluck('name')->values()->all();
        }

        return $this->columns[$table];
    }

    /** @var array<string, array<int, string>> */
    private array $jsonColumns = [];

    /** A table's JSON columns: typed json on the target, or a remap's column (Catalog json). */
    public function jsonColumns(string $table): array
    {
        return $this->jsonColumns[$table] ??= array_values(array_unique([
            ...array_keys(Catalog::get($table)[3]['json'] ?? []),
            ...collect($this->target()->getSchemaBuilder()->getColumns($table))->filter(fn ($c) => in_array(strtolower((string) ($c['type_name'] ?? '')), ['json', 'jsonb'], true))->pluck('name')->all(),
        ]));
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array($column, $this->writable($table), true);
    }

    // ---- encrypted values --------------------------------------------------------------------------------------------

    /** A Laravel encrypted payload (base64 JSON with iv, value and mac). */
    public static function looksEncrypted(mixed $v): bool
    {
        if (!is_string($v) || strlen($v) < 40 || !preg_match('/^[A-Za-z0-9+\/=]+$/', $v)) return false;
        $j = json_decode((string) base64_decode($v, true), true);

        return is_array($j) && isset($j['iv'], $j['value'], $j['mac']);
    }

    /**
     * --hold-encrypted (rehearsal only: --target-is-copy and the target's company_move.is_copy = 1, checked by the
     * command): with no usable source key, encrypted values are not refused but held: written as NULL ('' where the
     * column is NOT NULL), app_settings rows not written, and counted per "table.column". With a usable key it changes
     * nothing. Without the flag the missing key refuses, as always.
     */
    public bool $holdEncrypted = false;

    /** @var array<string, int> "table.column" => encrypted values held (counts only) */
    public array $held = [];

    /** Whether the encrypted value $v is held instead of re-encrypted (--hold-encrypted and no usable source key). */
    public function holds(mixed $v): bool
    {
        return $this->holdEncrypted && self::looksEncrypted($v) && SourceAppKey::problem($this->co) !== null;
    }

    public function hold(string $where): void
    {
        $this->held[$where] = ($this->held[$where] ?? 0) + 1;
    }

    /** @var array<string, array<string, bool>> */
    private array $nullable = [];

    /** Whether a target column takes NULL (from the schema; unknown columns: yes). */
    public function nullable(string $table, string $column): bool
    {
        $this->nullable[$table] ??= collect($this->target()->getSchemaBuilder()->getColumns($table))->mapWithKeys(fn ($c) => [$c['name'] => (bool) $c['nullable']])->all();

        return $this->nullable[$table][$column] ?? true;
    }

    /** --skip-undecryptable: a value the source key cannot decrypt is copied as it is (and counted) instead of refused. */
    public bool $skipUndecryptable = false;

    /** @var array<string, int> "table.column" => values the source key could not decrypt (counts only) */
    public array $undecryptable = [];

    /**
     * A value encrypted with the source key, encrypted again with this server's key (other values unchanged). A value
     * the key cannot decrypt (encrypted with an older source key) refuses the copy, or with --skip-undecryptable is
     * copied unchanged and counted under $where ("table.column").
     */
    public function reencrypt(mixed $v, string $where = ''): mixed
    {
        if (!self::looksEncrypted($v)) return $v;
        if ($this->holds($v)) {
            // --hold-encrypted (rehearsal on a copy, no source key): NULL, or '' where the column is NOT NULL; counted
            $this->hold($where);
            [$table, $col] = array_pad(explode('.', $where, 2), 2, '');

            return $table !== '' && $col !== '' && !$this->nullable($table, $col) ? '' : null;
        }
        $problem = SourceAppKey::problem($this->co);
        if ($problem !== null) throw new RuntimeException('Refused: an encrypted value cannot be copied: ' . $problem . '.');
        try {
            $plain = SourceAppKey::encrypter($this->co)->decrypt($v, false);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            if (!$this->skipUndecryptable) {
                throw new RuntimeException("Refused: $where has a value the source key cannot decrypt (an older key?); see --plan, or run with --skip-undecryptable.");
            }
            $this->undecryptable[$where] = ($this->undecryptable[$where] ?? 0) + 1;

            return $v;
        }

        return app('encrypter')->encrypt($plain, false);
    }

    /** True when the value is encrypted and the source key cannot decrypt it. */
    public function undecryptable(mixed $v): bool
    {
        if (!self::looksEncrypted($v)) return false;
        try {
            SourceAppKey::encrypter($this->co)->decrypt($v, false);

            return false;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return true;
        }
    }

    /** The plain text of an encrypted value (for comparisons only; never printed). */
    public function plain(mixed $v, bool $source): mixed
    {
        if (!self::looksEncrypted($v)) return $v;
        try {
            return ($source ? SourceAppKey::encrypter($this->co) : app('encrypter'))->decrypt($v, false);
        } catch (\Throwable) {
            return '(undecryptable)';
        }
    }
}

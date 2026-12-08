<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 362: /chatblast/history with Page = All reads each date column through its own index.
 *
 * The History list now runs one query per date column: status = 'sent' on sent_at, and the other History statuses
 * (an explicit list) on updated_at; the rows one part per status. These two indexes give each of them a range:
 *
 * - botcake_messages_history_sent_index    (status, sent_at, id, kind, page_name)
 * - botcake_messages_history_updated_index (status, updated_at, id, kind, page_name)
 *
 * kind and page_name are there so the counts (GROUP BY status, kind, page_name) read the index alone, without a row
 * lookup per counted row: with (status, date) only, MySQL went back to a full table scan from about a week of rows
 * (spec 362 result). id comes right after the date so, for one status, the entries are in (date, id) order: the list's
 * ORDER BY date DESC, id DESC LIMIT 100 reads the newest entries backwards, with no sort.
 *
 * On MySQL each index is built INPLACE with LOCK=NONE, so inserts and updates go on while it builds; if MySQL cannot
 * build it online it fails instead of locking. A short lock_wait_timeout (10 s) makes a step give up (and the migration
 * fail, to be run again) instead of queueing every botcake_messages query behind it while a long query holds the
 * table's metadata lock. Each step looks in information_schema first: an index of this name, or of any name with the
 * same columns in the same order (some indexes on this table were added on the server by hand), means nothing is
 * added. Before building, the live column types are checked: a TEXT column or a key over InnoDB's 3072 bytes stops
 * the migration with the reason. down() drops only the indexes of these names.
 */
return new class extends Migration
{
    private const TABLE = 'botcake_messages';

    /** index name => columns */
    private const INDEXES = [
        'botcake_messages_history_sent_index' => ['status', 'sent_at', 'id', 'kind', 'page_name'],
        'botcake_messages_history_updated_index' => ['status', 'updated_at', 'id', 'kind', 'page_name'],
    ];

    private const KEY_LIMIT = 3072;

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->withShortLockWait(function () {
                foreach (self::INDEXES as $name => $cols) {
                    if ($this->mysqlIndexExists($name) || $this->mysqlIndexWithColumns($cols)) continue;
                    $this->assertKeyFits($name, $cols);
                    DB::statement('ALTER TABLE ' . self::TABLE . " ADD INDEX $name (" . implode(', ', $cols) . '), ALGORITHM=INPLACE, LOCK=NONE');
                }
            }),
            // SQLite (tests) and PostgreSQL: CREATE INDEX IF NOT EXISTS (this code runs on MySQL in production).
            'sqlite', 'pgsql' => $this->eachIndex(fn ($name, $cols) => DB::statement("CREATE INDEX IF NOT EXISTS $name ON " . self::TABLE . ' (' . implode(', ', $cols) . ')')),
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->withShortLockWait(function () {
                foreach (array_keys(self::INDEXES) as $name) {
                    if ($this->mysqlIndexExists($name)) DB::statement('ALTER TABLE ' . self::TABLE . " DROP INDEX $name, ALGORITHM=INPLACE, LOCK=NONE");
                }
            }),
            'sqlite', 'pgsql' => $this->eachIndex(fn ($name) => DB::statement("DROP INDEX IF EXISTS $name")),
            default => null,
        };
    }

    private function eachIndex(callable $fn): void
    {
        foreach (self::INDEXES as $name => $cols) $fn($name, $cols);
    }

    private function mysqlIndexExists(string $name): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [self::TABLE, $name]
        );
    }

    /** True when some index (any name) has exactly $cols, in order, each whole (no prefix). */
    private function mysqlIndexWithColumns(array $cols): bool
    {
        $rows = DB::select(
            'SELECT INDEX_NAME AS name, SEQ_IN_INDEX AS seq, COLUMN_NAME AS col, SUB_PART AS sub
               FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [self::TABLE]
        );
        $byIndex = [];
        foreach ($rows as $r) $byIndex[$r->name][(int) $r->seq] = $r->sub === null ? strtolower((string) $r->col) : null;
        foreach ($byIndex as $parts) {
            ksort($parts);
            if (array_values($parts) === $cols) return true;
        }

        return false;
    }

    /**
     * The index only works whole if every column fits whole, so the live types are checked, not the ones in the
     * migrations: a TEXT column or a key over 3072 bytes stops the migration with the reason, instead of MySQL refusing
     * it with a bare error or (outside strict mode) quietly indexing a prefix.
     */
    private function assertKeyFits(string $name, array $cols): void
    {
        $info = collect(DB::select(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_OCTET_LENGTH AS bytes, DATETIME_PRECISION AS fsp
               FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [self::TABLE]
        ))->keyBy(fn ($c) => strtolower($c->name));

        $total = 0;
        foreach ($cols as $col) {
            $c = $info[$col] ?? null;
            $type = strtolower((string) ($c->type ?? ''));
            $total += match (true) {
                in_array($type, ['varchar', 'char'], true) => (int) $c->bytes + 2,
                $type === 'bigint' => 8,
                $type === 'int' => 4,
                $type === 'timestamp' => 4 + intdiv((int) ($c->fsp ?? 0) + 1, 2),
                $type === 'datetime' => 5 + intdiv((int) ($c->fsp ?? 0) + 1, 2),
                default => throw new RuntimeException(self::TABLE . ".$col is '$type'; $name needs its whole value: not added."),
            };
        }
        if ($total > self::KEY_LIMIT) {
            throw new RuntimeException("$name would be $total bytes, over InnoDB's " . self::KEY_LIMIT . '-byte key limit: not added.');
        }
    }

    /** Runs $fn with lock_wait_timeout = 10 s on this session, then puts the old value back. */
    private function withShortLockWait(callable $fn): void
    {
        $old = (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
        DB::statement('SET SESSION lock_wait_timeout = 10');
        try {
            $fn();
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $old);
        }
    }
};

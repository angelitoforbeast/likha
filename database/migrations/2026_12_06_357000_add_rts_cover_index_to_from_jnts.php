<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 357: /jnt_rts reads its date range from one index instead of looking up every row in the table.
 *
 * - from_jnts.rts_flags: a VIRTUAL generated column with the page's four status buckets as bits (1 = RTS,
 *   2 = delivered, 4 = problematic, 8 = detained). Each bit is the page's own CASE, character for character, so it
 *   counts exactly what the page counted. Nothing is written into the rows and nothing is backfilled.
 * - idx_from_jnts_rts_cover (submission_time, sender, item_name, cod, rts_flags): everything the page's three queries
 *   read. status and rts_reason can't go into the index themselves: five VARCHAR(255) utf8mb4 columns are 5105 bytes,
 *   over InnoDB's 3072-byte key limit, and a prefix would send MySQL back to the row for the full value.
 *
 * On MySQL both steps are online: the virtual column is a metadata change (INSTANT, else INPLACE), and the index is
 * built INPLACE with LOCK=NONE, so inserts and updates go on while it builds; if MySQL can't do either online it
 * fails instead of locking. A short lock_wait_timeout makes a step give up (and the migration fail, to be run again)
 * instead of queueing every from_jnts query behind it while a long query holds the table. Each step checks
 * information_schema by name first, so a second run finishes what the first did not and a third does nothing.
 */
return new class extends Migration
{
    private const INDEX = 'idx_from_jnts_rts_cover';

    private const FLAGS = "(CASE
                WHEN LOWER(status) LIKE '%return%' OR LOWER(status) LIKE '%rts%' THEN 1
                WHEN TRIM(COALESCE(rts_reason,'')) <> ''
                     AND LOWER(status) NOT LIKE '%delivered%'
                     AND LOWER(status) NOT LIKE '%returned%' THEN 1
                ELSE 0 END)
            + 2 * (CASE
                WHEN LOWER(status) LIKE '%delivered%'
                THEN 1 ELSE 0 END)
            + 4 * (CASE
                WHEN LOWER(status) LIKE '%problem%'
                THEN 1 ELSE 0 END)
            + 8 * (CASE
                WHEN LOWER(status) LIKE '%detain%'
                THEN 1 ELSE 0 END)";

    private const KEY_LIMIT = 3072;

    public function up(): void
    {
        if (!Schema::hasTable('from_jnts')) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->upMysql(),
            'sqlite' => $this->upSqlite(),
            // Other drivers: no column; the page keeps computing the buckets with its CASEs when rts_flags is missing.
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable('from_jnts')) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                if ($this->mysqlIndexExists()) DB::statement('ALTER TABLE from_jnts DROP INDEX ' . self::INDEX . ', ALGORITHM=INPLACE, LOCK=NONE');
                if ($this->mysqlColumnExists()) DB::statement('ALTER TABLE from_jnts DROP COLUMN rts_flags, ALGORITHM=INPLACE, LOCK=NONE');
            });

            return;
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
            if (Schema::hasColumn('from_jnts', 'rts_flags')) DB::statement('ALTER TABLE from_jnts DROP COLUMN rts_flags');
        }
    }

    private function upMysql(): void
    {
        $this->withShortLockWait(function () {
            if (!$this->mysqlColumnExists()) {
                $add = 'ALTER TABLE from_jnts ADD COLUMN rts_flags TINYINT UNSIGNED GENERATED ALWAYS AS (' . self::FLAGS . ') VIRTUAL';
                try {
                    DB::statement($add . ', ALGORITHM=INSTANT');
                } catch (\Throwable $e) {
                    // Servers that can't add it instantly: the same change in place, still without blocking writes.
                    DB::statement($add . ', ALGORITHM=INPLACE, LOCK=NONE');
                }
            }
            if (!$this->mysqlIndexExists()) {
                $this->assertKeyFits();
                DB::statement('ALTER TABLE from_jnts ADD INDEX ' . self::INDEX
                    . ' (submission_time, sender, item_name, cod, rts_flags), ALGORITHM=INPLACE, LOCK=NONE');
            }
        });
    }

    private function upSqlite(): void
    {
        if (!Schema::hasColumn('from_jnts', 'rts_flags')) {
            DB::statement('ALTER TABLE from_jnts ADD COLUMN rts_flags INTEGER GENERATED ALWAYS AS (' . self::FLAGS . ') VIRTUAL');
        }
        DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON from_jnts (submission_time, sender, item_name, cod, rts_flags)');
    }

    /**
     * The index only helps if it holds the whole value of every column, so the live column types are checked, not the
     * ones in the migrations: a TEXT column or a key over 3072 bytes stops the migration with the reason, instead of
     * MySQL refusing it with a bare error or (outside strict mode) quietly indexing a prefix.
     */
    private function assertKeyFits(): void
    {
        $cols = collect(DB::select(
            "SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_OCTET_LENGTH AS bytes, DATETIME_PRECISION AS fsp
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts'
                AND COLUMN_NAME IN ('submission_time', 'sender', 'item_name', 'cod')"
        ))->keyBy(fn ($c) => strtolower($c->name));

        $total = 1; // rts_flags, TINYINT
        foreach (['submission_time', 'sender', 'item_name', 'cod'] as $name) {
            $c = $cols[$name] ?? null;
            $type = strtolower((string) ($c->type ?? ''));
            if ($name === 'submission_time') {
                if ($type !== 'datetime') throw new RuntimeException("from_jnts.submission_time is '$type', not datetime: " . self::INDEX . ' not added.');
                $total += 5 + intdiv((int) ($c->fsp ?? 0) + 1, 2);
                continue;
            }
            if (!in_array($type, ['varchar', 'char'], true)) {
                throw new RuntimeException("from_jnts.$name is '$type'; the index needs its whole value: " . self::INDEX . ' not added.');
            }
            $total += (int) $c->bytes;
        }
        if ($total > self::KEY_LIMIT) {
            throw new RuntimeException(self::INDEX . " would be $total bytes, over InnoDB's " . self::KEY_LIMIT . '-byte key limit: not added.');
        }
    }

    private function mysqlIndexExists(): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            ['from_jnts', self::INDEX]
        );
    }

    private function mysqlColumnExists(): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            ['from_jnts', 'rts_flags']
        );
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 409: /jnt_rts reads its company's rows of a range from one index, with no row lookups.
 *
 * With two companies on the server every row of the range is the company's only by its host_scope, which is not in
 * idx_from_jnts_rts_cover (spec 357), so MySQL looks up every row of the range for it (2.55 s on production, limit 8 s,
 * target 0.5 s). The spec's index (host_scope, submission_time, sender, item_name, cod, rts_flags) does not fit: sender,
 * item_name and cod are VARCHAR(255) utf8mb4 (1020 bytes each), so with host_scope (VARCHAR(20), 80 bytes) the key is
 * 3146 bytes, over InnoDB's 3072-byte limit. Instead:
 *
 * - from_jnts.host_default: a VIRTUAL generated column, 1 when the row is the server's own company's by the company
 *   scope's own test (host_scope NULL or ''), else 0. Nothing is written into the rows and nothing is backfilled.
 * - idx_from_jnts_rts_host (host_default, submission_time, sender, item_name, cod, rts_flags): 1 + 5 + 3 x 1020 + 1 =
 *   3067 bytes. The default company's NULL/'' rows (nearly all of its rows) are a range of it read from the index alone;
 *   its rows stamped with its own token and another company's rows are the host_default = 0 range, each looked up for
 *   host_scope (only those rows, not the whole range).
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_16_409000_add_host_rts_index_to_from_jnts.php`.
 * The code works without it (RtsReport then reads as before, through idx_from_jnts_rts_cover).
 *
 * On MySQL both steps are online: the virtual column is a metadata change (INSTANT, else INPLACE), and the index is built
 * INPLACE with LOCK=NONE (one read of the table; inserts and updates go on). If MySQL can't do either online it fails
 * instead of locking. It waits at most 10 s for the table's metadata lock. Each step checks information_schema by name
 * first, so a second run finishes what the first did not and a third does nothing. Build time: spec 357's index of the
 * same width built in 7.1 s on 2.56 M rows locally; on production (~2.5 M rows) expect tens of seconds, a few minutes at
 * most if the table has to come from disk.
 */
return new class extends Migration
{
    public const TABLE = 'from_jnts';
    public const COLUMN = 'host_default';
    public const INDEX = 'idx_from_jnts_rts_host';
    public const COLUMNS = ['host_default', 'submission_time', 'sender', 'item_name', 'cod', 'rts_flags'];

    /** The company scope's test for the server's own company (Company::scopeHost: IN(co, '') OR NULL), the '' part. */
    public const EXPR = "(host_scope IS NULL OR host_scope = '')";

    private const KEY_LIMIT = 3072;

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'host_scope') || !Schema::hasColumn(self::TABLE, 'rts_flags')) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->upMysql(),
            'sqlite' => $this->upSqlite(),
            // Other drivers: no column; the page reads as before when the index is missing.
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                if ($this->mysqlIndexExists()) DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE');
                if ($this->mysqlColumnExists()) DB::statement('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `' . self::COLUMN . '`, ALGORITHM=INPLACE, LOCK=NONE');
            });

            return;
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
            if (Schema::hasColumn(self::TABLE, self::COLUMN)) DB::statement('ALTER TABLE ' . self::TABLE . ' DROP COLUMN ' . self::COLUMN);
        }
    }

    /** The MySQL statement that adds the column (INSTANT; the fallback adds ', ALGORITHM=INPLACE, LOCK=NONE'). Public for its test. */
    public function addColumnSql(): string
    {
        return 'ALTER TABLE `' . self::TABLE . '` ADD COLUMN `' . self::COLUMN . '` TINYINT UNSIGNED GENERATED ALWAYS AS (' . self::EXPR . ') VIRTUAL';
    }

    /** The MySQL statement that builds the index. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`' . implode('`, `', self::COLUMNS) . '`) ALGORITHM=INPLACE LOCK=NONE';
    }

    private function upMysql(): void
    {
        $this->withShortLockWait(function () {
            if (!$this->mysqlColumnExists()) {
                try {
                    DB::statement($this->addColumnSql() . ', ALGORITHM=INSTANT');
                } catch (\Throwable $e) {
                    // Servers that can't add it instantly: the same change in place, still without blocking writes.
                    DB::statement($this->addColumnSql() . ', ALGORITHM=INPLACE, LOCK=NONE');
                }
            }
            if (!$this->mysqlIndexExists()) {
                $this->assertKeyFits();
                DB::statement($this->createSql());
            }
        });
    }

    private function upSqlite(): void
    {
        if (!Schema::hasColumn(self::TABLE, self::COLUMN)) {
            DB::statement('ALTER TABLE ' . self::TABLE . ' ADD COLUMN ' . self::COLUMN . ' INTEGER GENERATED ALWAYS AS ' . self::EXPR . ' VIRTUAL');
        }
        DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (' . implode(', ', self::COLUMNS) . ')');
    }

    /**
     * The index only helps if it holds the whole value of every column, so the live column types are checked: a TEXT
     * column or a key over 3072 bytes stops the migration with the reason, instead of MySQL refusing it with a bare error
     * or (outside strict mode) quietly indexing a prefix.
     */
    private function assertKeyFits(): void
    {
        $cols = collect(DB::select(
            "SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_OCTET_LENGTH AS bytes, DATETIME_PRECISION AS fsp
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts'
                AND COLUMN_NAME IN ('submission_time', 'sender', 'item_name', 'cod')"
        ))->keyBy(fn ($c) => strtolower($c->name));

        $total = 2; // host_default and rts_flags, TINYINT each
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
            [self::TABLE, self::INDEX]
        );
    }

    private function mysqlColumnExists(): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, self::COLUMN]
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

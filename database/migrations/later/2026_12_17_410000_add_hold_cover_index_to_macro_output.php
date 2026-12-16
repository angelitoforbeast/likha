<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 410: /jnt/hold reads the columns it needs of a range's orders from one index, with no lookup of the order rows.
 *
 * The hold pass reads, per order of the range (~550 K orders for the default 46 days on production), only ts_date, PAGE,
 * ITEM_NAME, waybill and TIMESTAMP (and the primary key, which every InnoDB index holds). Through macro_output_ts_date_index
 * MySQL looks up each order's whole row for them: production rows are wide (addresses, status logs, AI text), and spec
 * 409 measured that per-row read at ~8.8 s for a 46-day window against 0.15 s from an index alone. This index holds
 * every one of those columns, so the same statement reads the range from the index only:
 *
 *   idx_macro_output_hold_cover (ts_date, PAGE, ITEM_NAME, waybill, TIMESTAMP)
 *   key: 3 + 1020 + 1020 + 400 + 400 = 2843 bytes (InnoDB's limit is 3072).
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_17_410000_add_hold_cover_index_to_macro_output.php`.
 * The code works without it (the hold pass then reads through the ts_date index, as before).
 *
 * On MySQL it is built online: INPLACE with LOCK=NONE (one read of the table; orders are inserted and updated meanwhile).
 * If MySQL can't build it online it fails instead of locking. It waits at most 10 s for the table's metadata lock. It
 * checks information_schema by name first, so a second run does nothing. Build time: 11-12 s locally for 3.4 M narrow
 * rows (MySQL 8.4, with the table's FULLTEXT index present; ~240 MB of index); production's rows are wider, so its one
 * read of the table takes longer: expect a few minutes, online.
 */
return new class extends Migration
{
    public const TABLE = 'macro_output';
    public const INDEX = 'idx_macro_output_hold_cover';
    public const COLUMNS = ['ts_date', 'PAGE', 'ITEM_NAME', 'waybill', 'TIMESTAMP'];

    private const KEY_LIMIT = 3072;

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        foreach (self::COLUMNS as $c) if (!Schema::hasColumn(self::TABLE, $c)) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->withShortLockWait(function () {
                if ($this->mysqlIndexExists()) return;
                $this->assertKeyFits();
                DB::statement($this->createSql());
            }),
            'sqlite' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' ("' . implode('", "', self::COLUMNS) . '")'),
            // Other drivers: no index; the page reads as before.
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                if ($this->mysqlIndexExists()) DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE');
            });

            return;
        }
        if (DB::getDriverName() === 'sqlite') DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
    }

    /** The MySQL statement that builds the index. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`' . implode('`, `', self::COLUMNS) . '`) ALGORITHM=INPLACE LOCK=NONE';
    }

    /**
     * The index only helps if it holds the whole value of every column, so the live column types are checked: a TEXT
     * column or a key over 3072 bytes stops the migration with the reason, instead of MySQL refusing it with a bare error
     * or (outside strict mode) quietly indexing a prefix.
     */
    private function assertKeyFits(): void
    {
        $cols = collect(DB::select(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_OCTET_LENGTH AS bytes
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?, ?, ?)',
            [self::TABLE, ...self::COLUMNS]
        ))->keyBy(fn ($c) => strtolower($c->name));

        $total = 0;
        foreach (self::COLUMNS as $name) {
            $c = $cols[strtolower($name)] ?? null;
            $type = strtolower((string) ($c->type ?? ''));
            if ($name === 'ts_date') {
                if ($type !== 'date') throw new RuntimeException("macro_output.ts_date is '$type', not date: " . self::INDEX . ' not added.');
                $total += 3;
                continue;
            }
            if (!in_array($type, ['varchar', 'char'], true)) {
                throw new RuntimeException("macro_output.$name is '$type'; the index needs its whole value: " . self::INDEX . ' not added.');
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

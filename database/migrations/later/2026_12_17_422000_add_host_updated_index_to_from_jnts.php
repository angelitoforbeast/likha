<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 422: the waybill feed to TeleSMS (telesms:send-waybills) reads a company's from_jnts rows in (updated_at, id)
 * order after its cursor, every 5 minutes, per host_scope value of the company. No index of from_jnts holds updated_at,
 * so each read would scan the table; this one makes every read an ordered range with no sort:
 *
 *   idx_from_jnts_host_updated (host_scope, updated_at, id)
 *   key: host_scope VARCHAR(20) utf8mb4 (80 + 2 length + 1 null) + TIMESTAMP (4 + 1 null) + BIGINT (8): ~96 bytes.
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_17_422000_add_host_updated_index_to_from_jnts.php`.
 * Build it before switching the feed on: until it exists the feed reads nothing and says so on /order-encode/telesms.
 *
 * On MySQL it is built online: INPLACE with LOCK=NONE (one read of the table; uploads and track syncs write meanwhile).
 * If MySQL can't build it online it fails instead of locking. It waits at most 10 s for the table's metadata lock. It
 * checks information_schema by name first, so a second run does nothing. Build time: spec 409's from_jnts index (6
 * columns, ~1.4 KB a key) took 7.1 s on 2.56 M rows locally and "tens of seconds, a few minutes at most" on production
 * (~2.5 M rows); this key is ~15 times narrower, so expect well under a minute on production, online.
 */
return new class extends Migration
{
    public const TABLE = 'from_jnts';
    public const INDEX = 'idx_from_jnts_host_updated';
    public const COLUMNS = ['host_scope', 'updated_at', 'id'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        foreach (self::COLUMNS as $c) if (!Schema::hasColumn(self::TABLE, $c)) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->withShortLockWait(function () {
                if ($this->mysqlIndexExists()) return;
                DB::statement($this->createSql());
            }),
            'sqlite' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (' . implode(', ', self::COLUMNS) . ')'),
            // Other drivers: no index; the feed reads as it can.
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

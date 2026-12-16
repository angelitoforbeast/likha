<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 402: the index for Chatblast's checks of a sequence's unsent rows, (kind, status, is_test).
 *
 * Chatblast::skipStale and the "requires On Delivery" check (and recheck / rerender, same shape) read
 *   WHERE kind = ? | kind IN (…)  AND status IN (…)  AND is_test = 0  [AND the company's page filter]  ORDER BY id LIMIT 500
 * (chunkById). Without an index on kind, MySQL walked the primary key in id order over all ~2M rows (5 GB), up to
 * ~600 s per call. With this index every condition is an equality or an IN list on its leading columns, so the read is a
 * few small ranges (one per kind and status); InnoDB keeps id at the end of every secondary entry, so `id > last` of the
 * next chunk narrows the same ranges. The company filter (LOWER(TRIM(page_name)) IN …) is checked only on those rows.
 * created_at is not in it: no condition of these queries reads it.
 *
 * Release: on its own, before or after the code (Chatblast names the index only when it exists). It lives in
 * database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_16_402000_add_kind_status_index_to_botcake_messages.php`.
 *
 * MySQL builds it INPLACE with LOCK=NONE: inserts and updates go on while it builds (one read of the whole table). If
 * MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's metadata
 * lock (a long botcake_messages query holds it; run it again after that query). An index of this name, or of any name
 * with the same columns in the same order, is skipped (rerun-safe). down() drops only the index of this name.
 */
return new class extends Migration
{
    public const TABLE = 'botcake_messages';
    public const INDEX = 'botcake_messages_kind_status_test_index';
    public const COLUMNS = ['kind', 'status', 'is_test'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || $this->present()) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (' . implode(', ', self::COLUMNS) . ')'),
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !$this->named()) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE')),
            'sqlite', 'pgsql' => DB::statement('DROP INDEX IF EXISTS ' . self::INDEX),
            default => null,
        };
    }

    /** The one MySQL statement. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`' . implode('`, `', self::COLUMNS) . '`) ALGORITHM=INPLACE LOCK=NONE';
    }

    /** An index of this name, or of any name with exactly these columns in this order. */
    private function present(): bool
    {
        foreach (Schema::getIndexes(self::TABLE) as $i) {
            if (strtolower((string) $i['name']) === self::INDEX) return true;
            if (array_map('strtolower', $i['columns']) === self::COLUMNS) return true;
        }

        return false;
    }

    private function named(): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(self::INDEX);
    }

    private function shortLockWait(callable $work): void
    {
        $before = (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
        DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $work();
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $before);
        }
    }
};

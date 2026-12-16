<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 408: the index for the newest batches of the AI Checker Logs page and its bot read (AiCheckerLogs::latestBatches),
 * (batch_id, created_at). Their first statement is `SELECT batch_id, MAX(created_at) FROM ai_checker_logs WHERE batch_id
 * IS NOT NULL [AND created_at >= ?] GROUP BY batch_id`: with this index MySQL reads it with a loose index scan (one dive
 * per batch, no table rows). The batch_id index alone is not enough: MAX(created_at) then reads every row of the table.
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_16_408000_add_batch_created_index_to_ai_checker_logs.php`.
 * The code works without it (that statement then reads the table, as the old GROUP BY did).
 *
 * MySQL builds it INPLACE with LOCK=NONE: the AI Checker goes on writing its logs while it builds (one read of the whole
 * table). If MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's
 * metadata lock, and an index of this name or with these columns is skipped (rerun-safe).
 */
return new class extends Migration
{
    public const TABLE = 'ai_checker_logs';
    public const INDEX = 'ai_checker_logs_batch_created_idx';
    public const COLUMNS = ['batch_id', 'created_at'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || $this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (batch_id, created_at)'),
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !$this->hasIndex(false)) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE')),
            'sqlite', 'pgsql' => DB::statement('DROP INDEX IF EXISTS ' . self::INDEX),
            default => null,
        };
    }

    /** The one MySQL statement. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`batch_id`, `created_at`) ALGORITHM=INPLACE LOCK=NONE';
    }

    /** An index of this name; with $sameColumns, also one of any name on exactly these columns. */
    private function hasIndex(bool $sameColumns = true): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->contains(fn ($i) => strtolower((string) $i['name']) === strtolower(self::INDEX)
            || ($sameColumns && array_map('strtolower', $i['columns']) === self::COLUMNS));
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

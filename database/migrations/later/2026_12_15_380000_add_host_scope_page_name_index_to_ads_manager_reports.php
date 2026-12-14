<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 380: the index for the company's page list of ads_manager_reports (SELECT DISTINCT page_name WHERE host_scope …,
 * on /owner/private and /items), (host_scope, page_name). Without it each list reads every row (1.27M, about 9 s on
 * 2026-12-14); with it the list is a loose index scan.
 *
 * Release: on its own, off-peak, apart from the code. It lives in database/migrations/later/, which a plain
 * `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_15_380000_add_host_scope_page_name_index_to_ads_manager_reports.php`.
 * The code works without it (the lists are as slow as before until it is built).
 *
 * MySQL builds it INPLACE with LOCK=NONE: inserts and updates go on while it builds (one read of the whole table). If
 * MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's metadata
 * lock, and an index that is there is skipped (rerun-safe).
 */
return new class extends Migration
{
    public const TABLE = 'ads_manager_reports';
    public const INDEX = 'ads_report_host_page_idx';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'host_scope') || $this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (host_scope, page_name)'),
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !$this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql' => $this->shortLockWait(fn () => DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, ALGORITHM=INPLACE, LOCK=NONE')),
            'sqlite', 'pgsql' => DB::statement('DROP INDEX IF EXISTS ' . self::INDEX),
            default => null,
        };
    }

    /** The one MySQL statement. Public for its test. */
    public function createSql(): string
    {
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`host_scope`, `page_name`) ALGORITHM=INPLACE LOCK=NONE';
    }

    private function hasIndex(): bool
    {
        return collect(Schema::getIndexes(self::TABLE))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower(self::INDEX));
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

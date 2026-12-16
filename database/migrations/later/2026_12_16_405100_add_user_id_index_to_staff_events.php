<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 405: the index for each user's newest staff event on /api/staff-status (StaffFeedController::status), (user_id,
 * id). The feed joins to the derived MAX(id) per user; with this index that is one dive per user. The other user index,
 * (user_id, created_at), is not in id order, so MAX(id) read every event of the users (~1.6M rows).
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_16_405100_add_user_id_index_to_staff_events.php`.
 * The code works without it (the read is then as slow as before, no slower).
 *
 * MySQL builds it INPLACE with LOCK=NONE: the staff events go on being written while it builds (one read of the whole
 * table). If MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's
 * metadata lock, and an index of this name or with these columns is skipped (rerun-safe).
 */
return new class extends Migration
{
    public const TABLE = 'staff_events';
    public const INDEX = 'staff_events_user_id_id_idx';
    public const COLUMNS = ['user_id', 'id'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || $this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (user_id, id)'),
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
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`user_id`, `id`) ALGORITHM=INPLACE LOCK=NONE';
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

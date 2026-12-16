<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 408: the index for the Checker 1 events of /encoder/timetable and its bot read (EncodingTimetableReport::encoding),
 * (source, kind, created_at, ref). Its statements keep `se.source = 'checker_1' AND se.kind IN (three kinds)` and a
 * created_at range (or list); with only the created_at index MySQL reads every staff event of the 19 days (every route
 * write and login of every person) and each event's row for kind, source and ref. With this index it reads only the
 * Checker 1 events, from the index alone (ref, the order id, is in it).
 *
 * Release: it lives in database/migrations/later/, which a plain `php artisan migrate` does not scan:
 * `php artisan migrate --path=database/migrations/later/2026_12_16_408100_add_checker_events_index_to_staff_events.php`.
 * The code works without it (the statements then read as before).
 *
 * MySQL builds it INPLACE with LOCK=NONE: the staff events go on being written while it builds (one read of the whole
 * table). If MySQL cannot build it online the statement fails instead of locking. It waits at most 5 s for the table's
 * metadata lock, and an index of this name or with these columns is skipped (rerun-safe).
 */
return new class extends Migration
{
    public const TABLE = 'staff_events';
    public const INDEX = 'staff_events_source_kind_created_idx';
    public const COLUMNS = ['source', 'kind', 'created_at', 'ref'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'source') || $this->hasIndex()) return;
        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->shortLockWait(fn () => DB::statement($this->createSql())),
            'sqlite', 'pgsql' => DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON ' . self::TABLE . ' (source, kind, created_at, ref)'),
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
        return 'CREATE INDEX `' . self::INDEX . '` ON `' . self::TABLE . '` (`source`, `kind`, `created_at`, `ref`) ALGORITHM=INPLACE LOCK=NONE';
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

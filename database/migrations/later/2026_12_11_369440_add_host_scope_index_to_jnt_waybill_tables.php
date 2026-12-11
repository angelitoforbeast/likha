<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c amendment 1: the index for the company reads of the J&T waybill tables, (host_scope, submission_time), on
 * from_jnts and from_jnts_2 (the two tables the screens read by date). Kept apart from the column (369430).
 *
 * Release review: not part of the 368c release. It lives in database/migrations/later/, which a plain `php artisan
 * migrate` does not scan. Run it on its own, at a quiet hour, when a second company is activated on the server:
 * `php artisan migrate --path=database/migrations/later/2026_12_11_369440_add_host_scope_index_to_jnt_waybill_tables.php`.
 *
 * With one company on the server no query filters on host_scope, so nothing waits for this index; it serves the
 * second company. MySQL builds it INPLACE with LOCK=NONE: inserts and updates go on while it builds (the build reads
 * the whole table once; see the 368c-s4 result for the time estimate). If MySQL cannot build it online the statement
 * fails instead of locking. It waits at most 5 s for the table's metadata lock, and an index that is there is skipped
 * (rerun-safe). The staging and winners tables are read by upload run (their bulk_run_id indexes), so they get none.
 */
return new class extends Migration
{
    /** table => index name. */
    public const INDEXES = [
        'from_jnts' => 'idx_from_jnts_host_submission',
        'from_jnts_2' => 'idx_from_jnts_2_host_submission',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $t => $name) {
            if (!Schema::hasTable($t) || !Schema::hasColumn($t, 'host_scope') || $this->hasIndex($t, $name)) continue;
            match (DB::getDriverName()) {
                'mysql' => $this->shortLockWait(fn () => DB::statement($this->createSql($t, $name))),
                'sqlite' => DB::statement("CREATE INDEX IF NOT EXISTS {$name} ON {$t} (host_scope, submission_time)"),
                default => null,
            };
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $t => $name) {
            if (!Schema::hasTable($t) || !$this->hasIndex($t, $name)) continue;
            match (DB::getDriverName()) {
                'mysql' => $this->shortLockWait(fn () => DB::statement("ALTER TABLE `{$t}` DROP INDEX `{$name}`, ALGORITHM=INPLACE, LOCK=NONE")),
                'sqlite' => DB::statement("DROP INDEX IF EXISTS {$name}"),
                default => null,
            };
        }
    }

    /** The one MySQL statement per table. Public for its test. */
    public function createSql(string $t, string $name): string
    {
        return "CREATE INDEX `{$name}` ON `{$t}` (`host_scope`, `submission_time`) ALGORITHM=INPLACE LOCK=NONE";
    }

    private function hasIndex(string $t, string $name): bool
    {
        return collect(Schema::getIndexes($t))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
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

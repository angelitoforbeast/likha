<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c, slice 4 (#11): jnt_track_sync_runs.kind from VARCHAR(20) to VARCHAR(40), so another company's kinds
 * (`auto@<slug>`, `manual@<slug>`) fit a slug of up to 33 characters. The default company's kinds (`auto`, NULL) and
 * the index on kind stay as they are.
 *
 * MySQL: one ALTER (MODIFY with the column's own character set and collation, still NULL), which only widens the
 * column; it waits at most 5 s for the table lock and is skipped when the column is already 40 or wider (rerun-safe).
 * sqlite (tests) does not enforce the length: nothing to do. Nothing to backfill.
 */
return new class extends Migration
{
    private const WIDTH = 40;

    public function up(): void
    {
        $this->modify(self::WIDTH, fn (int $len) => $len < self::WIDTH);
    }

    public function down(): void
    {
        // Back to 20 only when no stored kind is longer (the table is small: a few rows a day).
        if (Schema::hasTable('jnt_track_sync_runs') && DB::table('jnt_track_sync_runs')->whereRaw('LENGTH(kind) > 20')->exists()) return;
        $this->modify(20, fn (int $len) => $len > 20);
    }

    private function modify(int $width, callable $needed): void
    {
        if (DB::getDriverName() !== 'mysql' || !Schema::hasTable('jnt_track_sync_runs') || !Schema::hasColumn('jnt_track_sync_runs', 'kind')) return;
        $col = DB::selectOne(
            "SELECT CHARACTER_SET_NAME AS cs, COLLATION_NAME AS co, CHARACTER_MAXIMUM_LENGTH AS len
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jnt_track_sync_runs' AND COLUMN_NAME = 'kind'"
        );
        if (!$col || !$needed((int) $col->len)) return;

        $before = (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000);
        DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            DB::statement($this->modifySql($width, (string) ($col->cs ?? ''), (string) ($col->co ?? '')));
        } finally {
            DB::statement('SET SESSION lock_wait_timeout = ' . $before);
        }
    }

    /** The one MySQL statement. Public for its test. */
    public function modifySql(int $width, string $charset, string $collation): string
    {
        $cs = $charset !== '' && $collation !== '' ? " CHARACTER SET {$charset} COLLATE {$collation}" : '';

        return "ALTER TABLE `jnt_track_sync_runs` MODIFY `kind` VARCHAR({$width}){$cs} NULL";
    }
};

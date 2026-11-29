<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 326: from_jnts.sender_norm = LOWER(TRIM(COALESCE(sender,''))), a VIRTUAL generated column (nothing is written
 * into the rows and nothing is backfilled; the database keeps it in step on every insert and update), and the index
 * (sender_norm, submission_time) that the /owner/private J&T counts join through instead of computing LOWER(TRIM())
 * on every row of from_jnts.
 *
 * On MySQL both steps are online: adding a virtual column is a metadata change (INSTANT, else INPLACE), and the index
 * is built INPLACE with LOCK=NONE, so inserts and updates go on while it builds. A short lock_wait_timeout makes a
 * step give up (and the migration fail, to be run again) instead of queueing every from_jnts query behind it while a
 * long query holds the table. Each step checks first, so a second run finishes what the first did not.
 */
return new class extends Migration
{
    private const INDEX = 'idx_from_jnts_sender_norm_submission';

    public function up(): void
    {
        if (!Schema::hasTable('from_jnts')) return;

        match (DB::getDriverName()) {
            'mysql', 'mariadb' => $this->upMysql(),
            'sqlite' => $this->upSqlite(),
            // Other drivers: no column; the code keeps the LOWER(TRIM()) join when sender_norm is missing.
            default => null,
        };
    }

    public function down(): void
    {
        if (!Schema::hasTable('from_jnts')) return;

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->withShortLockWait(function () {
                if ($this->mysqlIndexExists()) DB::statement('ALTER TABLE from_jnts DROP INDEX ' . self::INDEX . ', ALGORITHM=INPLACE, LOCK=NONE');
                if (Schema::hasColumn('from_jnts', 'sender_norm')) DB::statement('ALTER TABLE from_jnts DROP COLUMN sender_norm, ALGORITHM=INPLACE, LOCK=NONE');
            });

            return;
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
            if (Schema::hasColumn('from_jnts', 'sender_norm')) DB::statement('ALTER TABLE from_jnts DROP COLUMN sender_norm');
        }
    }

    private function upMysql(): void
    {
        $this->withShortLockWait(function () {
            if (!Schema::hasColumn('from_jnts', 'sender_norm')) {
                // The same character set and collation as sender, so the join compares as the old LOWER(TRIM()) did.
                $col = DB::selectOne(
                    "SELECT CHARACTER_SET_NAME AS cs, COLLATION_NAME AS co, CHARACTER_MAXIMUM_LENGTH AS len
                       FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts' AND COLUMN_NAME = 'sender'"
                );
                // InnoDB keys are at most 3072 bytes: 760 utf8mb4 characters plus submission_time fit.
                $len = max(1, min(760, (int) ($col->len ?? 255)));
                $type = "VARCHAR($len)" . (!empty($col->cs) && !empty($col->co) ? " CHARACTER SET {$col->cs} COLLATE {$col->co}" : '');
                $add = "ALTER TABLE from_jnts ADD COLUMN sender_norm $type GENERATED ALWAYS AS (LOWER(TRIM(COALESCE(sender,'')))) VIRTUAL";
                try {
                    DB::statement($add . ', ALGORITHM=INSTANT');
                } catch (\Throwable $e) {
                    // Older servers: the same change in place, still without blocking writes.
                    DB::statement($add . ', ALGORITHM=INPLACE, LOCK=NONE');
                }
            }
            if (!$this->mysqlIndexExists()) {
                DB::statement('CREATE INDEX ' . self::INDEX . ' ON from_jnts (sender_norm, submission_time) ALGORITHM=INPLACE LOCK=NONE');
            }
        });
    }

    private function upSqlite(): void
    {
        if (!Schema::hasColumn('from_jnts', 'sender_norm')) {
            DB::statement("ALTER TABLE from_jnts ADD COLUMN sender_norm TEXT GENERATED ALWAYS AS (LOWER(TRIM(COALESCE(sender,'')))) VIRTUAL");
        }
        DB::statement('CREATE INDEX IF NOT EXISTS ' . self::INDEX . ' ON from_jnts (sender_norm, submission_time)');
    }

    private function mysqlIndexExists(): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            ['from_jnts', self::INDEX]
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

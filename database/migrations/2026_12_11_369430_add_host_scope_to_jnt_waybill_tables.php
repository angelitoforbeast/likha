<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c amendment 1: the J&T waybill rows carry their company. host_scope (the 368a pattern) on from_jnts and on the
 * tables the v1 upload and the v2 pipeline write (from_jnts_2_staging, from_jnts_2_winners, from_jnts_2). NULL = the
 * server's own company: every existing row, so nothing is backfilled. A row is stamped when it is written (the
 * uploader's company); the default company keeps writing NULL, so today's inserts are unchanged.
 *
 * MySQL: one `ALTER TABLE … ADD COLUMN host_scope VARCHAR(20) NULL, ALGORITHM=INSTANT` per table. INSTANT changes only
 * the table's metadata (no copy, no rebuild: from_jnts has about 1.1M rows on one server and 2.6M on the other). If the
 * server cannot add it INSTANT the statement fails instead of rebuilding the table; run it again after checking. Each
 * ALTER waits at most 5 s for the table lock (a long report holding the table makes it fail, to be run again, instead of
 * queueing every query behind it). A table that has the column is skipped (rerun-safe).
 *
 * The index on the new column is a separate migration (369440), so it can be run on its own.
 */
return new class extends Migration
{
    public const TABLES = ['from_jnts', 'from_jnts_2', 'from_jnts_2_staging', 'from_jnts_2_winners'];

    public function up(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (!Schema::hasTable($t) || Schema::hasColumn($t, 'host_scope')) continue;
                if (DB::getDriverName() === 'mysql') {
                    DB::statement($this->addSql($t));
                } else {
                    Schema::table($t, fn (Blueprint $table) => $table->string('host_scope', 20)->nullable());
                }
            }
        });
    }

    public function down(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (!Schema::hasTable($t) || !Schema::hasColumn($t, 'host_scope')) continue;
                if (DB::getDriverName() === 'mysql') {
                    DB::statement('ALTER TABLE `' . $t . '` DROP COLUMN `host_scope`, ALGORITHM=INSTANT');
                } else {
                    Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_scope'));
                }
            }
        });
    }

    /** The one MySQL statement per table. Public for its test. */
    public function addSql(string $t): string
    {
        return 'ALTER TABLE `' . str_replace('`', '``', $t) . '` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
    }

    private function shortLockWait(callable $work): void
    {
        $mysql = DB::getDriverName() === 'mysql';
        $before = $mysql ? (int) (DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v ?? 31536000) : 0;
        if ($mysql) DB::statement('SET SESSION lock_wait_timeout = 5');
        try {
            $work();
        } finally {
            if ($mysql) DB::statement('SET SESSION lock_wait_timeout = ' . $before);
        }
    }
};

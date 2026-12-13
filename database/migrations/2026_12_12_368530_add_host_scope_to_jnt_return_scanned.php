<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d (slice C, item 3): a scanned J&T return carries the company of the user who scanned it (the 368a host_scope
 * pattern: NULL = the server's own company). Old rows keep NULL; nothing is backfilled.
 *
 * MySQL: one `ALTER TABLE jnt_return_scanned ADD COLUMN host_scope VARCHAR(20) NULL, ALGORITHM=INSTANT` (metadata only;
 * it fails instead of copying the table), waiting at most 5 s for the table lock. Skipped when the column is there.
 */
return new class extends Migration
{
    public const TABLE = 'jnt_return_scanned';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, 'host_scope')) return;
        $this->shortLockWait(function () {
            if (DB::getDriverName() === 'mysql') {
                DB::statement($this->addSql());
            } else {
                Schema::table(self::TABLE, fn (Blueprint $t) => $t->string('host_scope', 20)->nullable());
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'host_scope')) return;
        $this->shortLockWait(function () {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE `' . DB::getTablePrefix() . self::TABLE . '` DROP COLUMN `host_scope`, ALGORITHM=INSTANT');
            } else {
                Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropColumn('host_scope'));
            }
        });
    }

    /** The MySQL statement. Public for its test. */
    public function addSql(): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . self::TABLE . '` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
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

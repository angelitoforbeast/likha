<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368e item 3: a macro import run carries the company it runs for (the 368a host_scope pattern: NULL = the server's
 * own company), stamped at its start: the button's user's company, or the company a night or n8n run runs as. Old rows
 * keep NULL (the server's company); nothing is backfilled.
 *
 * MySQL: one `ALTER TABLE macro_import_runs ADD COLUMN host_scope VARCHAR(20) NULL, ALGORITHM=INSTANT` (metadata only; it
 * fails instead of copying the table), waiting at most 5 s for the table lock. Skipped when the column is there. The
 * table has one row per import (a few a day), so no index is added.
 */
return new class extends Migration
{
    public const TABLE = 'macro_import_runs';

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

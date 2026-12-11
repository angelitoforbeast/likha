<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368: the company of the uploaded ads rows (offline_ads, payment_activity_ads_manager), so "delete all" deletes only
 * the signed-in company's rows. Nullable: NULL = the server's default company, so today's rows need no backfill and the
 * column is added without copying the table. No index: the column is filtered only on a server with a second company
 * (the list filters come in 368b, which adds the index if those reads need it).
 */
return new class extends Migration
{
    private const TABLES = ['offline_ads', 'payment_activity_ads_manager'];

    public function up(): void
    {
        $this->shortLockWait(fn () => $this->addColumns());
    }

    private function addColumns(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table) || Schema::hasColumn($table, 'host_scope')) continue;
            Schema::table($table, fn (Blueprint $t) => $t->string('host_scope', 20)->nullable());
        }
    }

    public function down(): void
    {
        $this->shortLockWait(fn () => $this->dropColumns());
    }

    private function dropColumns(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'host_scope')) continue;
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('host_scope'));
        }
    }

    /**
     * Spec 368: ALTER waits at most 5 s for a table lock. A long report holding the table makes the step fail (rerun
     * `php artisan migrate` later) instead of queueing every other query on that table behind the waiting ALTER.
     */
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

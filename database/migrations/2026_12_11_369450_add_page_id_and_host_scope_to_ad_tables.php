<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c amendment 2: the ad rows the Meta sync and the ads upload write carry their Facebook page id and their
 * company (the 368a host_scope pattern), both stamped when the row is written. Old rows keep NULL in both: NULL company
 * = the server's own company, NULL page id is allowed. Nothing is backfilled.
 *
 * MySQL: one `ALTER TABLE … ADD COLUMN page_id VARCHAR(32) NULL, ADD COLUMN host_scope VARCHAR(20) NULL,
 * ALGORITHM=INSTANT` per table (ads_manager_reports has about 1.28M rows on one server): metadata only, no copy. If the
 * server cannot add them INSTANT the statement fails instead of rebuilding the table. Each ALTER waits at most 5 s for
 * the table lock. A column that is there is left out, and a table that has both is skipped (rerun-safe).
 *
 * No index: no read filters on these columns yet (the upload looks a page id up by ad_id, which is indexed). An index
 * goes in its own migration when a read needs one.
 */
return new class extends Migration
{
    public const TABLES = ['ads_manager_reports', 'ad_campaign_creatives', 'ad_catalog'];

    /** column => MySQL type */
    public const COLUMNS = ['page_id' => 'VARCHAR(32)', 'host_scope' => 'VARCHAR(20)'];

    public function up(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (!Schema::hasTable($t)) continue;
                $missing = array_values(array_filter(array_keys(self::COLUMNS), fn ($c) => !Schema::hasColumn($t, $c)));
                if (!$missing) continue;
                if (DB::getDriverName() === 'mysql') {
                    DB::statement($this->addSql($t, $missing));
                } else {
                    Schema::table($t, function (Blueprint $table) use ($missing) {
                        foreach ($missing as $c) $table->string($c, $c === 'page_id' ? 32 : 20)->nullable();
                    });
                }
            }
        });
    }

    public function down(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (!Schema::hasTable($t)) continue;
                $there = array_values(array_filter(array_keys(self::COLUMNS), fn ($c) => Schema::hasColumn($t, $c)));
                if (!$there) continue;
                if (DB::getDriverName() === 'mysql') {
                    DB::statement('ALTER TABLE `' . $t . '` ' . implode(', ', array_map(fn ($c) => 'DROP COLUMN `' . $c . '`', $there)) . ', ALGORITHM=INSTANT');
                } else {
                    Schema::table($t, fn (Blueprint $table) => $table->dropColumn($there));
                }
            }
        });
    }

    /** The one MySQL statement of a table, for the columns it lacks. Public for its test. */
    public function addSql(string $t, array $columns): string
    {
        $parts = array_map(fn ($c) => 'ADD COLUMN `' . $c . '` ' . self::COLUMNS[$c] . ' NULL', $columns);

        return 'ALTER TABLE `' . str_replace('`', '``', $t) . '` ' . implode(', ', $parts) . ', ALGORITHM=INSTANT';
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

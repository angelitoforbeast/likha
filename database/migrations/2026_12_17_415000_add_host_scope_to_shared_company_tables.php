<?php

use App\Services\CompanyIsolation\SharedRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 415: the tables every company still shared get the company key of spec 368 (host_scope, NULL = the server's own
 * company): the Boardroom's agents and groups, the Chatblast messages and the chatbot sequences. Chatbot flows stay shared
 * (owner's decision).
 *
 * - The column: MySQL `ADD COLUMN host_scope VARCHAR(20) NULL, ALGORITHM=INSTANT` (metadata only; it fails instead of
 *   copying), waiting at most 5 s for the table lock. Skipped when there.
 * - The name (handle) stays unique per company: the unique index on the name becomes (name, host_scope), so a new company
 *   may name a sequence, message or role as another company did. MySQL: `ALGORITHM=INPLACE, LOCK=NONE` (each table is a
 *   few hundred rows at most). The server's own company (NULL) is kept unique by the pages' own check.
 * - Old rows stay NULL, the server's own company. On a server with two or more active companies (none today: every server
 *   serves one), SharedRows tags each row by its use: a sequence by the pages of its subscribers, flows and address
 *   question; a message by the sequences that send it; an agent by the meetings it sat in; a group by its agents. A row
 *   used by more than one company stays working for each of them (see SharedRows). With one company nothing is read or
 *   written but the columns and indexes.
 *
 * down() refuses while a row carries a company (dropping the column would give it to the server's company).
 */
return new class extends Migration
{
    /** table => the unique column (null: none) */
    public const TABLES = ['br_agents' => 'handle', 'br_groups' => null, 'chatblast_messages' => 'name', 'chatbot_sequences' => 'name'];

    public function up(): void
    {
        foreach (self::TABLES as $table => $unique) {
            if (!Schema::hasTable($table)) continue;
            if (!Schema::hasColumn($table, 'host_scope')) {
                $this->shortLockWait(function () use ($table) {
                    if (DB::getDriverName() === 'mysql') DB::statement($this->addSql($table));
                    else Schema::table($table, fn (Blueprint $t) => $t->string('host_scope', 20)->nullable());
                });
            }
            if ($unique !== null && Schema::hasIndex($table, "{$table}_{$unique}_unique")) {
                $this->shortLockWait(function () use ($table, $unique) {
                    if (DB::getDriverName() === 'mysql') {
                        DB::statement($this->uniqueSql($table, $unique));
                    } else {
                        Schema::table($table, function (Blueprint $t) use ($table, $unique) {
                            $t->dropUnique("{$table}_{$unique}_unique");
                            $t->unique([$unique, 'host_scope'], "{$table}_{$unique}_host_unique");
                        });
                    }
                });
            }
        }
        \App\Support\Company::flush();
        \App\Support\HostColumn::forget();
        SharedRows::tagAll();
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $unique) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'host_scope')) continue;
            $tagged = DB::table($table)->whereNotNull('host_scope')->count();
            if ($tagged > 0) {
                throw new \RuntimeException("{$table}: {$tagged} row(s) carry a company in host_scope. Rolling back would drop the column "
                    . 'and give them to the server\'s company. Move or remove those rows first; nothing was changed.');
            }
        }
        foreach (self::TABLES as $table => $unique) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'host_scope')) continue;
            Schema::table($table, function (Blueprint $t) use ($table, $unique) {
                if ($unique !== null) {
                    $t->dropUnique("{$table}_{$unique}_host_unique");
                    $t->unique([$unique], "{$table}_{$unique}_unique");
                }
            });
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('host_scope'));
        }
        DB::table('app_settings')->where('key', SharedRows::SEQUENCES_SHARED)->delete();
        \App\Support\HostColumn::forget();
    }

    /** The MySQL statements. Public for the test. */
    public function addSql(string $table): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . $table . '` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
    }

    public function uniqueSql(string $table, string $column): string
    {
        return 'ALTER TABLE `' . DB::getTablePrefix() . $table . "` DROP INDEX `{$table}_{$column}_unique`, "
            . "ADD UNIQUE INDEX `{$table}_{$column}_host_unique` (`{$column}`, `host_scope`), ALGORITHM=INPLACE, LOCK=NONE";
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

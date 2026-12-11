<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d slice D: the company of the sheet groups, the import settings (Checker2 sheet, Botcake PSID sheet, J&T
 * chatblast sheet, conversation tracker, cancel detector) and their run rows. host_scope is nullable: NULL = the server's
 * own company (every row today; nothing is backfilled), as in 368's 368200 and 368c's 368310 migrations, so today's rows
 * already belong to the server's company and one company reads and writes the same SQL as before (BelongsToCompany).
 *
 * One statement per change, rerun-safe (each step is guarded on what it makes). MySQL: the column is ALGORITHM=INSTANT
 * (metadata only; the statement fails instead of copying the table), the index ALGORITHM=INPLACE, LOCK=NONE; a lock wait
 * of at most 5 s, so a long report holding a table makes the step fail (rerun migrate later) instead of queueing others.
 */
return new class extends Migration
{
    public const TABLES = [
        'gsheet_groups',
        'gsheet_deletion_runs',
        'checker_2_settings',
        'botcake_psid_settings',
        'jnt_chatblast_gsheet_settings',
        'cancel_detector_settings',
        'cancel_detector_runs',
        'conversation_tracker_settings',
        'conversation_tracker_runs',
    ];

    public function up(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (!Schema::hasTable($t)) continue;
                if (!Schema::hasColumn($t, 'host_scope')) $this->addColumn($t);
                if (!$this->hasIndex($t, $this->index($t))) $this->addIndex($t);
            }
        });
    }

    public function down(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (!Schema::hasTable($t)) continue;
                if ($this->hasIndex($t, $this->index($t))) Schema::table($t, fn (Blueprint $table) => $table->dropIndex($this->index($t)));
                if (Schema::hasColumn($t, 'host_scope')) Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_scope'));
            }
        });
    }

    /** The MySQL statements of up() for one table. Public for its test. */
    public function columnSql(string $t): string
    {
        return 'ALTER TABLE ' . $this->q(DB::getTablePrefix() . $t) . ' ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT';
    }

    public function indexSql(string $t): string
    {
        return 'ALTER TABLE ' . $this->q(DB::getTablePrefix() . $t) . ' ADD INDEX ' . $this->q($this->index($t)) . ' (`host_scope`), ALGORITHM=INPLACE, LOCK=NONE';
    }

    private function addColumn(string $t): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->columnSql($t));

            return;
        }
        Schema::table($t, fn (Blueprint $table) => $table->string('host_scope', 20)->nullable());
    }

    private function addIndex(string $t): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->indexSql($t));

            return;
        }
        Schema::table($t, fn (Blueprint $table) => $table->index('host_scope', $this->index($t)));
    }

    private function index(string $t): string
    {
        return $t . '_host_scope_index';
    }

    private function q(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function hasIndex(string $t, string $name): bool
    {
        return collect(Schema::getIndexes($t))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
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

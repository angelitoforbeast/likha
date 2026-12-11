<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c, slice 4 (#7, #8, #9, #10, #12): the company of the J&T sender addresses, the upload log, the GPT tables, the
 * campaign assignments and the item settings log. host_scope is nullable and means what it means on the 368a tables:
 * NULL = the server's default company. New rows of the default company keep writing NULL (today's inserts unchanged).
 *
 * Per table one ALTER statement (MySQL): the column, its index and, for gpt_video_analyses, the widened unique key
 * (file_sha256 per company, through host_key = COALESCE(host_scope, ''), as the 368a tables do). Each ALTER waits at most
 * 5 s for the table lock; a run that fails or times out part way is finished by the next `php artisan migrate`, since
 * every part checks first what is already there.
 *
 * Then the rows that are already there get the server's company (APP_COMPANY) in batches of 5,000 ids, so a later data
 * move can tell them from another company's. Rows with a value are left alone (rerun-safe). Without APP_COMPANY nothing
 * is written (NULL already means the server's company).
 */
return new class extends Migration
{
    private const TABLES = [
        'sender_addresses', 'upload_logs', 'gpt_ad_generations', 'gpt_prompts', 'gpt_video_analyses',
        'campaign_assignments', 'campaign_assignments_log', 'page_item_settings_log',
    ];

    /** table => [unique columns today, its index name, the widened index name]. */
    private const WIDEN = [
        'gpt_video_analyses' => [['file_sha256'], 'gpt_video_analyses_file_sha256_unique', 'gpt_video_analyses_sha_company_unique'],
    ];

    private const BATCH = 5000;

    public function up(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (Schema::hasTable($t)) $this->addTo($t);
            }
        });
        $co = mb_strtolower(trim((string) config('company.default')));
        if ($co === '') return;
        foreach (self::TABLES as $t) {
            if (Schema::hasTable($t) && Schema::hasColumn($t, 'host_scope')) $this->backfill($t, $co);
        }
    }

    public function down(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (Schema::hasTable($t)) $this->dropFrom($t);
            }
        });
    }

    /** The column, its index and (WIDEN) the unique key per company: one ALTER on MySQL, only the parts not there yet. */
    private function addTo(string $t): void
    {
        $index = $t . '_host_scope_index';
        $widen = self::WIDEN[$t] ?? null;
        $needColumn = !Schema::hasColumn($t, 'host_scope');
        $needIndex = !$this->hasIndex($t, $index);
        $needKey = $widen !== null && !Schema::hasColumn($t, 'host_key');
        $needUnique = $widen !== null && !$this->hasIndex($t, $widen[2]);
        $dropOld = $needUnique && $this->hasIndex($t, $widen[1]);
        if (!$needColumn && !$needIndex && !$needKey && !$needUnique) return;

        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->alterSql($t, $needColumn, $needIndex, $needKey, $needUnique, $dropOld));

            return;
        }
        Schema::table($t, function (Blueprint $table) use ($t, $index, $widen, $needColumn, $needIndex, $needKey) {
            if ($needColumn) $table->string('host_scope', 20)->nullable();
            if ($needIndex) $table->index('host_scope', $index);
            if ($needKey) $table->string('host_key', 20)->virtualAs("coalesce(host_scope, '')");
        });
        if ($needUnique) {
            Schema::table($t, function (Blueprint $table) use ($widen, $dropOld) {
                if ($dropOld) $table->dropUnique($widen[1]);
                $table->unique([...$widen[0], 'host_key'], $widen[2]);
            });
        }
    }

    /** The one MySQL statement of addTo(). Public for its test. */
    public function alterSql(string $t, bool $column, bool $index, bool $key, bool $unique, bool $dropOld): string
    {
        $q = fn (string $name) => '`' . str_replace('`', '``', $name) . '`';
        $widen = self::WIDEN[$t] ?? null;
        $parts = [];
        if ($column) $parts[] = 'ADD COLUMN `host_scope` VARCHAR(20) NULL';
        if ($index) $parts[] = 'ADD INDEX ' . $q($t . '_host_scope_index') . ' (`host_scope`)';
        if ($key) $parts[] = "ADD COLUMN `host_key` VARCHAR(20) GENERATED ALWAYS AS (COALESCE(`host_scope`, '')) VIRTUAL";
        if ($unique && $widen !== null) {
            if ($dropOld) $parts[] = 'DROP INDEX ' . $q($widen[1]);
            $parts[] = 'ADD UNIQUE ' . $q($widen[2]) . ' (' . implode(', ', array_map($q, [...$widen[0], 'host_key'])) . ')';
        }

        return 'ALTER TABLE ' . $q($t) . ' ' . implode(', ', $parts);
    }

    private function dropFrom(string $t): void
    {
        $widen = self::WIDEN[$t] ?? null;
        if ($widen !== null && $this->hasIndex($t, $widen[2])) {
            Schema::table($t, function (Blueprint $table) use ($widen) {
                $table->dropUnique($widen[2]);
                $table->unique($widen[0], $widen[1]);
            });
        }
        if ($widen !== null && Schema::hasColumn($t, 'host_key')) Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_key'));
        if ($this->hasIndex($t, $t . '_host_scope_index')) Schema::table($t, fn (Blueprint $table) => $table->dropIndex($t . '_host_scope_index'));
        if (Schema::hasColumn($t, 'host_scope')) Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_scope'));
    }

    /** The rows already there get $co, 5,000 ids at a time; a row that has a value keeps it. */
    private function backfill(string $t, string $co): void
    {
        $lo = DB::table($t)->min('id');
        $hi = DB::table($t)->max('id');
        if ($lo === null || $hi === null) return;
        for ($from = (int) $lo; $from <= (int) $hi; $from += self::BATCH) {
            DB::table($t)->whereBetween('id', [$from, $from + self::BATCH - 1])->whereNull('host_scope')->update(['host_scope' => $co]);
        }
    }

    private function hasIndex(string $t, string $name): bool
    {
        return collect(Schema::getIndexes($t))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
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

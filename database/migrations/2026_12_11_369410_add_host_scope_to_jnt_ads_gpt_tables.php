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
 * Per table separate statements, each on its own, as in 368310 and 372100 (release review): add the column, add its
 * index and, for gpt_video_analyses, add the virtual host_key = COALESCE(host_scope, '') and swap the unique key to
 * (file_sha256, host_key) (file_sha256 per company, as the 368a tables do). On MySQL each statement names
 * ALGORITHM=INPLACE, LOCK=NONE, so MySQL refuses it rather than copying the table or blocking writes; the swap drops the
 * old unique key and adds the new one in the same statement, so the table is never without one. Each waits at most 5 s
 * for the table lock; a run that fails or times out part way is finished by the next `php artisan migrate`, since every
 * statement checks first whether its part is already there.
 *
 * Existing rows are not written: they keep NULL, which means the server's company, as on every other 368c table (spec
 * 368c merge, reviewer's answer: no writes to live rows, one rule for the server's company).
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

    public function up(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (Schema::hasTable($t)) $this->addTo($t);
            }
        });
    }

    public function down(): void
    {
        $this->shortLockWait(function () {
            foreach (self::TABLES as $t) {
                if (Schema::hasTable($t)) $this->dropFrom($t);
            }
        });
    }

    /** The column, its index and (WIDEN) the unique key per company: one statement per part, only the parts not there yet. */
    private function addTo(string $t): void
    {
        $index = $t . '_host_scope_index';
        $widen = self::WIDEN[$t] ?? null;
        if (!Schema::hasColumn($t, 'host_scope')) $this->run($t, 'column', fn (Blueprint $b) => $b->string('host_scope', 20)->nullable());
        if (!$this->hasIndex($t, $index)) $this->run($t, 'index', fn (Blueprint $b) => $b->index('host_scope', $index));
        if ($widen === null) return;
        if (!Schema::hasColumn($t, 'host_key')) $this->run($t, 'key', fn (Blueprint $b) => $b->string('host_key', 20)->virtualAs("coalesce(host_scope, '')"));
        if (!$this->hasIndex($t, $widen[2])) {
            $old = $this->hasIndex($t, $widen[1]) ? $widen[1] : null;
            $this->run($t, 'unique', function (Blueprint $b) use ($widen, $old) {
                if ($old !== null) $b->dropUnique($old);
                $b->unique([...$widen[0], 'host_key'], $widen[2]);
            }, $old);
        }
    }

    /** One part: on MySQL its own ALTER (sqlSteps()), elsewhere (the tests' sqlite) the schema builder. */
    private function run(string $t, string $part, callable $build, ?string $dropOld = null): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->stepSql($t, $part, $dropOld));

            return;
        }
        Schema::table($t, $build);
    }

    /**
     * The MySQL statement of one part ('column', 'index', 'key', 'unique'), each ALGORITHM=INPLACE, LOCK=NONE: MySQL
     * refuses a part it cannot do that way instead of copying the table. Public for its test.
     */
    public function stepSql(string $t, string $part, ?string $dropOld = null): string
    {
        $q = fn (string $name) => '`' . str_replace('`', '``', $name) . '`';
        $widen = self::WIDEN[$t] ?? null;
        $sql = match ($part) {
            'column' => 'ADD COLUMN `host_scope` VARCHAR(20) NULL',
            'index' => 'ADD INDEX ' . $q($t . '_host_scope_index') . ' (`host_scope`)',
            'key' => "ADD COLUMN `host_key` VARCHAR(20) GENERATED ALWAYS AS (COALESCE(`host_scope`, '')) VIRTUAL",
            'unique' => ($dropOld !== null ? 'DROP INDEX ' . $q($dropOld) . ', ' : '')
                . 'ADD UNIQUE ' . $q($widen[2]) . ' (' . implode(', ', array_map($q, [...$widen[0], 'host_key'])) . ')',
        };

        return 'ALTER TABLE ' . $q($t) . ' ' . $sql . ', ALGORITHM=INPLACE, LOCK=NONE';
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

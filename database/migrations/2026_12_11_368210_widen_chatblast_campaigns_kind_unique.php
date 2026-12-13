<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c (#4): `chatblast_campaigns.kind` unique per company, so another company can have its own `in_transit` and
 * `delivering` sequences. The row's company is host_scope (spec 368a, NULL = the server's default company); a unique index
 * treats NULLs as different, so the index is on (kind, host_key), host_key being the virtual COALESCE(host_scope, ''),
 * as 368a widened the item tables.
 *
 * Existing rows keep host_scope NULL (= the default company, as 368a left every row): nothing is backfilled, so today's
 * reads see the same rows. MySQL widens the index with one ALTER (the old index stays until the new one is in), waiting
 * at most 5 s for the table lock; every step checks what it makes, so a failed or timed-out run is finished by the next
 * `php artisan migrate`.
 */
return new class extends Migration
{
    public const TABLE = 'chatblast_campaigns';
    public const OLD = 'chatblast_campaigns_kind_unique';
    public const NEW = 'chatblast_campaigns_kind_company_unique';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        $this->shortLockWait(function () {
            $t = self::TABLE;
            if (!Schema::hasColumn($t, 'host_scope')) {
                // 2026_12_10_368200 adds it; kept here so this step never depends on the order of a partial run.
                Schema::table($t, fn (Blueprint $table) => $table->string('host_scope', 20)->nullable());
            }
            if (!$this->hasIndex($t, $t . '_host_scope_index')) {
                Schema::table($t, fn (Blueprint $table) => $table->index('host_scope', $t . '_host_scope_index'));
            }
            if ($this->hasIndex($t, self::NEW)) return;
            if (!Schema::hasColumn($t, 'host_key')) {
                Schema::table($t, fn (Blueprint $table) => $table->string('host_key', 20)->virtualAs("coalesce(host_scope, '')"));
            }
            $this->swapUnique($this->hasIndex($t, self::OLD) ? self::OLD : null, self::NEW, ['kind', 'host_key']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        $this->shortLockWait(function () {
            $t = self::TABLE;
            if (!$this->hasIndex($t, self::OLD)) $this->swapUnique($this->hasIndex($t, self::NEW) ? self::NEW : null, self::OLD, ['kind']);
            elseif ($this->hasIndex($t, self::NEW)) Schema::table($t, fn (Blueprint $table) => $table->dropUnique(self::NEW));
            if (Schema::hasColumn($t, 'host_key')) Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_key'));
            // host_scope and its index belong to 2026_12_10_368200: left in place.
        });
    }

    /** Replace unique $drop (null: none) by unique $add on $cols: one ALTER on MySQL, the schema builder elsewhere. */
    private function swapUnique(?string $drop, string $add, array $cols): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->swapSql($drop, $add, $cols));

            return;
        }
        Schema::table(self::TABLE, function (Blueprint $table) use ($drop, $add, $cols) {
            if ($drop !== null) $table->dropUnique($drop);
            $table->unique($cols, $add);
        });
    }

    /** The one MySQL statement of swapUnique(). Public for its test. */
    public function swapSql(?string $drop, string $add, array $cols): string
    {
        $q = fn (string $name) => '`' . str_replace('`', '``', $name) . '`';

        return 'ALTER TABLE ' . $q(self::TABLE) . ' ' . ($drop !== null ? 'DROP INDEX ' . $q($drop) . ', ' : '')
            . 'ADD UNIQUE ' . $q($add) . ' (' . implode(', ', array_map($q, $cols)) . ')';
    }

    private function hasIndex(string $t, string $name): bool
    {
        return collect(Schema::getIndexes($t))->pluck('name')->map(fn ($n) => strtolower((string) $n))->contains(strtolower($name));
    }

    /** ALTER waits at most 5 s for the table lock (a long read holding the table fails the step instead of queueing every query). */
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

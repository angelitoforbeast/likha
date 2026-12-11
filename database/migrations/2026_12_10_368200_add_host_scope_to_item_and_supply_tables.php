<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368 (S-368.E, Q3): the company of item, COGS, supply and account rows. host_scope is nullable: NULL = the
 * server's default company (every row today), so nothing is backfilled and today's reads see the same rows.
 *
 * A unique index that must allow the same item in two companies gets host_key, a virtual column
 * COALESCE(host_scope, ''), in place of host_scope itself: a unique index treats NULLs as different, so a plain
 * (item_name, date, host_scope) index would stop guarding today's rows.
 */
return new class extends Migration
{
    /** Tables that get host_scope. */
    private const TABLES = [
        'cogs', 'cogs_ceo', 'item_categories', 'item_category_assignments', 'item_class_rules', 'item_class_thresholds',
        'item_images', 'item_supplier_quotes', 'item_supplier_quote_history', 'item_type_mappings', 'item_hold_snapshots',
        'hold_snapshot_logs', 'item_edit_logs', 'nexus_stock_ins', 'suppliers', 'supply_orders', 'supply_settings',
        'supply_item_settings', 'supply_finance_logs', 'ad_accounts', 'jnt_accounts', 'chatblast_campaigns',
        'macro_gsheet_settings', 'likha_order_settings', 'gsheet_settings',
    ];

    /** table => [unique columns today, its index name, the widened index name]. */
    private const WIDEN = [
        'cogs' => [['item_name', 'date'], 'cogs_item_name_date_unique', 'cogs_item_date_company_unique'],
        'cogs_ceo' => [['item_name', 'date'], 'cogs_ceo_item_date_unique', 'cogs_ceo_item_date_company_unique'],
        'item_type_mappings' => [['item_name'], 'item_type_mappings_item_name_unique', 'item_type_mappings_item_company_unique'],
        'supply_item_settings' => [['item_name'], 'supply_item_settings_item_name_unique', 'supply_item_settings_item_company_unique'],
        'item_images' => [['item_name'], 'item_images_item_name_unique', 'item_images_item_company_unique'],
        'item_categories' => [['name'], 'item_categories_name_unique', 'item_categories_name_company_unique'],
        'item_category_assignments' => [['item_key'], 'item_category_assignments_item_key_unique', 'item_category_assignments_item_company_unique'],
        'item_hold_snapshots' => [['item_key', 'snapshot_date'], 'item_hold_snapshots_item_key_snapshot_date_unique', 'item_hold_snapshots_item_date_company_unique'],
        'item_class_rules' => [['class_key'], 'item_class_rules_class_key_unique', 'item_class_rules_class_company_unique'],
        'item_class_thresholds' => [['class_key'], 'item_class_thresholds_class_key_unique', 'item_class_thresholds_class_company_unique'],
        'supply_settings' => [['key'], 'supply_settings_key_unique', 'supply_settings_key_company_unique'],
        'nexus_stock_ins' => [['stock_date', 'name_key'], 'nexus_stock_ins_day_name_unique', 'nexus_stock_ins_day_name_company_unique'],
    ];

    public function up(): void
    {
        $this->shortLockWait(fn () => $this->addColumns());
    }

    /**
     * Every step is guarded on what it makes (review fixes 2 and 3), so a run that failed or timed out part way is
     * finished by the next `php artisan migrate`.
     */
    private function addColumns(): void
    {
        foreach (self::TABLES as $t) {
            if (!Schema::hasTable($t)) continue;
            if (!Schema::hasColumn($t, 'host_scope')) {
                Schema::table($t, fn (Blueprint $table) => $table->string('host_scope', 20)->nullable());
            }
            if (!$this->hasIndex($t, $t . '_host_scope_index')) {
                Schema::table($t, fn (Blueprint $table) => $table->index('host_scope', $t . '_host_scope_index'));
            }
        }

        foreach (self::WIDEN as $t => [$cols, $old, $new]) {
            if (!Schema::hasTable($t) || $this->hasIndex($t, $new)) continue;
            if (!Schema::hasColumn($t, 'host_key')) {
                Schema::table($t, fn (Blueprint $table) => $table->string('host_key', 20)->virtualAs("coalesce(host_scope, '')"));
            }
            $this->swapUnique($t, $this->hasIndex($t, $old) ? $old : null, $new, [...$cols, 'host_key']);
        }
    }

    public function down(): void
    {
        $this->shortLockWait(fn () => $this->dropColumns());
    }

    private function dropColumns(): void
    {
        foreach (self::WIDEN as $t => [$cols, $old, $new]) {
            if (!Schema::hasTable($t)) continue;
            if (!$this->hasIndex($t, $old)) $this->swapUnique($t, $this->hasIndex($t, $new) ? $new : null, $old, $cols);
            elseif ($this->hasIndex($t, $new)) Schema::table($t, fn (Blueprint $table) => $table->dropUnique($new));
            if (Schema::hasColumn($t, 'host_key')) Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_key'));
        }

        foreach (self::TABLES as $t) {
            if (!Schema::hasTable($t)) continue;
            if ($this->hasIndex($t, $t . '_host_scope_index')) {
                Schema::table($t, fn (Blueprint $table) => $table->dropIndex($t . '_host_scope_index'));
            }
            if (Schema::hasColumn($t, 'host_scope')) Schema::table($t, fn (Blueprint $table) => $table->dropColumn('host_scope'));
        }
    }

    /**
     * Replace unique index $drop (null: none to drop) by unique $add on $cols. MySQL: one ALTER, so a failed or timed-out
     * run leaves the old index in place (no moment, and no failure, with neither). Other drivers (the tests' sqlite):
     * the schema builder.
     */
    private function swapUnique(string $t, ?string $drop, string $add, array $cols): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->swapSql($t, $drop, $add, $cols));

            return;
        }
        Schema::table($t, function (Blueprint $table) use ($drop, $add, $cols) {
            if ($drop !== null) $table->dropUnique($drop);
            $table->unique($cols, $add);
        });
    }

    /** The one MySQL statement of swapUnique(). Public for its test. */
    public function swapSql(string $t, ?string $drop, string $add, array $cols): string
    {
        $q = fn (string $name) => '`' . str_replace('`', '``', $name) . '`';

        return 'ALTER TABLE ' . $q($t) . ' ' . ($drop !== null ? 'DROP INDEX ' . $q($drop) . ', ' : '')
            . 'ADD UNIQUE ' . $q($add) . ' (' . implode(', ', array_map($q, $cols)) . ')';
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

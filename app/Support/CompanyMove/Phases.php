<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;

/**
 * Spec 372 (plan section 10, phases and switch): which tables each phase copies, and which rows.
 *
 * - setup: what the bot, the encode and the screens need from minute one (company, users, roles, pages, flows,
 *   sequences, chatblast setups, items, COGS, stock, supply, validation lists, fees, settings). Whole tables, small.
 * - recent: the rows that decide replies and checks right after the switch (orders of the last N days and their
 *   children, the address notes, open sequence runs and waits, the botfields and customers touched in N days).
 * - history: every table, all ids; rows already there (setup, recent) are left alone.
 * - resync: rows changed or deleted on the source since a time, and new ones.
 */
class Phases
{
    public const NAMES = ['setup', 'recent', 'catchup', 'history', 'resync'];

    /** 372j: what --verify --freeze-set compares in the freeze (who sees what); the full verify runs after activation. */
    public const FREEZE_VERIFY = ['users', 'page_settings', 'macro_output', 'macro_output_pages'];

    /**
     * Host tables that are logs, runs or snapshots, not setup: they wait for history. The second line: tables that got
     * host_scope in 368c-368e and were history before (their phase is unchanged).
     */
    public const HISTORY_HOST = ['item_edit_logs', 'item_hold_snapshots', 'hold_snapshot_logs', 'night_run_steps', 'offline_ads',
        'payment_activity_ads_manager', 'finance_transactions',
        'card_statements', 'campaign_assignments_log', 'gsheet_deletion_runs', 'cancel_detector_runs', 'conversation_tracker_runs',
        'macro_import_runs', 'upload_logs', 'gpt_prompts', 'gpt_ad_generations', 'downloaded_macro_output_logs', 'from_jnts_2',
        'jnt_return_scanned', 'ads_manager_reports', 'ad_campaign_creatives', 'ad_catalog', 'page_item_settings_log'];

    /** Plain-copy tables that are setup (who sees what, flow versions, sheet and checker setups, page mappings). */
    public const SETUP_COPY = ['nav_link_role_visibility', 'user_roles', 'employee_profiles', 'chatbot_flow_versions', 'chatbot_sequence_steps',
        'supply_order_items', 'supply_payments', 'supply_payment_receipts', 'supply_excluded_pages',
        'conversation_flow_contents', 'page_item_settings', 'daily_page_primary_item', 'hr_employee_schedules', 'pancake_id', 'br_groups',
        'br_group_agents', 'br_credentials'];
    // (the sheet, checker, PSID and tracker setups, sender addresses, page J&T and sender mappings and campaign assignments are
    // host tables since 368c-368e: setup as every host table)

    /** The special tables that are not setup. */
    private const LATER_SPECIAL = ['macro_output', 'macro_output_pages'];

    /**
     * recent: table => how its rows are chosen, in copy order (parents first).
     *  since: the rows from the first id whose column is on or after the cutoff (ids grow with time; binary search)
     *  parent: [column, table] the rows whose column is at least the parent's first recent id
     *  scan: [column, op, value] the rows that match, read in id windows (not ordered by time)
     *  all: the whole table
     */
    public const RECENT = [
        'macro_output' => ['since' => 'created_at'],
        'macro_output_telesms' => ['parent' => ['macro_output_id', 'macro_output']],
        'order_encodes' => ['since' => 'created_at'],
        'jnt_shipments' => ['since' => 'created_at', 'parent' => ['macro_output_id', 'macro_output']],
        'likha_orders' => ['since' => 'created_at'],
        'from_jnts' => ['since' => 'created_at'],
        'botcake_messages' => ['since' => 'created_at'],
        'botcake_chats' => ['since' => 'received_at'],
        'chatbot_customer_values' => ['scan' => ['updated_at', '>=', 'cutoff']],
        'botcake_psids' => ['scan' => ['updated_at', '>=', 'cutoff']],
        'chatbot_waits' => ['scan' => ['dispatched_at', 'null', null]],
        'chatbot_sequence_subscriptions' => ['scan' => ['status', 'in', ['active', 'paused']]],
        'address_notes' => ['all' => true],
    ];

    /** @return array<int, string> in copy order */
    public static function setup(): array
    {
        $out = [];
        foreach (Catalog::tables() as $table => [$strategy]) {
            if ($strategy === 'skip') continue;
            $setup = match ($strategy) {
                'map' => true,
                'special' => !in_array($table, self::LATER_SPECIAL, true),
                'host' => !in_array($table, self::HISTORY_HOST, true) && !isset(self::RECENT[$table]),
                default => in_array($table, self::SETUP_COPY, true),
            };
            if ($setup) $out[] = $table;
        }

        return $out;
    }

    /**
     * The tables whose source rows a phase run checks before writing (Planner $scope): the phase's $tables, less (setup
     * and history) those already copied to the end with no source row past their watermark: a retry does not scan them
     * again, as the run writes nothing there. Global checks (settings, users, page names, ids, columns) always run.
     *
     * @param array<int, string> $tables
     * @return array<int, string>
     */
    public static function scope(Context $ctx, string $phase, array $tables): array
    {
        // catchup runs in the freeze window: no per-table source scan (they ran for setup and recent; --plan warm before the freeze)
        if ($phase === 'catchup') return [];
        $out = [];
        foreach ($tables as $table) {
            $pk = Catalog::pk($table);
            $p = $ctx->progress($table);
            $finished = in_array($phase, ['setup', 'history'], true) && $pk !== null && !in_array($table, Specials::OWN, true)
                && !empty($p['done']) && (int) $ctx->source()->table($table)->max($pk) <= (int) $p['w'];
            if ($finished) continue;
            $out[] = $table;
            if ($table === 'macro_output') $out[] = OrderRows::TABLE; // written with its orders
        }

        return $out;
    }

    /** @return array<int, string> */
    public static function recent(): array
    {
        $order = array_keys(Catalog::tables());

        return array_values(array_filter($order, fn ($t) => isset(self::RECENT[$t])));
    }

    /** @return array<int, string> every table that is moved, in copy order */
    public static function all(): array
    {
        return array_values(array_filter(array_keys(Catalog::tables()), fn ($t) => Catalog::strategy($t) !== 'skip'));
    }

    public static function of(string $table): string
    {
        if ($table === 'macro_output_pages') return self::of('macro_output'); // written with its orders (Copier::orderPages)
        if (in_array($table, self::setup(), true)) return 'setup';
        if (isset(self::RECENT[$table])) return 'recent';

        return Catalog::strategy($table) === 'skip' ? 'skip' : 'history';
    }

    /**
     * The first id of $table whose $col is on or after $cutoff, by binary search on the id (each step one primary-key
     * read), or null when no row is that recent. Assumes the column grows with the id, as created_at does.
     */
    public static function firstIdSince(Connection $db, string $table, string $col, string $cutoff, string $pk = 'id'): ?int
    {
        $lo = (int) $db->table($table)->min($pk);
        $hi = (int) $db->table($table)->max($pk);
        if ($hi === 0) return null;
        $at = fn (int $id) => $db->table($table)->where($pk, '>=', $id)->orderBy($pk)->first([$pk, $col]);
        $last = $at($hi);
        if ($last === null || $last->{$col} === null || (string) $last->{$col} < $cutoff) return null;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            $r = $at($mid);
            if ($r === null) break;
            if ($r->{$col} !== null && (string) $r->{$col} >= $cutoff) $hi = $mid; // no row between $mid and this one
            else $lo = (int) $r->{$pk} + 1;
        }

        return $lo;
    }
}

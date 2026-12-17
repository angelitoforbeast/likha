<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Spec 368 (S-368.D): the app_settings keys whose values differ per company. The company's value lives in
 * `company.<co>.<key>` and wins over the plain `<key>`.
 *
 * - readKey(): the row to read: `company.<co>.<key>` when that row exists, else the plain key. A company with the row
 *   `company.<co>.settings.own_only` (spec 372: moved in from its own server) never falls back to the plain key.
 * - writeKey(): the row to write: `company.<co>.<key>` for a company other than the server's default. The default company
 *   keeps writing the plain key (unless its company row already exists), so a server with one company writes exactly the
 *   rows it wrote before, and a rollback reads the latest value.
 *
 * AppSetting::get/set go through here; code that reads app_settings directly wraps the key with readKey()/writeKey().
 */
final class CompanySetting
{
    public const KEYS = [
        'campaigns_cols', 'daily_summary_cols', 'owner_private_cols', 'owner_private_col_format',
        'encoder_checker_1_shift_times', 'item_stock_start', 'jnt_pickup_days_offset', 'jnt_sender_default_columns',
        'meta_ads.accounts', 'meta_ads.schedule', 'meta_ads.interval_minutes', 'meta_ads.write_mode',
        'meta_ads.account_health', 'meta_ads.data_health', 'meta_ads.first_seen', 'rts_projection_rates',
        'night_macro_import_enabled', 'night_likha_import_enabled', 'night_astra_enabled', 'night_import_time_1',
        'night_import_time_2', 'night_astra_time', 'night_astra_stop_time', 'night_astra_max_rows',
        'nexus_stock_last_synced_at', 'nexus_stock_synced_through', 'nexus_stock_last_error', 'nexus_stock_pending_days',
        'nexus_stock_unconfirmed_empty', 'nexus_stock_daily_pass', 'nexus_stock_history_done_from', 'hold_snapshot_time',
        'supply_dlo_color_rules', 'ui_supply_table_state', 'jnt_track_sync_auto', 'stock_returned_source',
        'chatblast.paused', // spec 368c #16: each company pauses its own chatblast
        // Spec 368d item 5: the order-encode settings of /order-encode/final (OrderEncodeFinalController::save) and the
        // import shadow's daily skip count that goes with the cap.
        'order_encode_import_shadow', 'order_encode_import_daily_cap', 'order_encode_import_skip_pages', 'order_encode_import_skipped',
        'order_encode_rules', 'order_encode_duplicate_hold', 'order_encode_spot_astra', 'order_encode_address_sequence',
        // Spec 368e merge (E2 open question 1): the Marketing head's AI follow-ups, each company its own switch,
        // auto-approve, monthly budget and prices (AiFollowups::DEFAULTS).
        'ai_followups.enabled', 'ai_followups.auto_approve', 'ai_followups.monthly_cap_php', 'ai_followups.php_per_usd',
        'ai_followups.input_usd_per_1m', 'ai_followups.output_usd_per_1m',
        // Spec 372r: the breakdown column settings, the Astra API key (encrypted) and the order-encode extract model;
        // the moved company keeps its own values.
        'breakdown_cols', 'breakdown_col_format', 'astra_encoder_api_key', 'order_encode_model_extract',
        // Spec 412 (amendment 412-1): the company's business type (orders, appointments; BusinessType).
        'business_type',
        // Spec 421: the company's Image Host (botcake.pro) API key, encrypted (Chatbot\ImageHost).
        'image_host.api_key',
        // Spec 422: the J&T waybill feed to TeleSMS: each company its own switch and its own cursor and last results.
        'telesms_waybills.enabled', 'telesms_waybills.state',
    ];

    /** Keys made of a prefix and a name or id (each such key is per company). */
    public const PREFIXES = ['meta_ads.app.'];

    public static function scoped(string $key): bool
    {
        if (in_array($key, self::KEYS, true)) return true;
        foreach (self::PREFIXES as $p) if (str_starts_with($key, $p)) return true;

        return false;
    }

    public static function companyKey(string $key, ?string $co = null): string
    {
        return 'company.' . ($co ?? Company::current()) . '.' . $key;
    }

    public static function readKey(string $key, ?string $co = null): string
    {
        if (!self::scoped($key)) return $key;
        $co ??= Company::current();
        if ($co === Company::default() && Company::single()) return $key;
        $ck = self::companyKey($key, $co);
        if (self::exists($ck)) return $ck;

        // Spec 372 (Q2): a company moved in from its own server reads only its own rows; without one, the code's default,
        // as on its own server (never the plain key, which is the server company's value)
        return $co !== Company::default() && self::exists(self::ownOnlyKey($co)) ? $ck : $key;
    }

    /**
     * Spec 372 (Q2): the row (value 1) that stops readKey() falling back to the plain key for company $co. The data move
     * writes it for the company it moves in; the server's own company never reads it.
     */
    public static function ownOnlyKey(string $co): string
    {
        return 'company.' . $co . '.settings.own_only';
    }

    public static function writeKey(string $key, ?string $co = null): string
    {
        if (!self::scoped($key)) return $key;
        $co ??= Company::current();
        $ck = self::companyKey($key, $co);
        if ($co !== Company::default()) return $ck;
        if (Company::single()) return $key;

        return self::exists($ck) ? $ck : $key;
    }

    /**
     * Reads several keys at once: [plain key => value] for the rows that exist (each through readKey()).
     * @param array<int, string> $keys
     */
    public static function many(array $keys, ?string $co = null): array
    {
        $map = [];
        foreach ($keys as $k) $map[self::readKey($k, $co)] = $k;
        $out = [];
        foreach (DB::table('app_settings')->whereIn('key', array_keys($map))->pluck('value', 'key') as $rowKey => $value) {
            $out[$map[$rowKey]] = $value;
        }

        return $out;
    }

    private static function exists(string $key): bool
    {
        try {
            return DB::table('app_settings')->where('key', $key)->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}

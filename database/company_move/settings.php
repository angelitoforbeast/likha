<?php

/*
 * Spec 372 (Q3): app_settings keys whose value differs between the moved company's database and this one.
 * Reviewed by hand; `company:move` refuses while a differing key is not listed here.
 *
 *   'company' : the key is per company. The moved company's value is written as `company.<co>.<key>`. The key must also be
 *               per company in the code (App\Support\CompanySetting::scoped()), else the tool refuses.
 *   'target'  : this database's value is used by both companies; the moved company's value is not copied.
 *
 * A name ending in `*` matches every key that starts with the part before it.
 * Start: only the keys spec 368 already made per company (CompanySetting::KEYS and PREFIXES).
 */
return [
    'campaigns_cols' => 'company',
    'daily_summary_cols' => 'company',
    'owner_private_cols' => 'company',
    'owner_private_col_format' => 'company',
    'encoder_checker_1_shift_times' => 'company',
    'item_stock_start' => 'company',
    'jnt_pickup_days_offset' => 'company',
    'jnt_sender_default_columns' => 'company',
    'meta_ads.accounts' => 'company',
    'meta_ads.schedule' => 'company',
    'meta_ads.interval_minutes' => 'company',
    'meta_ads.write_mode' => 'company',
    'meta_ads.account_health' => 'company',
    'meta_ads.data_health' => 'company',
    'meta_ads.first_seen' => 'company',
    'rts_projection_rates' => 'company',
    'night_macro_import_enabled' => 'company',
    'night_likha_import_enabled' => 'company',
    'night_astra_enabled' => 'company',
    'night_import_time_1' => 'company',
    'night_import_time_2' => 'company',
    'night_astra_time' => 'company',
    'night_astra_stop_time' => 'company',
    'night_astra_max_rows' => 'company',
    'nexus_stock_last_synced_at' => 'company',
    'nexus_stock_synced_through' => 'company',
    'nexus_stock_last_error' => 'company',
    'nexus_stock_pending_days' => 'company',
    'nexus_stock_unconfirmed_empty' => 'company',
    'nexus_stock_daily_pass' => 'company',
    'nexus_stock_history_done_from' => 'company',
    'hold_snapshot_time' => 'company',
    'supply_dlo_color_rules' => 'company',
    'ui_supply_table_state' => 'company',
    'jnt_track_sync_auto' => 'company',
    'stock_returned_source' => 'company',
    'meta_ads.app.*' => 'company',
];

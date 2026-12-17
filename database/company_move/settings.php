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
 * Start: only the keys spec 368 already made per company (CompanySetting::KEYS and PREFIXES), kept equal to them
 * (CatalogTest). Keys a company owns under its own name (`company.<co>.orders.channel_prefixes` of 368c-6,
 * `company.<co>.config.*`) are copied as the moved company's rows and need no marking here.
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
    // Spec 421: the company's own Image Host key (encrypted).
    'image_host.api_key' => 'company',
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
    // made per company after the first marking: 368c #16, 368d item 5, 368e merge (CompanySetting::KEYS)
    'chatblast.paused' => 'company',
    'order_encode_import_shadow' => 'company',
    'business_type' => 'company', // spec 412 (amendment 412-1): Orders or Appointments
    'telesms_waybills.enabled' => 'company', // spec 422: the J&T waybill feed switch
    'telesms_waybills.state' => 'company', // spec 422: the feed's cursor and last results
    'order_encode_import_daily_cap' => 'company',
    'order_encode_import_skip_pages' => 'company',
    'order_encode_import_skipped' => 'company',
    'order_encode_rules' => 'company',
    'order_encode_duplicate_hold' => 'company',
    'order_encode_spot_astra' => 'company',
    'order_encode_address_sequence' => 'company',
    'ai_followups.enabled' => 'company',
    'ai_followups.auto_approve' => 'company',
    'ai_followups.monthly_cap_php' => 'company',
    'ai_followups.php_per_usd' => 'company',
    'ai_followups.input_usd_per_1m' => 'company',
    'ai_followups.output_usd_per_1m' => 'company',
    // spec 372r: only in the source on the first production --plan; per company (CompanySetting::KEYS)
    'breakdown_cols' => 'company',
    'breakdown_col_format' => 'company',
    'astra_encoder_api_key' => 'company',
    'order_encode_model_extract' => 'company',
    'meta_ads.app.*' => 'company',

    // A migration's own undo note (2026_11_29_299100): this database's nav_links ids and their old places. The
    // source's value names the source's ids, so it is never copied (rehearsal 2026-12-13).
    'nav.299_chat_before' => 'target',
];

<?php

/*
 * Spec 372: `php artisan company:move` copies one company's rows from its own database (connection `source`) into this
 * server's database. Nothing here is a secret.
 */
return [
    // Added to every id of a moved row (and to every stored id that points at one).
    'offset' => (int) env('COMPANY_MOVE_OFFSET', 1000000000),

    'source_connection' => 'source',

    // The source server's APP_KEY (spec 371 delivers it here, mode 600): one line, the key exactly as APP_KEY is written
    // in an env file (`base64:...`). Read only through App\Support\CompanyMove\SourceAppKey.
    'source_app_key_file' => env('COMPANY_MOVE_SOURCE_KEY_FILE', storage_path('app/company-transfer/source-app-key')),

    // The reviewed list of app_settings keys whose values differ between the two databases (Q3).
    'settings_file' => database_path('company_move/settings.php'),

    // Rows per read from the source; halved for wide tables (see Copier).
    'batch' => (int) env('COMPANY_MOVE_BATCH', 5000),

    // Ids reserved above the source's current ids for rows written before the freeze: max(ratio x ids, minimum).
    'headroom_ratio' => 0.1,
    'headroom_min' => 10000,

    // Every source read is cut off after this many milliseconds (MySQL max_execution_time).
    'source_read_ms' => 15000,
];

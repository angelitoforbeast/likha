<?php

/*
 * Spec 372: `php artisan company:move` copies one company's rows from its own database (connection `source`) into this
 * server's database. Nothing here is a secret.
 */
return [
    // Added to every id of a moved row (and to every stored id that points at one).
    'offset' => (int) env('COMPANY_MOVE_OFFSET', 1000000000),

    'source_connection' => 'source',

    // The source server's APP_KEY comes from spec 371's reader, App\Support\CompanyTransfer\SourceAppKey::for($slug)
    // (storage/app/company-transfer/source-app-key-<slug>, mode 600); see App\Support\CompanyMove\SourceAppKey.

    // The reviewed list of app_settings keys whose values differ between the two databases (Q3).
    'settings_file' => database_path('company_move/settings.php'),

    // Page names that belong to the moving company although the target's own company uses them too (owner's ruling
    // 2026-12-13): see the file.
    'pages_file' => database_path('company_move/pages.php'),

    // Page ids of the botcake:stress-page test pages (BotcakeMock): their rows are never moved, --plan counts them.
    'stress_page_ids' => [990000000000001, 990000000000099],

    // How long a saved shared-channel scan (SharedChannels) is used before the freeze, in minutes (0: never). After the
    // freeze mark only a scan made after it is used.
    'scan_cache_minutes' => 60,

    // Rows per read from the source; halved for wide tables (see Copier).
    'batch' => (int) env('COMPANY_MOVE_BATCH', 5000),

    // Ids reserved above the source's current ids for rows written before the freeze: max(ratio x ids, minimum).
    'headroom_ratio' => 0.1,
    'headroom_min' => 10000,

    // Every source read is cut off after this many milliseconds (MySQL max_execution_time).
    'source_read_ms' => 15000,
];

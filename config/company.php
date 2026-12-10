<?php

/*
 * Spec 368: the company of this server. Every page, user and row belongs to one company; a page or user with no company
 * row belongs to `default`. Nothing reads the request host to choose a company.
 *
 * The companies themselves are app_settings rows (amendment 368-1), not code: `company.<slug>.name`, `.url`,
 * `.mail_from_address`, `.mail_from_name`, `.ref_prefix`, and the company's own credentials and settings as
 * `company.<slug>.config.<config key>` (secrets encrypted). Adding a company = adding rows. See App\Support\Company and
 * App\Support\CompanyConfig.
 */
return [
    // The server's own company (its slug, one of the company rows). Required: empty or unknown fails `company:check`.
    'default' => env('APP_COMPANY'),

    // Read the default company's rows (page_settings site/company, app_settings company.user.<id> and its
    // company.<slug>.config.* values). Off: the server has one company, none of those rows is read and every value comes
    // from env as today (S-368.I). The company list itself (company.<slug>.name/url/ref_prefix) is read either way, only
    // where a list is needed: one cache read per web request that needs it (a worker: at most one per 30 seconds), a
    // query only when the cache is empty.
    // Turn on (APP_COMPANY_ROWS=true) after `company:import-env`, or when a second company's pages and users move onto
    // the server.
    'rows' => (bool) env('APP_COMPANY_ROWS', false),

    // The company list when the database has no company rows (a database before the 368 seed migration): today's two
    // companies, the same file the seed migration writes. slug => ['name' => ..., 'url' => ..., 'ref_prefix' => ...].
    'list' => require dirname(__DIR__) . '/database/companies.php',
];

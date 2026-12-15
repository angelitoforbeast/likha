<?php

/*
 * Shared contract: the site page reads the bot may ask for (GET /api/gateway/site/reads/page/{key}), key => class
 * implementing App\Services\SiteReads\Pages\PageRead. A key that isn't here is 404.
 */
return [
    // Spec 395: Marketing Summary (/owner/private).
    'marketing-summary' => \App\Services\SiteReads\Pages\MarketingSummary\Items::class,
    'marketing-summary-columns' => \App\Services\SiteReads\Pages\MarketingSummary\Columns::class,
    'marketing-summary-data' => \App\Services\SiteReads\Pages\MarketingSummary\Data::class,
    'marketing-summary-page' => \App\Services\SiteReads\Pages\MarketingSummary\PageBreakdown::class,
    'marketing-summary-breakdown' => \App\Services\SiteReads\Pages\MarketingSummary\Breakdown::class,
    'marketing-summary-daily' => \App\Services\SiteReads\Pages\MarketingSummary\Daily::class,
    'marketing-summary-edit-logs' => \App\Services\SiteReads\Pages\MarketingSummary\EditLogs::class,
];

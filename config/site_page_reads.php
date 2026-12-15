<?php

/*
 * The shared contract's page reads (GET /api/gateway/site/reads/page/{key}): key => class implementing
 * App\Services\SiteReads\Pages\PageRead. A key not listed here is 404.
 */
return [
    // Spec 396: the marketing pages.
    'ads_daily_output' => \App\Services\SiteReads\Pages\AdsDailyOutputRead::class,
    'cpp_timeline' => \App\Services\SiteReads\Pages\CppTimelineRead::class,
    'cpp_hourly' => \App\Services\SiteReads\Pages\CppHourlyRead::class,
    'cpp_hourly_totals' => \App\Services\SiteReads\Pages\CppHourlyTotalsRead::class,
    'retrieve' => \App\Services\SiteReads\Pages\RetrieveRead::class,
    'retrieve_export' => \App\Services\SiteReads\Pages\RetrieveExportRead::class,
];

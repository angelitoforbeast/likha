<?php

use App\Services\SiteReads\Pages;

/*
 * Spec 393 (shared contract): the site pages the bot reads through GET /api/gateway/site/reads/page/{key}. Each class
 * implements App\Services\SiteReads\Pages\PageRead and mirrors one site menu page (its navPath()).
 * Spec 398 (integration): one registry for the keys of specs 393 to 397.
 */
return [
    // Spec 393: order pages.
    'order-summary' => Pages\OrderSummaryRead::class,
    'pending-rate' => Pages\PendingRateRead::class,
    'encoding-timetable' => Pages\EncodingTimetableRead::class,
    'address-search' => Pages\AddressSearchRead::class,
    'purchases' => Pages\PurchasesRead::class,
    'macro-orders' => Pages\MacroOrdersRead::class,
    // Spec 394: Checker 1.
    'checker1' => Pages\Checker1\Checker1Read::class,
    'checker1-idle-summary' => Pages\Checker1\Checker1IdleSummaryRead::class,
    'checker1-ai-logs' => Pages\Checker1\Checker1AiLogsRead::class,
    // Spec 395: Marketing Summary (/owner/private).
    'marketing-summary' => Pages\MarketingSummary\Items::class,
    'marketing-summary-columns' => Pages\MarketingSummary\Columns::class,
    'marketing-summary-page' => Pages\MarketingSummary\PageBreakdown::class,
    'marketing-summary-breakdown' => Pages\MarketingSummary\Breakdown::class,
    'marketing-summary-daily' => Pages\MarketingSummary\Daily::class,
    'marketing-summary-edit-logs' => Pages\MarketingSummary\EditLogs::class,
    // Spec 396: the marketing pages (their keys use underscores, as built).
    'ads_daily_output' => Pages\AdsDailyOutputRead::class,
    'cpp_timeline' => Pages\CppTimelineRead::class,
    'cpp_hourly' => Pages\CppHourlyRead::class,
    'cpp_hourly_totals' => Pages\CppHourlyTotalsRead::class,
    'retrieve' => Pages\RetrieveRead::class,
    'retrieve_export' => Pages\RetrieveExportRead::class,
    // Spec 397: the shipping pages.
    'rts' => Pages\Shipping\RtsRead::class,
    'hold' => Pages\Shipping\HoldRead::class,
    'hold-download' => Pages\Shipping\HoldDownloadRead::class,
    'supply' => Pages\Shipping\SupplyRead::class,
    // Spec 423: Supply Finance (Transactions), view only; access by SupplyAccess (PageReadAccess).
    'finance-supply' => Pages\FinanceSupplyRead::class,
];

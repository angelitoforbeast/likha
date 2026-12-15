<?php

use App\Services\SiteReads\Pages;

/*
 * Spec 393 (shared contract): the site pages the bot reads through GET /api/gateway/site/reads/page/{key}. Each class
 * implements App\Services\SiteReads\Pages\PageRead and mirrors one site menu page (its navPath()).
 */
return [
    'order-summary' => Pages\OrderSummaryRead::class,
    'pending-rate' => Pages\PendingRateRead::class,
    'encoding-timetable' => Pages\EncodingTimetableRead::class,
    'address-search' => Pages\AddressSearchRead::class,
    'purchases' => Pages\PurchasesRead::class,
    'macro-orders' => Pages\MacroOrdersRead::class,
];

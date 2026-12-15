<?php

// Spec 397: a site page's file export for the bot (GET /api/gateway/site/reads/export/{key}): key => class implementing
// App\Services\SiteReads\Pages\PageExport. A key not listed here answers 404 not_found.
return [
    'hold-download' => \App\Services\SiteReads\Pages\Shipping\HoldDownloadExport::class,
];

<?php

// The shared contract's generic page reads (GET /api/gateway/site/reads/page/{key}): key => class implementing
// App\Services\SiteReads\Pages\PageRead. A key not listed here answers 404 not_found.
return [
    // Spec 397: the shipping pages.
    'rts' => \App\Services\SiteReads\Pages\Shipping\RtsRead::class,
    'hold' => \App\Services\SiteReads\Pages\Shipping\HoldRead::class,
    'hold-download' => \App\Services\SiteReads\Pages\Shipping\HoldDownloadRead::class,
    'supply' => \App\Services\SiteReads\Pages\Shipping\SupplyRead::class,
];

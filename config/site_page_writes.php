<?php

/*
 * Spec 394: the signed page writes, POST /api/gateway/site/writes/{action}. Each class implements
 * App\Services\SiteReads\Pages\PageWrite. Actions: lower case letters, digits and hyphens.
 */
return [
    'checker1-update-field' => \App\Services\SiteReads\Pages\Checker1\Checker1UpdateField::class,
    'checker1-bulk-update' => \App\Services\SiteReads\Pages\Checker1\Checker1BulkUpdate::class,
    'checker1-validate' => \App\Services\SiteReads\Pages\Checker1\Checker1Validate::class,
];

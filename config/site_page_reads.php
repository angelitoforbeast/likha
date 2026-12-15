<?php

/*
 * Shared contract (specs 393/394): the signed page reads, GET /api/gateway/site/reads/page/{key}. Each class implements
 * App\Services\SiteReads\Pages\PageRead. Keys: lower case letters, digits and hyphens.
 */
return [
    'checker1' => \App\Services\SiteReads\Pages\Checker1\Checker1Read::class,
    'checker1-idle-summary' => \App\Services\SiteReads\Pages\Checker1\Checker1IdleSummaryRead::class,
    'checker1-ai-logs' => \App\Services\SiteReads\Pages\Checker1\Checker1AiLogsRead::class,
];

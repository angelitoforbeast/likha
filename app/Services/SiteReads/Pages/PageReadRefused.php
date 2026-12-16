<?php

namespace App\Services\SiteReads\Pages;

/**
 * Spec 393: a page read stopped with no partial answer. $reason is the 357 error code the read answers with:
 * too_large (a source statement over its cap), too_slow (the time budget ran out) or filters (a parameter the read can't use).
 */
final class PageReadRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

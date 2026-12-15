<?php

namespace App\Services\SiteReads\Pages;

/** A read refused with one of the envelope's codes (too_large, too_slow, filters, empty). */
class PageReadRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

<?php

namespace App\Services\SiteReads\Pages;

/** A page read stopped with no partial answer; $reason is a SiteReadResponse error code (too_large, too_slow, ...). */
final class PageReadRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

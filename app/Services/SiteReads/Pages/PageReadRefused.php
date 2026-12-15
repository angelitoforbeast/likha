<?php

namespace App\Services\SiteReads\Pages;

/**
 * A page read that answers one of the read API's error codes (SiteReadResponse::STATUS): `actor` (the page refuses this
 * person), `filters` (the page refuses the parameters), `too_slow`, `too_large` or `unavailable`. Never a partial answer.
 */
final class PageReadRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

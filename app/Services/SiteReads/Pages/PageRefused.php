<?php

namespace App\Services\SiteReads\Pages;

use RuntimeException;

/**
 * A page read or write refused with a fixed code (the answers' error words). $text is a fixed sentence for the person
 * (never data from the request); $extra fixed-shape details (e.g. the ids of the rows that moved).
 */
final class PageRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $text = null, public readonly array $extra = [])
    {
        parent::__construct($reason);
    }
}

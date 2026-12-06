<?php

namespace App\Services\SiteRead;

/**
 * Results can't be answered safely now (busy lock, cache failure, or a stored copy of an unexpected shape): 503.
 * For a rejected copy, $reason and $field say why and where (a field path or a cap name from this code, never a value),
 * so the warning log can point at the cause without carrying any stored data.
 */
final class ResultsUnavailable extends \RuntimeException
{
    public function __construct(public readonly ?string $reason = null, public readonly ?string $field = null)
    {
        parent::__construct('results unavailable');
    }
}

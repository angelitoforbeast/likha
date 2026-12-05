<?php

namespace App\Services\Chatbot;

use RuntimeException;

/**
 * A table step that cannot finish (spec 355): the message is the short reason shown in the run, the Test tab and the
 * history, so it never holds a key, a link, a query or a raw answer. $outage marks a source that did not answer (no answer,
 * timeout, 5xx, quota): those count toward the short pause of the source (TableStep::BREAKER_*).
 */
class TableStepFailed extends RuntimeException
{
    public function __construct(string $reason, public readonly bool $outage = false)
    {
        parent::__construct(mb_substr($reason, 0, 200));
    }
}

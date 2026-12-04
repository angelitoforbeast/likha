<?php

namespace App\Services\SiteRead;

/** Results can't be answered safely now (busy lock, cache failure, or a stored copy of an unexpected shape): 503. */
final class ResultsUnavailable extends \RuntimeException
{
}

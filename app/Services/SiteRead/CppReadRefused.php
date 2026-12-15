<?php

namespace App\Services\SiteRead;

/** Spec 388: the CPP read stopped with no partial answer; $code is the 357 error code (too_large or too_slow). */
final class CppReadRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

<?php

namespace App\Support;

/** Spec 368c D6: background work was asked to run as a company that is not active on this server. */
final class CompanyInactive extends \RuntimeException
{
    public function __construct(public readonly string $company)
    {
        parent::__construct("Company not active on this server: {$company}");
    }
}

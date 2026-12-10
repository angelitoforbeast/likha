<?php

namespace App\Http\Middleware;

use App\Support\Company;
use App\Support\CompanyConfig;
use Closure;
use Illuminate\Http\Request;

/**
 * Spec 368 (amendment 368-1): a signed-in user's request runs with the user's company's config values (its keys,
 * sender, mail-from). Off (APP_COMPANY_ROWS=false): nothing is read, every request runs with today's env values.
 */
class ApplyCompanyConfig
{
    public function handle(Request $request, Closure $next)
    {
        if (config('company.rows')) CompanyConfig::apply(Company::current());

        return $next($request);
    }
}

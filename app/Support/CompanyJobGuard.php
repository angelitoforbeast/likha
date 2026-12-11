<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Spec 368c D6: a queued job that meets an inactive company (Company::runAs throws CompanyInactive) is dropped once:
 * one log line (COMPANY_INACTIVE_SKIPPED: company, job class) and the job ends as done, so it is not retried and does
 * not go to failed_jobs. Any other exception passes through as before. A Bus pipe (Bus::pipeThrough, AppServiceProvider),
 * so it covers every job, queued or run now; with one company it adds no query and changes nothing.
 */
final class CompanyJobGuard
{
    public const LOG = 'COMPANY_INACTIVE_SKIPPED';

    public function handle(mixed $command, Closure $next): mixed
    {
        try {
            return $next($command);
        } catch (CompanyInactive $e) {
            Log::warning(self::LOG, ['company' => $e->company, 'job' => is_object($command) ? $command::class : gettype($command)]);

            return null;
        }
    }
}

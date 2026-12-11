<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Spec 368c D6: a queued job that meets an inactive company (Company::runAs throws CompanyInactive) is dropped once:
 * one log line (COMPANY_INACTIVE_SKIPPED: company, job class) and the job ends as done, so it is not retried and does
 * not go to failed_jobs. Any other exception passes through as before. A Bus pipe (Bus::pipeThrough, AppServiceProvider),
 * so it covers every job, queued or run now; with one company it adds no query and changes nothing.
 *
 * Spec 368d item 4: a queued job whose dispatching company is no longer active was refused by Company::enterJob (in the
 * JobProcessing listener, outside this pipe); Company::refuseJob() throws that refusal here, so it is dropped the same way.
 */
final class CompanyJobGuard
{
    public const LOG = 'COMPANY_INACTIVE_SKIPPED';

    public function handle(mixed $command, Closure $next): mixed
    {
        try {
            Company::refuseJob();

            return $next($command);
        } catch (CompanyInactive $e) {
            Log::warning(self::LOG, ['company' => $e->company, 'job' => is_object($command) ? $command::class : gettype($command)]);

            return null;
        }
    }
}

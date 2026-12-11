<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use App\Support\CompanyJobGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** A job that runs its work as one company (Company::runAs). */
class RunsAsCompanyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public static int $ran = 0;

    public function __construct(public string $company, public bool $boom = false)
    {
    }

    public function handle(): void
    {
        Company::runAs($this->company, function () {
            if ($this->boom) throw new \RuntimeException('other failure');
            self::$ran++;
        });
    }
}

/**
 * Spec 368c D6 (reviewer's answer 3): a job that fails with CompanyInactive is dropped once with the log line
 * COMPANY_INACTIVE_SKIPPED (company, job class): not retried, not in failed_jobs. Other failures as before.
 */
class InactiveCompanyJobTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/0001_01_01_000002_create_jobs_table.php']]);
        config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => config('database.default')]);
        RunsAsCompanyJob::$ran = 0;
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--backoff' => 0]);
    }

    public function test_a_job_of_an_inactive_company_is_dropped_once_with_a_log_line(): void
    {
        Log::spy();
        RunsAsCompanyJob::dispatch('incepxion'); // listed by the seed rows, not active
        $this->assertSame(1, DB::table('jobs')->count());

        $this->work();

        $this->assertSame(0, RunsAsCompanyJob::$ran);
        $this->assertSame(0, DB::table('jobs')->count(), 'not released for a retry');
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'not in failed_jobs');
        Log::shouldHaveReceived('warning')->once()->with(CompanyJobGuard::LOG, ['company' => 'incepxion', 'job' => RunsAsCompanyJob::class]);
    }

    public function test_the_same_job_runs_once_the_company_is_active(): void
    {
        ActiveCompanies::activate('incepxion');
        RunsAsCompanyJob::dispatch('incepxion');
        $this->work();
        $this->assertSame(1, RunsAsCompanyJob::$ran);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_other_failures_are_retried_as_before(): void
    {
        ActiveCompanies::activate('incepxion');
        RunsAsCompanyJob::dispatch('incepxion', true);
        $this->work();
        $this->assertSame(1, DB::table('jobs')->count(), 'released for its next try');
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_run_now_an_inactive_company_job_is_skipped_too(): void
    {
        Log::spy();
        RunsAsCompanyJob::dispatchSync('incepxion');
        $this->assertSame(0, RunsAsCompanyJob::$ran);
        Log::shouldHaveReceived('warning')->once()->with(CompanyJobGuard::LOG, ['company' => 'incepxion', 'job' => RunsAsCompanyJob::class]);
    }
}

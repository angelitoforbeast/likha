<?php

namespace Tests\Feature\Company\S368d\A;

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
use Tests\Feature\Company\ActiveCompanies;
use Tests\Feature\Company\CompanyTestCase;

/** A job that does not call runAs itself: it only uses the company it was dispatched with. */
class RecordsCompanyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, string> */
    public static array $ran = [];

    public function handle(): void
    {
        self::$ran[] = Company::current();
    }
}

/**
 * Spec 368d slice A item 4: Company::enterJob refuses a job of a company that is not active (CompanyInactive), and
 * CompanyJobGuard drops the job once with its log line: not run, not retried, not in failed_jobs.
 */
class InactiveJobCompanyTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/0001_01_01_000002_create_jobs_table.php']]);
        config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => config('database.default')]);
        RecordsCompanyJob::$ran = [];
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--backoff' => 0]);
    }

    public function test_item4_a_job_queued_by_a_company_made_inactive_is_dropped_once(): void
    {
        Log::spy();
        ActiveCompanies::activate('incepxion');
        Company::as('incepxion', function () { RecordsCompanyJob::dispatch(); }); // no return: the PendingDispatch is sent inside as()
        $this->assertSame(1, DB::table('jobs')->count());
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey('incepxion')], ['value' => '0']);
        Company::flush();

        $this->work();

        $this->assertSame([], RecordsCompanyJob::$ran, 'not run as an inactive company');
        $this->assertSame(0, DB::table('jobs')->count(), 'not released for a retry');
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'not in failed_jobs');
        Log::shouldHaveReceived('warning')->once()->with(CompanyJobGuard::LOG, ['company' => 'incepxion', 'job' => RecordsCompanyJob::class]);
        $this->assertSame('likha', Company::current(), 'the worker is back to its own company');
    }

    public function test_item4_enter_job_throws_for_an_inactive_company_and_leave_job_restores(): void
    {
        try {
            Company::enterJob('j1', 'incepxion');
            $this->fail('no CompanyInactive');
        } catch (\App\Support\CompanyInactive $e) {
            $this->assertSame('incepxion', $e->company);
        }
        Company::leaveJob('j1');
        $this->assertSame('likha', Company::current());
    }

    public function test_item4_jobs_of_active_companies_run_as_before(): void
    {
        ActiveCompanies::activate('incepxion');
        Company::as('incepxion', function () { RecordsCompanyJob::dispatch(); }); // no return: the PendingDispatch is sent inside as()
        RecordsCompanyJob::dispatch();
        $this->work();
        $this->work();
        $this->assertSame(['incepxion', 'likha'], RecordsCompanyJob::$ran);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_item4_one_company_the_job_runs_and_reads_no_row(): void
    {
        config(['company.rows' => false]);
        RecordsCompanyJob::dispatch();
        DB::flushQueryLog();
        DB::enableQueryLog();
        Company::enterJob('j2', 'likha');
        Company::leaveJob('j2');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->work();
        $this->assertSame(['likha'], RecordsCompanyJob::$ran);
    }
}

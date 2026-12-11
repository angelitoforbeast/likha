<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** S-368.H: a "delete all" deletes only the current company's rows. */
class DeleteAllTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
        });
        Schema::create('offline_ads', function (Blueprint $t) {
            $t->id();
            $t->string('campaign_name')->nullable();
        });
        Schema::create('payment_activity_ads_manager', function (Blueprint $t) {
            $t->id();
            $t->string('transaction_id')->nullable();
        });
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368100_add_host_scope_to_ads_upload_tables.php']]);
    }

    private function macroRows(): void
    {
        DB::table('macro_output')->insert([['PAGE' => 'Shop L'], ['PAGE' => 'Shop L'], ['PAGE' => 'Shop I'], ['PAGE' => 'Shop I2'], ['PAGE' => 'No Row Page']]);
    }

    public function test_S_368_H_likha_deletes_all_and_the_incepxion_rows_remain(): void
    {
        $this->twoCompanies();
        $this->macroRows();
        $this->userOf(5, 'likha');
        $this->actingAs((new \App\Models\User())->forceFill(['id' => 5]));

        // Spec 368c D9: two active companies; a page with no company row belongs to no company and is not deleted.
        $this->assertSame(2, Company::deleteAll('macro_output', 'PAGE'));
        $this->assertSame(['No Row Page', 'Shop I', 'Shop I2'], DB::table('macro_output')->orderBy('PAGE')->pluck('PAGE')->all());
    }

    public function test_S_368_H_incepxion_deletes_all_and_the_likha_rows_remain(): void
    {
        $this->twoCompanies();
        $this->macroRows();
        $this->userOf(6, 'incepxion');
        $this->actingAs((new \App\Models\User())->forceFill(['id' => 6]));

        $this->assertSame(2, Company::deleteAll('macro_output', 'PAGE'));
        $this->assertSame(['No Row Page', 'Shop L', 'Shop L'], DB::table('macro_output')->orderBy('PAGE')->pluck('PAGE')->all());
    }

    public function test_S_368_H_host_scope_tables_keep_the_other_company_rows(): void
    {
        $this->twoCompanies();
        DB::table('offline_ads')->insert([['campaign_name' => 'today', 'host_scope' => null], ['campaign_name' => 'L', 'host_scope' => 'likha'],
            ['campaign_name' => 'I', 'host_scope' => 'incepxion']]);
        DB::table('payment_activity_ads_manager')->insert([['transaction_id' => 't1', 'host_scope' => null], ['transaction_id' => 't2', 'host_scope' => 'incepxion']]);

        Company::as('likha', fn () => Company::deleteAll('offline_ads', 'host_scope', 'host'));
        $this->assertSame(['I'], DB::table('offline_ads')->pluck('campaign_name')->all());
        Company::as('incepxion', fn () => Company::deleteAll('payment_activity_ads_manager', 'host_scope', 'host'));
        $this->assertSame(['t1'], DB::table('payment_activity_ads_manager')->pluck('transaction_id')->all());
    }

    public function test_S_368_I_one_company_server_empties_the_table_as_before(): void
    {
        $this->macroRows();
        $this->assertTrue(Company::single());
        $this->assertNull(Company::deleteAll('macro_output', 'PAGE'), 'TRUNCATE, as before');
        $this->assertSame(0, DB::table('macro_output')->count());
    }

    public function test_inserts_carry_the_company_only_for_a_non_default_company(): void
    {
        $this->assertSame([], Company::hostColumns('likha'));
        $this->assertSame(['host_scope' => 'incepxion'], Company::hostColumns('incepxion'));
    }

    public function test_a_queued_job_runs_as_the_company_that_dispatched_it(): void
    {
        $this->twoCompanies();
        CompanySeenJob::$seen = null;
        Company::as('incepxion', function () { dispatch(new CompanySeenJob()); });
        $this->assertSame('incepxion', CompanySeenJob::$seen);
        $this->assertSame('likha', Company::current(), 'the context is restored after the job');
    }
}

class CompanySeenJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Foundation\Bus\Dispatchable, \Illuminate\Queue\InteractsWithQueue, \Illuminate\Bus\Queueable;

    public static ?string $seen = null;

    public function handle(): void
    {
        self::$seen = Company::current();
    }
}

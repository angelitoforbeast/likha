<?php

namespace Tests\Feature\CompanyMove;

use App\Models\NightRunStep;
use App\Services\OrderEncode\ForbeastOrders;
use App\Support\Company;

/** Spec 372 (Q2): moved orders keep their old ref, with the reverse lookup; night_run_steps per company. */
class OldRefsAndNightStepsTest extends MoveTestCase
{
    public function test_a_moved_order_keeps_its_old_ref_and_the_ref_finds_the_row_again(): void
    {
        $this->user($this->src(), 1, 'one@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->src()->table('macro_output')->insert([['id' => 41, 'PAGE' => 'Likha Shop', 'created_at' => now()], ['id' => 42, 'PAGE' => 'Likha Shop', 'created_at' => now()]]);
        $this->tgt()->table('macro_output')->insert(['id' => 41, 'PAGE' => 'Incep Shop', 'created_at' => now()]);
        foreach (['setup', 'recent'] as $phase) $this->assertSame(0, $this->move(['--phase' => $phase]));
        Company::flush();
        \App\Support\CompanyMove\MovedOrders::flush();

        $this->assertSame('likha-mo-41', ForbeastOrders::ref(self::OFFSET + 41));
        $this->assertSame('likha-mo-42', ForbeastOrders::ref(self::OFFSET + 42, 'Likha Shop'));
        $this->assertSame('incepxion-mo-41', ForbeastOrders::ref(41));
        $this->assertSame(self::OFFSET + 41, ForbeastOrders::rowIdOfRef('likha-mo-41'));
        $this->assertSame(41, ForbeastOrders::rowIdOfRef('incepxion-mo-41'));
        $this->assertNull(ForbeastOrders::rowIdOfRef('nobody-mo-41'));

        // a Likha order made here after the switch gets an id above the reserved range and keeps it in its ref
        $new = (int) $this->tgt()->table('macro_output')->insertGetId(['PAGE' => 'Likha Shop', 'created_at' => now()]);
        $this->assertGreaterThan(self::OFFSET + 42 + 99, $new);
        $this->assertSame('likha-mo-' . $new, ForbeastOrders::ref($new));
        $this->assertSame($new, ForbeastOrders::rowIdOfRef('likha-mo-' . $new));
    }

    public function test_a_one_company_server_reads_nothing_for_a_ref(): void
    {
        config(['company.default' => 'likha']);
        Company::flush();
        \App\Support\CompanyMove\MovedOrders::flush();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->assertSame('likha-mo-12', ForbeastOrders::ref(12));
        $this->assertSame(12, ForbeastOrders::rowIdOfRef('likha-mo-12'));
        $this->assertSame([], array_filter(\Illuminate\Support\Facades\DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'macro_output')));
    }

    public function test_the_372_migration_lets_two_companies_have_the_same_night_step_and_reruns_safely(): void
    {
        $indexes = collect(\Illuminate\Support\Facades\Schema::getIndexes('night_run_steps'))->keyBy('name');
        $this->assertTrue($indexes->has('night_run_steps_night_date_kind_company_unique'));
        $this->assertFalse($indexes->has('night_run_steps_night_date_kind_unique'));

        $this->setting($this->tgt(), Company::USER_PREFIX . '99', 'likha'); // two companies on this server
        Company::flush();
        \App\Support\CompanyMove\MovedOrders::flush();
        $row = ['night_date' => '2026-12-11', 'kind' => 'astra', 'state' => 'done', 'trigger' => 'schedule'];
        NightRunStep::create($row);
        Company::as('likha', fn () => NightRunStep::create($row));
        $this->assertSame(2, NightRunStep::withoutGlobalScopes()->count());
        $this->assertSame(1, NightRunStep::count()); // each company sees its own step
        $this->expectException(\Illuminate\Database\QueryException::class);
        \Illuminate\Support\Facades\DB::table('night_run_steps')->insert($row); // still one per night, kind and company

        $migration = require base_path('database/migrations/2026_12_11_372100_add_host_scope_to_night_run_steps.php');
        $migration->up(); // rerun: nothing to do
    }

    public function test_the_372_migration_is_one_mysql_statement(): void
    {
        $migration = require base_path('database/migrations/2026_12_11_372100_add_host_scope_to_night_run_steps.php');
        $this->assertSame('ALTER TABLE `night_run_steps` DROP INDEX `night_run_steps_night_date_kind_unique`, ADD UNIQUE `night_run_steps_night_date_kind_company_unique` (`night_date`, `kind`, `host_key`)',
            $migration->swapSql('night_run_steps', 'night_run_steps_night_date_kind_unique', 'night_run_steps_night_date_kind_company_unique', ['night_date', 'kind', 'host_key']));
    }
}

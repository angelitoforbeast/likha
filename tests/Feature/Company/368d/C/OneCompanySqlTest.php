<?php

namespace Tests\Feature\Company\Slice368dC;

require_once __DIR__ . '/SliceCTestCase.php';

use App\Jobs\ConsolidateAndMergeJntV2Run;
use App\Jobs\CreateJntOrder;
use App\Models\FeeSetting;
use App\Models\JntWaybillPrintRun;
use App\Models\MacroImportRun;
use App\Models\MacroOutput;
use App\Services\OrderEncode\OrderChannels;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 368d slice C, "one company changes nothing": only the server's company (company rows on, no other company active,
 * no page or user naming one). Every family of this slice sends today's SQL: no host_scope, no macro_output_pages read,
 * no page list, the same cache keys; the converted order reads are Company::scope's SQL and bindings to the letter.
 * Also the migrations of this slice (rerun-safe, one statement each).
 */
class OneCompanySqlTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Schema::table('macro_output', function (\Illuminate\Database\Schema\Blueprint $t) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('macro_output', 'all_user_input')) $t->text('all_user_input')->nullable();
        });
        $this->mysqlFunctions();
        $this->assertTrue(Company::single());
    }

    /** Item 4: OrderPages::scope is Company::scope, SQL and bindings, for every query shape the converted reads use. */
    public function test_S_368d_C4_one_company_order_reads_are_company_scope_to_the_letter(): void
    {
        $this->macro('Shop L');
        $shapes = [
            'eloquent' => [fn () => MacroOutput::query(), 'PAGE'],
            'eloquent whereIn' => [fn () => MacroOutput::whereIn('id', [1, 2]), 'PAGE'],
            'table' => [fn () => DB::table('macro_output'), 'PAGE'],
            'alias' => [fn () => DB::table('macro_output as mo'), 'mo.PAGE'],
            'join' => [fn () => DB::table('jnt_shipments as s')->join('macro_output as m', 'm.id', '=', 's.macro_output_id'), 'm.PAGE'],
            'left join' => [fn () => DB::table('night_astra_rows as r')->leftJoin('macro_output as m', 'm.id', '=', 'r.macro_output_id'), 'm.PAGE'],
        ];
        foreach ($shapes as $name => [$q, $col]) {
            foreach ([null, 'likha'] as $co) {
                $a = OrderPages::scope($q(), $col, $co);
                $b = Company::scope($q(), $col, $co);
                $this->assertSame([$b->toSql(), $b->getBindings()], [$a->toSql(), $a->getBindings()], $name);
            }
        }
        $this->assertSame([], $this->sqlOf(function () {
            OrderPages::ensure(1, 'Shop L');
            OrderPages::ensurePageName('TELE Ana');
            $this->assertSame('likha', OrderPages::companyOf(1, 'TELE Ana'));
        }), 'id checks: no SQL, as Company::ensurePage / ofPage');
    }

    /** Item 4: the screens of each family. */
    public function test_S_368d_C4_one_company_screens_send_todays_sql(): void
    {
        $this->signIn('likha');
        $this->macro('Shop L', ['ts_date' => '2026-12-01']);
        $this->macro('TELE Ana', ['ts_date' => '2026-12-01']);
        $screens = [
            'orders' => fn () => $this->get('/encoder/checker_1?date=2026-12-01')->assertOk(),
            'macro list' => fn () => $this->get('/macro/gsheet/index')->assertOk(),
            'encoder' => fn () => $this->get('/encoder/pending-rate?start_date=2026-12-01&end_date=2026-12-01')->assertOk(),
            'report' => fn () => $this->postJson('/macro/export/count', ['table' => 'macro_output'])->assertOk(),
            'tally' => fn () => $this->get('/orders/tally')->assertOk(),
            'jnt orders' => fn () => $this->get('/jnt/orders?date=2026-12-01')->assertOk(),
            'print' => fn () => $this->get('/jnt/waybills/print?date=2026-12-01')->assertOk(),
            'shipments' => fn () => $this->get('/jnt/shipments')->assertOk(),
        ];
        foreach ($screens as $family => $call) $this->assertTodaysSql($this->sqlOf($call), $family);
        $this->assertSame(2, (int) $this->get('/orders/tally')->viewData('totals')['macro_output']);
    }

    /** Item 1: the booking reads no order company (no side table, no page lookup) and keeps its cache key. */
    public function test_S_368d_C1_one_company_booking_sends_todays_sql(): void
    {
        $this->signIn('likha');
        DB::table('page_sender_mappings')->insert(['PAGE' => 'TELE Ana', 'SENDER_NAME' => 'TELE SENDER', 'created_at' => now(), 'updated_at' => now()]);
        $order = $this->macro('TELE Ana');
        $sid = (int) DB::table('jnt_shipments')->insertGetId(['macro_output_id' => $order, 'status' => 'NEW', 'created_at' => now(), 'updated_at' => now()]);
        config(['jnt.base_url' => 'https://jnt.test', 'jnt.credentials' => ['eccompanyid' => 'EC-L', 'customerid' => 'CU-L', 'secret' => 's', 'api_key' => null]]);

        $sql = $this->sqlOf(function () use ($sid) {
            try {
                (new CreateJntOrder($sid))->handle();
            } catch (\Throwable) {
                // The fake J&T answers nothing useful; only the SQL is checked.
            }
        });
        $this->assertTodaysSql($sql, 'booking');
        $this->assertStringNotContainsString('select "PAGE" from "macro_output"', implode("\n", $sql));
        $this->assertTrue(Cache::has('jnt_sender_opts:TELE Ana'));
    }

    /** Item 2: today's one statement and rule (at most one distinct run: TRUNCATE). */
    public function test_S_368d_C2_one_company_cleanup_check_is_todays_statement(): void
    {
        DB::table('from_jnts_2_staging')->insert(['bulk_run_id' => 7, 'waybill_number' => 'A']);
        $job = new ConsolidateAndMergeJntV2Run(5);
        $only = new \ReflectionMethod($job, 'onlyRunIn');
        $result = null;
        $sql = $this->sqlOf(function () use ($only, $job, &$result) {
            $result = $only->invoke($job, 'from_jnts_2_staging', 5);
        });
        $this->assertSame(['SELECT COUNT(DISTINCT bulk_run_id) as cnt FROM from_jnts_2_staging'], $sql);
        $this->assertTrue($result); // today's rule, unchanged with one company
    }

    /** Item 3: the id-taking routes read nothing more and filter nothing. */
    public function test_S_368d_C3_one_company_id_routes_send_todays_sql(): void
    {
        Storage::fake('local');
        $user = $this->signIn('likha');
        $run = (int) JntWaybillPrintRun::query()->create(['created_by' => $user->id, 'status' => 'finished', 'date' => '2026-12-01', 'mode' => 'all'])->id;
        Storage::disk('local')->put("jnt_waybills/bulk_runs/run_{$run}/a.pdf", '%PDF');
        $fee = FeeSetting::create(['setting_key' => 'cod_fee_rate', 'setting_value' => 0.02, 'effective_date' => '2026-12-01', 'host_scope' => 'likha']);
        $import = MacroImportRun::create(['started_by' => $user->id, 'status' => 'running', 'total_settings' => 1]);

        $files = $this->sqlOf(function () use ($run) {
            $this->get('/jnt/waybills/files')->assertOk();
            $this->get("/jnt/waybills/files/download/{$run}/a.pdf")->assertOk();
        });
        $this->assertTodaysSql($files, 'waybill files');
        $this->assertSame(1, count(array_filter($files, fn ($s) => str_contains($s, 'jnt_waybill_print_runs')))); // the index's own read only

        $feeSql = $this->sqlOf(fn () => $this->put('/jnt/fee-settings/' . $fee->id, ['setting_value' => 0.03, 'effective_date' => '2026-12-01'])->assertRedirect());
        $this->assertSame(1, count(array_filter($feeSql, fn ($s) => str_starts_with($s, 'select') && str_contains($s, 'fee_settings') && str_contains($s, '"id" = ?')))); // the route binding only

        $this->assertTodaysSql($this->sqlOf(function () {
            $this->post('/jnt/return/scanned/upload', ['waybills' => "WB1\nWB2", 'scanned_at' => '2026-12-10'])->assertRedirect();
            $this->get('/jnt/return/scanned?start_date=2026-12-01&end_date=2026-12-31')->assertOk();
            $this->delete('/jnt/return/scanned/' . DB::table('jnt_return_scanned')->value('id'))->assertRedirect();
        }), 'scanned returns');
        $this->assertSame([null], DB::table('jnt_return_scanned')->pluck('host_scope')->all());

        $this->assertTodaysSql($this->sqlOf(function () use ($import) {
            $this->get('/macro/gsheet/import')->assertOk();
            $this->getJson('/macro/gsheet/import/status?run_id=' . $import->id)->assertOk();
            $this->post('/macro/gsheet/import/cancel')->assertRedirect();
        }), 'macro import');
        $this->assertTrue((bool) MacroImportRun::query()->find($import->id)->cancel_requested);
    }

    /**
     * "Delete all" of the macro list: TRUNCATE as today, and (amendment 368d-C1, Q3) the one allowed added statement:
     * TRUNCATE of the order company rows, macro_output_pages.
     */
    public function test_S_368d_C4_one_company_delete_all_truncates_as_today(): void
    {
        $this->signIn('likha');
        $this->macro('Shop L');
        OrderPages::hasTable(); // read once per connection
        $truncate = $this->sqlOf(function () {
            DB::table('macro_output')->truncate(); // today's Company::deleteAll on one company
            DB::table(OrderPages::TABLE)->truncate(); // the added statement
        });
        $this->macro('Shop L');
        $mine = fn (array $sql) => array_values(array_filter($sql, fn ($s) => str_contains($s, 'macro_output') || str_contains($s, 'sqlite_sequence')));
        $this->assertSame($truncate, $mine($this->sqlOf(fn () => $this->assertNull(OrderPages::deleteAll()))));
        $this->assertSame(0, DB::table('macro_output')->count());
    }

    /** The migrations: jnt_return_scanned.host_scope (one INSTANT statement, rerun-safe) and D11's ff/manual channels. */
    public function test_S_368d_C_migrations_are_one_statement_and_rerun_safe(): void
    {
        $m = require base_path('database/migrations/2026_12_12_368530_add_host_scope_to_jnt_return_scanned.php');
        $this->assertSame('ALTER TABLE `jnt_return_scanned` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addSql());
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('jnt_return_scanned', 'host_scope'));
        $m->up(); // there: nothing
        $m->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('jnt_return_scanned', 'host_scope'));
        $m->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('jnt_return_scanned', 'host_scope'));

        $d11 = require base_path('database/migrations/2026_12_12_368540_add_ff_and_manual_order_channels.php');
        $this->assertSame(['4ro', 'tele', 'tcp', 'rid', 'ff', 'manual'], OrderChannels::prefixes('likha')); // after migrate
        $this->assertTrue(OrderChannels::is('FF Shop', 'likha'));
        $this->assertTrue(OrderChannels::is('Manual', 'likha'));
        OrderChannels::set('tele,ff', 'likha'); // an owner's edit
        $d11->up();
        $this->assertSame('tele,ff,manual', OrderChannels::text('likha'));
        $d11->up();
        $this->assertSame('tele,ff,manual', OrderChannels::text('likha'));
        DB::table('app_settings')->where('key', OrderChannels::settingKey('likha'))->delete();
        $d11->up();
        $this->assertSame('4ro,tele,tcp,rid,ff,manual', OrderChannels::text('likha'));
        $this->assertSame([], OrderChannels::prefixes('incepxion')); // the server's own company only
    }
}

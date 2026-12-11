<?php

namespace Tests\Feature\Company\Slice368bD;

use App\Jobs\CreateJntOrder;
use App\Models\JntBatchRun;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/JntCompanyTestCase.php';

/** 368b slice D: J&T orders, shipments, waybills and print runs keep to the user's company. */
class JntOrderScreensTest extends JntCompanyTestCase
{
    private int $macroL;
    private int $macroI;
    private int $shipL;
    private int $shipI;
    private int $runL;
    private int $runI;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->macroL = $this->macro('Shop L');
        $this->macroI = $this->macro('Shop I');
        $this->runL = (int) JntBatchRun::query()->create(['filters' => ['date' => '2026-12-01', 'page' => 'Shop L'], 'status' => 'running'])->id;
        $this->runI = (int) JntBatchRun::query()->create(['filters' => ['date' => '2026-12-01', 'page' => 'Shop I'], 'status' => 'running'])->id;
        $this->shipL = (int) DB::table('jnt_shipments')->insertGetId(['jnt_batch_run_id' => $this->runL, 'macro_output_id' => $this->macroL,
            'txlogisticid' => 'TXL', 'mailno' => 'ML1', 'success' => 0, 'created_at' => '2026-12-01 11:00:00', 'updated_at' => now()]);
        $this->shipI = (int) DB::table('jnt_shipments')->insertGetId(['jnt_batch_run_id' => $this->runI, 'macro_output_id' => $this->macroI,
            'txlogisticid' => 'TXI', 'mailno' => 'MI1', 'success' => 0, 'created_at' => '2026-12-01 11:00:00', 'updated_at' => now()]);
    }

    public function test_S_368b_1_order_lists_show_only_the_users_company_pages_and_shipments(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt/orders?date=2026-12-01')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('pages'));
        $this->assertSame(['Shop I'], collect($r->viewData('rows')->items())->pluck('page')->unique()->values()->all());

        $r = $this->get('/jnt/waybills?date=2026-12-01')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('pages'));
        $this->assertSame([$this->shipI], collect($r->viewData('rows')->items())->pluck('id')->all());

        $r = $this->get('/jnt/order-management?upload_date=2026-12-01')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('pages'));
        $this->assertSame([$this->shipI], collect($r->viewData('rows')->items())->pluck('id')->all());

        $r = $this->get('/jnt/shipments')->assertOk();
        $this->assertSame([$this->shipI], collect($r->viewData('shipments')->items())->pluck('id')->all());

        $r = $this->get('/jnt/waybills/print?date=2026-12-01')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('pages'));
        $this->assertSame(['Item Shop I'], $r->viewData('items'));
        $this->assertSame([$this->macroI], collect($r->viewData('rows')->items())->pluck('macro_output_id')->all());

        $this->signIn('likha');
        $r = $this->get('/jnt/orders?date=2026-12-01')->assertOk();
        $this->assertSame(['Shop L'], $r->viewData('pages'));
    }

    public function test_S_368b_2_another_companys_page_run_or_shipment_is_404(): void
    {
        $this->signIn('incepxion');
        $this->get('/jnt/orders?date=2026-12-01&page=Shop+L')->assertNotFound();
        $this->get('/jnt/orders?run_id=' . $this->runL)->assertNotFound();
        $this->get('/jnt/orders/batch/' . $this->runL . '/status')->assertNotFound();
        $this->post('/jnt/orders/batch/' . $this->runL . '/retry-failed')->assertNotFound();
        $this->post('/jnt/orders/batch/' . $this->runL . '/stop')->assertNotFound();
        $this->post('/jnt/orders/batch/' . $this->runL . '/print-zip')->assertNotFound();
        $this->post('/jnt/orders/retry-by-date-page', ['date' => '2026-12-01', 'page' => 'Shop L'])->assertNotFound();
        $this->post('/jnt/orders/batch', ['date' => '2026-12-01', 'page' => 'Shop L'])->assertNotFound();
        $this->get('/jnt/orders/debug/' . $this->shipL)->assertNotFound();
        $this->post('/jnt/orders/print-one', ['shipment_id' => $this->shipL])->assertNotFound();
        $this->post('/jnt/shipments/track/' . $this->shipL)->assertNotFound();
        $this->post('/jnt/shipments/cancel/' . $this->shipL)->assertNotFound();
        $this->post('/jnt/shipments/create/' . $this->macroL)->assertNotFound();
        $this->get('/jnt/waybills?date=2026-12-01&page=Shop+L')->assertNotFound();
        $this->get('/jnt/order-management?page=Shop+L')->assertNotFound();
        $this->get('/jnt/waybills/print?date=2026-12-01&filter_by=page&filter_value=Shop+L')->assertNotFound();

        // Own rows still open.
        $this->get('/jnt/orders/batch/' . $this->runI . '/status')->assertOk();
        $this->get('/jnt/orders/debug/' . $this->shipI)->assertOk();
    }

    public function test_S_368b_2_print_runs_belong_to_the_company_of_who_made_them(): void
    {
        $likha = $this->signIn('likha');
        $runId = (int) DB::table('jnt_waybill_print_runs')->insertGetId(['created_by' => $likha->id, 'date' => '2026-12-01',
            'mode' => 'all', 'filter_by' => 'page', 'filter_value' => '', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/jnt/waybills/print-bulk/status/' . $runId)->assertOk();

        $this->signIn('incepxion');
        $this->get('/jnt/waybills/print-bulk/status/' . $runId)->assertNotFound();
        $this->get('/jnt/waybills/print-bulk/run/' . $runId)->assertNotFound();
        $this->get('/jnt/waybills/print-bulk/download/' . $runId)->assertNotFound();
        $this->post('/jnt/waybills/print-bulk/cancel/' . $runId)->assertNotFound();

        // Selected waybills: another company's are dropped.
        $this->post('/jnt/waybills/print-bulk', ['mode' => 'selected', 'date' => '2026-12-01', 'mailnos' => ['ML1', 'MI1']]);
        $this->assertSame(['MI1'], DB::table('jnt_waybill_print_run_items')->pluck('mailno')->all());
    }

    public function test_S_368b_1_batches_and_bulk_create_queue_only_the_users_company_orders(): void
    {
        $this->signIn('incepxion');
        $acct = \App\Models\JntAccount::create(['label' => 'I', 'eccompanyid' => 'E', 'customerid' => 'C']);
        // incepxion's own mapping rows (368d amendment C1: a mapping is its company's)
        foreach (['Shop I', 'Shop L'] as $p) DB::table('page_jnt_mappings')->insert(['page' => $p, 'jnt_account_id' => $acct->id, 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        $i2 = $this->macro('Shop I', ['ts_date' => '2026-12-02 10:00:00']);
        $this->macro('Shop L', ['ts_date' => '2026-12-02 10:00:00']);
        $this->post('/jnt/orders/batch', ['date' => '2026-12-02', 'page' => '__all_ready__'])->assertRedirect();
        $this->assertSame([$i2], DB::table('jnt_shipments')->where('created_at', '>', '2026-12-01 23:59:59')->pluck('macro_output_id')->map(fn ($v) => (int) $v)->all());
        Queue::assertPushed(CreateJntOrder::class, 1);

        $this->post('/jnt/shipments/bulk-create')->assertRedirect();
        Queue::assertPushed(CreateJntOrder::class, 1 + 2); // the two Shop I orders, never Shop L's
    }

    public function test_S_368b_4_one_company_reads_no_company_rows(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt/orders?date=2026-12-01')->assertOk();
        $this->get('/jnt/orders/batch/' . $this->runI . '/status')->assertOk();
        $this->get('/jnt/orders/debug/' . $this->shipI)->assertOk();
        $this->get('/jnt/waybills?date=2026-12-01')->assertOk();
        $this->get('/jnt/order-management?upload_date=2026-12-01')->assertOk();
        $this->get('/jnt/shipments')->assertOk();
        $this->get('/jnt/waybills/print?date=2026-12-01')->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('not in', $sql);
        $this->assertStringNotContainsString('"PAGE" from "macro_output" where "id"', $sql);
    }
}

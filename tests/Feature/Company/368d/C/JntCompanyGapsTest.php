<?php

namespace Tests\Feature\Company\Slice368dC;

require_once __DIR__ . '/SliceCTestCase.php';

use App\Jobs\ConsolidateAndMergeJntV2Run;
use App\Jobs\CreateJntOrder;
use App\Models\BulkUploadRun;
use App\Models\FeeSetting;
use App\Models\JntBatchRun;
use App\Models\JntReturnScanned;
use App\Models\JntWaybillPrintRun;
use App\Models\MacroImportRun;
use App\Support\Company;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 368d slice C, items 1–3, with two active companies (likha the server's own, incepxion the second): the J&T booking
 * of an order of no company and of a channel order, the v2 pipeline's cleanup, and the id-taking J&T and macro routes.
 * Each test fails on the base (900d5c44); the one-company checks are in OneCompanySqlTest.
 */
class JntCompanyGapsTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function shipment(int $orderId, ?int $runId = null): int
    {
        return (int) DB::table('jnt_shipments')->insertGetId(['macro_output_id' => $orderId, 'jnt_batch_run_id' => $runId,
            'status' => 'NEW', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A fake J&T that books every order and records the account (eccompanyid) and sender phone of each booking. */
    private function fakeJnt(): \ArrayObject
    {
        $seen = new \ArrayObject();
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['jnt.test/*' => function (Request $req) use ($seen) {
            $li = json_decode($req->data()['logistics_interface'] ?? '{}', true) ?: [];
            $seen[] = ['ec' => (string) ($req->data()['eccompanyid'] ?? ''), 'phone' => (string) ($li['sender']['phone'] ?? $li['sender']['mobile'] ?? '')];
            $tx = (string) ($li['txlogisticid'] ?? '');

            return Http::response(['responseitems' => [['success' => 'true', 'txlogisticid' => $tx, 'mailno' => '7' . substr($tx, -8)]]]);
        }]);
        config(['jnt.base_url' => 'https://jnt.test',
            'jnt.credentials' => ['eccompanyid' => 'EC-L', 'customerid' => 'CU-L', 'secret' => 'secret-l', 'api_key' => null]]);
        foreach (['eccompanyid' => 'EC-I', 'customerid' => 'CU-I', 'secret' => Crypt::encryptString('secret-i')] as $k => $v) {
            DB::table('app_settings')->insert(['key' => 'company.incepxion.' . Company::CONFIG_PREFIX . 'jnt.credentials.' . $k, 'value' => $v]);
        }
        DB::table('sender_addresses')->insert(['jnt_sender_phone' => '09110000001', 'jnt_sender_prov' => 'CEBU', 'jnt_sender_city' => 'CEBU CITY',
            'jnt_sender_area' => 'LAHUG', 'jnt_sender_address' => 'L warehouse', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sender_addresses')->insert(['jnt_sender_phone' => '09220000002', 'jnt_sender_prov' => 'CEBU', 'jnt_sender_city' => 'CEBU CITY',
            'jnt_sender_area' => 'LAHUG', 'jnt_sender_address' => 'I warehouse', 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();

        return $seen;
    }

    // ---- item 1: CreateJntOrder ----

    /** The review's proof: an order of a page with no company row, two companies active (a TypeError on the base). */
    public function test_S_368d_C1_an_order_of_no_company_waits_and_is_logged_never_a_type_error(): void
    {
        $this->signIn('likha');
        $order = $this->macro('TELE SALES 1');
        $run = (int) JntBatchRun::query()->create(['filters' => ['date' => '2026-12-01'], 'status' => 'running', 'total' => 1])->id;
        $sid = $this->shipment($order, $run);

        (new CreateJntOrder($sid))->handle(); // the base threw TypeError (Company::as(null))

        $s = DB::table('jnt_shipments')->where('id', $sid)->first();
        $this->assertNull($s->mailno);
        $this->assertSame(0, (int) $s->success);
        $this->assertSame(CreateJntOrder::NO_COMPANY_REASON, $s->reason);
        $r = JntBatchRun::query()->find($run);
        $this->assertSame([1, 1, 'finished'], [(int) $r->processed, (int) $r->fail_count, $r->status]); // counted once

        // Once the order has its company (its stamped row), the next try books it with that company's J&T account.
        $seen = $this->fakeJnt();
        DB::table('page_sender_mappings')->insert(['PAGE' => 'TELE SALES 1', 'SENDER_NAME' => 'TELE SENDER', 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]); // incepxion's own mapping (368d-C1)
        $this->stamp($order, 'incepxion');
        (new CreateJntOrder($sid))->handle();
        $this->assertNotNull(DB::table('jnt_shipments')->where('id', $sid)->value('mailno'));
        $this->assertSame([['ec' => 'EC-I', 'phone' => '09220000002']], $seen->getArrayCopy());
    }

    /** Channel orders (tele, rid, …) book with their stamped company; a page's order with its page's company. */
    public function test_S_368d_C1_a_channel_order_books_with_its_stamped_company(): void
    {
        $seen = $this->fakeJnt();
        foreach (['RID Ana' => 'RID SENDER', 'Shop L' => 'Sender L', 'Shop I' => 'Sender I'] as $page => $sender) {
            if ($page === 'RID Ana') DB::table('page_sender_mappings')->insert(['PAGE' => $page, 'SENDER_NAME' => $sender, 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]); // incepxion's own mapping (368d-C1)
        }
        Company::flush();
        $rid = $this->macro('RID Ana');
        $this->stamp($rid, 'incepxion');
        $l = $this->macro('Shop L');
        $i = $this->macro('Shop I');

        foreach ([$rid, $l, $i] as $order) (new CreateJntOrder($this->shipment($order)))->handle();

        $this->assertSame([
            ['ec' => 'EC-I', 'phone' => '09220000002'],
            ['ec' => 'EC-L', 'phone' => '09110000001'],
            ['ec' => 'EC-I', 'phone' => '09220000002'],
        ], $seen->getArrayCopy());
        $this->assertSame(3, DB::table('jnt_shipments')->whereNotNull('mailno')->count());
    }

    // ---- item 2: the v2 pipeline's cleanup ----

    /** Staging holds only another run's rows (this run's are gone): the base truncated them; now only this run's are deleted. */
    public function test_S_368d_C2_cleanup_truncates_only_when_the_one_run_left_is_this_run(): void
    {
        foreach ([5, 7] as $id) DB::table('bulk_upload_runs')->insert(['id' => $id, 'status' => 'consolidating', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['from_jnts_2_staging', 'from_jnts_2_winners'] as $t) {
            DB::table($t)->insert(['bulk_run_id' => 7, 'waybill_number' => 'WB-OTHER-' . $t]);
        }

        $job = new ConsolidateAndMergeJntV2Run(5);
        $only = new \ReflectionMethod($job, 'onlyRunIn');
        $this->assertFalse($only->invoke($job, 'from_jnts_2_staging', 5)); // the one run left is run 7
        $this->assertTrue($only->invoke($job, 'from_jnts_2_staging', 7));

        (new \ReflectionMethod($job, 'phase3Cleanup'))->invoke($job, BulkUploadRun::query()->find(5));

        $this->assertSame(1, DB::table('from_jnts_2_staging')->where('bulk_run_id', 7)->count());
        $this->assertSame(1, DB::table('from_jnts_2_winners')->where('bulk_run_id', 7)->count());
        $this->assertSame('done', BulkUploadRun::query()->find(5)->status);

        DB::table('from_jnts_2_staging')->delete();
        $this->assertTrue($only->invoke($job, 'from_jnts_2_staging', 5)); // empty
        DB::table('from_jnts_2_staging')->insert([['bulk_run_id' => 5, 'waybill_number' => 'A'], ['bulk_run_id' => 7, 'waybill_number' => 'B']]);
        $this->assertFalse($only->invoke($job, 'from_jnts_2_staging', 5)); // two runs
    }

    // ---- item 3: id-taking routes ----

    public function test_S_368d_C3_waybill_files_of_another_company_are_not_found(): void
    {
        Storage::fake('local');
        $likha = $this->signIn('likha');
        $incx = $this->signIn('incepxion');
        $runL = (int) JntWaybillPrintRun::query()->create(['created_by' => $likha->id, 'status' => 'finished', 'date' => '2026-12-01', 'mode' => 'all'])->id;
        $runI = (int) JntWaybillPrintRun::query()->create(['created_by' => $incx->id, 'status' => 'finished', 'date' => '2026-12-01', 'mode' => 'all'])->id;
        $disk = Storage::disk('local');
        foreach ([$runL => 'l.pdf', $runI => 'i.pdf'] as $run => $file) {
            $disk->put("jnt_waybills/bulk_runs/run_{$run}/{$file}", '%PDF');
            touch($disk->path("jnt_waybills/bulk_runs/run_{$run}/{$file}"), time() - 3 * 86400);
        }

        $this->actingAs($incx);
        $files = $this->get('/jnt/waybills/files')->assertOk()->viewData('files');
        $this->assertSame(['i.pdf'], collect($files)->pluck('name')->all());
        $this->get("/jnt/waybills/files/download/{$runL}/l.pdf")->assertNotFound();
        $this->delete("/jnt/waybills/files/{$runL}/l.pdf")->assertNotFound();
        $this->get("/jnt/waybills/files/download/{$runI}/i.pdf")->assertOk();
        $this->post('/jnt/waybills/files/destroy-old')->assertRedirect();
        $this->assertTrue($disk->exists("jnt_waybills/bulk_runs/run_{$runL}/l.pdf"));
        $this->assertFalse($disk->exists("jnt_waybills/bulk_runs/run_{$runI}/i.pdf"));

        $this->actingAs($likha);
        $this->delete("/jnt/waybills/files/{$runL}/l.pdf")->assertRedirect();
        $this->assertFalse($disk->exists("jnt_waybills/bulk_runs/run_{$runL}/l.pdf"));
    }

    public function test_S_368d_C3_fee_settings_of_another_company_are_not_found(): void
    {
        $this->signIn('incepxion');
        $l = FeeSetting::create(['setting_key' => 'cod_fee_rate', 'setting_value' => 0.02, 'effective_date' => '2026-12-01', 'host_scope' => 'likha']);
        $i = FeeSetting::create(['setting_key' => 'cod_fee_rate', 'setting_value' => 0.03, 'effective_date' => '2026-12-01', 'host_scope' => 'incepxion']);

        $this->put('/jnt/fee-settings/' . $l->id, ['setting_value' => 0.5, 'effective_date' => '2026-12-02'])->assertNotFound();
        $this->delete('/jnt/fee-settings/' . $l->id)->assertNotFound();
        $this->assertSame('0.020000', FeeSetting::query()->find($l->id)->setting_value);

        $this->put('/jnt/fee-settings/' . $i->id, ['setting_value' => 0.04, 'effective_date' => '2026-12-01'])->assertRedirect();
        $this->assertSame('0.040000', FeeSetting::query()->find($i->id)->setting_value);
        $this->delete('/jnt/fee-settings/' . $i->id)->assertRedirect();
        $this->assertNull(FeeSetting::query()->find($i->id));
    }

    public function test_S_368d_C3_scanned_returns_are_the_scanning_users_company(): void
    {
        $likha = $this->signIn('likha');
        $this->post('/jnt/return/scanned/upload', ['waybills' => "WB1\nWB2", 'scanned_at' => '2026-12-10'])->assertRedirect();
        $wb1 = (int) DB::table('jnt_return_scanned')->where('waybill_number', 'WB1')->value('id');
        $this->assertSame([null, null], DB::table('jnt_return_scanned')->orderBy('id')->pluck('host_scope')->all());

        $this->signIn('incepxion');
        $rows = $this->get('/jnt/return/scanned?start_date=2026-12-01&end_date=2026-12-31')->assertOk()->viewData('rows');
        $this->assertSame([], collect($rows->items())->pluck('waybill_number')->all());
        $this->delete('/jnt/return/scanned/' . $wb1)->assertNotFound();
        $this->post('/jnt/return/scanned/upload', ['waybills' => "WB1\nWB3", 'scanned_at' => '2026-12-11'])
            ->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, '1 skipped: already scanned by another company.'));
        $this->assertSame(['WB1' => null, 'WB2' => null, 'WB3' => 'incepxion'],
            DB::table('jnt_return_scanned')->orderBy('id')->pluck('host_scope', 'waybill_number')->all());
        $this->assertSame('2026-12-10', substr((string) DB::table('jnt_return_scanned')->where('id', $wb1)->value('scanned_at'), 0, 10));
        $rows = $this->get('/jnt/return/scanned?start_date=2026-12-01&end_date=2026-12-31')->assertOk()->viewData('rows');
        $this->assertSame(['WB3'], collect($rows->items())->pluck('waybill_number')->all());

        $this->actingAs($likha);
        $this->delete('/jnt/return/scanned/' . $wb1)->assertRedirect();
        $this->assertNull(JntReturnScanned::query()->find($wb1));
    }

    public function test_S_368d_C3_macro_import_cancel_and_status_only_for_the_users_company(): void
    {
        $likha = $this->signIn('likha');
        $run = MacroImportRun::create(['started_by' => $likha->id, 'status' => 'running', 'total_settings' => 1]);

        $this->signIn('incepxion');
        $this->post('/macro/gsheet/import/cancel')->assertRedirect();
        $this->assertFalse((bool) MacroImportRun::query()->find($run->id)->cancel_requested);
        $this->getJson('/macro/gsheet/import/status?run_id=' . $run->id)->assertNotFound();
        $this->assertNull($this->get('/macro/gsheet/import')->assertOk()->viewData('running'));

        $this->actingAs($likha);
        $this->getJson('/macro/gsheet/import/status?run_id=' . $run->id)->assertOk();
        $this->assertSame($run->id, $this->get('/macro/gsheet/import')->assertOk()->viewData('running')->id);
        $this->post('/macro/gsheet/import/cancel')->assertRedirect();
        $this->assertTrue((bool) MacroImportRun::query()->find($run->id)->cancel_requested);
    }
}

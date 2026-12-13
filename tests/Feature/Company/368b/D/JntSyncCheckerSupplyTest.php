<?php

namespace Tests\Feature\Company\Slice368bD;

use App\Services\Jnt\JntAutoTrackSync;
use App\Services\Jnt\JntCheckerMatcher;
use App\Support\Company;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require_once __DIR__ . '/JntCompanyTestCase.php';

/** 368b slice D: track-sync runs, the J&T checker and supply's excluded pages keep to the company. */
class JntSyncCheckerSupplyTest extends JntCompanyTestCase
{
    private array $tracked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mysqlFunctions();
        $this->twoCompanies();
    }

    private function trackSyncFixture(): void
    {
        config([
            'jnt.base_url' => 'https://jnt.test',
            'jnt.credentials' => ['eccompanyid' => 'EC-TEST', 'customerid' => 'CU-TEST', 'secret' => 'secret-test', 'api_key' => null],
            'services.jnt.track_sync_auto' => true,
        ]);
        Http::fake(['jnt.test/*' => function (HttpRequest $req) {
            array_push($this->tracked, ...explode(',', json_decode($req->data()['logistics_interface'], true)['billcode']));

            return Http::response(['responseitems' => [['tracesList' => []]]]);
        }]);
        $this->travelTo('2026-12-01 09:20:00');
        $this->jnt('Sender L', ['waybill_number' => 'TL1', 'status' => 'In Transit', 'submission_time' => '2026-11-30 10:00:00']);
        $this->jnt('Sender I', ['waybill_number' => 'TI1', 'status' => 'In Transit', 'submission_time' => '2026-11-30 10:00:00']);
    }

    public function test_S_368b_3_the_hourly_track_sync_tracks_and_records_each_companys_own_waybills(): void
    {
        $this->trackSyncFixture();
        $l = app(JntAutoTrackSync::class)->runIfDue();
        $this->assertSame(1, $l['total']);
        $this->assertSame(['TL1'], $this->tracked);
        $this->assertSame('auto', DB::table('jnt_track_sync_runs')->where('id', $l['run_id'])->value('kind'));

        // The other company has its own switch, hour claim and runs ('auto@incepxion').
        Company::as('incepxion', fn () => \App\Models\AppSetting::set(JntAutoTrackSync::SETTING, '1'));
        $i = Company::as('incepxion', fn () => app(JntAutoTrackSync::class)->runIfDue());
        $this->assertNotNull($i);
        $this->assertSame(1, $i['total']);
        $this->assertSame('auto@incepxion', DB::table('jnt_track_sync_runs')->where('id', $i['run_id'])->value('kind'));
        $this->assertNull(app(JntAutoTrackSync::class)->runIfDue(), 'the default company already ran this hour');

        $this->signIn('incepxion');
        $r = $this->get('/jnt/track-sync')->assertOk();
        $this->assertSame([$i['run_id']], $r->viewData('autoRuns')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->getJson('/jnt/track-sync/status/' . $l['run_id'])->assertNotFound();
        $this->getJson('/jnt/track-sync/status/' . $i['run_id'])->assertOk();
    }

    public function test_S_368b_2_manual_track_sync_runs_belong_to_the_company_that_started_them(): void
    {
        $this->signIn('likha');
        $l = $this->postJson('/jnt/track-sync/start', ['date_from' => '2026-12-01', 'date_to' => '2026-12-01'])->assertOk()->json('run_id');
        $this->assertNull(DB::table('jnt_track_sync_runs')->where('id', $l)->value('kind'));
        $this->signIn('incepxion');
        $i = $this->postJson('/jnt/track-sync/start', ['date_from' => '2026-12-01', 'date_to' => '2026-12-01'])->assertOk()->json('run_id');
        $this->assertSame('manual@incepxion', DB::table('jnt_track_sync_runs')->where('id', $i)->value('kind'));

        $this->assertSame([$i], array_column($this->getJson('/jnt/track-sync/history')->assertOk()->json('runs'), 'id'));
        $this->getJson('/jnt/track-sync/status/' . $l)->assertNotFound();
        $this->signIn('likha');
        $this->assertSame([$l], array_column($this->getJson('/jnt/track-sync/history')->assertOk()->json('runs'), 'id'));
        $this->getJson('/jnt/track-sync/status/' . $i)->assertNotFound();
    }

    public function test_S_368b_3_the_checker_matches_only_against_the_uploading_companys_orders(): void
    {
        $this->macro('Shop L', ['FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '09170000001', 'COD' => '299', 'TIMESTAMP' => '10:00 01-12-2026']);
        $i = $this->macro('Shop I', ['FULL NAME' => 'Ben Reyes', 'PHONE NUMBER' => '09170000002', 'COD' => '299', 'TIMESTAMP' => '10:00 01-12-2026']);
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jnt368bD_' . uniqid();
        @mkdir($dir, 0775, true);
        $book = new Spreadsheet();
        $rows = [
            ['Waybill No', 'Sender Name', 'Receiver Name', 'Receiver Cellphone', 'Item Name', 'COD', 'Order Status', 'Total Shipping Cost'],
            ['CW1', 'Sender I', 'Ben Reyes', '09170000002', 'Item Shop I', '299', 'Delivered', '120'],
            ['CW2', 'Sender L', 'Ana Cruz', '09170000001', 'Item Shop L', '299', 'Delivered', '120'],
        ];
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) $book->getActiveSheet()->setCellValueExplicit([$c + 1, $r + 1], $v, DataType::TYPE_STRING);
        }
        (new Xlsx($book))->save($dir . DIRECTORY_SEPARATOR . 'u.xlsx');

        $out = app(JntCheckerMatcher::class)->run($dir . DIRECTORY_SEPARATOR . 'u.xlsx', 'xlsx', 'u.xlsx', '2026-12-01', null, 'incepxion', $dir);
        $this->assertNull($out['error']);
        $d = $out['data'];
        $this->assertSame(1, $d['matchedCount']);
        $this->assertSame([$i], array_values(array_filter(array_column($d['results'], 'matched_id'))));
        $this->assertSame(0, $d['notInExcelCount'], "another company's orders are never 'not in the file'");
        @unlink($dir . DIRECTORY_SEPARATOR . 'u.xlsx');
        @rmdir($dir);
    }

    public function test_S_368b_1_and_2_supply_excluded_pages_are_per_company(): void
    {
        // Spec 368m: a row carries its company (host_scope; NULL = the server's company), as the 368m migration tags them.
        DB::table('supply_excluded_pages')->insert(['page_name' => 'Shop L', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('supply_excluded_pages')->insert(['page_name' => 'Shop I', 'created_at' => now(), 'updated_at' => now()] + Company::hostColumns('incepxion'));
        $this->macro('Shop L', ['ts_date' => now()->format('Y-m-d H:i:s')]);
        $this->macro('Shop I', ['ts_date' => now()->format('Y-m-d H:i:s')]);
        $this->signIn('incepxion');
        $r = $this->get('/jnt/supply/excluded-pages')->assertOk();
        $this->assertSame(['Shop I'], $r->viewData('excluded')->pluck('page_name')->all());
        $this->assertSame(['Shop I'], $r->viewData('pages'));

        $this->postJson('/jnt/supply/excluded-pages', ['page_name' => 'Shop L', 'reason' => 'x'])->assertNotFound();
        $this->assertNull(DB::table('supply_excluded_pages')->where('page_name', 'Shop L')->value('reason'));
        $this->deleteJson('/jnt/supply/excluded-pages/' . DB::table('supply_excluded_pages')->where('page_name', 'Shop L')->value('id'))->assertNotFound();
        $this->assertTrue(DB::table('supply_excluded_pages')->where('page_name', 'Shop L')->exists());
        $this->postJson('/jnt/supply/excluded-pages', ['page_name' => 'Shop I2'])->assertOk();
    }

    public function test_S_368b_4_one_company_keeps_todays_sql_and_keys(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->trackSyncFixture();
        DB::enableQueryLog();
        $l = app(JntAutoTrackSync::class)->runIfDue();
        $this->assertSame(2, $l['total'], 'one company: every open waybill, as before');
        $this->assertSame('auto', DB::table('jnt_track_sync_runs')->where('id', $l['run_id'])->value('kind'));
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(JntAutoTrackSync::SLOT . ':2026-12-01 09'));
        $this->signIn('likha');
        $this->getJson('/jnt/track-sync/history')->assertOk();
        $this->getJson('/jnt/track-sync/status/' . $l['run_id'])->assertOk();
        $this->get('/jnt/supply/excluded-pages')->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('LOWER(TRIM(COALESCE(', $sql);
        $this->assertStringNotContainsString('not like', $sql);
    }
}

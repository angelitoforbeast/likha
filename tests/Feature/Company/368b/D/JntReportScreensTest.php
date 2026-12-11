<?php

namespace Tests\Feature\Company\Slice368bD;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/JntCompanyTestCase.php';

/** 368b slice D: holds, J&T status, returns, barcodes, stickers and the sender-name check count only the user's company. */
class JntReportScreensTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->mysqlFunctions();
        $this->twoCompanies();
        // Holds: orders with a waybill and no J&T row yet.
        $this->macro('Shop L', ['waybill' => 'HL1']);
        $this->macro('Shop I', ['waybill' => 'HI1']);
        // J&T rows, returned and scanned back.
        $this->jnt('Sender L', ['waybill_number' => 'RL1', 'status' => 'Returned', 'signingtime' => '2026-12-01 09:00:00']);
        $this->jnt('Sender I', ['waybill_number' => 'RI1', 'status' => 'Returned', 'signingtime' => '2026-12-01 09:00:00']);
        foreach (['RL1', 'RI1'] as $wb) {
            DB::table('jnt_return_scanned')->insert(['waybill_number' => $wb, 'scanned_at' => '2026-12-01 12:00:00', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_S_368b_1_holds_list_count_and_export_only_the_users_company(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt/hold/download')->assertOk();
        $this->assertSame(['HI1'], collect($r->viewData('records')->items())->pluck('waybill')->all());
        $this->assertSame(['Shop I'], $r->viewData('pages')->all());
        $this->assertSame(1, $r->viewData('totalHolds'));
        $csv = (string) $this->get('/jnt/hold/export')->assertOk()->getContent();
        $this->assertStringContainsString('ITEM SHOP I', $csv);
        $this->assertStringNotContainsString('ITEM SHOP L', $csv);

        $r = $this->get('/jnt/hold?q=&date_range=2026-12-01+to+2026-12-01&group=page&per_date=0&lookback_days=3&as_of_date=2026-12-02')->assertOk();
        $this->assertSame(['Shop I'], collect($r->viewData('byItem'))->pluck('page')->all());
    }

    public function test_S_368b_1_status_and_returns_show_only_the_users_company(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt/status?date_range=2026-12-01+to+2026-12-01')->assertOk();
        $this->assertSame(['RI1'], collect($r->viewData('rows')->items())->pluck('waybill_number')->all());
        $tsv = (string) $this->get('/jnt/status?copy=1&date_range=2026-12-01+to+2026-12-01')->assertOk()->getContent();
        $this->assertStringContainsString('RI1', $tsv);
        $this->assertStringNotContainsString('RL1', $tsv);

        $r = $this->get('/jnt/return/reconciliation?start_date=2026-12-01&end_date=2026-12-01')->assertOk();
        $this->assertSame(1, $r->viewData('grandTotal'));
        $r = $this->get('/jnt/return/inventory?start_date=2026-12-01&end_date=2026-12-01&mode=raw')->assertOk();
        $this->assertSame(['Item Sender I'], array_keys($r->viewData('perItem')));
    }

    public function test_S_368b_1_barcodes_stickers_and_sender_name_check_read_only_the_users_pages(): void
    {
        $this->signIn('incepxion');
        $j = $this->getJson('/macro/barcodes/data?date=2026-12-01')->assertOk()->json();
        $this->assertSame(['HI1'], array_column($j['rows'], 'waybill'));
        $j = $this->postJson('/jnt/stickers/db', ['filter_date' => '2026-12-01'])->assertOk()->json();
        $this->assertSame(['HI1'], $j['waybills']);

        $this->macro('Shop L', ['ts_date' => '2026-12-03']);
        $this->macro('Shop I', ['ts_date' => '2026-12-03']);
        $r = $this->get('/jnt/waybills/sender-name?date=2026-12-03')->assertOk();
        $this->assertSame(['Shop I'], collect($r->viewData('rows'))->pluck('PAGE')->all());
    }

    public function test_S_368b_4_one_company_adds_no_clause(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt/hold/download')->assertOk();
        $this->get('/jnt/status?date_range=2026-12-01+to+2026-12-01')->assertOk();
        $this->get('/jnt/return/reconciliation?start_date=2026-12-01&end_date=2026-12-01')->assertOk();
        $this->get('/jnt/return/inventory?start_date=2026-12-01&end_date=2026-12-01')->assertOk();
        $this->getJson('/macro/barcodes/data?date=2026-12-01')->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('not in', $sql);
        $this->assertStringNotContainsString('LOWER(TRIM(COALESCE(', $sql);
    }
}

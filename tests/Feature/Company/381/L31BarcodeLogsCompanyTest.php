<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L31: /macro/barcodes/logs lists the prints of the viewer's company's people only (barcode_print_logs has no
 * company column; a row is its user's company, ViewerRows).
 */
class L31BarcodeLogsCompanyTest extends JntCompanyTestCase
{
    public function test_S_381_1_L31_barcode_print_logs_are_the_viewers_company_only(): void
    {
        $this->twoCompanies();
        $users = [];
        foreach (['likha', 'incepxion'] as $co) {
            $users[$co] = $this->signIn($co);
            DB::table('barcode_print_logs')->insert(['target_date' => '2026-12-01', 'user_id' => $users[$co]->id, 'user_name' => 'Printer ' . $co,
                'created_at' => now(), 'updated_at' => now()]);
        }

        foreach (['likha', 'incepxion'] as $co) {
            $this->actingAs($users[$co]);
            $logs = $this->get('/macro/barcodes/logs')->assertOk()->viewData('logs');
            $this->assertSame(['Printer ' . $co], $logs->pluck('user_name')->all(), $co);
        }
    }

    public function test_S_381_3_L31_one_company_lists_every_print(): void
    {
        $this->pageOf('Shop L', 'likha');
        $u = $this->signIn('likha');
        DB::table('barcode_print_logs')->insert([['target_date' => '2026-12-01', 'user_id' => $u->id, 'user_name' => 'A'],
            ['target_date' => '2026-12-01', 'user_id' => null, 'user_name' => 'B']]);
        $this->assertCount(2, $this->get('/macro/barcodes/logs')->assertOk()->viewData('logs'));
    }
}

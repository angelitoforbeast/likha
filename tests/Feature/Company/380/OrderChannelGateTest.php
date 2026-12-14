<?php

namespace Tests\Feature\Company\S380;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380 A3: /jnt/orders' status gate and the batch's orders (batchPage) count only the viewer's company's orders of
 * the page. A shared channel name can carry the other company's orders (their macro_output_pages row); those are not
 * the viewer's to check or to ship.
 */
class OrderChannelGateTest extends JntCompanyTestCase
{
    private function seedChannel(): void
    {
        $this->twoCompanies();
        $this->macro('Shop L', ['STATUS' => 'PROCEED']);
        $theirs = $this->macro('Shop L', ['STATUS' => '']);   // incepxion's order on a channel named like likha's page
        DB::table('macro_output_pages')->insert(['macro_output_id' => $theirs, 'host_scope' => 'incepxion', 'created_at' => now()]);
    }

    public function test_S_380_5_the_status_gate_counts_only_the_viewers_orders_of_the_page(): void
    {
        $this->seedChannel();
        $this->signIn('likha');
        $gate = $this->get('/jnt/orders?page=Shop+L&date=2026-12-01')->assertOk()->viewData('statusGate');
        $this->assertSame([1, 0, true], [$gate->total_all, $gate->missing_status, $gate->ok]);
    }

    public function test_S_380_5_the_batch_reads_only_the_viewers_orders_of_the_page(): void
    {
        $this->seedChannel();
        $this->signIn('likha');
        $orders = new \ReflectionMethod(\App\Http\Controllers\JntOrderUiController::class, 'pageOrders');
        $day = Carbon::parse('2026-12-01', 'Asia/Manila');
        $q = $orders->invoke(new \App\Http\Controllers\JntOrderUiController(), $day->copy()->startOfDay(), $day->copy()->endOfDay(), 'Shop L', 'likha');
        $this->assertSame(['PROCEED'], $q->pluck('STATUS')->all());
        $q = $orders->invoke(new \App\Http\Controllers\JntOrderUiController(), $day->copy()->startOfDay(), $day->copy()->endOfDay(), 'Shop L', 'incepxion');
        $this->assertSame([''], $q->pluck('STATUS')->all());
    }
}

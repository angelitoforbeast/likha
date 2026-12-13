<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Support\Facades\Schema;

/**
 * Release review (blocker): the code can be live before `migrate` made macro_output_pages (Likha migrates by hand after
 * the push). With one company and no table, an order is saved as today and nothing is logged or thrown.
 */
class OrderPagesNoTableTest extends SliceS3TestCase
{
    protected function tearDown(): void
    {
        OrderPages::flush();
        parent::tearDown();
    }

    public function test_one_company_without_the_table_the_order_is_saved(): void
    {
        $this->assertTrue(Company::single());
        Schema::drop(OrderPages::TABLE);
        OrderPages::flush();
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($m) use (&$logged) { $logged[] = $m->message; });

        $live = app(LiveOrder::class)->create($this->encode(self::L));

        $this->assertFalse(OrderPages::hasTable());
        $this->assertSame([$live->id], MacroOutput::pluck('id')->all());
        $this->assertNotContains('ORDER_PAGE_ROW_FAILED', $logged);
    }

    private function encode(string $page): OrderEncode
    {
        return OrderEncode::create([
            'page' => $page, 'psid' => 0, 'spreadsheet_id' => 'S', 'tab' => 'T', 'mode' => 'live', 'status' => 'done',
            'input' => ['page_id' => null, 'fields' => ['date' => '2026-12-10 09:05:00', 'page' => $page, 'name' => 'Ben Cruz', 'phone' => '09171112222',
                'input' => 'order po', 'shop' => '', 'cxd' => '', 'price' => '']],
            'outputs' => ['name' => 'Ben Cruz', 'phone' => '09171112222', 'address_line' => 'Street 1', 'province' => 'CEBU', 'city' => 'CEBU CITY',
                'barangay' => 'LAHUG', 'item' => '', 'cod' => '', 'remark' => '', 'final' => '', 'proceed' => false],
        ]);
    }
}

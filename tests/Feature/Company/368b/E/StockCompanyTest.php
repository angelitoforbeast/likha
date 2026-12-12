<?php

namespace Tests\Feature\Company\SliceE;

require_once __DIR__ . '/SliceETestCase.php';

use App\Models\Cogs;
use App\Services\HoldService;
use App\Services\ItemStockService;
use App\Services\Stock\JntReturnedSource;
use Illuminate\Support\Facades\DB;

/** Spec 368b slice E: the /item stock (demand, hold, shipped, returned, values) reads only the company's orders and costs. */
class StockCompanyTest extends SliceETestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        // Likha: SOAP on Shop L (one held, one shipped then returned). Incepxion: CREAM on Shop I and Shop I2.
        $this->order('1 x SOAP', 'Shop L', 'L1', '2026-12-05');
        $this->order('1 x SOAP', 'Shop L', 'L2', '2026-12-05');
        $this->order('1 x CREAM', 'Shop I', 'I1', '2026-12-05');
        $this->order('2 x CREAM', 'Shop I2', 'I2', '2026-12-06');
        $this->shipped('L2', '2026-12-06 09:00:00', 'Returned', '2026-12-08 10:00:00');
        $this->shipped('I1', '2026-12-06 09:00:00', 'Returned', '2026-12-08 10:00:00');
        $this->shipped('I2', '2026-12-07 09:00:00');
        Cogs::create(['item_name' => '1 x SOAP', 'date' => '2026-12-01', 'unit_cost' => 50]);
        $this->as('incepxion', fn () => Cogs::create(['item_name' => '1 x CREAM', 'date' => '2026-12-01', 'unit_cost' => 30]));
    }

    public function test_S_368b_1_stock_items_and_values_are_the_companys_own(): void
    {
        $build = fn () => app(ItemStockService::class)->build('2026-12-01', '2026-12-10', true);

        $likha = $build();
        $this->assertSame(['soap'], array_keys((array) $likha['items']));
        $this->assertSame(1, $likha['items']['soap']['hold_units']);
        $this->assertSame(['1 x soap'], array_keys((array) $likha['values']));
        $this->assertEquals(50, $likha['values']['1 x soap']['item_value']);

        $incepxion = $this->as('incepxion', $build);
        $this->assertSame(['cream'], array_keys((array) $incepxion['items']));
        $this->assertSame(0, $incepxion['items']['cream']['hold_units']);
        $this->assertEqualsCanonicalizing(['1 x cream', '2 x cream'], array_keys((array) $incepxion['values']));
        $this->assertEquals(30, $incepxion['values']['1 x cream']['item_value']);
    }

    public function test_S_368b_1_shipped_and_returned_rows_are_the_companys_own(): void
    {
        $shipped = fn () => collect(DB::select(ItemStockService::shippedSql(), ItemStockService::shippedBindings('2026-12-01')))
            ->map(fn ($r) => $r->item_name . ':' . $r->cnt)->sort()->values()->all();
        $this->assertSame(['1 x SOAP:1'], $shipped());
        $this->assertSame(['1 x CREAM:1', '2 x CREAM:1'], $this->as('incepxion', $shipped));

        $returned = fn () => app(JntReturnedSource::class)->returned('2026-12-01', '2026-12-31 23:59:59')->pieces;
        $this->assertSame(['soap' => 1], $returned());
        $this->assertSame(['cream' => 1], $this->as('incepxion', $returned));

        DB::table('from_jnts')->where('waybill_number', 'I1')->update(['signingtime' => null]);
        $this->assertSame(['unsigned' => 0, 'future' => 0], app(JntReturnedSource::class)->flags('2026-12-31 00:00:00'));
        $this->assertSame(['unsigned' => 1, 'future' => 0], $this->as('incepxion', fn () => app(JntReturnedSource::class)->flags('2026-12-31 00:00:00')));
    }

    public function test_S_368b_4_one_company_keeps_the_raw_sql(): void
    {
        DB::table('page_settings')->where('key', 'company')->delete();
        // Spec 368g: one company is one active company with no row naming another (Company::single()). With two active
        // companies the stock reads keep the company's orders by order id (OrderPages::whereSql), as every other order read.
        DB::table('app_settings')->where('key', 'like', 'company.user.%')->where('value', '<>', 'likha')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        \App\Support\Company::flush();
        $this->assertTrue(\App\Support\Company::single());
        $this->assertSame(['', []], ItemStockService::pageSql());
        $this->assertSame(ItemStockService::notCancelledSql(), ItemStockService::rowSql());
        $this->assertSame(HoldService::CANCELLED_STATUSES, ItemStockService::rowBindings());
        $this->assertStringNotContainsString('PAGE', JntReturnedSource::sql() . JntReturnedSource::flagsSql() . ItemStockService::shippedSql());
    }
}

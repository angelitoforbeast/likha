<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 380 A7: the item-type screens list the item names of the viewer's company's orders only (OrderPages::scope). */
class ItemTypeListsTest extends JntCompanyTestCase
{
    private function seedOrders(): void
    {
        $this->twoCompanies();
        $today = now('Asia/Manila')->toDateString();
        $this->macro('Shop L', ['ITEM_NAME' => 'Soap L', 'ts_date' => $today]);
        $this->macro('Shop I', ['ITEM_NAME' => 'Soap I', 'ts_date' => $today]);
        $this->macro('Shop I2', ['ITEM_NAME' => 'Soap I2', 'ts_date' => $today]);
    }

    public function test_S_380_5_unmapped_item_names_are_the_viewers_company_only(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame(['Soap L'], \App\Http\Controllers\ItemTypeMappingController::unmapped()->all());
        $this->signIn('incepxion');
        $this->assertSame(['Soap I', 'Soap I2'], \App\Http\Controllers\ItemTypeMappingController::unmapped()->all());
    }

    public function test_S_380_5_the_inline_item_list_is_the_viewers_company_only(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame(['Soap L'], $this->get('/jnt/item-types/inline')->assertOk()->viewData('rows')->pluck('item_name')->values()->all());
        $this->signIn('incepxion');
        $this->assertSame(['Soap I', 'Soap I2'], $this->get('/jnt/item-types/inline')->assertOk()->viewData('rows')->pluck('item_name')->values()->all());
    }
}

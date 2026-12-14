<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 380 A6: /likha_order/view lists the orders and pages of the viewer's company only (page name, Company::scope). */
class LikhaOrdersListTest extends JntCompanyTestCase
{
    public function test_S_380_5_the_likha_order_list_and_page_filter_show_only_the_viewers_company(): void
    {
        $this->twoCompanies();
        foreach (['Shop L' => 'Buyer L', 'Shop I' => 'Buyer I', 'Shop I2' => 'Buyer I2'] as $page => $name) {
            DB::table('likha_orders')->insert(['date' => '2026-12-01', 'page_name' => $page, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->signIn('likha');
        $r = $this->get('/likha_order/view')->assertOk();
        $this->assertSame(['Buyer L'], collect($r->viewData('orders')->items())->pluck('name')->all());
        $this->assertSame(['Shop L'], $r->viewData('pages')->all());

        $this->signIn('incepxion');
        $r = $this->get('/likha_order/view?search=Buyer')->assertOk();
        $this->assertEqualsCanonicalizing(['Buyer I', 'Buyer I2'], collect($r->viewData('orders')->items())->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Shop I', 'Shop I2'], $r->viewData('pages')->all());
    }
}

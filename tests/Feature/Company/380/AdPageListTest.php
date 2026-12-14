<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380 A4 and the /owner/private page list: the page filter lists only the viewer's company's ad pages, read as
 * DISTINCT (host_scope, page_name) (a loose scan of the (host_scope, page_name) index), trimmed and sorted after.
 */
class AdPageListTest extends JntCompanyTestCase
{
    private function ad(string $page, ?string $host): void
    {
        static $n = 0;
        $n++;
        DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'campaign_name' => 'C' . $n,
            'ad_id' => (string) (9000 + $n), 'amount_spent_php' => '10',
            'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function seedAds(): void
    {
        $this->twoCompanies();
        $this->ad('Shop L', null);
        $this->ad(' Shop L ', null);
        $this->ad('Shop B', null);
        $this->ad('Shop I', 'incepxion');
        $this->ad('Shop I2', 'incepxion');
    }

    public function test_S_380_5_the_item_page_filter_lists_only_the_viewers_pages(): void
    {
        $this->seedAds();
        $this->signIn('likha');
        $this->assertSame(['Shop B', 'Shop L'], $this->get('/item')->assertOk()->viewData('pages'));
        $this->signIn('incepxion');
        $this->assertSame(['Shop I', 'Shop I2'], $this->get('/item')->assertOk()->viewData('pages'));
    }

    public function test_S_380_8_the_owner_private_page_list_reads_index_columns_only(): void
    {
        $this->seedAds();
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(['Shop I', 'Shop I2'], $this->get('/owner/private')->assertOk()->viewData('pages'));
        $this->signIn('likha');
        $this->assertSame(['Shop B', 'Shop L'], $this->get('/owner/private')->assertOk()->viewData('pages'));

        $lists = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'AS page_name') && str_contains($q['query'], 'ads_manager_reports')));
        $this->assertCount(2, $lists);
        foreach ($lists as $q) {
            $this->assertStringContainsString('(select distinct "host_scope", "page_name" from "ads_manager_reports" where', $q['query']);
        }
    }
}

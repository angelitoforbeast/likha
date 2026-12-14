<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380 A2: /jnt/supply's ad spend per (day, page key) is the viewer's company's (host_scope). Two companies that keep
 * the same page name would otherwise add up each other's spend in the page's profit.
 */
class SupplyAdSpendTest extends JntCompanyTestCase
{
    public function test_S_380_5_the_supply_ad_spend_reads_only_the_viewers_company(): void
    {
        $this->twoCompanies();
        foreach (['likha', 'incepxion'] as $co) {
            foreach (['cod_fee_rate' => 0.02, 'cod_fee_vat_rate' => 0.12, 'shipping_fee_per_order' => 36] as $key => $value) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2026-01-01',
                    'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/jnt/supply')->assertOk();
        $ads = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "ads_manager_reports"')));
        $this->assertNotEmpty($ads);
        foreach ($ads as $q) {
            $this->assertStringContainsString('"host_scope" = ?', $q['query']);
            $this->assertContains('incepxion', $q['bindings']);
        }
    }

    public function test_S_380_5_a_page_name_both_companies_keep_gets_each_companys_own_spend(): void
    {
        $this->twoCompanies();
        $n = 0;
        $ad = function (string $page, string $spend, ?string $host) use (&$n) {
            $n++;
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'campaign_name' => 'C' . $n,
                'ad_id' => 'ad-' . $n, 'amount_spent_php' => $spend, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        };
        $ad('Shop S', '10', null);         // likha, the default company: NULL
        $ad('Shop S', '₱5', 'likha');      // likha, stamped
        $ad('Shop S', '40', 'incepxion');  // the same page name, the other company
        $ad('Shop L', '7', null);
        $ad('Shop I', '3', 'incepxion');
        $spend = new \ReflectionMethod(\App\Http\Controllers\JntSupplyController::class, 'adSpend');
        $read = fn () => $spend->invoke(app(\App\Http\Controllers\JntSupplyController::class), '2026-12-01', '2026-12-01');

        $this->signIn('likha');
        $likha = $read();
        ksort($likha['2026-12-01']);
        $this->assertSame(['2026-12-01' => ['shop l' => 7.0, 'shop s' => 15.0]], $likha);

        $this->signIn('incepxion');
        $incx = $read();
        ksort($incx['2026-12-01']);
        $this->assertSame(['2026-12-01' => ['shop i' => 3.0, 'shop s' => 40.0]], $incx);
    }
}

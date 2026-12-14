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
}

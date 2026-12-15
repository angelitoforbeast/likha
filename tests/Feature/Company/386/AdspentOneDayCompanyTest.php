<?php

namespace Tests\Feature\Company\S386;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 386 A.6: Adspent (1D) on /owner/private/item-summary keeps the company scoping of Adspent. The 368j fixture:
 * on 2026-12-01 Shop L (likha) spends 50, Shop I (incepxion) 70, and the shared channel TELE 1 20 for likha and 30
 * for incepxion; one order each.
 */
class AdspentOneDayCompanyTest extends SliceCTestCase
{
    private const DAY = ['start_date' => '2026-12-01', 'end_date' => '2026-12-01'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        foreach ([['Shop L', 'L', null], ['Shop I', 'I', 'incepxion'], ['TELE 1', 'TL', null], ['TELE 1', 'TI', 'incepxion']] as [$page, $x, $co]) {
            $id = $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => '2026-12-01', 'waybill' => 'W' . $x,
                'fb_name' => 'Buyer ' . $x, 'COD' => '100']);
            if ($co !== null) $this->stamp($id, $co);
        }
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $ad = 0;
        foreach ([['Shop L', 50, null, 'L'], ['Shop I', 70, 'incepxion', 'I'], ['TELE 1', 20, null, 'TL'], ['TELE 1', 30, 'incepxion', 'TI']] as [$page, $spend, $host, $x]) {
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => $spend,
                'ad_id' => '12025000000000000' . (++$ad), 'host_scope' => $host, 'campaign_id' => 'c' . $x, 'campaign_name' => 'Camp ' . $x,
                'ad_set_id' => 's' . $x, 'ad_set_name' => 'Set ' . $x, 'campaign_delivery' => 'active', 'ad_set_delivery' => 'active',
                'impressions' => 1000, 'purchases' => 1]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** page_key => [adspent, adspent_last_day] for a viewer of $co. */
    private function spend(string $co, string $role = 'CEO'): array
    {
        $this->signIn($co, $role);
        Company::flush();
        Cache::flush();
        $rows = $this->getJson('/owner/private/item-summary?' . http_build_query(self::DAY))->assertOk()->json('rows');
        $out = [];
        foreach ($rows as $r) $out[$r['page_key']] = [(float) $r['adspent'], (float) $r['adspent_last_day']];
        ksort($out);

        return $out;
    }

    public function test_S_386_A_6_each_company_sees_only_its_own_pages_and_spend_in_adspent_1d(): void
    {
        $this->assertSame(['shop l' => [50.0, 50.0], 'tele 1' => [20.0, 20.0]], $this->spend('likha', 'Marketing'),
            "likha's staff: not Shop I, and only likha's spend on the shared TELE 1");
        $this->assertSame(['shop l' => [50.0, 50.0], 'tele 1' => [20.0, 20.0]], $this->spend('likha'), 'the owner: his own company (spec 368k)');
        $this->assertSame(['shop i' => [70.0, 70.0], 'tele 1' => [30.0, 30.0]], $this->spend('incepxion'), "incepxion's CEO: its own");
    }
}

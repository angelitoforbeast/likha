<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 381 L17: the per-ad creative rows the backfill creates carry the run's company (host_scope). */
class L17BackfillCreativesCompanyTest extends JntCompanyTestCase
{
    private function report(string $page, string $ad, ?string $host): void
    {
        DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'campaign_name' => 'C ' . $page,
            'campaign_id' => 'camp-' . $ad, 'ad_id' => $ad, 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_381_1_L17_backfilled_creatives_are_filed_under_the_run_company(): void
    {
        $this->twoCompanies();
        $this->report('Shop L', 'ad-l', null);
        $this->report('Shop I', 'ad-i', 'incepxion');

        $this->artisan('ads:backfill-creatives-per-ad', ['--company' => 'incepxion'])->assertExitCode(0);
        $this->artisan('ads:backfill-creatives-per-ad', ['--company' => 'likha'])->assertExitCode(0);

        $this->assertSame(['ad-i' => 'incepxion', 'ad-l' => null],
            DB::table('ad_campaign_creatives')->orderBy('ad_id')->pluck('host_scope', 'ad_id')->all());
    }
}

<?php

namespace Tests\Feature\Company\C368b;

require_once __DIR__ . '/TwoCompanies.php';

use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\AdsDailyOutput\AdsDailyOutputTestCase;

/**
 * Spec 368b slice C: /ads_manager/daily-output counts and lists the signed-in company's ads only (S-368b.1), and a
 * one-company server reads it with no company SQL (S-368b.4). Shop L is likha (the default company), Shop I incepxion.
 */
class AdsDailyOutputCompanyTest extends AdsDailyOutputTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_04_10_000003_create_app_settings_table.php'], '--force' => true]);

        foreach (['L', 'I'] as $s) {
            $camp = ["c{$s}", "Shop {$s} | ITEM {$s} | FB"];
            // New today, turned off today, and a budget change: one of each per shop.
            $this->report(self::D, "Shop {$s}", $camp, ["sn{$s}", "New set {$s}"], "n{$s}", 100);
            $this->catalog("n{$s}", self::D, "Shop {$s}", $camp, ["sn{$s}", "New set {$s}"]);
            $this->report(self::PREV, "Shop {$s}", $camp, ["so{$s}", "Off set {$s}"], "o{$s}", 50);
            $this->report(self::D, "Shop {$s}", $camp, ["so{$s}", "Off set {$s}"], "o{$s}", 0);
            $this->report(self::PREV, "Shop {$s}", $camp, ["sb{$s}", "Budget set {$s}"], "b{$s}", 50, 500);
            $this->report(self::D, "Shop {$s}", $camp, ["sb{$s}", "Budget set {$s}"], "b{$s}", 60, 800);
            $this->orders(self::D, "n{$s}", 2, 'SHIPPED', "Shop {$s}");
        }
    }

    private function openAs(?string $co)
    {
        $u = $this->user('CEO', "{$co} user");
        if ($co !== null) $this->userCompany($u->id, $co);

        return $this->actingAs($u)->get(self::URL)->assertOk();
    }

    /** Every page named in the lists and the 14-day table of a response. */
    private function pagesOf($res): array
    {
        return array_values(array_unique(array_merge(...array_map(fn ($l) => array_map('strval', array_keys($l)), array_values($res->viewData('lists'))))));
    }

    public function test_S_368b_1_daily_output_counts_and_lists_only_the_companys_ads(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);

        $res = $this->openAs('incepxion');
        $tiles = $res->viewData('tiles');
        $this->assertSame([1, 1, 1, 2, 1], [$tiles['new'], $tiles['off'], $tiles['budget_up'], $tiles['running_ads'], $tiles['running_pages']]);
        $this->assertSame(['Shop I'], $this->pagesOf($res));
        $this->assertStringNotContainsString('Shop L', $res->getContent());

        $res = $this->openAs('likha');
        $this->assertSame(['Shop L'], $this->pagesOf($res));
        $this->assertStringNotContainsString('Shop I', $res->getContent());
    }

    public function test_S_368b_4_one_company_lists_both_shops_with_no_company_sql(): void
    {
        Company::flush();
        $res = null;
        $sql = $this->sqlOf(function () use (&$res) { $res = $this->openAs(null); });
        $this->assertSame(2, $res->viewData('tiles')['new']);
        $pages = $this->pagesOf($res);
        sort($pages);
        $this->assertSame(['Shop I', 'Shop L'], $pages);
        $this->assertNoCompanySql($sql);
    }
}

<?php

namespace Tests\Feature\Company\S376;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 376b on the two-company paths of 368l: a price is its own offer, so the own-roster streaks (CPP "Days running"
 * and OwnRoster::streakStarts() for owner private's anchors) end where the rounded price changes, even by ₱1.
 * incepxion sells Item S on "Page 1" every day from Oct 20 to Dec 3: at ₱90 to Nov 25, at ₱91 from Nov 26.
 */
class OwnRosterExactPriceTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Manila'));
        $n = 0;
        for ($t = strtotime('2026-10-20'); $t <= strtotime('2026-12-03'); $t += 86400) {
            $d = date('Y-m-d', $t);
            $id = $this->macro('Page 1', ['ITEM_NAME' => 'Item S', 'ts_date' => $d, 'COD' => $d >= '2026-11-26' ? '91' : '90',
                'waybill' => 'W' . (++$n), 'fb_name' => 'B' . $n]);
            $this->stamp($id, 'incepxion');
        }
        $this->signIn('incepxion');
        Company::flush();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_376_two_company_cpp_days_running_restarts_at_the_price_change(): void
    {
        $r = (new \ReflectionMethod(\App\Http\Controllers\CPPController::class, 'daysRunning'))
            ->invoke(app(\App\Http\Controllers\CPPController::class), ['Page 1'], '2026-12-03');

        $this->assertSame([8, '2026-11-26', 91], [$r['Page 1']['days'] ?? null, $r['Page 1']['since'] ?? null, $r['Page 1']['price'] ?? null]);
    }

    public function test_376_two_company_owner_private_streak_start_is_the_price_change(): void
    {
        $walk = \App\Services\OwnerPrivate\OwnRoster::of('incepxion')->streakStarts(['page 1' => ['items', 91]], '2026-12-03', null);

        $this->assertSame('2026-11-26', $walk['starts']['page 1'] ?? null);
    }

    public function test_376_two_company_ads_daily_output_promo_is_the_own_setting_at_the_main_item_price(): void
    {
        $base = ['page_name' => 'Page 1', 'item_name' => 'Item S', 'rts_pct' => 20, 'effective_date' => '2026-11-01'];
        \Illuminate\Support\Facades\DB::table('page_item_settings')->insert([
            ['promo' => 'P90', 'mode_cod_int' => 90, 'effective_date' => '2026-11-15'] + $base + \App\Models\PageItemSetting::hostColumns('incepxion'),
            $base + ['promo' => 'P91', 'mode_cod_int' => 91] + \App\Models\PageItemSetting::hostColumns('incepxion'),
            ['promo' => 'LIKHA91', 'mode_cod_int' => 91, 'effective_date' => '2026-11-20', 'host_scope' => null] + $base, // likha: the server's own company (NULL)
        ]);
        $c = app(\App\Http\Controllers\AdsDailyOutputController::class);
        $call = fn (string $m, array $args) => (new \ReflectionMethod($c, $m))->invokeArgs($c, $args);
        $settingCods = $primaryCods = null;
        $ctx = [
            'settings' => (new \ReflectionMethod($c, 'itemSettings'))->invokeArgs($c, ['2026-12-03', ['page 1'], &$settingCods]),
            'primary' => (new \ReflectionMethod($c, 'primaryItems'))->invokeArgs($c, ['2026-11-19', '2026-12-03', ['page 1'], &$primaryCods]),
            'pictures' => [],
        ];
        $ctx['setting_cods'] = $settingCods;
        $ctx['primary_cods'] = $primaryCods;

        $d = $call('describe', ['Page 1', 'Page 1 | WIDGET | FB', '2026-12-03', '2026-12-03 23:59:59', $ctx]);
        $this->assertSame(['Item S', 'main', 'P91'], [$d['item'], $d['item_from'], $d['promo']], "incepxion's own ₱91 promo");
    }
}

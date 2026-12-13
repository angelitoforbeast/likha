<?php

namespace Tests\Feature\Company\S368l;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Services\DailyPrimaryItemService;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368l (ii): with two companies the ads daily output, CPP "Days running" and the J&T supply profit read the viewer's
 * own roster (368k: its orders by order id), not daily_page_primary_item (every order on the page name). "TELE 1" is a
 * channel name likha tagged: likha sells Item A at 100 four times a day Nov 30 to Dec 3, incepxion Item B at 150 twice a
 * day Dec 1 to Dec 3, so the stored roster says Item A every day. incepxion also sells Item S on "Page 1" every day from
 * Oct 20 (a streak longer than one 31-day chunk).
 */
class OwnRosterScreensTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'Asia/Manila'));
        $n = 0;
        foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03'] as $d) {
            for ($i = 0; $i < 4; $i++) $this->macro('TELE 1', ['ITEM_NAME' => 'Item A', 'ts_date' => $d, 'COD' => '100', 'waybill' => 'W' . (++$n), 'fb_name' => 'B' . $n, 'STATUS' => 'PROCEED']);
            if ($d === '2026-11-30') continue;
            for ($i = 0; $i < 2; $i++) {
                $id = $this->macro('TELE 1', ['ITEM_NAME' => 'Item B', 'ts_date' => $d, 'COD' => '150', 'waybill' => 'W' . (++$n), 'fb_name' => 'B' . $n, 'STATUS' => 'PROCEED']);
                $this->stamp($id, 'incepxion');
            }
        }
        for ($t = strtotime('2026-10-20'); $t <= strtotime('2026-12-03'); $t += 86400) {
            $id = $this->macro('Page 1', ['ITEM_NAME' => 'Item S', 'ts_date' => date('Y-m-d', $t), 'COD' => '90', 'waybill' => 'W' . (++$n), 'fb_name' => 'B' . $n]);
            $this->stamp($id, 'incepxion');
        }
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        Company::as('likha', fn () => (new DailyPrimaryItemService())->recomputeRange('2026-10-01', '2026-12-03'));
        $this->assertSame('itema', DB::table('daily_page_primary_item')->where('ts_date', '2026-12-03')->where('page_key', 'tele 1')->value('primary_item_key'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actAs(string $co): void
    {
        $this->signIn($co);
        Company::flush();
        Cache::flush();
    }

    private function invokePrivate(string $class, string $method, array $args): mixed
    {
        return (new \ReflectionMethod($class, $method))->invoke(app($class), ...$args);
    }

    public function test_l_ii1_the_ads_daily_output_main_item_is_the_viewer_s_own(): void
    {
        $main = fn () => $this->invokePrivate(\App\Http\Controllers\AdsDailyOutputController::class, 'primaryItems', ['2026-11-20', '2026-12-03', ['tele 1']]);
        $this->actAs('incepxion');
        $this->assertSame(['2026-12-03' => 'Item B', '2026-12-02' => 'Item B', '2026-12-01' => 'Item B'], $main()['tele 1'] ?? null);
        $this->actAs('likha');
        $this->assertSame(['2026-12-03' => 'Item A', '2026-12-02' => 'Item A', '2026-12-01' => 'Item A', '2026-11-30' => 'Item A'], $main()['tele 1'] ?? null);
    }

    public function test_l_ii2_cpp_days_running_is_the_viewer_s_own_streak_read_in_chunks(): void
    {
        $running = fn () => $this->invokePrivate(\App\Http\Controllers\CPPController::class, 'daysRunning', [['TELE 1', 'Page 1'], '2026-12-03']);
        $this->actAs('incepxion');
        $r = $running();
        $this->assertSame([3, false, 'Item B', '2026-12-01'], [$r['TELE 1']['days'] ?? null, $r['TELE 1']['plus'] ?? null, $r['TELE 1']['item'] ?? null, $r['TELE 1']['since'] ?? null]);
        // 45 days: past the first 31-day chunk.
        $this->assertSame([45, false, '2026-10-20'], [$r['Page 1']['days'] ?? null, $r['Page 1']['plus'] ?? null, $r['Page 1']['since'] ?? null]);
        $this->actAs('likha');
        $r = $running();
        $this->assertSame([4, 'Item A', '2026-11-30'], [$r['TELE 1']['days'] ?? null, $r['TELE 1']['item'] ?? null, $r['TELE 1']['since'] ?? null]);
        $this->assertArrayNotHasKey('Page 1', $r, "incepxion's page is not likha's");
    }

    public function test_l_ii3_jnt_supply_profit_slices_are_the_viewer_s_own_primary_items(): void
    {
        $slices = fn (string $item) => $this->getJson('/jnt/supply?' . http_build_query(['as_of_date' => '2026-12-03', 'debug_item' => $item]))->assertOk()->json('slices');
        $this->actAs('incepxion');
        $mine = collect($slices('item b'))->where('page_key', 'tele 1');
        // Item B is new (first order Dec 1): its profit window here is the as-of day, its own primary item on TELE 1.
        $this->assertSame(['2026-12-03'], $mine->pluck('date')->values()->all(), "incepxion's own Item B on TELE 1");
        $this->assertSame([150.0], $mine->pluck('mode_cod')->map(fn ($v) => (float) $v)->unique()->values()->all());
        $this->actAs('likha');
        $this->assertSame(['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03'], collect($slices('item a'))->where('page_key', 'tele 1')->pluck('date')->sort()->values()->all());
    }
}

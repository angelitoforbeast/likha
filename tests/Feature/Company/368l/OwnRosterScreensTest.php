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
        $main = fn () => $this->invokePrivate(\App\Services\AdsManager\DailyOutputReport::class, 'primaryItems', ['2026-11-20', '2026-12-03', ['tele 1']]);
        $this->actAs('incepxion');
        $this->assertSame(['2026-12-03' => 'Item B', '2026-12-02' => 'Item B', '2026-12-01' => 'Item B'], $main()['tele 1'] ?? null);
        $this->actAs('likha');
        $this->assertSame(['2026-12-03' => 'Item A', '2026-12-02' => 'Item A', '2026-12-01' => 'Item A', '2026-11-30' => 'Item A'], $main()['tele 1'] ?? null);
    }

    /**
     * Spec 396 (review): a signed page read has no signed-in user; the report is told whose it is, so the main item is
     * the read person's company's, never the server's default company's (here Incepxion's "Item B").
     */
    public function test_396_a_signed_read_takes_the_main_item_of_the_read_person_s_company(): void
    {
        $likha = $this->signIn('likha');
        \Illuminate\Support\Facades\Auth::logout();
        Company::flush();
        Cache::flush();

        $report = app(\App\Services\AdsManager\DailyOutputReport::class)->as($likha);
        $main = (new \ReflectionMethod($report, 'primaryItems'))->invoke($report, '2026-11-20', '2026-12-03', ['tele 1']);

        $this->assertSame(['2026-12-03' => 'Item A', '2026-12-02' => 'Item A', '2026-12-01' => 'Item A', '2026-11-30' => 'Item A'], $main['tele 1'] ?? null);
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

    /**
     * Review fix 3: with two companies CPP spends at most owner_private.inline_seconds computing roster days; past that
     * the pages it can't settle show "computing" and the rest of the window goes to the warm (SummaryDays::want).
     */
    public function test_l_ii4_cpp_days_running_computes_within_the_budget_and_marks_the_rest_computing(): void
    {
        $running = function () {
            request()->attributes->remove('own_roster.index'); // a new open
            return $this->invokePrivate(\App\Http\Controllers\CPPController::class, 'daysRunning', [['TELE 1', 'Page 1'], '2026-12-03']);
        };
        $shape = fn (array $r, string $page) => isset($r[$page]) ? [$r[$page]['computing'] ?? false, $r[$page]['days'], $r[$page]['since'] ?? null] : null;
        $this->actAs('incepxion');
        config(['owner_private.inline_seconds' => 0]);

        // Nothing kept: no day is computed inline, both pages say computing, the window goes to the warm.
        $r = $running();
        $this->assertSame([true, 0, null], $shape($r, 'TELE 1'));
        $this->assertSame([true, 0, null], $shape($r, 'Page 1'));
        $this->assertSame('computing', $r['TELE 1']['text']);
        $wanted = \App\Services\OwnerPrivate\SummaryDays::wanted('incepxion')['cpp|2026-12-03']['need']['roster'] ?? [];
        $this->assertContains('2026-12-03', $wanted);
        $this->assertContains('2026-08-05', $wanted, 'the whole window (End - 120 days)');

        // The last 31 days kept (the warm got that far): TELE 1's 3-day streak is settled, Page 1's 45 days reach past them.
        (new \App\Services\OwnerPrivate\SummaryDays('incepxion'))->load(['roster' => \App\Services\OwnerPrivate\SummaryDays::span('2026-11-02', '2026-12-03')], null);
        $r = $running();
        $this->assertSame([false, 3, '2026-12-01'], $shape($r, 'TELE 1'));
        $this->assertSame([true, 32, '2026-11-02'], $shape($r, 'Page 1'), 'the days counted so far, still computing');

        // Every day kept: the answers of l_ii2.
        (new \App\Services\OwnerPrivate\SummaryDays('incepxion'))->load(['roster' => \App\Services\OwnerPrivate\SummaryDays::span('2026-08-05', '2026-11-01')], null);
        $r = $running();
        $this->assertSame([false, 3, '2026-12-01'], $shape($r, 'TELE 1'));
        $this->assertSame([false, 45, '2026-10-20'], $shape($r, 'Page 1'));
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

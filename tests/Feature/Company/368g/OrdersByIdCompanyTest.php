<?php

namespace Tests\Feature\Company\S368g;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\ChatblastCampaign;
use App\Models\PageSetting;
use App\Services\AdDeliveryStatus;
use App\Services\BotcakePsidMatcher;
use App\Services\Chatblast;
use App\Services\Chatbot\ChatbotResults;
use App\Services\Chatbot\PageExpectedItem;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\ItemStockService;
use App\Services\MetaAds\HourlyTimeline;
use App\Services\NavBadgeService;
use App\Services\PageSettingsGrid;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368g G2: an order's company is its order id's (macro_output_pages.host_scope; no row = the server's company),
 * never its page name, in every report, count and check. The fixture: "TELE 1" is a channel name the server's company
 * (likha) tagged (company:tag-own), and incepxion's orders use it too. Four orders on 2026-12-01:
 *  - Shop L (likha's page, no row: likha), Shop I (incepxion's page, row incepxion),
 *  - TELE 1 with no row (likha's), TELE 1 with an incepxion row (incepxion's).
 * On the base the page-name rule gave incepxion only Shop I and likha both TELE 1 orders.
 */
class OrdersByIdCompanyTest extends SliceCTestCase
{
    private int $l;
    private int $i;
    private int $tl;
    private int $ti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        $this->l = $this->order('Shop L', 'L');
        $this->i = $this->order('Shop I', 'I', 'incepxion');
        $this->tl = $this->order('TELE 1', 'TL');
        $this->ti = $this->order('TELE 1', 'TI', 'incepxion');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(string $page, string $x, ?string $co = null): int
    {
        $id = $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => '2026-12-01', 'waybill' => 'W' . $x,
            'fb_name' => 'Buyer ' . $x, 'COD' => '100']);
        if ($co !== null) $this->stamp($id, $co);
        DB::table('from_jnts')->insert(['waybill_number' => 'W' . $x, 'sender' => 'S' . $x, 'item_name' => 'Item ' . $x,
            'status' => 'Delivering', 'cod' => '100', 'submission_time' => '2026-12-01 12:00:00', 'receiver' => 'Buyer ' . $x,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function actAs(string $co): void
    {
        $this->signIn($co);
        Company::flush();
    }

    private function invoke(object|string $target, string $method, array $args = []): mixed
    {
        $m = new \ReflectionMethod($target, $method);

        return $m->invokeArgs(is_object($target) ? $target : null, $args);
    }

    public function test_g2_item_cogs_grid_and_edit_check(): void
    {
        DB::table('macro_output')->update(['TIMESTAMP' => '2026-12-01 10:00:00']);
        $this->actAs('incepxion');
        $items = array_column($this->getJson('/item/cogs/grid?month=2026-12')->assertOk()->json('rows'), 'item_name');
        sort($items);
        $this->assertSame(['Item I', 'Item TI'], $items);
        $this->postJson('/item/cogs/update', ['item_name' => 'Item TI', 'date' => '2026-12-01', 'price' => 10])->assertOk();
        $this->postJson('/item/cogs/update', ['item_name' => 'Item TL', 'date' => '2026-12-01', 'price' => 10])->assertStatus(422);

        $this->actAs('likha');
        $items = array_column($this->getJson('/item/cogs/grid?month=2026-12')->assertOk()->json('rows'), 'item_name');
        sort($items);
        $this->assertSame(['Item L', 'Item TL'], $items);
    }

    public function test_g2_nav_badges(): void
    {
        $this->actAs('incepxion');
        $reset = fn () => (new \ReflectionProperty(NavBadgeService::class, 'cache'))->setValue(null, null);
        $reset();
        $this->assertSame(1, $this->invoke(NavBadgeService::class, 'unmappedPagesForSender'), 'TELE 1 has no sender mapping');
        $this->assertSame(2, $this->invoke(NavBadgeService::class, 'unmappedItems'));
        $this->assertSame(2, $this->invoke(NavBadgeService::class, 'unmappedPagesForJntAccount'));
        $this->actAs('likha');
        $this->assertSame(2, $this->invoke(NavBadgeService::class, 'unmappedItems'));
    }

    public function test_g2_hourly_timeline_orders(): void
    {
        $this->actAs('incepxion');
        $orders = $this->invoke(new HourlyTimeline(now(), false), 'orders', [['2026-12-01'], '2026-12-01', '2026-12-01']);
        $this->assertSame([10 => 1], $orders['2026-12-01'][HourlyTimeline::pageKey('TELE 1')] ?? null);
        $this->assertSame([10 => 1], $orders['2026-12-01'][HourlyTimeline::pageKey('Shop I')] ?? null);
        $this->actAs('likha');
        $orders = $this->invoke(new HourlyTimeline(now(), false), 'orders', [['2026-12-01'], '2026-12-01', '2026-12-01']);
        $this->assertSame([10 => 1], $orders['2026-12-01'][HourlyTimeline::pageKey('TELE 1')] ?? null, 'only likha\'s TELE 1 order');
    }

    public function test_g2_psid_coverage_summary_and_page_orders(): void
    {
        $c = app(\App\Http\Controllers\PsidCoverageController::class);
        $this->actAs('incepxion');
        $rows = $c->summaryQuery('2026-12-01', '2026-12-01')->get()->keyBy('page_key');
        $this->assertSame(1, (int) ($rows['tele 1']->orders ?? 0));
        $this->assertSame(1, (int) ($rows['shop i']->orders ?? 0));
        $this->assertSame([$this->ti], $c->ordersQuery('tele 1', null, '2026-12-01', '2026-12-01', 'all', 'all')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->actAs('likha');
        $this->assertSame([$this->tl], $c->ordersQuery('tele 1', null, '2026-12-01', '2026-12-01', 'all', 'all')->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_g2_chatblast_candidates(): void
    {
        $camp = new ChatblastCampaign(['kind' => 'g2test', 'statuses' => ['Delivering'], 'window_days' => 30]);
        $this->actAs('incepxion');
        $ids = $this->invoke(app(Chatblast::class), 'candidates', [$camp])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $this->assertSame([$this->i, $this->ti], $ids);
        $this->actAs('likha');
        $ids = $this->invoke(app(Chatblast::class), 'candidates', [$camp])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $this->assertSame([$this->l, $this->tl], $ids);
    }

    public function test_g2_page_expected_item_and_problems_panel_selling(): void
    {
        $this->actAs('incepxion');
        $orders = $this->invoke(app(PageExpectedItem::class), 'orders');
        $this->assertSame(['ITEM TI'], array_values(array_map(fn ($r) => $r['item'], $orders['tele 1'] ?? [])));
        $selling = array_keys($this->invoke(app(ProblemsPanel::class), 'selling'));
        sort($selling);
        $this->assertSame(['shop i', 'tele 1'], $selling);

        $this->actAs('likha');
        $orders = $this->invoke(app(PageExpectedItem::class), 'orders');
        $this->assertSame(['ITEM TL'], array_values(array_map(fn ($r) => $r['item'], $orders['tele 1'] ?? [])));
    }

    public function test_g2_psid_reorders_copy_within_the_company(): void
    {
        // incepxion's TELE 1 customer "Buyer TI" ordered before with a PSID; likha's TELE 1 order of the same name has none.
        $this->ti2 = $this->order('TELE 1', 'TI2', 'incepxion');
        DB::table('macro_output')->where('id', $this->ti2)->update(['fb_name' => 'Buyer TI', 'botcake_psid' => 'PSID-I']);
        DB::table('macro_output')->where('id', $this->tl)->update(['fb_name' => 'Buyer TI']);

        $this->actAs('incepxion');
        $this->assertSame(1, app(BotcakePsidMatcher::class)->copyReorders());
        $this->assertSame('PSID-I', DB::table('macro_output')->where('id', $this->ti)->value('botcake_psid'));
        $this->assertNull(DB::table('macro_output')->where('id', $this->tl)->value('botcake_psid'), "likha's order is not written");
    }

    private int $ti2 = 0;

    public function test_g2_chatbot_results_deliveries(): void
    {
        PageSetting::create(['page_name' => 'TELE 1', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '9001', 'active' => true]);
        Cache::flush();
        DB::table('macro_output')->whereIn('id', [$this->tl, $this->ti])->update(['botcake_psid' => 'PS1']);
        $event = (object) ['id' => 1, 'psid' => 'PS1', 'page_id' => '9001', 'created_at' => '2026-12-01 09:00:00'];

        $this->actAs('incepxion');
        $this->assertSame('WTI', app(ChatbotResults::class)->deliveries(collect([$event]))[1]['waybill']);
        $this->actAs('likha');
        $this->assertSame('WTL', app(ChatbotResults::class)->deliveries(collect([$event]))[1]['waybill']);
    }

    public function test_g2_page_settings_in_orders_and_grid_counts(): void
    {
        $this->actAs('incepxion');
        $this->getJson('/chatblast/page-settings/page-check?page_name=TELE%201')->assertOk()->assertJson(['in_orders' => true]);
        $counts = $this->invoke(app(PageSettingsGrid::class), 'orderCounts');
        $this->assertSame(1, $counts['tele 1']['orders'] ?? null);

        // A name only the other company's orders use is not in this company's orders.
        DB::table('macro_output')->where('id', $this->ti)->update(['PAGE' => 'TELE 9']);
        $this->actAs('likha');
        $this->getJson('/chatblast/page-settings/page-check?page_name=TELE%209')->assertOk()->assertJson(['in_orders' => false]);
    }

    public function test_g2_stock_shipped_and_left_rows(): void
    {
        $this->actAs('incepxion');
        $rows = DB::select(ItemStockService::shippedSql(), ItemStockService::shippedBindings('2026-12-01', '2026-12-01'));
        $items = array_map(fn ($r) => $r->item_name, $rows);
        sort($items);
        $this->assertSame(['Item I', 'Item TI'], $items);
        $this->actAs('likha');
        $rows = DB::select(ItemStockService::shippedSql(), ItemStockService::shippedBindings('2026-12-01', '2026-12-01'));
        $items = array_map(fn ($r) => $r->item_name, $rows);
        sort($items);
        $this->assertSame(['Item L', 'Item TL'], $items);
    }

    public function test_g2_ad_delivery_status_counts_the_company_s_orders_of_a_shared_name(): void
    {
        $this->actAs('incepxion');
        $out = app(AdDeliveryStatus::class)->forPages(['TELE 1'], '2026-12-01', '2026-12-01');
        $this->assertSame(1, $out['TELE 1']['page']['shipped'] ?? null);
        $this->actAs('likha');
        $out = app(AdDeliveryStatus::class)->forPages(['TELE 1', 'Shop I'], '2026-12-01', '2026-12-01');
        $this->assertSame(1, $out['TELE 1']['page']['shipped'] ?? null);
        $this->assertArrayNotHasKey('Shop I', $out);
    }

    public function test_g2_owner_summary_days_orders(): void
    {
        $this->actAs('incepxion');
        $rows = $this->invoke(app(\App\Services\OwnerPrivate\SummaryDays::class), 'orders', ['2026-12-01', '2026-12-01']);
        $keys = array_values(array_unique(array_map(fn ($r) => (string) $r[0], $rows["2026-12-01"] ?? [])));
        sort($keys);
        $this->assertSame(['shop i', 'tele 1'], $keys);
    }

    public function test_g2_summary_overall_counts_by_order_id(): void
    {
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01', 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (['Shop L', 'Shop I'] as $page) DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => 50]);
        // An order of incepxion's page Shop I that likha took (its row says likha): by order id it is likha's.
        $this->order('Shop I', 'IL', 'likha');
        $q = '/summary/overall/data?' . http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'page_name' => 'all']);
        $byPage = fn () => collect($this->getJson($q)->assertOk()->json('ads_daily'))->where('is_total', false)->pluck('orders', 'page')->all();
        $this->actAs('incepxion');
        $this->assertSame(['Shop I' => 1], $byPage());
        $this->actAs('likha');
        $this->assertSame(['Shop L' => 1], $byPage());
    }
}

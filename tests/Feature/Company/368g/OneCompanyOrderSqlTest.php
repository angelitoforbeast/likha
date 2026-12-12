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
 * Spec 368g: with one company on the server every read 368g moved to the order id sends the statements (SQL and
 * bindings) it sent before 368g. The fixture was recorded on 21f40950 (live 368e, before these edits), with the company
 * rows switch off and on, time frozen. One step per changed read: COGS grid and edit check, the three nav badges, the
 * hourly timeline's orders, PSID coverage (summary and a page's orders), chatblast candidates, the expected item and the
 * problems panel's selling pages, PSID reorder copy, chatbot deliveries, the page check and the page settings counts,
 * stock shipped rows, ad delivery status, the owner's summary orders and /summary/overall.
 */
class OneCompanyOrderSqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-order-sql.json';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_368g_one_company_every_changed_order_read_sends_the_base_sql(): void
    {
        $out = [];
        foreach ([false, true] as $rows) {
            Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) {
                foreach (['Shop L', 'TELE 1'] as $page) {
                    PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
                }
            }
            Company::flush();
            Cache::flush();
            $this->assertTrue(Company::single());
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }

        if (getenv('S368G_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array<int, array{0: string, 1: array}>> step => [SQL, bindings] */
    private function measured(string $run): array
    {
        DB::table('macro_output')->delete();
        DB::table('from_jnts')->delete();
        DB::table('fee_settings')->delete();
        DB::table('ads_manager_reports')->delete();
        DB::table('cogs')->delete();
        foreach (['L' => 'Shop L', 'T' => 'TELE 1', 'T2' => 'TELE 1'] as $x => $page) {
            $this->macro($page, ['ITEM_NAME' => 'Item ' . $x, 'ts_date' => '2026-12-01', 'waybill' => 'W' . $x, 'fb_name' => 'Buyer T',
                'COD' => '100', 'botcake_psid' => $x === 'T2' ? 'PS1' : null]);
            DB::table('from_jnts')->insert(['waybill_number' => 'W' . $x, 'sender' => 'S' . $x, 'item_name' => 'Item ' . $x,
                'status' => 'Delivering', 'cod' => '100', 'submission_time' => '2026-12-01 12:00:00', 'receiver' => 'Buyer',
                'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => 'Shop L', 'amount_spent_php' => 50]);
        if (!PageSetting::where('provider', 'botcake')->where('key', 'page_id')->exists()) {
            PageSetting::create(['page_name' => 'TELE 1', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '9001', 'active' => true]);
        }
        // A CEO of the server's company with a fixed email (signIn()'s counter differs when the folder runs; the email is a binding).
        $user = \App\Models\User::create(['name' => 'One CEO ' . $run, 'email' => 'one.' . $run . '@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        $this->actingAs($user->fresh());
        Company::flush();
        Cache::flush();

        $call = function (object|string $target, string $method, array $args = []) {
            return (new \ReflectionMethod($target, $method))->invokeArgs(is_object($target) ? $target : null, $args);
        };
        $q = '/summary/overall/data?' . http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'page_name' => 'all']);
        $psid = app(\App\Http\Controllers\PsidCoverageController::class);
        $steps = [
            'cogs_grid' => fn () => $this->withTimestamps(fn () => $this->getJson('/item/cogs/grid?month=2026-12')->assertOk()),
            'cogs_update' => fn () => $this->withTimestamps(fn () => $this->postJson('/item/cogs/update', ['item_name' => 'Item T', 'date' => '2026-12-01', 'price' => 10])->assertOk()),
            'nav_sender' => fn () => $call(NavBadgeService::class, 'unmappedPagesForSender'),
            'nav_items' => fn () => $call(NavBadgeService::class, 'unmappedItems'),
            'nav_jnt_account' => fn () => $call(NavBadgeService::class, 'unmappedPagesForJntAccount'),
            'hourly_orders' => fn () => $call(new HourlyTimeline(now(), false), 'orders', [['2026-12-01'], '2026-12-01', '2026-12-01']),
            'psid_summary' => fn () => $psid->summaryQuery('2026-12-01', '2026-12-01')->get(),
            'psid_page_orders' => fn () => $psid->ordersQuery('tele 1', null, '2026-12-01', '2026-12-01', 'all', 'all')->get(),
            'chatblast_candidates' => fn () => $call(app(Chatblast::class), 'candidates', [new ChatblastCampaign(['kind' => 'g2test', 'statuses' => ['Delivering'], 'window_days' => 30])])->get(),
            'expected_item' => fn () => $call(app(PageExpectedItem::class), 'orders'),
            'problems_selling' => fn () => $call(app(ProblemsPanel::class), 'selling'),
            'psid_reorders' => fn () => app(BotcakePsidMatcher::class)->copyReorders(),
            'chatbot_deliveries' => fn () => app(ChatbotResults::class)->deliveries(collect([(object) ['id' => 1, 'psid' => 'PS1', 'page_id' => '9001', 'created_at' => '2026-12-01 09:00:00']])),
            'page_check' => fn () => $this->getJson('/chatblast/page-settings/page-check?page_name=TELE%201')->assertOk(),
            'page_grid_counts' => fn () => $call(app(PageSettingsGrid::class), 'orderCounts'),
            'stock_shipped' => fn () => DB::select(ItemStockService::shippedSql(), ItemStockService::shippedBindings('2026-12-01', '2026-12-01')),
            'stock_left' => fn () => $call(app(ItemStockService::class), 'leftRows', ['2026-12-01']),
            'ad_delivery' => fn () => app(AdDeliveryStatus::class)->forPages(['TELE 1', 'Shop L'], '2026-12-01', '2026-12-01'),
            'summary_days_orders' => fn () => $call(app(\App\Services\OwnerPrivate\SummaryDays::class), 'orders', ['2026-12-01', '2026-12-01']),
            'summary_overall' => fn () => $this->getJson($q)->assertOk(),
        ];
        $out = [];
        foreach ($steps as $name => $step) {
            (new \ReflectionProperty(NavBadgeService::class, 'cache'))->setValue(null, null);
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $step();
            } finally {
                DB::disableQueryLog();
            }
            // Schema reads (hasColumn, hasTable) are left out: some classes keep them per process, so they depend on the tests run
            // before this one, not on the code.
            $log = array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master/', $l['query'])));
            $out[$name] = array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : $b, $l['bindings'])], $log);
        }

        return $out;
    }

    /** The COGS screens read TIMESTAMP as 'Y-m-d H:i:s' on sqlite. */
    private function withTimestamps(callable $work): mixed
    {
        DB::table('macro_output')->update(['TIMESTAMP' => '2026-12-01 10:00:00']);
        try {
            return $work();
        } finally {
            DB::table('macro_output')->update(['TIMESTAMP' => '10:00 01-12-2026']);
        }
    }
}

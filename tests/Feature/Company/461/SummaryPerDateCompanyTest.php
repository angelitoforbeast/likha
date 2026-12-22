<?php

namespace Tests\Feature\Company\S461;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Http\Controllers\SummaryOverallController;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 461: /summary/overall/data?view=date with two companies (Shop L and Shop L2 are likha's pages, Shop I incepxion's): each
 * company's days hold its own pages only, the view has its own cache entry, and it reads the live tables exactly as the
 * default view does (one id read per day of the range, the J&T rows by waybill).
 */
class SummaryPerDateCompanyTest extends SliceCTestCase
{
    private const FROM = '2026-11-02';
    private const TO = '2026-12-01';
    private const RANGE = ['start_date' => self::FROM, 'end_date' => self::TO, 'page_name' => 'all'];
    private const PER_DATE = self::RANGE + ['view' => 'date'];

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('Shop L2', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse(self::TO . ' 12:00:00', 'Asia/Manila'));
        DB::listen(function ($q) {
            $this->sent[] = ltrim($q->sql);
        });
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (['cogs_ceo', 'cogs'] as $t) {
            if (\Illuminate\Support\Facades\Schema::hasTable($t)) DB::table($t)->insert(['item_name' => 'Item A', 'date' => '2026-10-01', 'unit_cost' => 100]);
        }
        $this->seedRange();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SummaryOverallController::$moNormBatch = SummaryOverallController::MO_NORM_BATCH;
        parent::tearDown();
    }

    private function seedRange(): void
    {
        $statuses = ['Delivered', 'Returned to sender', 'In Transit', 'DELIVERED', 'For Return'];
        $cods = ['₱1,299.50', '499php', 'abc', ' 1,250.00', '750.25'];
        $n = 0;
        $order = function (string $page, string $day, string $wb, string $cod, ?string $co) {
            $id = $this->macro($page, ['ITEM_NAME' => 'Item A', 'STATUS' => 'Proceed', 'COD' => $cod, 'waybill' => $wb, 'ts_date' => $day, 'fb_name' => 'Buyer ' . $wb]);
            if ($co !== null) $this->stamp($id, $co);
        };
        $jnt = fn (string $wb, string $status, string $day) => DB::table('from_jnts')->insert(['waybill_number' => $wb, 'sender' => 'S', 'item_name' => 'Item', 'status' => $status,
            'cod' => '100', 'submission_time' => $day . ' 20:00:00', 'receiver' => 'Buyer', 'total_shipping_cost' => 80.25, 'created_at' => $day . ' 08:00:00', 'updated_at' => $day . ' 08:00:00']);
        foreach ($this->days() as $i => $day) {
            if ($i % 7 !== 3) {
                foreach ([['Shop L', 'L', null], ['Shop L2', 'M', null], ['Shop I', 'I', 'incepxion']] as $k => [$page, $x, $co]) {
                    $wb = sprintf('P%s%02d', $x, $i);
                    $order($page, $day, $wb, $cods[($i + $k) % 5], $co);
                    $jnt($wb, $statuses[($i + $k) % 5], $day);
                }
            }
            // Shop L2 spends every other day only.
            foreach ([['Shop L', 100 + $i, null], ['Shop L2', $i % 2 ? 0 : 40, null], ['Shop I', 5000, 'incepxion']] as [$page, $spend, $host]) {
                if ($spend) DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'amount_spent_php' => $spend . '.50',
                    'ad_id' => '120250000' . str_pad((string) (++$n), 7, '0', STR_PAD_LEFT), 'host_scope' => $host]);
            }
        }
        $order('Shop L', '2026-11-20', 'PL00', '₱2,000', null); // the waybill of Nov 2 again
    }

    /** @return list<string> */
    private function days(): array
    {
        $out = [];
        for ($d = new \DateTimeImmutable(self::FROM); $d->format('Y-m-d') <= self::TO; $d = $d->modify('+1 day')) $out[] = $d->format('Y-m-d');

        return $out;
    }

    private function actAs(string $co, string $role = 'CEO'): void
    {
        $this->signIn($co, $role);
        Company::flush();
    }

    private function fetch(array $query): \Illuminate\Testing\TestResponse
    {
        $this->sent = [];

        return $this->getJson('/summary/overall/data?' . http_build_query($query));
    }

    private function reads(string $table): array
    {
        return array_values(array_filter($this->sent, fn ($s) => str_contains($s, $table)));
    }

    private function total(array $query): array
    {
        $rows = $this->fetch($query)->assertOk()->json('ads_daily');

        return end($rows);
    }

    public function test_case_6_a_day_holds_only_the_company_s_own_pages(): void
    {
        foreach (['likha' => ['Shop L', 'Shop L2'], 'incepxion' => ['Shop I']] as $co => $pages) {
            $this->actAs($co);
            $rows = $this->fetch(self::PER_DATE)->assertOk()->json('ads_daily');
            $this->assertCount(31, $rows, '30 days and the total');
            foreach ($rows as $r) {
                if ($r['is_total']) continue;
                $spend = DB::table('ads_manager_reports')->where('day', $r['date'])->whereIn('page_name', $pages)->sum('amount_spent_php');
                $orders = DB::table('macro_output')->where('ts_date', $r['date'])->whereIn('PAGE', $pages)->count();
                $this->assertEqualsWithDelta((float) $spend, $r['adspent'], 1e-6, "$co {$r['date']}");
                $this->assertSame($orders, $r['orders'], "$co {$r['date']}");
            }
        }
    }

    public function test_case_2_the_totals_equal_per_page_for_each_company_and_with_one_company_alone(): void
    {
        $same = ['adspent', 'orders', 'proceed', 'shipped', 'delivered', 'returned', 'for_return', 'in_transit', 'hold', 'gross_sales', 'shipping_fee', 'cogs', 'net_profit',
            'net_profit_pct', 'expected_net_profit', 'avg_delay_days'];
        $check = function (string $what) use ($same) {
            $page = $this->total(self::RANGE + ['fresh' => 1]);
            $date = $this->total(self::PER_DATE + ['fresh' => 1]);
            foreach ($same as $field) $this->assertEqualsWithDelta($page[$field], $date[$field], 1e-6, "$what $field");
            $this->assertGreaterThan(0, $date['delivered'], $what);

            return $date;
        };
        $this->actAs('incepxion');
        $check('incepxion');
        $this->actAs('likha');
        $two = $check('likha');
        SummaryOverallController::$moNormBatch = 1;
        $this->assertSame($two, $check('likha, chunks of 1'));

        // One company on the server: the INSERT ... SELECT path.
        DB::table('macro_output')->where('PAGE', 'Shop I')->delete();
        DB::table('ads_manager_reports')->where('page_name', 'Shop I')->delete();
        DB::table('page_settings')->where('value', 'incepxion')->delete();
        DB::table(\App\Services\OrderEncode\OrderPages::TABLE)->delete();
        DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        \App\Services\OrderEncode\OrderPages::flush();
        $this->assertTrue(Company::single());
        $this->assertSame($two, $check('one company'));
    }

    public function test_case_6_a_non_ceo_gets_403_on_both_views(): void
    {
        $this->actAs('likha');
        foreach ([self::RANGE, self::PER_DATE] as $q) $this->fetch($q)->assertOk();
        foreach (['Marketing - OIC', 'Marketing', 'Encoder'] as $role) {
            $this->actAs('likha', $role);
            foreach ([self::RANGE, self::PER_DATE] as $q) {
                $this->fetch($q)->assertForbidden();
                $this->fetch($q + ['fresh' => 1])->assertForbidden();
            }
            $this->get('/summary/overall?view=date')->assertForbidden();
        }
    }

    public function test_case_7_the_cache_keeps_the_views_apart_and_refresh_computes_the_one_shown(): void
    {
        $this->actAs('likha');
        $page = $this->fetch(self::RANGE)->assertOk()->getContent();
        $date = $this->fetch(self::PER_DATE)->assertOk()->getContent();
        $this->assertNotEmpty($this->reads('macro_output'), 'per date is not answered from the default view');
        $this->assertNotSame($page, $date);
        foreach ([[self::RANGE, $page], [self::PER_DATE, $date]] as [$q, $body]) {
            $this->assertSame($body, $this->fetch($q)->getContent());
            $this->assertSame([], $this->reads('macro_output'), 'a second open reads no order');
        }

        DB::table('ads_manager_reports')->where('page_name', 'Shop L')->where('day', self::TO)->update(['amount_spent_php' => '9000']);
        $fresh = $this->fetch(self::PER_DATE + ['fresh' => 1])->assertOk()->getContent();
        $this->assertNotSame($date, $fresh);
        $this->assertSame($fresh, $this->fetch(self::PER_DATE)->getContent(), 'Refresh stored the view shown');
        $this->assertSame($page, $this->fetch(self::RANGE)->getContent(), 'and left the other view\'s entry');
    }

    public function test_case_7_the_default_view_keeps_its_key_and_its_warm_entry(): void
    {
        // The key as 455 builds it, from the same parts.
        $parts = ['v' => 1, 'host' => Company::host('likha'), 'ceo' => true, 'today' => self::TO, 'params' => ['end_date' => self::TO, 'page_name' => 'all', 'start_date' => self::FROM]];
        $key = 'summary_overall.data:likha:' . sha1(json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $this->assertSame($key, SummaryOverallController::cacheKey('likha', true, self::RANGE));
        $this->assertSame($key, SummaryOverallController::cacheKey('likha', true, self::RANGE + ['view' => 'page']));
        $this->assertNotSame($key, SummaryOverallController::cacheKey('likha', true, self::PER_DATE));
        $one = ['page_name' => 'Shop L'] + self::RANGE;
        $this->assertSame(SummaryOverallController::cacheKey('likha', true, $one), SummaryOverallController::cacheKey('likha', true, $one + ['view' => 'date']));

        Artisan::call('summary:warm');
        $this->actAs('likha');
        $this->fetch(self::RANGE)->assertOk();
        $this->assertSame([], $this->reads('macro_output'));
    }

    public function test_case_8_per_date_reads_the_live_tables_exactly_as_per_page(): void
    {
        $this->actAs('likha');
        $this->fetch(['end_date' => '2026-11-30'] + self::RANGE)->assertOk(); // the column names are known from here on
        $live = fn () => array_map(fn ($t) => $this->reads($t), ['macro_output' => 'FROM macro_output', 'from_jnts' => 'FROM from_jnts']);
        $temp = fn () => count(array_filter($this->sent, fn ($s) => str_contains($s, 'FROM _mo_norm') || str_contains($s, '_jnt_agg')));

        $this->fetch(self::RANGE)->assertOk();
        [$perPage, $pageCount, $pageTemp, $pageAds] = [$live(), count($this->sent), $temp(), $this->reads('ads_manager_reports')];
        $this->fetch(self::PER_DATE)->assertOk();

        $this->assertSame($perPage, $live(), 'the same statements on the orders and the J&T rows');
        $this->assertSame($pageCount, count($this->sent), 'the same number of statements');
        $this->assertSame($pageTemp, $temp(), 'and of the ones on the temporary tables');
        $ads = $this->reads('ads_manager_reports');
        $this->assertCount(count($pageAds), $ads, 'one ad spend read');
        $this->assertStringContainsString('"day" between ? and ?', end($ads));
        $this->assertCount(30, array_filter($this->reads('macro_output mo'), fn ($s) => str_starts_with($s, 'SELECT mo.id') && str_contains($s, 'WHERE mo.ts_date = ?')));
        $this->assertSame([], array_values(array_filter($this->sent, fn ($s) => preg_match('/^CREATE TEMPORARY TABLE (?!_mo_norm|_jnt_agg)/', $s))), 'no other temporary table');
    }
}

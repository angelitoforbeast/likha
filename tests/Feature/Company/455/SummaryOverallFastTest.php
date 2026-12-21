<?php

namespace Tests\Feature\Company\S455;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Http\Controllers\SummaryOverallController;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 455: /summary/overall/data opens fast.
 * - Cold: with two companies the range's order ids are read one day at a time (`ts_date = ?`, no ORDER BY), the shipped
 *   aggregate runs once (day and page) and the page numbers are rolled up from it, COD is cast once into _mo_norm.
 * - Warm: the whole answer is cached 10 minutes per company, CEO flag and request; Refresh (fresh=1) reads again.
 * - Pre-warm: summary:warm caches each active company's default view (last 30 days, All Pages) under the key the page
 *   reads.
 *
 * The fixture: 30 days (2026-11-02 to 2026-12-01). Shop L is likha's page (its orders have no side-table row), Shop I
 * incepxion's (each order stamped). One Shop L waybill (WDUP) sits on two days with two CODs, so a page number counted per
 * day would count it twice. CODs carry the peso sign, commas, spaces and dirty text. fixtures/*.json are the answers of
 * the code before 455 (11c9bfe6) on this fixture, recorded with S455_RECORD_FIXTURE=1.
 */
class SummaryOverallFastTest extends SliceCTestCase
{
    private const FROM = '2026-11-02';
    private const TO = '2026-12-01';
    private const RANGE = ['start_date' => self::FROM, 'end_date' => self::TO, 'page_name' => 'all'];

    /** The statements of the current request (see fetch()). */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse(self::TO . ' 12:00:00', 'Asia/Manila'));
        DB::listen(function ($q) {
            $this->sent[] = ['query' => ltrim($q->sql), 'bindings' => $q->bindings];
        });
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->seedRange();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SummaryOverallController::$moNormBatch = SummaryOverallController::MO_NORM_BATCH;
        parent::tearDown();
    }

    /** The 30-day fixture: orders, J&T rows, ad spend and COGS of both companies. */
    private function seedRange(): void
    {
        $n = 0;
        $order = function (string $page, string $day, string $status, string $cod, ?string $wb, ?string $co = null, string $item = 'Item A') use (&$n) {
            $n++;
            $id = $this->macro($page, ['ITEM_NAME' => $item, 'STATUS' => $status, 'COD' => $cod, 'waybill' => $wb,
                'ts_date' => $day, 'TIMESTAMP' => '10:00 ' . date('d-m-Y', strtotime($day)), 'fb_name' => 'Buyer ' . $n]);
            if ($co !== null) $this->stamp($id, $co);

            return $id;
        };
        $jnt = function (string $wb, string $status, ?string $submitted, ?float $ship, string $sender) {
            DB::table('from_jnts')->insert(['waybill_number' => $wb, 'sender' => $sender, 'item_name' => 'Item', 'status' => $status,
                'cod' => '100', 'submission_time' => $submitted, 'receiver' => 'Buyer', 'total_shipping_cost' => $ship,
                'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00']);
        };
        $cods = ['₱1,299.50', '899', ' 1,250.00', '499php', 'abc', '₱ 2,000', '750.25'];
        $statuses = ['Delivered', 'Returned to sender', 'For Return', 'In Transit', 'DELIVERED', 'Picked Up'];
        $day = new \DateTimeImmutable(self::FROM);
        for ($i = 0; $i < 30; $i++, $day = $day->modify('+1 day')) {
            $d = $day->format('Y-m-d');
            if ($i % 7 === 3) continue; // a few days with no order at all
            // Shop L: two proceed orders with waybills, one hold, every third day a Cannot Proceed and an ODZ.
            foreach ([0, 1] as $k) {
                $wb = sprintf('WL%02d%d', $i, $k);
                $order('Shop L', $d, $k ? 'PROCEED' : 'Proceed', $cods[($i + $k) % count($cods)], $wb, null, $k ? 'Item B' : 'Item A');
                $submitted = $day->modify('+' . (1 + ($i + $k) % 3) . ' days')->format('Y-m-d') . ' 09:00:00';
                $jnt($wb, $statuses[($i + $k) % count($statuses)], $submitted, 80 + $k * 5, 'Sender L');
            }
            $order('Shop L', $d, 'Proceed', '899', null);
            if ($i % 3 === 0) {
                $order('Shop L', $d, 'Cannot Proceed', '899', null);
                $order('Shop L', $d, 'ODZ', '1,250', null);
            }
            // Shop I (incepxion): one order a day with a waybill.
            $wb = sprintf('WI%02d', $i);
            $order('Shop I', $d, 'Proceed', $cods[($i + 3) % count($cods)], $wb, 'incepxion');
            $jnt($wb, $statuses[($i + 2) % count($statuses)], $day->modify('+2 days')->format('Y-m-d') . ' 09:00:00', 90, 'Sender I');
        }
        // One Shop L waybill on two days (an order encoded twice): per page it is one shipped order with the higher COD.
        $order('Shop L', '2026-11-05', 'Proceed', '899', 'WDUP');
        $order('Shop L', '2026-11-20', 'Proceed', '₱1,299.50', 'WDUP');
        $jnt('WDUP', 'Delivered', '2026-11-07 09:00:00', 95, 'Sender L');
        // Outside the range.
        $order('Shop L', '2026-11-01', 'Proceed', '999', 'WOUT');
        $jnt('WOUT', 'Delivered', '2026-11-02 09:00:00', 90, 'Sender L');

        $ad = 0;
        $day = new \DateTimeImmutable(self::FROM);
        for ($i = 0; $i < 30; $i++, $day = $day->modify('+1 day')) {
            foreach ([['Shop L', 100 + $i, null], ['Shop I', 50 + $i, 'incepxion']] as [$page, $spend, $host]) {
                DB::table('ads_manager_reports')->insert(['day' => $day->format('Y-m-d'), 'page_name' => $page, 'amount_spent_php' => $spend . '.50',
                    'ad_id' => '120250000' . str_pad((string) (++$ad), 7, '0', STR_PAD_LEFT), 'host_scope' => $host]);
            }
        }
        foreach ([['Item A', '2026-10-01', 400], ['Item A', '2026-11-15', 420], ['Item B', '2026-10-01', 300]] as [$item, $date, $cost]) {
            foreach (['cogs_ceo', 'cogs'] as $t) {
                if (\Illuminate\Support\Facades\Schema::hasTable($t)) DB::table($t)->insert(['item_name' => $item, 'date' => $date, 'unit_cost' => $cost]);
            }
        }
    }

    private function actAs(string $co, string $role = 'CEO'): void
    {
        $this->signIn($co, $role);
        Company::flush();
    }

    /** GET /summary/overall/data with $query: the response; $this->sent holds its statements. */
    private function fetch(array $query): \Illuminate\Testing\TestResponse
    {
        $this->sent = [];

        return $this->getJson('/summary/overall/data?' . http_build_query($query));
    }

    /** @return list<string> the statements of the last request that start with $prefix */
    private function starting(string $prefix): array
    {
        return array_values(array_map(fn ($s) => $s['query'], array_filter($this->sent, fn ($s) => str_starts_with($s['query'], $prefix))));
    }

    /** The statements of the last request that read or write macro_output. */
    private function orderReads(): array
    {
        return array_values(array_filter(array_column($this->sent, 'query'), fn ($s) => str_contains($s, 'macro_output')));
    }

    private function fixture(string $name, string $json): string
    {
        $file = __DIR__ . "/fixtures/$name.json";
        if (getenv('S455_RECORD_FIXTURE') === '1') {
            @mkdir(dirname($file));
            file_put_contents($file, $json);
        }

        return (string) file_get_contents($file);
    }

    // ---- 1: cold ----

    public static function answers(): array
    {
        return [
            'likha, all pages' => ['likha', 'all', 'likha-all'],
            'likha, one page' => ['likha', 'Shop L', 'likha-shop-l'],
            'incepxion, all pages' => ['incepxion', 'all', 'incepxion-all'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function test_1_the_answer_is_byte_for_byte_the_old_one(string $co, string $page, string $fixture): void
    {
        $this->actAs($co);
        $res = $this->fetch(['page_name' => $page] + self::RANGE);
        $res->assertOk();
        $this->assertSame($this->fixture($fixture, $res->getContent()), $res->getContent());
    }

    public function test_1_the_answer_is_the_same_in_small_insert_chunks(): void
    {
        $this->actAs('likha');
        SummaryOverallController::$moNormBatch = 1;
        $res = $this->fetch(self::RANGE);
        $res->assertOk();
        $this->assertSame((string) file_get_contents(__DIR__ . '/fixtures/likha-all.json'), $res->getContent());
    }

    public function test_1a_the_ids_are_read_one_select_per_day_with_no_order_by(): void
    {
        $this->actAs('likha');
        SummaryOverallController::$moNormBatch = 2;
        $this->fetch(self::RANGE)->assertOk();

        $reads = array_values(array_filter($this->sent, fn ($s) => str_starts_with($s['query'], 'SELECT mo.id')));
        $this->assertCount(30, $reads, 'one id read per day of the 30-day range, nothing more');
        $days = array_map(fn ($s) => $s['bindings'][0], $reads);
        $this->assertSame($this->days(self::FROM, self::TO), $days, 'each day once, in order');
        foreach ($reads as $s) {
            $this->assertStringContainsString('WHERE mo.ts_date = ?', $s['query']);
            $this->assertStringNotContainsStringIgnoringCase('ORDER BY', $s['query']);
            $this->assertStringContainsString(\App\Services\OrderEncode\OrderPages::TABLE, $s['query'], 'the company clause in the plain SELECT');
        }
        // The id step: the id reads and the inserts into _mo_norm. No ORDER BY, and the side table only in the plain reads.
        $inserts = array_values(array_filter($this->sent, fn ($s) => preg_match('/^INSERT( IGNORE)? INTO _mo_norm/', $s['query'])));
        foreach ($inserts as $s) {
            $this->assertStringNotContainsStringIgnoringCase('ORDER BY', $s['query']);
            $this->assertStringNotContainsString(\App\Services\OrderEncode\OrderPages::TABLE, $s['query'], 'spec 368h locking rule');
            $this->assertLessThanOrEqual(2, count($s['bindings']), 'chunks of $moNormBatch ids');
        }
        // Shop L has 2, 3 or 5 orders a day (+ WDUP twice): each day's ids in chunks of 2, every order once.
        $inserted = array_merge(...array_map(fn ($s) => $s['bindings'], $inserts));
        sort($inserted);
        $mine = DB::table('macro_output')->where('PAGE', 'Shop L')->whereBetween('ts_date', [self::FROM, self::TO])->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame($mine, $inserted, 'every likha order of the range once, none of incepxion');
    }

    public function test_1b_the_shipped_aggregate_runs_once(): void
    {
        $this->actAs('likha');
        $this->fetch(self::RANGE)->assertOk();

        $shipped = array_values(array_filter(array_column($this->sent, 'query'), fn ($s) => str_contains($s, 'shipped_total')));
        $this->assertCount(1, $shipped, 'one shipped aggregate for All Pages');
        $this->assertStringContainsString('n.day_key, n.page_key, n.wb', $shipped[0], 'at the day and page level');
    }

    public function test_1c_cod_is_cast_once_into_mo_norm_and_read_as_a_number(): void
    {
        $this->actAs('likha');
        $this->fetch(self::RANGE)->assertOk();

        $all = array_column($this->sent, 'query');
        $this->assertSame([], array_values(array_filter($all, fn ($s) => str_contains($s, 'cod_raw'))), 'no raw COD column');
        $reads = array_values(array_filter($all, fn ($s) => str_contains($s, 'FROM _mo_norm')));
        $this->assertNotEmpty($reads);
        foreach ($reads as $s) {
            if (str_starts_with($s, 'CREATE TEMPORARY TABLE _jnt_agg')) continue;
            $this->assertStringNotContainsString('₱', $s, 'no money cast on _mo_norm reads: ' . substr($s, 0, 80));
        }
        $fill = array_values(array_filter($all, fn ($s) => preg_match('/^INSERT( IGNORE)? INTO _mo_norm/', $s)));
        $this->assertNotEmpty($fill);
        foreach ($fill as $s) {
            $this->assertStringContainsString('cod_num', $s);
            $this->assertStringContainsString("REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '')", $s, 'the same cleaning as before');
        }
    }

    // ---- 2: warm ----

    public function test_2_a_second_open_answers_from_the_cache_and_refresh_reads_again(): void
    {
        $this->actAs('likha');
        $first = $this->fetch(self::RANGE);
        $first->assertOk();
        $this->assertNotEmpty($this->orderReads());
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+08:00$/', (string) $first->headers->get('X-Summary-As-Of'));

        $second = $this->fetch(self::RANGE);
        $second->assertOk();
        $this->assertSame([], $this->orderReads(), 'the second open reads no order');
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame($first->headers->get('X-Summary-As-Of'), $second->headers->get('X-Summary-As-Of'), 'when the numbers were computed');

        // Refresh: reads again, and stores what it read.
        DB::table('ads_manager_reports')->where('page_name', 'Shop L')->where('day', self::TO)->update(['amount_spent_php' => '1000.50']);
        $fresh = $this->fetch(self::RANGE + ['fresh' => 1]);
        $fresh->assertOk();
        $this->assertNotEmpty($this->orderReads(), 'Refresh reads the orders');
        $this->assertNotSame($first->getContent(), $fresh->getContent(), 'the new ad spend');
        $after = $this->fetch(self::RANGE);
        $this->assertSame([], $this->orderReads());
        $this->assertSame($fresh->getContent(), $after->getContent(), 'Refresh stored the fresh answer');

        // Another range or page is its own entry.
        $this->fetch(['page_name' => 'Shop L'] + self::RANGE)->assertOk();
        $this->assertNotEmpty($this->orderReads());
        $this->fetch(['end_date' => '2026-11-30'] + self::RANGE)->assertOk();
        $this->assertNotEmpty($this->orderReads());

        // Ten minutes later the entry is gone.
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->fetch(self::RANGE)->assertOk();
        $this->assertNotEmpty($this->orderReads(), 'expired after 10 minutes');
    }

    public function test_2_the_page_s_refresh_sends_fresh_and_shows_when_the_numbers_were_computed(): void
    {
        $this->actAs('likha');
        $html = $this->get('/summary/overall')->assertOk()->getContent();

        $this->assertStringContainsString('@click="reload(true)">Refresh</button>', $html);
        $this->assertStringContainsString("if (fresh) params.set('fresh', '1');", $html);
        $this->assertStringContainsString("res.headers.get('X-Summary-As-Of')", $html);
        $this->assertStringContainsString('x-text="\'As of \' + asOf"', $html);
        $this->assertSame(1, substr_count($html, 'reload(true)'), 'only Refresh reads past the cache');
    }

    public function test_2_no_dates_and_the_page_s_default_dates_share_one_entry(): void
    {
        $this->actAs('likha');
        $this->fetch(['page_name' => 'all'])->assertOk();
        $this->assertNotEmpty($this->orderReads());
        $this->fetch(self::RANGE)->assertOk();
        $this->assertSame([], $this->orderReads(), 'the last 30 days either way');
    }

    public function test_2_two_companies_never_share_an_entry(): void
    {
        $this->actAs('likha');
        $likha = $this->fetch(self::RANGE)->assertOk()->getContent();
        $this->actAs('incepxion');
        $inc = $this->fetch(self::RANGE);
        $inc->assertOk();
        $this->assertNotEmpty($this->orderReads(), 'incepxion computes its own');
        $this->assertNotSame($likha, $inc->getContent());
        $this->assertStringNotContainsString('Shop L', $inc->getContent());
        $this->assertSame((string) file_get_contents(__DIR__ . '/fixtures/incepxion-all.json'), $inc->getContent());
        $this->actAs('likha');
        $again = $this->fetch(self::RANGE)->assertOk()->getContent();
        $this->assertSame([], $this->orderReads());
        $this->assertSame($likha, $again);
        $this->assertStringNotContainsString('Shop I', $again);
    }

    public function test_2_a_non_ceo_never_gets_the_ceo_s_cached_numbers(): void
    {
        $this->actAs('likha');
        $this->fetch(self::RANGE)->assertOk();
        foreach (['Marketing - OIC', 'Marketing', 'Encoder'] as $role) {
            $this->actAs('likha', $role);
            $this->fetch(self::RANGE)->assertForbidden();
            $this->fetch(self::RANGE + ['fresh' => 1])->assertForbidden();
        }
    }

    public function test_2_the_key_holds_company_ceo_flag_and_every_parameter(): void
    {
        $base = SummaryOverallController::cacheKey('likha', true, self::RANGE);
        $this->assertSame($base, SummaryOverallController::cacheKey('likha', true, array_reverse(self::RANGE, true)), 'order of parameters');
        $this->assertSame($base, SummaryOverallController::cacheKey('likha', true, self::RANGE + ['fresh' => '1']), 'fresh is not a parameter of the numbers');
        foreach ([
            SummaryOverallController::cacheKey('incepxion', true, self::RANGE),
            SummaryOverallController::cacheKey('likha', false, self::RANGE),
            SummaryOverallController::cacheKey('likha', true, ['page_name' => 'Shop L'] + self::RANGE),
            SummaryOverallController::cacheKey('likha', true, ['start_date' => '2026-11-03'] + self::RANGE),
            SummaryOverallController::cacheKey('likha', true, self::RANGE + ['item' => 'Item A']),
        ] as $other) {
            $this->assertNotSame($base, $other);
        }
    }

    // ---- 3: pre-warm ----

    public function test_3_summary_warm_caches_each_company_s_default_view_under_the_page_s_key(): void
    {
        $logged = [];
        Log::listen(function ($m) use (&$logged) {
            if (str_starts_with((string) $m->message, 'SUMMARY_WARM')) $logged[] = $m->message . ' ' . json_encode($m->context);
        });
        $this->assertSame(0, Artisan::call('summary:warm'));
        $out = Artisan::output();
        $this->assertCount(2, $logged, 'one line per company');
        foreach (['likha', 'incepxion'] as $i => $co) {
            $this->assertStringContainsString('"company":"' . $co . '"', $logged[$i]);
            $this->assertMatchesRegularExpression('/"ms":\d+/', $logged[$i]);
            $this->assertMatchesRegularExpression('/' . $co . ': \d+ ms/', $out);
        }

        // The page's first open (the last 30 days, All Pages) reads nothing, and is what a fresh read gives.
        foreach (['likha' => 'likha-all', 'incepxion' => 'incepxion-all'] as $co => $fixture) {
            $this->actAs($co);
            $res = $this->fetch(self::RANGE);
            $res->assertOk();
            $this->assertSame([], $this->orderReads(), $co . ': from the pre-warmed entry');
            $this->assertSame((string) file_get_contents(__DIR__ . "/fixtures/$fixture.json"), $res->getContent(), $co);
        }
    }

    public function test_3_summary_warm_is_scheduled_every_ten_minutes_on_one_server(): void
    {
        \Illuminate\Support\Facades\Schedule::swap($schedule = new \Illuminate\Console\Scheduling\Schedule());
        require base_path('routes/console.php');
        $mine = array_values(array_filter($schedule->events(), fn ($e) => str_ends_with((string) $e->command, 'summary:warm')));
        $this->assertCount(1, $mine, 'one entry: the command runs every active company itself');
        $this->assertSame('8-59/10 * * * *', $mine[0]->expression);
        $this->assertTrue($mine[0]->withoutOverlapping);
        $this->assertTrue($mine[0]->onOneServer);
    }

    // ---- 4: isolation ----

    public function test_4_a_company_s_cache_entry_holds_none_of_the_other_company_s_rows(): void
    {
        Artisan::call('summary:warm');
        $range = SummaryOverallController::defaultParams();
        $likha = json_encode(Cache::get(SummaryOverallController::cacheKey('likha', true, $range)));
        $inc = json_encode(Cache::get(SummaryOverallController::cacheKey('incepxion', true, $range)));
        $this->assertStringContainsString('Shop L', $likha);
        $this->assertStringNotContainsString('Shop I', $likha);
        $this->assertStringContainsString('Shop I', $inc);
        $this->assertStringNotContainsString('Shop L', $inc);
    }

    /** @return list<string> the days $from..$to */
    private function days(string $from, string $to): array
    {
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) $out[] = $d->format('Y-m-d');

        return $out;
    }
}

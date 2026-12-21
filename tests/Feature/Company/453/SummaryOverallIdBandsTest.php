<?php

namespace Tests\Feature\Company\S453;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Http\Controllers\SummaryOverallController;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 453: with two companies /summary/overall/data reads the range's order ids by the matching rows, so the number of id
 * reads never follows the span between the range's first and last id. The orders sit in two far-apart id bands (around 10
 * and around 1,000,000,010), as on the server where the rows moved in from the other server have ids near 1e9. Spec 455
 * replaced 453's (ts_date, id) pages with one id read per day of the range (`WHERE mo.ts_date = ?`, no ORDER BY), the
 * day's ids inserted in chunks of the batch: these tests now count one read per day and the chunks.
 *
 * Shop L is likha's page (its orders have no side-table row), Shop I incepxion's (each order stamped with incepxion).
 */
class SummaryOverallIdBandsTest extends SliceCTestCase
{
    private const DAY = ['start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'page_name' => 'all'];

    /** More id reads than this and the request is stopped: the old id-window walk would run ~500 million here. */
    private const READ_CAP = 200;

    private const HIGH = 1_000_000_000;

    /** The id reads of the current request (see fetch()). */
    private array $reads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        // Every id read is kept; past READ_CAP the request is stopped (a statement error), so a walk over the whole id
        // span fails fast instead of running ~500 million reads.
        DB::listen(function ($q) {
            if (!str_starts_with(ltrim($q->sql), 'SELECT mo.id')) return;
            $this->reads[] = ['query' => $q->sql, 'bindings' => $q->bindings];
            if (count($this->reads) > self::READ_CAP) throw new \RuntimeException('more than ' . self::READ_CAP . ' id reads');
        });
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // The page rows of the screen come with the day's ad spend: one ad row per page on the order day.
        foreach ([['Shop L', 50, null, 1], ['Shop I', 70, 'incepxion', 2]] as [$page, $spend, $host, $n]) {
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => $spend,
                'ad_id' => '1202500000000000' . $n, 'host_scope' => $host]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SummaryOverallController::$moNormBatch = SummaryOverallController::MO_NORM_BATCH;
        parent::tearDown();
    }

    /** An order of $page with id $id on $day; stamped with $co when given (an incepxion order). */
    private function order(string $page, int $id, ?string $co = null, string $day = '2026-12-01'): void
    {
        $this->macro($page, ['id' => $id, 'ITEM_NAME' => 'Item ' . $page, 'ts_date' => $day, 'waybill' => 'W' . $id,
            'fb_name' => 'Buyer ' . $id, 'COD' => '100']);
        if ($co !== null) $this->stamp($id, $co);
    }

    /** Ids $from, $from + 1, ... ($n of them). */
    private function ids(int $from, int $n): array
    {
        return range($from, $from + $n - 1);
    }

    private function actAs(string $co): void
    {
        $this->signIn($co, 'CEO');
        Company::flush();
        Cache::flush();
    }

    /**
     * GET /summary/overall/data for $query: the orders per page (the total row left out) and the id reads it ran.
     *
     * @return array{0: array<string, int>, 1: list<array{query: string, bindings: array}>, 2: \Illuminate\Testing\TestResponse}
     */
    private function fetch(array $query): array
    {
        $this->reads = [];
        $res = $this->getJson('/summary/overall/data?' . http_build_query($query));
        $byPage = collect($res->json('ads_daily') ?? [])->where('is_total', false)->groupBy('page')
            ->map(fn ($rows) => (int) $rows->sum('orders'))->sortKeys()->all();

        return [$byPage, $this->reads, $res];
    }

    public function test_story_1_two_far_apart_id_bands_are_read_in_chunks_of_matching_rows(): void
    {
        $mine = [...$this->ids(10, 3), ...$this->ids(self::HIGH + 10, 4)];
        foreach ($mine as $id) $this->order('Shop I', $id, 'incepxion');
        foreach ([...$this->ids(20, 2), ...$this->ids(self::HIGH + 20, 2)] as $id) $this->order('Shop L', $id);
        $this->actAs('incepxion');

        // The default batch: one id read for the one day, one insert.
        $inserts = $this->insertsOf(function () use (&$whole, &$reads, &$res) {
            [$whole, $reads, $res] = $this->fetch(self::DAY);
        });
        $res->assertOk();
        $this->assertSame(['Shop I' => 7], $whole, 'both bands counted, only the company\'s page');
        $this->assertCount(1, $reads, 'one id read: one day');
        $this->assertSame([7], $inserts);

        // Chunks of 2: still one id read (one day); its 7 ids inserted as 2 + 2 + 2 + 1, not one read per 2 ids of the span.
        SummaryOverallController::$moNormBatch = 2;
        Cache::flush();
        $inserts = $this->insertsOf(function () use (&$batched, &$reads, &$res) {
            [$batched, $reads, $res] = $this->fetch(self::DAY);
        });
        $res->assertOk();
        $this->assertSame($whole, $batched, 'the same totals in chunks of 2');
        $this->assertCount(1, $reads, 'one id read per day');
        $this->assertSame([2, 2, 2, 1], $inserts, 'the day\'s ids in chunks of the batch');
        foreach ($reads as $l) {
            $this->assertStringContainsString('WHERE mo.ts_date = ?', $l['query']);
            $this->assertStringNotContainsStringIgnoringCase('ORDER BY', $l['query']);
            $this->assertStringContainsString(\App\Services\OrderEncode\OrderPages::TABLE, $l['query'], 'the company clause in the plain SELECT');
        }
    }

    /** @return list<int> the number of ids of each INSERT INTO _mo_norm $work sends */
    private function insertsOf(callable $work): array
    {
        $sizes = [];
        DB::listen(function ($q) use (&$sizes) {
            if (str_starts_with(ltrim($q->sql), 'INSERT INTO _mo_norm')) $sizes[] = count($q->bindings);
        });
        $work();
        $out = $sizes;
        $sizes = [];

        return $out;
    }

    public function test_amendment_1_a_day_split_over_two_pages_with_ids_out_of_date_order_loses_no_row_and_reads_none_twice(): void
    {
        // Shop L's orders (likha, no side-table row) by (ts_date, id): (12-01, 40) (12-01, 41) | (12-02, 10) (12-02, 30) |
        // (12-02, HIGH + 5) (12-03, 5). Dec 2 straddles pages 2 and 3; Dec 3's id 5 is lower than every id before it.
        $orders = [[40, '2026-12-01'], [41, '2026-12-01'], [10, '2026-12-02'], [30, '2026-12-02'], [self::HIGH + 5, '2026-12-02'], [5, '2026-12-03']];
        foreach ($orders as [$id, $day]) $this->order('Shop L', $id, null, $day);
        foreach ([[20, '2026-12-02'], [self::HIGH + 6, '2026-12-03']] as [$id, $day]) $this->order('Shop I', $id, 'incepxion', $day);
        foreach (['2026-12-02', '2026-12-03'] as $n => $day) {
            DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => 'Shop L', 'amount_spent_php' => 10 + $n,
                'ad_id' => '1202500000000001' . $n, 'host_scope' => null]);
        }
        $range = ['start_date' => '2026-12-01', 'end_date' => '2026-12-03', 'page_name' => 'all'];
        $shopL = fn ($res) => collect($res->json('ads_daily'))->where('page', 'Shop L')->values()->all();
        $inserted = [];
        DB::listen(function ($q) use (&$inserted) {
            if (str_starts_with(ltrim($q->sql), 'INSERT INTO _mo_norm')) array_push($inserted, ...$q->bindings);
        });

        $this->actAs('likha');
        SummaryOverallController::$moNormBatch = 2;
        [$byPage, $reads, $res] = $this->fetch($range);
        $res->assertOk();
        $this->assertSame(['Shop L' => 6], $byPage);
        $this->assertCount(3, $reads, 'one id read per day of the 3-day range');
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], array_map(fn ($l) => $l['bindings'][0], $reads));
        sort($inserted);
        $expected = array_column($orders, 0);
        sort($expected);
        $this->assertSame($expected, $inserted, 'every order inserted once: none lost, none twice');
        $twoCompanies = $shopL($res);
        $this->assertNotEmpty($twoCompanies);

        // A batch of 4: the same one read per day; each day's ids fit one insert.
        SummaryOverallController::$moNormBatch = 4;
        Cache::flush();
        $inserted = [];
        [, $reads, $res] = $this->fetch($range);
        $this->assertCount(3, $reads);
        sort($inserted);
        $this->assertSame($expected, $inserted);
        $this->assertSame($twoCompanies, $shopL($res));

        // The one-company path (one CREATE ... SELECT, no id reads) gives the same Shop L rows.
        DB::table('page_settings')->where('value', 'incepxion')->delete();
        DB::table(\App\Services\OrderEncode\OrderPages::TABLE)->delete();
        DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        \App\Services\OrderEncode\OrderPages::flush();
        $this->assertTrue(Company::single());
        Cache::flush();
        [, $reads, $res] = $this->fetch($range);
        $res->assertOk();
        $this->assertSame([], $reads, 'one company: no id reads');
        $this->assertSame($twoCompanies, $shopL($res), 'the same Shop L rows as the one-company path');
    }

    public function test_story_1_a_full_last_chunk_takes_one_more_empty_read(): void
    {
        foreach ([...$this->ids(10, 2), ...$this->ids(self::HIGH + 10, 2)] as $id) $this->order('Shop I', $id, 'incepxion');
        $this->actAs('incepxion');
        SummaryOverallController::$moNormBatch = 2;

        [$byPage, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame(['Shop I' => 4], $byPage);
        $this->assertCount(1, $reads, 'one read for the one day, whatever the batch (no empty read after a full chunk)');
    }

    public function test_story_1_no_min_max_bounds_read_and_side_table_never_in_create_or_insert(): void
    {
        foreach ([10, self::HIGH + 10] as $id) $this->order('Shop I', $id, 'incepxion');
        $this->actAs('incepxion');
        SummaryOverallController::$moNormBatch = 2;

        $sql = $this->sqlOf(fn () => $this->getJson('/summary/overall/data?' . http_build_query(self::DAY))->assertOk());
        $this->assertSame([], array_values(array_filter($sql, fn ($s) => str_contains($s, 'MIN(mo.id)'))), 'no bounds read');
        $writes = array_filter($sql, fn ($s) => preg_match('/^\s*(CREATE|INSERT)\b/i', $s) && str_contains($s, 'macro_output'));
        $this->assertNotEmpty($writes);
        foreach ($writes as $s) $this->assertStringNotContainsString(\App\Services\OrderEncode\OrderPages::TABLE, $s, 'spec 368h locking rule');
    }

    public function test_story_3_each_company_sees_only_its_own_band(): void
    {
        // likha's orders in the low band, incepxion's in the high band, and one of each in the other band.
        foreach ([...$this->ids(10, 5), self::HIGH + 50] as $id) $this->order('Shop L', $id);
        foreach ([...$this->ids(self::HIGH + 10, 3), 30] as $id) $this->order('Shop I', $id, 'incepxion');
        SummaryOverallController::$moNormBatch = 2;

        $this->actAs('likha');
        [$likha, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame(['Shop L' => 6], $likha);
        $this->assertCount(1, $reads, 'one read for the one day');

        $this->actAs('incepxion');
        [$inc, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame(['Shop I' => 4], $inc);
        $this->assertCount(1, $reads);
    }

    public function test_story_4_a_range_with_no_orders_is_empty_without_error(): void
    {
        foreach ([10, self::HIGH + 10] as $id) $this->order('Shop I', $id, 'incepxion');
        $this->actAs('incepxion');
        SummaryOverallController::$moNormBatch = 2;

        [$byPage, $reads, $res] = $this->fetch(['start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'page_name' => 'all']);
        $res->assertOk();
        $this->assertSame([], array_filter($byPage), 'no orders in the range');
        $this->assertCount(2, $reads, 'one empty id read per day of the 2-day range');
    }
}

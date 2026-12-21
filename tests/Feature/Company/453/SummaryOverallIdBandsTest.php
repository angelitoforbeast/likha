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
 * Spec 453: with two companies /summary/overall/data reads the range's order ids page by page over the matching rows
 * (`AND mo.id > ? ORDER BY mo.id LIMIT <batch>`), so the number of id reads follows the number of matching orders, not
 * the span between the range's first and last id. The orders sit in two far-apart id bands (around 10 and around
 * 1,000,000,010), as on the server where the rows moved in from the other server have ids near 1e9.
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
            if (!str_starts_with(ltrim($q->sql), 'SELECT mo.id FROM macro_output mo')) return;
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

        // One chunk (the default batch holds all 7 matching orders): one id read, shorter than the batch.
        [$whole, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame(['Shop I' => 7], $whole, 'both bands counted, only the company\'s page');
        $this->assertCount(1, $reads, 'one id read: the chunk is shorter than the batch');

        // Chunks of 2: 7 matching rows = 2 + 2 + 2 + 1, so 4 id reads (ceil(7 / 2)), not one per 2 ids of the ~1e9 span.
        SummaryOverallController::$moNormBatch = 2;
        Cache::flush();
        [$batched, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame($whole, $batched, 'the same totals in chunks of 2');
        $this->assertCount(4, $reads, 'ceil(matching rows / batch) id reads');
        $this->assertSame([0, 11, self::HIGH + 10, self::HIGH + 12], array_map(fn ($l) => end($l['bindings']), $reads),
            'each read starts after the last id of the chunk before');
        foreach ($reads as $l) {
            $this->assertStringContainsString('AND mo.id > ? ORDER BY mo.id LIMIT 2', $l['query']);
            $this->assertStringContainsString(\App\Services\OrderEncode\OrderPages::TABLE, $l['query'], 'the company clause in the plain SELECT');
        }
    }

    public function test_story_1_a_full_last_chunk_takes_one_more_empty_read(): void
    {
        foreach ([...$this->ids(10, 2), ...$this->ids(self::HIGH + 10, 2)] as $id) $this->order('Shop I', $id, 'incepxion');
        $this->actAs('incepxion');
        SummaryOverallController::$moNormBatch = 2;

        [$byPage, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame(['Shop I' => 4], $byPage);
        $this->assertCount(3, $reads, '4 matching rows in chunks of 2: two full chunks, then an empty read (ceil + 1)');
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
        $this->assertCount(4, $reads, '6 rows in chunks of 2: three full chunks and an empty read');

        $this->actAs('incepxion');
        [$inc, $reads, $res] = $this->fetch(self::DAY);
        $res->assertOk();
        $this->assertSame(['Shop I' => 4], $inc);
        $this->assertCount(3, $reads);
    }

    public function test_story_4_a_range_with_no_orders_is_empty_without_error(): void
    {
        foreach ([10, self::HIGH + 10] as $id) $this->order('Shop I', $id, 'incepxion');
        $this->actAs('incepxion');
        SummaryOverallController::$moNormBatch = 2;

        [$byPage, $reads, $res] = $this->fetch(['start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'page_name' => 'all']);
        $res->assertOk();
        $this->assertSame([], array_filter($byPage), 'no orders in the range');
        $this->assertCount(1, $reads, 'one empty id read');
    }
}

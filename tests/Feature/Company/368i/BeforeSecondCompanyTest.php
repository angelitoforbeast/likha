<?php

namespace Tests\Feature\Company\S368i;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Http\Controllers\SummaryOverallController;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368i: the last fixes before a second company. As in 368h's ReviewFixesCompanyTest: "TELE 1" is a channel name the
 * server's company (likha) tagged, and incepxion's orders use it too. Four orders on 2026-12-01: Shop L (likha, no row),
 * Shop I (incepxion row), TELE 1 with no row (likha's), TELE 1 with an incepxion row (incepxion's). Ad spend that day:
 * Shop L 50 (no company: the server's), Shop I 70 (incepxion), TELE 1 20 (the server's) and 30 (incepxion). J&T on
 * 2026-11-30: Sender L (Shop L) and Sender I (Shop I).
 *
 * The owner (a CEO of likha) sees every company on /owner/private in every part; anyone else sees their own company.
 * The screens that cannot run to the end on sqlite (MySQL temporary tables) are checked on the read they send: the
 * statement is taken from the query log and run again, and its rows are what the screen counted.
 */
class BeforeSecondCompanyTest extends SliceCTestCase
{
    private const DAY = ['start_date' => '2026-12-01', 'end_date' => '2026-12-01'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->pageOf('TELE 1', 'likha');
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        $this->order('Shop L', 'L');
        $this->order('Shop I', 'I', 'incepxion');
        $this->order('TELE 1', 'TL');
        $this->order('TELE 1', 'TI', 'incepxion');
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $ad = 0;
        foreach ([['Shop L', 50, null], ['Shop I', 70, 'incepxion'], ['TELE 1', 20, null], ['TELE 1', 30, 'incepxion']] as [$page, $spend, $host]) {
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => $spend,
                'ad_id' => '12025000000000000' . (++$ad), 'host_scope' => $host]);
        }
        foreach (['Sender L', 'Sender I'] as $sender) $this->jnt($sender, ['submission_time' => '2026-11-30 10:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (property_exists(SummaryOverallController::class, 'moNormBatch')) SummaryOverallController::$moNormBatch = SummaryOverallController::MO_NORM_BATCH;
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

    private function actAs(string $co, string $role = 'CEO', bool $flush = true): void
    {
        $this->signIn($co, $role);
        Company::flush();
        if ($flush) Cache::flush();
    }

    /** The statements $request sends (it may fail after them: sqlite has no MySQL temporary tables). */
    private function sent(callable $request): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $request();
        } catch (\Throwable) {
        } finally {
            DB::disableQueryLog();
        }

        return DB::getQueryLog();
    }

    /**
     * The rows of the first statement $request sends that reads $table and contains every one of $markers, run again now.
     *
     * @return list<array<string, mixed>>
     */
    private function readRows(callable $request, string $table, string ...$markers): array
    {
        return $this->readAll($request, true, $table, ...$markers);
    }

    /**
     * The rows of the statements $request sends that read $table and contain every one of $markers (only the first when
     * $first), run again now.
     *
     * @return list<array<string, mixed>>
     */
    private function readAll(callable $request, bool $first, string $table, string ...$markers): array
    {
        $out = null;
        foreach ($this->sent($request) as $l) {
            if (!str_contains($l['query'], $table)) continue;
            foreach ($markers as $m) if (!str_contains($l['query'], $m)) continue 2;
            $rows = array_map(fn ($r) => (array) $r, DB::select($l['query'], $l['bindings']));
            if ($first) return $rows;
            $out = [...($out ?? []), ...$rows];
        }
        if ($out === null) $this->fail('No statement on ' . $table . ' with ' . implode(', ', $markers));

        return $out;
    }

    /** $rows summed as key column => value column, keys sorted. */
    private function sums(array $rows, string $key, string $value): array
    {
        $out = [];
        foreach ($rows as $r) $out[(string) $r[$key]] = ($out[(string) $r[$key]] ?? 0) + (float) $r[$value];
        ksort($out);

        return $out;
    }

    // ---- I1: the day parts (item-summary) ----

    public function test_i1_item_summary_day_parts_follow_the_viewer(): void
    {
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY);
        $parts = function () use ($q) {
            $open = fn () => $this->getJson($q . '&refresh=1');
            $projection = array_count_values(array_column($this->readAll($open, false, 'macro_output', '"j"."submission_time"'), 'PAGE'));
            ksort($projection);

            return [
                'orders' => $this->sums($this->readAll($open, false, 'macro_output', 'orders_live'), 'page_key', 'orders_live'),
                'ads' => $this->sums($this->readAll($open, false, 'ads_manager_reports', 'adspent'), 'page_key', 'adspent'),
                'jnt' => array_keys($this->sums($this->readAll($open, false, 'from_jnts', 'del_cnt'), 'page_key', 'total')),
                'projection' => $projection,
            ];
        };

        $this->actAs('likha');
        $this->assertSame([
            'orders' => ['shop i' => 1.0, 'shop l' => 1.0, 'tele 1' => 2.0],
            'ads' => ['shop i' => 70.0, 'shop l' => 50.0, 'tele 1' => 50.0],
            'jnt' => ['shop i', 'shop l'],
            'projection' => ['Shop I' => 1, 'Shop L' => 1, 'TELE 1' => 2],
        ], $parts(), 'the owner: every company');

        $this->actAs('incepxion');
        $this->assertSame([
            'orders' => ['shop i' => 1.0, 'tele 1' => 1.0],
            'ads' => ['shop i' => 70.0, 'tele 1' => 30.0],
            'jnt' => ['shop i'],
            'projection' => ['Shop I' => 1, 'TELE 1' => 1],
        ], $parts(), "another company's CEO: its own");

        $this->actAs('likha', 'Marketing - OIC');
        $this->assertSame([
            'orders' => ['shop l' => 1.0, 'tele 1' => 1.0],
            'ads' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'jnt' => ['shop l'],
            'projection' => ['Shop L' => 1, 'TELE 1' => 1],
        ], $parts(), "the server company's staff: its own");
    }

    public function test_i1_item_summary_day_entries_are_kept_per_viewer_scope(): void
    {
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY);

        $this->actAs('likha');
        $this->getJson($q)->assertOk();
        $owner = Cache::get('owner_private:day:v1:*:orders:2026-12-01');
        $this->assertIsArray($owner, "the owner's day entry has its own key");
        $this->assertEqualsCanonicalizing(['shop l', 'shop i', 'tele 1'], array_unique(array_column($owner['rows'], 0)));

        // incepxion's CEO right after (no cache flush): its own entry, not the owner's.
        $this->actAs('incepxion', 'CEO', false);
        $sent = $this->sent(fn () => $this->getJson($q)->assertOk());
        $this->assertNotEmpty(array_filter($sent, fn ($l) => str_contains($l['query'], 'orders_live')), 'read again for incepxion');
        $inc = Cache::get('owner_private:day:v1:incepxion:orders:2026-12-01');
        $this->assertEqualsCanonicalizing(['shop i', 'tele 1'], array_unique(array_column($inc['rows'], 0)));
        $this->assertNull(Cache::get('owner_private:day:v1:orders:2026-12-01'), "nobody here sees only likha's orders");
    }

    public function test_i1_warm_finishes_the_owner_s_and_each_company_s_ranges(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY + ['async' => 1]);
        $this->actAs('likha');
        $this->getJson($q)->assertStatus(202);
        $this->actAs('incepxion', 'CEO', false);
        $this->getJson($q)->assertStatus(202);

        Artisan::call('owner-private:warm');

        $pages = fn (string $key) => array_values(array_unique(array_column(Cache::get($key)['rows'] ?? [], 0)));
        $this->assertEqualsCanonicalizing(['shop l', 'shop i', 'tele 1'], $pages('owner_private:day:v1:*:orders:2026-12-01'));
        $this->assertEqualsCanonicalizing(['shop i', 'tele 1'], $pages('owner_private:day:v1:incepxion:orders:2026-12-01'));
        $this->assertEqualsCanonicalizing(['shop i', 'tele 1'], array_keys(Cache::get('owner_private:day:v1:incepxion:ads:2026-12-01')['rows'] ?? []));
    }

    // ---- I1: the Delivered / RTS% expand ----

    public function test_i1_ad_delivery_expand_follows_the_viewer(): void
    {
        $shipped = fn () => array_map(fn ($p) => $p['page']['shipped'], $this->postJson('/owner/private/ad-delivery',
            self::DAY + ['pages' => ['Shop L', 'Shop I', 'TELE 1']])->assertOk()->json('by_page'));

        $this->actAs('likha');
        $owner = $shipped();
        ksort($owner);
        $this->assertSame(['Shop I' => 1, 'Shop L' => 1, 'TELE 1' => 2], $owner, 'the owner: every company');

        $this->actAs('incepxion', 'CEO', false); // no flush: the owner's answer is not served to incepxion
        $inc = $shipped();
        ksort($inc);
        $this->assertSame(['Shop I' => 1, 'TELE 1' => 1], $inc);

        $this->actAs('likha', 'Marketing', false);
        $staff = $shipped();
        ksort($staff);
        $this->assertSame(['Shop L' => 1, 'TELE 1' => 1], $staff, "the server company's staff: its own");
    }

    // ---- I2: ad spend ----

    public function test_i2_ad_spend_follows_the_viewer_in_every_part(): void
    {
        $data = '/owner/private/data?' . http_build_query(self::DAY + ['page_name' => 'all', 'refresh' => 1]);
        $daily = '/owner/private/daily/data?' . http_build_query(self::DAY);
        $matrix = '/owner/private/breakdown?' . http_build_query(self::DAY);
        $range = '/owner/private/page-range-breakdown?' . http_build_query(self::DAY + ['page_key' => 'tele 1']);
        // Daily data is the CEO's only (checkCEOAccess): left out for the staff.
        $spend = fn (bool $ceo = true) => [
            'data' => $this->sums($this->readRows(fn () => $this->getJson($data), 'ads_manager_reports', 'adspent'), 'page_key', 'adspent'),
            ...($ceo ? [
                'daily' => $this->sums($this->readRows(fn () => $this->getJson($daily), 'ads_manager_reports', 'adspent', 'page_key'), 'page_key', 'adspent'),
                'daily_total' => $this->sums($this->readRows(fn () => $this->getJson($daily), 'ads_manager_reports', 'messages'), 'd', 'adspent'),
            ] : []),
            'matrix' => $this->sums($this->readRows(fn () => $this->get($matrix), 'ads_manager_reports', 'AS pg'), 'pg', 'spent'),
            'range' => $this->sums($this->readRows(fn () => $this->getJson($range), 'ads_manager_reports', 'spent'), 'd', 'spent'),
            'picker' => array_column($this->readRows(fn () => $this->get('/owner/private'), 'ads_manager_reports', 'distinct'), 'page_name'),
        ];

        $this->actAs('incepxion');
        $this->assertSame([
            'data' => ['shop i' => 70.0, 'tele 1' => 30.0],
            'daily' => ['shop i' => 70.0, 'tele 1' => 30.0],
            'daily_total' => ['2026-12-01' => 100.0],
            'matrix' => ['shop i' => 70.0, 'tele 1' => 30.0],
            'range' => ['2026-12-01' => 30.0],
            'picker' => ['Shop I', 'TELE 1'],
        ], $spend(), "another company's CEO: its own ad spend only");

        $this->actAs('likha', 'Marketing - OIC');
        $this->assertSame([
            'data' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'matrix' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'range' => ['2026-12-01' => 20.0],
            'picker' => ['Shop L', 'TELE 1'],
        ], $spend(false), "the server company's staff: its own (rows with no company are the server's)");

        $this->actAs('likha');
        $this->assertSame([
            'data' => ['shop i' => 70.0, 'shop l' => 50.0, 'tele 1' => 50.0],
            'daily' => ['shop i' => 70.0, 'shop l' => 50.0, 'tele 1' => 50.0],
            'daily_total' => ['2026-12-01' => 170.0],
            'matrix' => ['shop i' => 70.0, 'shop l' => 50.0, 'tele 1' => 50.0],
            'range' => ['2026-12-01' => 50.0],
            'picker' => ['Shop I', 'Shop L', 'TELE 1'],
        ], $spend(), 'the owner: every company');
    }

    // ---- I3: /summary/overall reads the range's order ids in batches ----

    public function test_i3_summary_overall_reads_order_ids_in_batches_with_the_same_totals(): void
    {
        foreach (['I2', 'I3', 'I4'] as $x) $this->order('Shop I', $x, 'incepxion');
        $q = '/summary/overall/data?' . http_build_query(self::DAY + ['page_name' => 'all']);
        $this->actAs('incepxion');
        $answer = fn () => collect($this->getJson($q)->assertOk()->json('ads_daily'))->where('is_total', false)->pluck('orders', 'page')->all();

        $whole = $answer();
        $this->assertSame(4, $whole['Shop I'] ?? null);

        SummaryOverallController::$moNormBatch = 2;
        $sent = $this->sent(function () use ($answer, &$batched) {
            $batched = $answer();
        });
        $this->assertSame($whole, $batched, 'the same totals in batches of 2');
        $idReads = array_values(array_filter($sent, fn ($l) => str_starts_with(ltrim($l['query']), 'SELECT mo.id FROM macro_output mo')));
        $this->assertCount(3, $idReads, '5 orders in batches of 2: 2 + 2 + 1');
        foreach ($idReads as $l) {
            $this->assertStringContainsString('AND mo.id > ? ORDER BY mo.id LIMIT 2', $l['query'], 'never the whole range at once');
        }
        $this->assertSame(0, $idReads[0]['bindings'][count($idReads[0]['bindings']) - 1], 'the first batch starts after id 0');
        $inserts = array_filter($sent, fn ($l) => str_starts_with(ltrim($l['query']), 'INSERT INTO _mo_norm'));
        $this->assertCount(3, $inserts, 'each batch is inserted as it is read');
    }

    // ---- I4: tag-own --from-id note ----

    public function test_i4_tag_own_from_id_says_to_run_it_off_peak(): void
    {
        $option = Artisan::all()['company:tag-own']->getDefinition()->getOption('from-id')->getDescription();
        $this->assertStringContainsString('off-peak', $option);
        $doc = (string) (new \ReflectionMethod(\App\Support\CompanyOwnTags::class, 'foreignRowUpTo'))->getDocComment();
        $this->assertStringContainsString('off-peak', $doc);
    }
}

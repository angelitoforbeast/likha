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
 * Everyone sees their own company on /owner/private in every part (spec 368k: no all-companies view); the owner, a CEO
 * of likha, sees likha.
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
            'orders' => ['shop l' => 1.0, 'tele 1' => 1.0],
            'ads' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'jnt' => ['shop l'],
            'projection' => ['Shop L' => 1, 'TELE 1' => 1],
        ], $parts(), 'the owner: his own company (spec 368k)');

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
        $owner = Cache::get('owner_private:day:v1:orders:2026-12-01');
        $this->assertIsArray($owner, "the owner's day entry is likha's (spec 368k), under the server company's key");
        $this->assertEqualsCanonicalizing(['shop l', 'tele 1'], array_unique(array_column($owner['rows'], 0)));
        $this->assertNull(Cache::get('owner_private:day:v1:*:orders:2026-12-01'), 'no all-companies entry');

        // incepxion's CEO right after (no cache flush): its own entry, not the owner's.
        $this->actAs('incepxion', 'CEO', false);
        $sent = $this->sent(fn () => $this->getJson($q)->assertOk());
        $this->assertNotEmpty(array_filter($sent, fn ($l) => str_contains($l['query'], 'orders_live')), 'read again for incepxion');
        $inc = Cache::get('owner_private:day:v1:incepxion:orders:2026-12-01');
        $this->assertEqualsCanonicalizing(['shop i', 'tele 1'], array_unique(array_column($inc['rows'], 0)));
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
        $this->assertEqualsCanonicalizing(['shop l', 'tele 1'], $pages('owner_private:day:v1:orders:2026-12-01'), "the owner's: likha's");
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
        $this->assertSame(['Shop L' => 1, 'TELE 1' => 1], $owner, 'the owner: his own company (spec 368k)');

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
            'data' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'daily' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'daily_total' => ['2026-12-01' => 70.0],
            'matrix' => ['shop l' => 50.0, 'tele 1' => 20.0],
            'range' => ['2026-12-01' => 20.0],
            'picker' => ['Shop L', 'TELE 1'],
        ], $spend(), 'the owner: his own company (spec 368k)');
    }

    // ---- I3: /summary/overall reads the range's order ids in batches ----

    public function test_i3_summary_overall_reads_the_range_s_ids_in_pages_with_the_same_totals(): void
    {
        foreach (['I2', 'I3', 'I4'] as $x) $this->order('Shop I', $x, 'incepxion');
        foreach (['L2', 'L3'] as $x) $this->order('Shop L', $x); // likha's, at the end: incepxion's last window is empty
        $q = '/summary/overall/data?' . http_build_query(self::DAY + ['page_name' => 'all']);
        $this->actAs('incepxion');
        $answer = fn () => collect($this->getJson($q)->assertOk()->json('ads_daily'))->where('is_total', false)->pluck('orders', 'page')->all();

        $whole = $answer();
        $this->assertSame(4, $whole['Shop I'] ?? null);

        SummaryOverallController::$moNormBatch = 2;
        Cache::flush(); // spec 455: the answer above is cached; read it again
        $sent = $this->sent(function () use ($answer, &$batched) {
            $batched = $answer();
        });
        $this->assertSame($whole, $batched, 'the same totals in batches of 2 ids');
        $starts = fn (string $p) => array_values(array_filter($sent, fn ($l) => str_starts_with(ltrim($l['query']), $p)));
        // Spec 455: no MIN/MAX bounds read; the ids of incepxion's 5 matching orders (4 of Shop I, TELE 1 with an incepxion
        // row), all on the one day of the range, are read with one SELECT for that day (no ORDER BY) and inserted in chunks
        // of 2, 2 and 1.
        $this->assertSame([], $starts('SELECT MIN(mo.id)'), 'no bounds read');
        $mine = DB::table(\App\Services\OrderEncode\OrderPages::TABLE)->where('host_scope', 'incepxion')->orderBy('macro_output_id')
            ->pluck('macro_output_id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(5, $mine);
        $idReads = $starts('SELECT mo.id');
        $this->assertCount(1, $idReads, 'one id read for the one day');
        $this->assertStringContainsString('WHERE mo.ts_date = ?', $idReads[0]['query']);
        $this->assertSame('2026-12-01', $idReads[0]['bindings'][0]);
        $this->assertStringNotContainsStringIgnoringCase('ORDER BY', $idReads[0]['query']);
        $inserts = $starts('INSERT INTO _mo_norm');
        $this->assertSame([2, 2, 1], array_map(fn ($l) => count($l['bindings']), $inserts), "the day's ids inserted in chunks of 2");
        $inserted = array_merge(...array_map(fn ($l) => $l['bindings'], $inserts));
        sort($inserted);
        $this->assertSame($mine, $inserted);
    }
    // ---- I4: tag-own --from-id note ----

    public function test_i4_tag_own_from_id_says_to_run_it_off_peak(): void
    {
        $option = Artisan::all()['company:tag-own']->getDefinition()->getOption('from-id')->getDescription();
        $this->assertStringContainsString('off-peak', $option);
        $doc = (string) (new \ReflectionMethod(\App\Support\CompanyOwnTags::class, 'foreignRowUpTo'))->getDocComment();
        $this->assertStringContainsString('off-peak', $doc);
    }

    // ---- Review fixes ----

    /** daily_page_primary_item rows of 2026-12-01: the roster every company's page shares, counts of all companies. */
    private function roster(): void
    {
        $alias = new \App\Services\ItemAliasResolver();
        foreach ([['Shop L', 'Item L', 1], ['Shop I', 'Item I', 1], ['TELE 1', 'Item TL', 2], ['Shop X', 'Item X', 5]] as [$page, $item, $n]) {
            DB::table('daily_page_primary_item')->insert(['ts_date' => '2026-12-01', 'page_label' => $page, 'page_key' => strtolower($page),
                'primary_item' => $item, 'primary_item_key' => $alias->canonicalKey($item), 'primary_orders' => $n, 'total_orders_all' => $n,
                'primary_mode_cod' => 100, 'second_item' => 'Other', 'second_orders' => 1, 'computed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_r1_item_summary_roster_keeps_the_view_s_pages_and_live_counts(): void
    {
        $this->roster();
        $rows = function () {
            $out = collect($this->getJson('/owner/private/item-summary?' . http_build_query(self::DAY + ['refresh' => 1]))->assertOk()->json('rows'))
                ->pluck('orders', 'page_name')->all();
            ksort($out);

            return $out;
        };

        $this->actAs('incepxion');
        // Spec 368k: TELE 1's stored roster item (Item TL) is likha's; incepxion's own roster has its own Item TI (1).
        $this->assertSame(['Shop I' => 1, 'TELE 1' => 1], $rows(), "another company's CEO: its own pages and roster only");

        $this->actAs('likha', 'Marketing - OIC');
        $this->assertSame(['Shop L' => 1, 'TELE 1' => 1], $rows(), "the server company's staff: its own pages only");

        $this->actAs('likha');
        $this->assertSame(['Shop L' => 1, 'TELE 1' => 1], $rows(), 'the owner: his own company (spec 368k)');
    }

    public function test_r1_breakdown_matrix_and_page_range_keep_the_view_s_pages(): void
    {
        $this->roster();
        $matrix = function () {
            $pages = $this->get('/owner/private/breakdown?' . http_build_query(self::DAY))->assertOk()->viewData('pages');
            $out = [];
            foreach ($pages as $p) $out[$p['page_key']] = $p['cells']['2026-12-01']['orders'] ?? null;
            ksort($out);

            return $out;
        };
        $range = fn (string $page) => $this->getJson('/owner/private/page-range-breakdown?' . http_build_query(self::DAY + ['page_key' => $page]))
            ->assertOk()->json();

        $this->actAs('incepxion');
        $this->assertSame(['shop i' => 1, 'tele 1' => 1], $matrix(), "another company's CEO: its own pages and roster (spec 368k)");
        $shopL = $range('shop l');
        $this->assertNull($shopL['anchor_item'], "likha's page: no roster for incepxion");
        $this->assertFalse($shopL['rows'][0]['has_data']);
        $this->assertSame(0, $shopL['rows'][0]['primary_orders']);
        $tele = $range('tele 1')['rows'][0];
        $this->assertTrue($tele['has_data'], 'TELE 1 has incepxion orders and ads');
        $this->assertSame(['Item TI', 1, 1], [$tele['primary_item'], $tele['primary_orders'], $tele['total_orders']], "incepxion's own roster (spec 368k), not the stored count of both companies");
        $this->assertNull($tele['second_orders'], 'no second item of its own');

        $this->actAs('likha');
        $this->assertSame(['shop l' => 1, 'tele 1' => 1], $matrix(), 'the owner: his own company (spec 368k)');
        $x = $range('shop x')['rows'][0];
        $this->assertSame([false, 0], [$x['has_data'], $x['primary_orders']], 'a page with none of his orders or ads: no roster (spec 368k)');
    }

    public function test_r2_data_cogs_are_read_through_the_company_table(): void
    {
        // data() stops on sqlite before its COGS read (MySQL temporary tables), so the read is checked in the source:
        // the same Company::table() as itemSummary and daily (one company: DB::table() as before).
        $m = new \ReflectionMethod(\App\Services\OwnerPrivate\OwnerPrivateRead::class, 'data');
        $src = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        $this->assertSame(1, preg_match('/\$cogsAll\s*=\s*([^;]+)->get\(\)/s', $src, $read), 'the COGS read of data()');
        $this->assertStringContainsString('Company::table($cogsTable)', $read[1]);
        $this->assertStringNotContainsString('DB::table($cogsTable)', $src);

        foreach ([[11, null], [22, 'incepxion']] as [$cost, $host]) {
            DB::table('cogs')->insert(['item_name' => 'Item I', 'date' => '2026-11-01', 'unit_cost' => $cost, 'host_scope' => $host]);
        }
        $this->assertSame([22.0], Company::runAs('incepxion', fn () => \App\Support\Company::table('cogs')->pluck('unit_cost')->map(fn ($v) => (float) $v)->all()));
        $this->assertSame([11.0], \App\Support\Company::table('cogs')->pluck('unit_cost')->map(fn ($v) => (float) $v)->all());
    }
    public function test_r3_campaign_expand_follows_the_ad_rows_company(): void
    {
        $camp = ['Shop L' => [null, 'L'], 'Shop I' => ['incepxion', 'I'], 'TELE 1' => [null, 'TL']];
        foreach (DB::table('ads_manager_reports')->orderBy('id')->get() as $r) {
            $x = $r->page_name === 'TELE 1' && $r->host_scope === 'incepxion' ? 'TI' : $camp[$r->page_name][1];
            DB::table('ads_manager_reports')->where('id', $r->id)->update(['campaign_id' => 'c' . $x, 'campaign_name' => 'Camp ' . $x,
                'ad_set_id' => 's' . $x, 'ad_set_name' => 'Set ' . $x, 'campaign_delivery' => 'active', 'ad_set_delivery' => 'active']);
        }
        $data = fn (array $q = []) => collect($this->getJson('/ads_manager/campaigns/data?' . http_build_query(self::DAY + ['level' => 'campaigns'] + $q))
            ->assertOk()->json('rows'))->pluck('spend', 'campaign_name')->map(fn ($v) => (float) $v)->sortKeys()->all();
        $batch = fn () => collect($this->postJson('/ads_manager/campaigns/batch-data', ['end_date' => '2026-12-01',
            'pages' => [['name' => 'TELE 1', 'start_date' => '2026-12-01']]])->assertOk()->json('by_page.TELE 1.rows'))
            ->pluck('spend', 'campaign_name')->map(fn ($v) => (float) $v)->sortKeys()->all();

        $this->actAs('likha', 'Marketing');
        $this->assertSame(['Camp L' => 50.0, 'Camp TL' => 20.0], $data(), "the server company's staff: rows with no company (the server's)");
        $this->assertSame(['Camp TL' => 20.0], $data(['page_name' => 'TELE 1']));
        $this->assertSame(['Camp TL' => 20.0], $batch(), "TELE 1's expand: not incepxion's campaign");

        $this->actAs('incepxion');
        $this->assertSame(['Camp I' => 70.0, 'Camp TI' => 30.0], $data(), "another company's CEO: its own rows");
        $this->assertSame(['Camp TI' => 30.0], $batch());

        $this->actAs('likha');
        $this->assertSame(['Camp L' => 50.0, 'Camp TL' => 20.0], $data(), 'the owner: his own company (spec 368k)');
        $this->assertSame(['Camp TL' => 20.0], $batch());
    }

    public function test_r4_activating_a_company_renews_the_day_entries_kept_with_one_company(): void
    {
        // One company on the server (no page or user of another company yet), without the shared TELE 1 name (the
        // activation refuses it, spec 368g G3).
        $ti = DB::table('macro_output')->where('waybill', 'WTI')->value('id');
        DB::table(\App\Services\OrderEncode\OrderPages::TABLE)->where('macro_output_id', $ti)->delete();
        DB::table('macro_output')->where('id', $ti)->delete();
        DB::table('page_settings')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('value', 'incepxion')->delete();
        DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->where('value', 'incepxion')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        $this->assertTrue(Company::single());
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY);
        $pages = fn () => array_values(array_unique(array_column(Cache::get('owner_private:day:v1:orders:2026-12-01')['rows'] ?? [], 0)));

        $this->actAs('likha', 'Marketing');
        $this->getJson($q)->assertOk();
        $this->assertEqualsCanonicalizing(['shop l', 'shop i', 'tele 1'], $pages(), 'one company: every order is the server\'s');

        Artisan::call('company:tag-own');
        $this->assertSame(0, Artisan::call('company:activate', ['company' => 'incepxion']), Artisan::output());
        $this->pageOf('Shop I', 'incepxion');
        $this->assertFalse(Company::single());

        $this->actAs('likha', 'Marketing', false); // the same cache: the entry kept with one company is not reused
        $this->getJson($q)->assertOk();
        $this->assertEqualsCanonicalizing(['shop l', 'tele 1'], $pages(), "the server company's staff: its own orders after the activation");
    }

    public function test_r6_warm_goes_on_to_the_other_views_when_one_fails(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $q = '/owner/private/item-summary?' . http_build_query(self::DAY + ['async' => 1]);
        $this->actAs('likha');
        $this->getJson($q)->assertStatus(202);
        $this->actAs('incepxion', 'CEO', false);
        $this->getJson($q)->assertStatus(202);
        // likha's own view (first in the order) has a range that fails to read.
        Cache::forever('owner_private:days:wanted', ['broken' => ['need' => ['orders' => 'not a list of days'], 'at' => now()->timestamp]]);

        $code = Artisan::call('owner-private:warm');
        $said = Artisan::output();

        $this->assertSame(1, $code, $said); // spec 368j: a failed view fails the run, after the others ran
        $this->assertStringContainsString('view likha: failed', $said, "likha's failure is reported");
        $this->assertIsArray(Cache::get('owner_private:day:v1:incepxion:orders:2026-12-01'), "incepxion's range is still read");
    }
}

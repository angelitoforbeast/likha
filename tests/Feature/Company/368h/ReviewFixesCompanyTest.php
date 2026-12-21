<?php

namespace Tests\Feature\Company\S368h;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\BotcakePsid;
use App\Models\BotcakePsidSetting;
use App\Services\BotcakeCustomerMatcher;
use App\Services\BotcakePsidMatcher;
use App\Services\NavBadgeService;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368h: the 368g release review's fixes. As in 368g's OrdersByIdCompanyTest: "TELE 1" is a channel name the server's
 * company (likha) tagged, and incepxion's orders use it too. Four orders on 2026-12-01: Shop L (likha, no row), Shop I
 * (incepxion row), TELE 1 with no row (likha's), TELE 1 with an incepxion row (incepxion's).
 *
 * The screens that cannot run to the end on sqlite (MySQL temporary tables) are checked on the order read they send: the
 * statement is taken from the query log and run again, and its rows are the orders the screen counted.
 */
class ReviewFixesCompanyTest extends SliceCTestCase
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
        foreach (['likha', 'incepxion'] as $host) {
            foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
                DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                    'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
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

    private function actAs(string $co, string $role = 'CEO'): void
    {
        $this->signIn($co, $role);
        Company::flush();
        Cache::flush();
    }

    /**
     * The rows of the first statement $request sends that reads macro_output and contains $marker, run again now. The
     * request may fail after it (sqlite has no MySQL temporary tables): only the order read is checked.
     *
     * @return list<array<string, mixed>>
     */
    private function readRows(callable $request, string $marker): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $request();
        } catch (\Throwable) {
        } finally {
            DB::disableQueryLog();
        }
        // Spec 404: a screen may read the company's orders as OrderPages::scopeParts parts, one statement per part (each
        // order in exactly one): the rows of every such statement (each distinct statement once).
        $rows = null;
        $seen = [];
        foreach (DB::getQueryLog() as $l) {
            if (str_contains($l['query'], $marker) && str_contains($l['query'], 'macro_output')) {
                $key = serialize([$l['query'], $l['bindings']]);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $rows = array_merge($rows ?? [], array_map(fn ($r) => (array) $r, DB::select($l['query'], $l['bindings'])));
            }
        }
        if ($rows === null) $this->fail("No statement with {$marker}");

        return $rows;
    }

    /** $rows as key column => value column, keys sorted. */
    private function pairs(array $rows, string $key, string $value): array
    {
        $out = [];
        foreach ($rows as $r) $out[(string) $r[$key]] = (int) $r[$value];
        ksort($out);

        return $out;
    }

    /** $rows' $value added up per $key, keys sorted (spec 409: the supply pass has a row per day, page key and item). */
    private function sums(array $rows, string $key, string $value): array
    {
        $out = [];
        foreach ($rows as $r) $out[(string) $r[$key]] = ($out[(string) $r[$key]] ?? 0) + (int) $r[$value];
        ksort($out);

        return $out;
    }

    /** The statements $work sends. */
    private function statements(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        return array_map(fn ($l) => $l['query'], DB::getQueryLog());
    }

    /** Statements that write (UPDATE, INSERT, CREATE ... SELECT) and read macro_output_pages. */
    private function lockingSideReads(array $sql): array
    {
        return array_values(array_filter($sql, fn ($s) => preg_match('/^\s*(update|insert|create)/i', $s) && str_contains($s, 'macro_output_pages')));
    }

    // ---- 1 and 8: BotcakePsidMatcher ----

    public function test_h1_a_psid_sheet_row_writes_only_the_company_s_order_of_a_shared_name(): void
    {
        DB::table('macro_output')->whereIn('id', [$this->tl, $this->ti])->update(['fb_name' => 'Buyer Same']);
        $setting = BotcakePsidSetting::create(['gsheet_name' => 'T', 'sheet_url' => 'https://docs.google.com/spreadsheets/d/T1/edit', 'sheet_range' => 'PSID!A:J']);

        $this->actAs('incepxion');
        $sql = $this->statements(fn () => $this->assertSame('matched',
            app(BotcakePsidMatcher::class)->recordSheetRow($setting, 'TELE 1', 'Buyer Same', 'PSID-I', '2026-12-01')));

        $this->assertSame('PSID-I', DB::table('macro_output')->where('id', $this->ti)->value('botcake_psid'));
        $this->assertNull(DB::table('macro_output')->where('id', $this->tl)->value('botcake_psid'), "likha's order is not written");
        $this->assertSame([], $this->lockingSideReads($sql), 'the UPDATE reads no macro_output_pages (ids first)');
    }

    public function test_h1_case_insensitive_match_keeps_to_the_company_too(): void
    {
        DB::table('macro_output')->whereIn('id', [$this->tl, $this->ti])->update(['fb_name' => 'buyer same']);
        $setting = BotcakePsidSetting::create(['gsheet_name' => 'T', 'sheet_url' => 'https://docs.google.com/spreadsheets/d/T1/edit', 'sheet_range' => 'PSID!A:J']);

        $this->actAs('likha');
        app(BotcakePsidMatcher::class)->recordSheetRow($setting, 'tele 1', 'Buyer Same', 'PSID-L', '2026-12-01');

        $this->assertSame('PSID-L', DB::table('macro_output')->where('id', $this->tl)->value('botcake_psid'));
        $this->assertNull(DB::table('macro_output')->where('id', $this->ti)->value('botcake_psid'), "incepxion's order is not written");
    }

    public function test_h8_psid_reorder_copy_updates_by_id_without_reading_the_side_table(): void
    {
        $ti2 = $this->order('TELE 1', 'TI2', 'incepxion');
        DB::table('macro_output')->where('id', $ti2)->update(['fb_name' => 'Buyer TI', 'botcake_psid' => 'PSID-I']);
        DB::table('macro_output')->where('id', $this->tl)->update(['fb_name' => 'Buyer TI']);

        $this->actAs('incepxion');
        $sql = $this->statements(fn () => $this->assertSame(1, app(BotcakePsidMatcher::class)->copyReorders()));

        $this->assertSame('PSID-I', DB::table('macro_output')->where('id', $this->ti)->value('botcake_psid'));
        $this->assertNull(DB::table('macro_output')->where('id', $this->tl)->value('botcake_psid'));
        $this->assertSame([], $this->lockingSideReads($sql));
    }

    // ---- 5: BotcakeCustomerMatcher ----

    public function test_h5_customer_match_writes_psid_and_ad_only_on_the_company_s_orders(): void
    {
        DB::table('macro_output')->whereIn('id', [$this->tl, $this->ti])->update(['fb_name' => 'Buyer Same']);
        BotcakePsid::create(['page' => 'TELE 1', 'fb_name' => 'Buyer Same', 'psid' => 'API-I', 'status' => 'available', 'source' => 'api',
            'phone_numbers' => [], 'ad_id' => '120250000000000009', 'ad_ids' => ['120250000000000009']]);

        $this->actAs('incepxion');
        app(BotcakeCustomerMatcher::class)->matchPage('TELE 1');
        $this->assertSame(['API-I', '120250000000000009'], [
            DB::table('macro_output')->where('id', $this->ti)->value('botcake_psid'),
            DB::table('macro_output')->where('id', $this->ti)->value('botcake_ad_id')]);
        $this->assertNull(DB::table('macro_output')->where('id', $this->tl)->value('botcake_psid'), "likha's order gets no PSID");

        // The ad fill (orders with a PSID and no ad): likha's order of the same PSID is not filled by incepxion's run.
        DB::table('macro_output')->where('id', $this->tl)->update(['botcake_psid' => 'API-I']);
        DB::table('macro_output')->where('id', $this->ti)->update(['botcake_ad_id' => null]);
        app(BotcakeCustomerMatcher::class)->matchPage('TELE 1');
        $this->assertSame('120250000000000009', DB::table('macro_output')->where('id', $this->ti)->value('botcake_ad_id'));
        $this->assertNull(DB::table('macro_output')->where('id', $this->tl)->value('botcake_ad_id'), "likha's order gets no ad");
    }

    // ---- 6: BotcakeCustomersController ----

    public function test_h6_customers_order_counts_are_the_company_s(): void
    {
        DB::table('macro_output')->whereIn('id', [$this->tl, $this->ti])->update(['botcake_psid' => 'PS1']);
        $count = fn () => (int) (app(\App\Http\Controllers\BotcakeCustomersController::class)->orderCountsQuery('TELE 1', ['PS1'])->pluck('c', 'botcake_psid')['PS1'] ?? 0);

        $this->actAs('incepxion');
        $this->assertSame(1, $count());
        $this->actAs('likha');
        $this->assertSame(1, $count());
    }

    // ---- 2: OwnerPrivateController ----

    public function test_h2_owner_private_data_orders_per_viewer(): void
    {
        $q = '/owner/private/data?' . http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'page_name' => 'all', 'refresh' => 1]);
        $orders = fn () => $this->pairs($this->readRows(fn () => $this->getJson($q), 'orders_total'), 'page_key', 'orders_total');

        $this->actAs('incepxion');
        $this->assertSame(['shop i' => 1, 'tele 1' => 1], $orders(), "another company's CEO: its own orders");
        $this->actAs('incepxion', 'Marketing');
        $this->assertSame(['shop i' => 1, 'tele 1' => 1], $orders());
        $this->actAs('likha', 'Marketing - OIC');
        $this->assertSame(['shop l' => 1, 'tele 1' => 1], $orders(), "the server company's staff: its own orders");
        $this->actAs('likha');
        $this->assertSame(['shop l' => 1, 'tele 1' => 1], $orders(), 'the owner: his own company (spec 368k)');
    }

    public function test_h2_owner_private_daily_data_orders_and_proceed(): void
    {
        $q = '/owner/private/daily/data?' . http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01']);

        $this->actAs('incepxion');
        $this->assertSame(2, (int) ($this->readRows(fn () => $this->getJson($q), 'AS orders,')[0]['orders'] ?? 0));
        $this->assertSame(['shop i' => 1, 'tele 1' => 1], $this->pairs($this->readRows(fn () => $this->getJson($q), 'proceed_orders'), 'page_key', 'proceed_orders'));
        $this->actAs('likha');
        $this->assertSame(2, (int) ($this->readRows(fn () => $this->getJson($q), 'AS orders,')[0]['orders'] ?? 0), 'the owner: his own company (spec 368k)');
    }

    public function test_h2_owner_private_page_range_breakdown_orders_and_hold(): void
    {
        DB::table('from_jnts')->whereIn('waybill_number', ['WTL', 'WTI'])->delete(); // both TELE 1 orders on hold
        $q = '/owner/private/page-range-breakdown?' . http_build_query(['page_key' => 'tele 1', 'start_date' => '2026-12-01', 'end_date' => '2026-12-01']);

        $this->actAs('likha', 'Marketing');
        $this->assertSame(['Item TL' => 1], $this->pairs($this->readRows(fn () => $this->getJson($q), 'AS proceed'), 'item_raw', 'orders'));
        $this->assertSame(['Item TL' => 1], $this->pairs($this->readRows(fn () => $this->getJson($q), 'hold_orders'), 'item_raw', 'hold_orders'));
        $this->actAs('likha');
        $this->assertSame(['Item TL' => 1], $this->pairs($this->readRows(fn () => $this->getJson($q), 'hold_orders'), 'item_raw', 'hold_orders'), 'the owner: his own company (spec 368k)');
    }

    public function test_h2_owner_private_breakdown_matrix_orders(): void
    {
        $q = '/owner/private/breakdown?' . http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01']);

        $this->actAs('incepxion');
        $this->assertSame(['shop i' => 1, 'tele 1' => 1], $this->pairs($this->readRows(fn () => $this->get($q), 'AS pg'), 'pg', 'orders'));
    }

    // ---- 3: JntSupplyController ----

    public function test_h3_supply_hold_velocity_and_proceed_counts_are_the_company_s(): void
    {
        DB::table('from_jnts')->whereIn('waybill_number', ['WTL', 'WTI'])->delete();
        $q = '/jnt/supply?' . http_build_query(['as_of_date' => '2026-12-01']);

        $this->actAs('incepxion');
        $this->assertSame(['Item TI' => 1], $this->pairs($this->readRows(fn () => $this->get($q), 'hold_count'), 'item_name', 'hold_count'));
        // Spec 409: velocity and the proceed counts come from one pass by (day, page key, item name): its `cnt` per group.
        $this->assertSame(['Item I' => 1, 'Item TI' => 1], $this->sums($this->readRows(fn () => $this->get($q), 'proceed_orders'), 'item_name', 'cnt'));
        $this->assertSame(['Item I', 'Item TI'], array_keys($this->pairs($this->readRows(fn () => $this->get($q), 'last_date'), 'item_name', 'last_date')));
        $this->assertSame(['Item I', 'Item TI'], array_keys($this->pairs($this->readRows(fn () => $this->get($q), 'first_date'), 'item_name', 'first_date')));
        $this->assertSame(['shop i' => 1, 'tele 1' => 1], $this->sums($this->readRows(fn () => $this->get($q), 'proceed_orders'), 'page_key', 'cnt'));
        $this->actAs('likha');
        $this->assertSame(['Item L' => 1, 'Item TL' => 1], $this->sums($this->readRows(fn () => $this->get($q), 'proceed_orders'), 'item_name', 'cnt'));
    }

    // ---- 4: NavBadgeService ----

    public function test_h4_nav_badge_counts_are_cached_per_company(): void
    {
        $reset = fn () => (new \ReflectionProperty(NavBadgeService::class, 'cache'))->setValue(null, null);
        $this->actAs('incepxion');
        $reset();
        $first = NavBadgeService::counts();
        $this->assertSame(2, $first['jnt_item_types'] ?? null);
        $this->assertTrue(Cache::has('nav_badges:counts:incepxion'));

        // A new incepxion item within the minute: the cached counts are answered, with no order read.
        $this->order('Shop I', 'I3', 'incepxion');
        $reset();
        $sql = $this->statements(fn () => $this->assertSame($first, NavBadgeService::counts()));
        $this->assertSame([], array_values(array_filter($sql, fn ($s) => str_contains($s, 'macro_output'))));

        // likha has its own entry.
        Company::flush();
        $this->signIn('likha');
        $reset();
        $this->assertSame(2, NavBadgeService::counts()['jnt_item_types'] ?? null);
        $this->assertTrue(Cache::has('nav_badges:counts'));
    }

    // ---- 8: /summary/overall ----

    public function test_h8_summary_overall_fills_mo_norm_by_id(): void
    {
        foreach (['Shop L', 'Shop I'] as $page) DB::table('ads_manager_reports')->insert(['day' => '2026-12-01', 'page_name' => $page, 'amount_spent_php' => 50]);
        $q = '/summary/overall/data?' . http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'page_name' => 'all']);

        $this->actAs('incepxion');
        $sql = $this->statements(function () use ($q, &$byPage) {
            $byPage = collect($this->getJson($q)->assertOk()->json('ads_daily'))->where('is_total', false)->pluck('orders', 'page')->all();
        });
        $this->assertSame(['Shop I' => 1], $byPage);
        $this->assertSame([], $this->lockingSideReads($sql), '_mo_norm is filled by id');
        // Spec 455: the ids are read one day at a time (`SELECT mo.id FROM macro_output mo WHERE mo.ts_date = ? ...`).
        $this->assertNotEmpty(array_filter($sql, fn ($s) => str_starts_with(ltrim($s), 'SELECT mo.id FROM macro_output mo') && str_contains($s, 'macro_output_pages')));
    }
}

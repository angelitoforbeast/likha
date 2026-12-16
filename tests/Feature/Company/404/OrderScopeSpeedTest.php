<?php

namespace Tests\Feature\Company\S404;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Models\OrderEncode;
use App\Services\HoldService;
use App\Services\ItemStockService;
use App\Services\OrderEncode\Duplicates;
use App\Services\OrderEncode\NotesBuilder;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 404: the order readers moved from OrderPages::scope() (two macro_output_pages subqueries per order, inside an OR)
 * to OrderPages::scopeParts() (rollup / union / one statement per part), and DATE(ts_date) in WHERE to a day range.
 *
 * One dataset with both companies: orders with and without a macro_output_pages row, on a page of each company, on a
 * channel name (TELE 1: no company row), on a page of no company and on an empty page. Each test runs a caller's
 * statement as it was before this spec (the "old" SQL, copied from 1d777893) and the statements the caller sends now
 * (taken from the query log and run again), for each company, and compares their rows (S-404.1); and checks that no
 * statement the caller sends has the per-order OR subquery form or DATE() on ts_date in WHERE (S-404.2).
 */
class OrderScopeSpeedTest extends SliceCTestCase
{
    private const DAY = '2026-12-01';

    /** @var array<string, int> */
    private array $o = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->mysqlFunctions();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        // name => [page, row company (null: no row), item, held, status, ts_date]
        $orders = [
            'l1'  => ['Shop L', null, 'Soap', true, 'PROCEED', self::DAY],
            'l2'  => ['Shop L', 'incepxion', 'Cream', true, 'PROCEED', self::DAY],   // a row decides: incepxion's
            'i1'  => ['Shop I', null, 'Soap', true, 'PROCEED', self::DAY],
            'i2'  => ['Shop I', 'likha', 'Lotion', true, null, self::DAY],          // a row decides: likha's
            't1'  => ['TELE 1', 'incepxion', 'soap', true, 'PROCEED', self::DAY],   // a channel name: by its row
            't2'  => ['TELE 1', 'likha', 'Gel', false, 'PROCEED', self::DAY],
            't3'  => ['TELE 1', null, 'Tele', true, 'PROCEED', self::DAY],          // no row, no company page: nobody's
            'x1'  => ['Old Page', null, 'Ghost', true, 'PROCEED', self::DAY],        // a page of no company
            'e1'  => ['', null, 'Blank', true, 'PROCEED', self::DAY],                // empty page: the default company's
            'c1'  => ['Shop L', null, 'Soap', true, 'CANNOT PROCEED', self::DAY],    // cancelled
            'l3'  => ['Shop L', null, 'Soap', true, 'PROCEED', '2026-11-20'],
            'i3'  => ['Shop I', 'incepxion', 'Soap', true, 'PROCEED', '2026-11-25'],
        ];
        foreach ($orders as $k => [$page, $co, $item, $held, $status, $day]) {
            [$y, $m, $d] = explode('-', $day);
            $id = $this->macro($page, ['ITEM_NAME' => $item, 'STATUS' => $status, 'ts_date' => $day, 'TIMESTAMP' => "10:00 $d-$m-$y",
                'waybill' => 'W' . $k, 'fb_name' => 'Buyer ' . $k,
                'status_logs' => "$day 10:00:00|Ana $k|PROCEED",
                'HISTORICAL LOGS' => "$day 11:00:00|Ben $k|CITY|Old City|New City"]);
            if ($co !== null) $this->stamp($id, $co);
            if (!$held) {
                DB::table('from_jnts')->insert(['waybill_number' => 'W' . $k, 'sender' => 'S', 'item_name' => $item, 'status' => 'Delivering',
                    'cod' => '100', 'submission_time' => '2026-12-01 12:00:00', 'receiver' => 'Buyer', 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->o[$k] = $id;
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function companies(): array
    {
        return ['likha' => ['likha'], 'incepxion' => ['incepxion']];
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    /**
     * The statements $work sends that read macro_output and contain $marker, and their rows (each distinct statement run
     * again once; the rows of every one). The request may stop after them (sqlite has no MySQL temporary tables).
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function sent(callable $work, string $marker): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } catch (\Throwable) {
        } finally {
            DB::disableQueryLog();
        }
        $rows = [];
        $sql = [];
        $seen = [];
        foreach (DB::getQueryLog() as $l) {
            if (!str_contains($l['query'], 'macro_output') || !str_contains($l['query'], $marker)) continue;
            $key = serialize([$l['query'], $l['bindings']]);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $sql[] = $l['query'];
            array_push($rows, ...array_map(fn ($r) => (array) $r, DB::select($l['query'], $l['bindings'])));
        }
        $this->assertNotSame([], $sql, "no statement with $marker");

        return [$rows, $sql];
    }

    /** S-404.2: no per-order OR subquery form of scope(), no DATE() on ts_date in WHERE. */
    private function assertIndexedForm(array $sql): void
    {
        foreach ($sql as $s) {
            $this->assertStringNotContainsStringIgnoringCase('or (not exists', $s, $s);
            $where = (string) preg_replace('/^.*?\bwhere\b/is', '', $s, 1);
            $where = (string) preg_replace('/\bgroup by\b.*$/is', '', $where);
            $this->assertDoesNotMatchRegularExpression('/DATE\([^)]*ts_date[^)]*\)/i', $where, $s);
        }
    }

    /** Rows as comparable lists: numeric strings as numbers, sorted. */
    private function norm(array $rows): array
    {
        $out = array_map(function ($r) {
            $r = (array) $r;
            ksort($r);
            foreach ($r as $k => $v) if (is_string($v) && is_numeric($v)) $r[$k] = $v + 0;

            return $r;
        }, $rows);
        usort($out, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $out;
    }

    /** $rows added up by $keys (the parts of one group as one row). */
    private function sumBy(array $rows, array $keys): array
    {
        $out = [];
        foreach ($rows as $r) {
            $k = json_encode(array_map(fn ($c) => $r[$c], $keys));
            if (!isset($out[$k])) { $out[$k] = $r; continue; }
            foreach ($r as $c => $v) if (!in_array($c, $keys, true)) $out[$k][$c] = (int) $out[$k][$c] + (int) $v;
        }

        return array_values($out);
    }

    private function invoke(object $obj, string $method, ...$args): mixed
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    private function as(string $co): void
    {
        $this->signIn($co);
        Company::flush();
        Cache::flush();
    }

    private function idsOf(array $keys): array
    {
        $ids = array_map(fn ($k) => $this->o[$k], $keys);
        sort($ids);

        return $ids;
    }

    // ---- HoldService --------------------------------------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\DataProvider('companies')]
    public function test_S_404_1_hold_snapshot_units_by_item(string $co): void
    {
        $this->as($co);
        $start = Carbon::parse('2026-11-01', 'Asia/Manila');
        $end = Carbon::parse('2026-12-01', 'Asia/Manila');
        $old = OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE')
            ->leftJoin('from_jnts as fj', 'fj.waybill_number', '=', 'mo.waybill')
            ->whereNull('fj.waybill_number')
            ->whereRaw("NULLIF(TRIM(mo.waybill), '') IS NOT NULL")
            ->whereBetween(DB::raw("STR_TO_DATE(mo.`TIMESTAMP`, '%H:%i %d-%m-%Y')"), [$start->format('Y-m-d 00:00:00'), $end->format('Y-m-d 23:59:59')])
            ->selectRaw('mo.`ITEM_NAME` as item_name, COUNT(*) as hold_count')->groupByRaw('mo.`ITEM_NAME`')->get()->all();
        [$new, $sql] = $this->sent(fn () => app(HoldService::class)->unitsByBaseItem($start, $end), 'hold_count');

        $this->assertSame($this->norm($old), $this->norm($new));
        $this->assertIndexedForm($sql);
        $svc = app(HoldService::class);
        $this->assertSame($svc->groupUnitsByBaseItem($old), $svc->unitsByBaseItem($start, $end));
        $this->assertNotSame([], $old);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('companies')]
    public function test_S_404_1_live_hold_by_item_and_by_item_and_page_with_search(string $co): void
    {
        $this->as($co);
        $svc = app(HoldService::class);
        $old = $svc->liveHoldQuery('2026-11-01', self::DAY)
            ->selectRaw('mo.`ITEM_NAME` as item_name, COUNT(*) as hold_count')->groupByRaw('mo.`ITEM_NAME`')->get()->all();
        [$new, $sql] = $this->sent(fn () => $svc->liveHoldByItem('2026-11-01', self::DAY), 'hold_count');
        $this->assertSame($this->norm($old), $this->norm($new));
        $this->assertIndexedForm($sql);
        $this->assertNotSame([], $old);

        // /item/data: by item and page, with the search filter on every part.
        $search = fn ($q) => $q->where(fn ($w) => $w->whereRaw('mo.`ITEM_NAME` LIKE ?', ['%oa%'])->orWhereRaw('mo.`PAGE` LIKE ?', ['%oa%']));
        $base = $svc->liveHoldQuery('2026-11-01', self::DAY);
        $search($base);
        $old = $base->selectRaw('mo.`ITEM_NAME` as item_name, mo.`PAGE` as page, COUNT(*) as hold_count')->groupByRaw('mo.`ITEM_NAME`, mo.`PAGE`')->get()->all();
        [$new, $sql] = $this->sent(fn () => $svc->liveHoldCounts('2026-11-01', self::DAY, ['mo.`ITEM_NAME`' => 'item_name', 'mo.`PAGE`' => 'page'], $search), 'hold_count');
        $this->assertSame($this->norm($old), $this->norm($new));
        $this->assertIndexedForm($sql);
        $this->assertNotSame([], $old);
    }

    public function test_S_404_1_live_hold_counts_per_company_are_the_expected_orders(): void
    {
        $svc = app(HoldService::class);
        $this->as('likha');
        // l1 Soap, i2 Lotion (likha row), e1 Blank (empty page), l3 Soap (Nov 20); c1 cancelled, t2 not held.
        $this->assertSame(['Blank' => 1, 'Lotion' => 1, 'Soap' => 2], $svc->liveHoldByItem('2026-11-01', self::DAY)->pluck('hold_count', 'item_name')->map(fn ($v) => (int) $v)->sortKeys()->all());
        $this->as('incepxion');
        // l2 Cream (incepxion row), i1 Soap, t1 soap (incepxion row), i3 Soap (Nov 25).
        $this->assertSame(['Cream' => 1, 'Soap' => 2, 'soap' => 1], $svc->liveHoldByItem('2026-11-01', self::DAY)->pluck('hold_count', 'item_name')->map(fn ($v) => (int) $v)->sortKeys()->all());
    }

    // ---- ItemStockService ---------------------------------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\DataProvider('companies')]
    public function test_S_404_1_item_stock_demand_lifecycle_first_dates_and_values(string $co): void
    {
        $this->as($co);
        $svc = app(ItemStockService::class);
        $item = 'mo.`ITEM_NAME`';
        $scoped = fn () => OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE');

        // demandByBase (14 days to the end)
        $old = $scoped()->whereBetween('mo.ts_date', ['2026-11-18', self::DAY])
            ->whereRaw(ItemStockService::notCancelledSql(), HoldService::CANCELLED_STATUSES)
            ->selectRaw("$item as item_name, COUNT(*) as cnt, MIN(mo.ts_date) as first_date, SUM(CASE WHEN mo.ts_date >= ? THEN 1 ELSE 0 END) as cnt7", ['2026-11-25'])
            ->groupByRaw($item)->get()->all();
        [$new, $sql] = $this->sent(fn () => $this->invoke($svc, 'demandByBase', self::DAY), 'cnt7');
        $this->assertSame($this->norm($old), $this->norm($new), 'demand');
        $this->assertIndexedForm($sql);
        $this->assertNotSame([], $old);

        // lifecycleInputs (28 days)
        $old = $scoped()->whereBetween('mo.ts_date', ['2026-11-04', self::DAY])
            ->selectRaw("$item as item_name, SUM(CASE WHEN mo.ts_date >= ? THEN 1 ELSE 0 END) as recent, SUM(CASE WHEN mo.ts_date <= ? THEN 1 ELSE 0 END) as prev, MIN(mo.ts_date) as window_first", ['2026-11-18', '2026-11-17'])
            ->groupByRaw($item)->get()->all();
        [$new, $sql] = $this->sent(fn () => $this->invoke($svc, 'lifecycleInputs', self::DAY), 'window_first');
        $this->assertSame($this->norm($old), $this->norm($new), 'lifecycle');
        $this->assertIndexedForm($sql);

        // firstDates
        Cache::flush();
        $old = $scoped()->where('mo.ts_date', '<=', self::DAY)->selectRaw("$item as item_name, MIN(mo.ts_date) as first_date")->groupByRaw($item)->get()->all();
        [$new, $sql] = $this->sent(fn () => $this->invoke($svc, 'firstDates', self::DAY), 'first_date');
        $this->assertSame($this->norm($old), $this->norm($new), 'first dates');
        $this->assertIndexedForm($sql);

        // values(): the distinct item names in the range
        $old = $scoped()->whereBetween('mo.ts_date', ['2026-11-01', self::DAY])->whereRaw("NULLIF(TRIM($item), '') IS NOT NULL")
            ->distinct()->selectRaw("$item as item_name")->pluck('item_name')->sort()->values()->all();
        [$new, $sql] = $this->sent(fn () => $this->invoke($svc, 'values', '2026-11-01', self::DAY, false), 'item_name');
        $this->assertSame($old, collect($new)->pluck('item_name')->sort()->values()->all(), 'values');
        $this->assertIndexedForm($sql);
        $this->assertSame(array_map('mb_strtolower', $old), array_values(array_intersect(array_map('mb_strtolower', $old), array_keys($this->invoke($svc, 'values', '2026-11-01', self::DAY, false)))));
    }

    public function test_S_404_1_hold_by_base_is_the_companys(): void
    {
        $svc = app(ItemStockService::class);
        $units = fn () => $this->sortedKeys(array_map(fn ($i) => $i['units'], $this->invoke($svc, 'holdByBase', '2026-11-01', self::DAY)));
        $this->as('likha');
        $this->assertSame(['blank' => 1, 'lotion' => 1, 'soap' => 2], $units());
        $this->as('incepxion');
        $this->assertSame(['cream' => 1, 'soap' => 3], $units());
    }

    // ---- Checker 1 summary --------------------------------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\DataProvider('companies')]
    public function test_S_404_1_checker1_summary_reads_the_same_orders(string $co): void
    {
        $this->as($co);
        $old = OrderPages::scope(DB::table('macro_output'), 'PAGE')->select(['id'])
            ->where(fn ($q) => $q->where(fn ($s) => $s->whereNotNull('status_logs')->whereRaw("COALESCE(status_logs, '') <> ''")->where('status_logs', 'like', '%' . self::DAY . '%'))
                ->orWhere(fn ($h) => $h->whereRaw('`HISTORICAL LOGS` IS NOT NULL')->whereRaw("COALESCE(`HISTORICAL LOGS`, '') <> ''")->whereRaw('`HISTORICAL LOGS` LIKE ?', ['%' . self::DAY . '%'])))
            ->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $url = '/encoder/checker_1/summary?start=' . self::DAY . '&end=' . self::DAY;
        [$new, $sql] = $this->sent(fn () => $this->get($url), 'status_logs');
        $this->assertSame($old, collect($new)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all());
        $this->assertIndexedForm($sql);

        $own = $co === 'likha' ? ['l1', 'i2', 't2', 'e1', 'c1'] : ['l2', 'i1', 't1'];
        $this->assertSame($this->idsOf($own), $old);
        $view = $this->get($url)->assertOk();
        $this->assertSame(array_map(fn ($k) => "Ana $k", $this->sorted($own)), array_column($view->viewData('matrix'), 'user'));
        $this->assertSame(array_map(fn ($k) => "Ben $k", $this->sorted($own)), array_column($view->viewData('histMatrix'), 'user'));
    }

    private function sorted(array $keys): array
    {
        sort($keys, SORT_NATURAL | SORT_FLAG_CASE);

        return $keys;
    }

    // ---- Duplicates ---------------------------------------------------------------------------------------------------

    public static function duplicatePages(): array
    {
        return ['Shop L' => ['Shop L'], 'Shop I' => ['Shop I'], 'TELE 1 (no company page)' => ['TELE 1']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('duplicatePages')]
    public function test_S_404_1_duplicates_read_the_same_orders(string $page): void
    {
        $this->as('likha');
        $o = (new OrderEncode())->forceFill(['page' => $page, 'psid' => null, 'macro_output_id' => null]);
        $co = Company::ofPage($page);
        $phone = '9170000000';
        $old = [];
        if ($co !== null) {
            $q = \App\Models\MacroOutput::query()->where(fn ($s) => $s->whereNull('STATUS')->orWhere('STATUS', '<>', 'CANNOT PROCEED'));
            OrderPages::scope($q, 'PAGE', $co);
            $old = $q->where('ts_date', '=', self::DAY)->where(fn ($s) => $s->orWhereIn('PHONE NUMBER', [$phone, '0' . $phone]))
                ->orderBy('id')->limit(50)->pluck('id')->map(fn ($v) => (int) $v)->all();
        }
        $dup = app(Duplicates::class);
        [$new, $sql] = $co === null ? [[], []] : $this->sent(fn () => $this->invoke($dup, 'macroRows', $o, self::DAY, $phone, '', $page), 'PHONE NUMBER');
        $this->assertSame($old, array_map(fn ($r) => (int) $r['id'], $new));
        $this->assertIndexedForm($sql);
        if ($page === 'Shop L') $this->assertSame($this->idsOf(['l1', 'i2', 't2', 'e1']), $old);
        if ($page === 'Shop I') $this->assertSame($this->idsOf(['l2', 'i1', 't1']), $old);
        if ($co === null) return; // a page of no company: the caller stops before macroRows (spec 368c D9), as before
        $this->assertSame($old, array_map(fn ($r) => (int) $r->id, collect($this->invoke($dup, 'macroRows', $o, self::DAY, $phone, '', $page))->all()));
    }

    public function test_S_404_1_duplicates_keep_the_first_50_by_id_over_both_parts(): void
    {
        $this->as('incepxion');
        $ids = [];
        for ($n = 0; $n < 30; $n++) {
            $ids[] = $a = $this->macro('Shop I', ['ts_date' => self::DAY]);
            $ids[] = $b = $this->macro('Shop L', ['ts_date' => self::DAY]);
            $this->stamp($b, 'incepxion');
        }
        $o = (new OrderEncode())->forceFill(['page' => 'Shop I', 'psid' => null, 'macro_output_id' => null]);
        $all = array_merge($this->idsOf(['l2', 'i1', 't1']), $ids);
        sort($all);
        $got = collect($this->invoke(app(Duplicates::class), 'macroRows', $o, self::DAY, '9170000000', '', 'Shop I'))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(array_slice($all, 0, 50), $got);
    }

    // ---- NotesBuilder -------------------------------------------------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\DataProvider('companies')]
    public function test_S_404_1_notes_builder_staff_fixes_read_the_same_orders_by_id(string $co): void
    {
        $this->as($co);
        $since = Carbon::parse('2026-11-30', 'Asia/Manila')->startOfDay();
        $old = OrderPages::scope(DB::table('macro_output'), 'PAGE')->whereNotNull('HISTORICAL LOGS')->where('ts_date', '>=', '2026-11-23')
            ->where(fn ($w) => $w->orWhereRaw('"HISTORICAL LOGS" LIKE ?', ['%|PROVINCE|%'])->orWhereRaw('"HISTORICAL LOGS" LIKE ?', ['%|CITY|%'])->orWhereRaw('"HISTORICAL LOGS" LIKE ?', ['%|BARANGAY|%']))
            ->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $builder = app(NotesBuilder::class);
        [$new, $sql] = $this->sent(fn () => $this->invoke($builder, 'staffFixes', $since), 'HISTORICAL LOGS');
        $this->assertSame($old, collect($new)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all());
        $this->assertIndexedForm($sql);
        foreach ($sql as $s) {
            $this->assertStringNotContainsString('offset', strtolower($s), 'chunkById: no OFFSET');
            $this->assertStringNotContainsString('select *', strtolower($s), 'only the columns used');
        }
        // The candidates (i3's line is from before $since: read, then left out by its time).
        $this->assertSame($co === 'likha' ? $this->idsOf(['l1', 'i2', 't2', 'e1', 'c1']) : $this->idsOf(['l2', 'i1', 't1', 'i3']), $old);
        $this->assertSame($co === 'likha' ? $this->idsOf(['l1', 'i2', 't2', 'e1', 'c1']) : $this->idsOf(['l2', 'i1', 't1']),
            array_keys($this->invoke($builder, 'staffFixes', $since))); // in id order, as before
    }

    private function sortedKeys(array $a): array
    {
        ksort($a);

        return $a;
    }

    // ---- OwnerPrivate pageRangeBreakdown ------------------------------------------------------------------------------

    public static function breakdownCases(): array
    {
        return ['likha shop l' => ['likha', 'shop l'], 'incepxion shop l' => ['incepxion', 'shop l'],
            'likha tele 1' => ['likha', 'tele 1'], 'incepxion tele 1' => ['incepxion', 'tele 1']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakdownCases')]
    public function test_S_404_1_owner_page_range_breakdown_orders_and_hold(string $co, string $pageKey): void
    {
        $this->as($co);
        $url = '/owner/private/page-range-breakdown?' . http_build_query(['page_key' => $pageKey, 'start_date' => '2026-11-20', 'end_date' => self::DAY]);
        $date = 'DATE(mo.ts_date)';
        $item = "TRIM(COALESCE(mo.`ITEM_NAME`,''))";
        $pageKeyExpr = "LOWER(TRIM(COALESCE(mo.`PAGE`,'')))";
        $old = OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE', $co)
            ->whereRaw("$pageKeyExpr = ?", [$pageKey])->whereRaw("$date BETWEEN ? AND ?", ['2026-11-20', self::DAY])
            ->selectRaw("$date AS d, $item AS item_raw, COUNT(*) AS orders, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS proceed")
            ->groupByRaw("$date, $item")->get()->all();
        [$new, $sql] = $this->sent(fn () => $this->getJson($url), 'AS proceed');
        $this->assertSame($this->norm($old), $this->norm($this->sumBy($new, ['d', 'item_raw'])));
        $this->assertIndexedForm($sql);

        $old = OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE', $co)
            ->leftJoin('from_jnts as fj', 'fj.waybill_number', '=', 'mo.waybill')->whereNull('fj.waybill_number')
            ->whereRaw("NULLIF(TRIM(mo.`waybill`), '') IS NOT NULL")
            ->whereRaw("$pageKeyExpr = ?", [$pageKey])->whereRaw("$date BETWEEN ? AND ?", ['2026-11-20', self::DAY])
            ->selectRaw("$date AS d, $item AS item_raw, COUNT(*) AS hold_orders")->groupByRaw("$date, $item")->get()->all();
        [$new, $sql] = $this->sent(fn () => $this->getJson($url), 'hold_orders');
        $this->assertSame($this->norm($old), $this->norm($this->sumBy($new, ['d', 'item_raw'])));
        $this->assertIndexedForm($sql);
        if ($co === 'likha' && $pageKey === 'shop l') $this->assertSame(['Soap' => 3], collect($old)->groupBy('item_raw')->map->sum('hold_orders')->all());
        if ($co === 'incepxion' && $pageKey === 'tele 1') $this->assertSame(['soap' => 1], collect($old)->groupBy('item_raw')->map->sum('hold_orders')->all());
    }

    // ---- /jnt/supply search (S-404.3) ---------------------------------------------------------------------------------

    public function test_S_404_3_the_supply_search_returns_the_page_instead_of_an_error(): void
    {
        $this->as('likha');
        foreach ([['cod_fee_rate', 0.015], ['cod_fee_vat_rate', 0.12], ['shipping_fee_per_order', 33]] as [$key, $value]) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $value, 'effective_date' => '2025-01-01',
                'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = $this->get('/jnt/supply?q=Soap&as_of_date=' . self::DAY);
        $this->assertSame(200, $r->status(), mb_substr((string) $r->getContent(), 0, 1500));
        // Spec 409: the velocity's search is the `q_cnt` of the one pass by date.
        $vel = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'q_cnt'));
        $this->assertNotNull($vel);
        $this->assertStringContainsString('`ITEM_NAME` LIKE ?', $vel['query']);
        $this->assertStringNotContainsString('```', $vel['query']);
        $this->assertContains('%Soap%', $vel['bindings']);
        $this->assertGreaterThan(0, (int) collect(DB::select($vel['query'], $vel['bindings']))->sum('q_cnt'), 'the search finds the orders');
    }

    // ---- one company: the statement as before -------------------------------------------------------------------------

    public function test_with_one_company_rollup_and_union_are_one_statement_without_the_side_table(): void
    {
        DB::table('page_settings')->where('page_name', 'like', 'Shop I%')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        $this->assertTrue(Company::single());
        $roll = OrderPages::rollup(DB::table('macro_output as mo'), 'mo.PAGE', fn ($q) => $q->selectRaw('COUNT(*) as n'), fn ($o) => $this->fail('no outer statement'));
        $this->assertStringNotContainsString('macro_output_pages', $roll->toSql());
        $this->assertStringNotContainsString('union', strtolower($roll->toSql()));
        $union = OrderPages::union(DB::table('macro_output as mo'), 'mo.PAGE', fn ($q) => $q->select('mo.id'));
        $this->assertSame('select "mo"."id" from "macro_output" as "mo"', $union->toSql());
    }
}

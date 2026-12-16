<?php

namespace Tests\Feature\Company\S408;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';
require_once dirname(__DIR__, 2) . '/SiteReads/Shipping397/ShippingFixture.php';
require_once dirname(__DIR__, 2) . '/SiteReads/Shipping397/SignsPageReads.php';
require_once __DIR__ . '/base/BaseHoldReport.php';
require_once __DIR__ . '/base/BaseSupplyReport.php';
require_once __DIR__ . '/base/BaseEncodingTimetableReport.php';

use App\Services\Checker1\AiCheckerLogs;
use App\Services\Jnt\HoldReport;
use App\Services\Jnt\SupplyReport;
use App\Services\SiteReads\Pages\Checker1\Checker1AiLogsRead;
use App\Services\SiteReads\Pages\EncodingTimetableRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\Reports\EncodingTimetableReport;
use App\Services\SiteReads\Pages\Shipping\HoldRead;
use App\Services\SiteReads\Pages\Shipping\SupplyRead;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S408\Base\BaseEncodingTimetableReport;
use Tests\Feature\Company\S408\Base\BaseHoldReport;
use Tests\Feature\Company\S408\Base\BaseSupplyReport;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;
use Tests\Feature\SiteReads\Shipping397\ShippingFixture;
use Tests\Feature\SiteReads\Shipping397\SignsPageReads;

/**
 * Spec 408: the four slow site reads (and their pro pages) give the same numbers as before, read the company's orders
 * through an index, and answer within their limits on made-up data.
 *
 * One dataset with both companies (the spec 397 shipping rows, plus orders whose macro_output_pages row decides the
 * company, a channel name of both companies, a page of no company, an empty page, an order without ts_date, recent
 * orders and a "×" bundle). Each report runs as it was on 1ba46439 (tests/Feature/Company/408/base, the classes of then,
 * renamed) and as it is now, for each company and for bot readers' teams, and the results must be equal (S-408.1). The
 * statements sent must not have OrderPages::scope()'s per-order OR form nor DATE() on an indexed date in WHERE (S-408.2).
 */
class SiteReadSpeedTest extends SliceCTestCase
{
    use ShippingFixture;
    use SignsPageReads;

    private const TEAMS = [null, ['Shop L'], ['TELE 1', 'Shop I'], []];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeNow(); // 2026-12-10 12:00 Manila
        $this->seedShipping(true);
        $this->moreOrders();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Orders whose company a macro_output_pages row decides, on a shared channel, of no company, without ts_date, recent. */
    private function moreOrders(): void
    {
        $add = function (string $page, string $item, ?string $day, ?string $wb, ?string $co = null, string $status = 'PROCEED') {
            $ts = $day === null ? '2026-08- 10' : '10:00 ' . Carbon::parse($day)->format('d-m-Y');
            $id = $this->macro($page, ['ITEM_NAME' => $item, 'TIMESTAMP' => $ts, 'ts_date' => $day, 'waybill' => $wb, 'STATUS' => $status]);
            if ($co !== null) $this->stamp($id, $co);

            return $id;
        };
        $add('TELE 1', 'Soap', '2026-12-02', 'T1', 'likha');
        $add('TELE 1', 'Soap', '2026-12-03', 'T2', 'incepxion');
        $add('TELE 1', 'Tele Gel', '2026-11-12', 'T3', 'incepxion');
        $add('TELE 1', '2 × Fan', '2026-12-08', 'T4', 'likha');
        $add('TELE 1', 'Orphan', '2026-12-04', 'T5');                         // no row, no company page
        $add('Shop L', 'Cream', '2026-12-06', 'R1', 'incepxion');             // a row decides: incepxion's
        $add('Shop I', 'Lotion', '2026-12-06', 'R2', 'likha');                // a row decides: likha's
        $add('Old Page', 'Ghost', '2026-12-05', 'G1');                        // a page of no company
        $add('', 'Blank Page Item', '2026-12-05', 'B1');                      // empty page: the default company's
        $add('Shop L', 'Soap', null, 'N1');                                   // no ts_date (malformed TIMESTAMP)
        $add('Shop L', 'Brand New', '2026-12-10', 'BN1');                     // today: only in the live part
        $add('Shop I', 'Secret Item', '2026-12-09', 'S9');                    // yesterday
        $add('Shop L2', 'Fan', '2026-06-01', 'OLD1');                         // long ago (first order date)
        $add('Shop L', 'Lotion', '2026-12-09', 'L9', null, 'CANNOT PROCEED');
        DB::table('from_jnts')->insert(['waybill_number' => 'T2', 'sender' => 'Sender I', 'item_name' => 'Soap', 'status' => 'Delivered',
            'cod' => '350', 'submission_time' => '2026-12-04 10:00:00', 'receiver' => 'Buyer', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Collections and objects as plain arrays, maps with sorted keys (a map's key order is never shown: lookups only). */
    private static function norm(mixed $v): mixed
    {
        $v = json_decode(json_encode(self::plain($v), JSON_PRESERVE_ZERO_FRACTION), true);
        if (is_array($v) && isset($v['recentMap']) && is_array($v['recentMap'])) ksort($v['recentMap']);

        return $v;
    }

    private function user(string $co): \App\Models\User
    {
        $u = $this->signIn($co);
        auth()->forgetGuards();

        return $u;
    }

    // ---- S-408.1: the same numbers --------------------------------------------------------------------------------------

    public function test_S_408_1_hold_gives_the_base_numbers_for_each_company_team_and_view(): void
    {
        $views = [
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10'],
            ['group' => 'item', 'per_date' => '1', 'lookback_days' => '5', 'as_of_date' => '2026-12-10'],
            ['group' => 'page', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-09'],
            ['group' => 'page', 'per_date' => '0', 'lookback_days' => '3', 'as_of_date' => '2026-12-09'],
            ['group' => 'item', 'per_date' => '0', 'lookback_days' => '3', 'as_of_date' => '2026-12-10'],
            ['group' => 'item_name', 'per_date' => '0', 'lookback_days' => '7', 'as_of_date' => '2026-12-10', 'q' => 'soap', 'include_blank' => '1'],
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'include_blank' => '1'],
        ];
        $holds = [];
        foreach (['likha', 'incepxion'] as $co) {
            foreach (self::TEAMS as $team) {
                foreach ($views as $v) {
                    $req = Request::create('/jnt/hold', 'GET', ['q' => '', 'date_range' => '2026-11-01 to 2026-12-10'] + $v);
                    $base = Company::as($co, fn () => (new BaseHoldReport())->forTeam($team)->build($req));
                    $now = Company::as($co, fn () => (new HoldReport())->forTeam($team)->build($req));
                    $this->assertSame(self::norm($base), self::norm($now), $co . ' ' . json_encode($team) . ' ' . json_encode($v));
                    $holds[$co][] = $base['holdsCount'];
                }
            }
        }
        // The data has holds for both companies (the comparisons are not of empty pages).
        $this->assertGreaterThan(0, max($holds['likha']));
        $this->assertGreaterThan(0, max($holds['incepxion']));
    }

    public function test_S_408_1_supply_gives_the_base_numbers_cold_and_from_the_warm_copy(): void
    {
        $requests = [[], ['q' => 'soap', 'velocity_days' => '14', 'running_threshold' => '0.2', 'as_of_date' => '2026-12-09', 'recent_days' => '7'],
            ['as_of_date' => '2026-12-10', 'velocity_days' => '60']];
        $items = 0;
        foreach (['likha', 'incepxion'] as $co) {
            $viewer = $this->user($co);
            foreach (self::TEAMS as $team) {
                foreach ($requests as $in) {
                    $req = Request::create('/jnt/supply', 'GET', $in);
                    $base = Company::as($co, fn () => (new BaseSupplyReport())->forTeam($team)->build($req, $viewer));
                    foreach (['cold', 'cached'] as $pass) {
                        if ($pass === 'cold') Cache::flush();
                        $now = Company::as($co, fn () => (new SupplyReport())->forTeam($team)->build($req, $viewer));
                        $this->assertSame('2026-12-10 12:00', $now['itemDatesBuiltAt']);
                        unset($now['itemDatesBuiltAt']);
                        $this->assertSame(self::norm($base), self::norm($now), "$pass $co " . json_encode($team) . ' ' . json_encode($in));
                    }
                    $items += count($base['items']);
                }
            }
            // The warm job's copy (the command, as the company): the same numbers.
            Cache::flush();
            $this->assertSame(0, Artisan::call('supply:warm', $co === 'likha' ? [] : ['--company' => $co]));
            $this->assertStringContainsString('Built the supply item dates', Artisan::output());
            $req = Request::create('/jnt/supply', 'GET', []);
            $base = Company::as($co, fn () => (new BaseSupplyReport())->build($req, $viewer));
            $now = Company::as($co, fn () => (new SupplyReport())->build($req, $viewer));
            unset($now['itemDatesBuiltAt']);
            $this->assertSame(self::norm($base), self::norm($now), "warm $co");
        }
        $this->assertGreaterThan(0, $items);
    }

    public function test_S_408_1_supply_orders_after_the_copy_count_at_once(): void
    {
        $viewer = $this->user('likha');
        Company::as('likha', fn () => (new SupplyReport())->warmItemDates());
        // A copy built yesterday morning: today's and yesterday's new orders, and a first order of a new item, are read live.
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
        $this->macro('Shop L', ['ITEM_NAME' => 'Newest Item', 'ts_date' => '2026-12-11', 'TIMESTAMP' => '08:00 11-12-2026', 'waybill' => 'NEW1']);
        $this->macro('Shop L2', ['ITEM_NAME' => 'Fan', 'ts_date' => '2026-12-10', 'TIMESTAMP' => '08:00 10-12-2026', 'waybill' => 'NEW2']);
        $req = Request::create('/jnt/supply', 'GET', []);
        $base = Company::as('likha', fn () => (new BaseSupplyReport())->build($req, $viewer));
        $now = Company::as('likha', fn () => (new SupplyReport())->build($req, $viewer));
        $this->assertSame('2026-12-10 12:00', $now['itemDatesBuiltAt'], 'the copy of before is used');
        unset($now['itemDatesBuiltAt']);
        $this->assertSame(self::norm($base), self::norm($now));
        $rows = collect($now['items'])->keyBy('item');
        $this->assertSame('2026-12-11', $rows['Newest Item']['last_order_date']);
        $this->assertSame(-1, $rows['Newest Item']['days_running'], 'first order today, after the as-of date (yesterday), as the base counts it');
        $this->assertSame('2026-12-10', $rows['Fan']['last_order_date']);
    }

    public function test_S_408_1_encoding_timetable_gives_the_base_rows_for_each_company_and_team(): void
    {
        $users = ['likha' => [$this->user('likha')->id, $this->user('likha')->id], 'incepxion' => [$this->user('incepxion')->id]];
        $orders = DB::table('macro_output')->whereNotNull('ts_date')->where('ts_date', '>=', '2026-11-26')->orderBy('id')->get(['id', 'ts_date']);
        $this->assertGreaterThan(10, $orders->count());
        $n = 0;
        foreach ($orders as $o) {
            $n++;
            $day = Carbon::parse($o->ts_date)->addDay();
            foreach (['checker.validate', 'checker.edit'] as $i => $kind) {
                $by = $n % 3 === 0 ? $users['incepxion'][0] : $users['likha'][$n % 2];
                DB::table('staff_events')->insert(['user_id' => $by, 'kind' => $kind, 'source' => 'checker_1', 'ref' => (string) $o->id,
                    'created_at' => $day->copy()->setTime(8 + $n % 9, 10 * $i + $n % 7)->toDateTimeString()]);
            }
        }
        // Other events: another source, another kind, older events of each company (the "no record" line).
        DB::table('staff_events')->insert(['user_id' => $users['likha'][0], 'kind' => 'checker.validate', 'source' => 'other', 'ref' => (string) $orders[0]->id, 'created_at' => '2026-12-01 09:00:00']);
        DB::table('staff_events')->insert(['user_id' => $users['likha'][1], 'kind' => 'login', 'source' => null, 'ref' => null, 'created_at' => '2026-11-20 09:00:00']);
        DB::table('staff_events')->insert(['user_id' => $users['incepxion'][0], 'kind' => 'login', 'source' => null, 'ref' => null, 'created_at' => '2026-11-28 09:00:00']);

        [$from, $to] = [Carbon::parse('2026-11-26'), Carbon::parse('2026-12-09')];
        $finishers = 0;
        foreach (['likha', 'incepxion'] as $co) {
            foreach (self::TEAMS as $team) {
                $base = Company::as($co, fn () => BaseEncodingTimetableReport::build($from->copy(), $to->copy(), $team));
                $now = Company::as($co, fn () => EncodingTimetableReport::build($from->copy(), $to->copy(), $team));
                $this->assertSame(self::norm($base), self::norm($now), $co . ' ' . json_encode($team));
                $finishers += count(array_filter($now['rows'], fn ($r) => ($r['encoding']['finisher'] ?? null) !== null));
            }
            $this->assertSame($co === 'likha' ? '2026-11-20' : '2026-11-28', Company::as($co, fn () => EncodingTimetableReport::build($from->copy(), $to->copy()))['oldestDay']);
        }
        $this->assertGreaterThan(0, $finishers);
    }

    public function test_S_408_1_ai_checker_logs_newest_batches_equal_the_group_by_of_every_row(): void
    {
        $t0 = Carbon::parse('2026-12-01 00:00:00');
        $row = fn (?string $batch, string $page, Carbon $at, string $outcome = 'fixed') => ['user_name' => 'Ana', 'source' => $batch ? 'batch' : 'single',
            'batch_id' => $batch, 'batch_total' => $batch ? 3 : null, 'page' => $page, 'item' => 'Serum', 'final_code' => 'R1', 'outcome' => $outcome,
            'duration_ms' => 1000 + strlen($page) * 10, 'created_at' => $at->toDateTimeString(), 'updated_at' => $at->toDateTimeString()];
        $rows = [];
        for ($b = 0; $b < 260; $b++) {
            $page = $b % 5 === 0 ? 'Shop I' : 'Shop L';
            $rows[] = $row("b$b", $page, $t0->copy()->addMinutes($b * 10));
            $rows[] = $row("b$b", $page, $t0->copy()->addMinutes($b * 10 + 1), $b % 3 ? 'failed' : 'partial');
            // A later row of the other company: the batch's newest time (no company filter) is later than its company's.
            if ($b % 7 === 0) $rows[] = $row("b$b", $page === 'Shop L' ? 'Shop I' : 'Shop L', $t0->copy()->addMinutes(3000 + $b));
        }
        for ($b = 0; $b < 40; $b++) $rows[] = $row("i$b", 'Shop I', $t0->copy()->addMinutes(5000 + $b)); // newest: incepxion only
        $rows[] = $row('old', 'Shop L', Carbon::parse('2026-08-01 09:00:00'));                          // older than 90 days
        $rows[] = $row(null, 'Shop L', $t0->copy()->addMinutes(7));
        foreach (array_chunk($rows, 100) as $chunk) DB::table('ai_checker_logs')->insert($chunk);

        foreach (['likha', 'incepxion'] as $co) {
            foreach ([null, now()->subDays(90)] as $since) {
                $base = Company::as($co, fn () => ($since ? AiCheckerLogs::batchesQuery()->where('created_at', '>=', $since) : AiCheckerLogs::batchesQuery())->get());
                $now = Company::as($co, fn () => AiCheckerLogs::latestBatches($since));
                $this->assertCount(100, $now, $co);
                $this->assertSame(self::norm($base), self::norm($now), $co . ($since ? ' since' : ''));
            }
        }
        // The page and the read show them.
        $this->signIn('likha');
        $web = $this->get('/encoder/checker_1/ai-checker/logs')->assertOk();
        $this->assertSame(self::norm(Company::as('likha', fn () => AiCheckerLogs::batchesQuery()->get()))[0]['batch_id'], $web->viewData('batches')->first()->batch_id);
    }

    // ---- S-408.2: the indexed form ------------------------------------------------------------------------------------

    /** @return list<array{query: string, bindings: array}> the statements $work sends */
    private function statements(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        return DB::getQueryLog();
    }

    private function assertIndexedForm(array $log, string $table): void
    {
        $reads = array_values(array_filter(array_column($log, 'query'), fn ($q) => str_contains($q, '"' . $table . '"')));
        $this->assertNotSame([], $reads, $table);
        foreach ($reads as $q) {
            $where = preg_replace('/^.*? where /s', '', $q);
            $this->assertStringNotContainsString('or (not exists', $q, $q);
            $this->assertDoesNotMatchRegularExpression('/DATE\((mo\.)?(ts_date|day)\) BETWEEN/i', $where, $q);
        }
    }

    public function test_S_408_2_two_companies_every_statement_has_the_company_test_at_the_top_level(): void
    {
        $viewer = $this->user('incepxion');
        Company::as('incepxion', fn () => (new SupplyReport())->warmItemDates());
        $req = Request::create('/jnt/hold', 'GET', ['q' => '', 'date_range' => '2026-11-01 to 2026-12-10', 'group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10']);
        $hold = $this->statements(fn () => Company::as('incepxion', fn () => (new HoldReport())->build($req)));
        $this->assertIndexedForm($hold, 'macro_output');
        // Spec 409: one pass (408: universe, by item name with the holds count, within N days, per date).
        $this->assertCount(1, array_filter(array_column($hold, 'query'), fn ($q) => str_contains($q, '"macro_output"')),
            'one pass: labels, days, holds and the within N days counts');

        $supply = $this->statements(fn () => Company::as('incepxion', fn () => (new SupplyReport())->build(Request::create('/jnt/supply'), $viewer)));
        // Not 408's: the profit's own roster (OwnRoster / SummaryDays, shared with /owner/private, CPP and the ads output)
        // reads each day once and keeps it (its cache and owner-private:warm); its statement is left as it is.
        $supply = array_values(array_filter($supply, fn ($l) => !str_contains($l['query'], 'AS page_label')));
        $this->assertIndexedForm($supply, 'macro_output');
        $this->assertIndexedForm($supply, 'ads_manager_reports');
        // Spec 409: the holds' upper bound (MAX of the ts_date index, one dive) reads no order.
        foreach (array_filter(array_column($supply, 'query'), fn ($q) => str_contains($q, '"macro_output"') && !str_starts_with($q, 'select max("ts_date")')) as $q) {
            $this->assertStringContainsString('ts_date', preg_replace('/^.*? from /s', '', $q), 'with the copy, every order read is bounded by ts_date: ' . $q);
        }

        $tt = $this->statements(fn () => Company::as('incepxion', fn () => EncodingTimetableReport::build(Carbon::parse('2026-11-26'), Carbon::parse('2026-12-09'))));
        $this->assertIndexedForm($tt, 'staff_events');
    }

    // ---- S-408.3: limits, indexes, schedule ---------------------------------------------------------------------------

    public function test_S_408_3_the_read_limits(): void
    {
        $this->assertSame(12000, (new EncodingTimetableRead())->limitMs());
        $ai = new Checker1AiLogsRead();
        $this->assertInstanceOf(PageReadLimits::class, $ai);
        $this->assertSame([8000, 2000], [$ai->limitMs(), $ai->maxRows()]);
        $this->assertSame([8000, 15000], [(new HoldRead())->limitMs(), (new SupplyRead())->limitMs()], 'unchanged');
    }

    public function test_S_408_3_hold_and_supply_reads_answer_within_their_limits(): void
    {
        $this->readApiOn();
        $reader = $this->person('Marketing');
        foreach (['/jnt/hold', '/jnt/supply'] as $path) $this->menuShows($path, 'Marketing');
        foreach (['hold' => 8000, 'supply' => 15000] as $key => $limit) {
            $t = hrtime(true);
            $j = $this->pageData($this->pageRead('page', $key, 'site_user=' . $reader), $key);
            $this->assertLessThan($limit, (hrtime(true) - $t) / 1e6, $key);
            $this->assertNotEmpty($j['data']['rows'], $key);
        }
        $this->assertSame('2026-12-10 12:00', $j['data']['item_dates_built_at']);
    }

    public static function laterIndexes(): array
    {
        return [
            'ai_checker_logs' => ['2026_12_16_408000_add_batch_created_index_to_ai_checker_logs', 'ai_checker_logs', 'ai_checker_logs_batch_created_idx', ['batch_id', 'created_at']],
            'staff_events' => ['2026_12_16_408100_add_checker_events_index_to_staff_events', 'staff_events', 'staff_events_source_kind_created_idx', ['source', 'kind', 'created_at', 'ref']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('laterIndexes')]
    public function test_S_408_3_the_index_migration_up_down_and_rerun(string $file, string $table, string $index, array $columns): void
    {
        $migrator = app('migrator');
        $this->assertArrayNotHasKey($file, $migrator->getMigrationFiles([database_path('migrations')]), 'a plain migrate does not run it');
        $m = require database_path('migrations/later/' . $file . '.php');
        $has = fn () => collect(Schema::getIndexes($table))->firstWhere('name', $index);

        $this->assertNull($has());
        $m->up();
        $this->assertSame($columns, $has()['columns']);
        $m->up(); // rerun: skipped
        $m->down();
        $this->assertNull($has());
        $m->down(); // nothing to drop
        $this->assertNull($has());
        $this->assertStringEndsWith('ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $this->assertStringContainsString('(`' . implode('`, `', $columns) . '`)', $m->createSql());
    }

    public function test_S_408_3_supply_warm_is_scheduled_every_two_hours_and_skips_while_a_build_runs(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'supply:warm'));
        $this->assertNotEmpty($events);
        foreach ($events as $e) $this->assertSame('25 */2 * * *', $e->expression);

        $lock = Cache::lock(SupplyReport::itemDatesKey() . ':lock', 60);
        $this->assertTrue($lock->get());
        $this->assertSame(0, Artisan::call('supply:warm'));
        $this->assertStringContainsString('Skipped', Artisan::output());
        $lock->release();
        $this->assertNull(Cache::get(SupplyReport::itemDatesKey()));
    }
}

<?php

namespace Tests\Feature\Company\S409;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';
require_once dirname(__DIR__, 2) . '/SiteReads/Shipping397/ShippingFixture.php';
require_once dirname(__DIR__, 2) . '/SiteReads/Shipping397/SignsPageReads.php';
foreach (['BaseOrderPages', 'BaseHoldReport', 'BaseHoldDownloadReport', 'BaseSupplyReport', 'BaseRtsReport', 'BaseEncodingTimetableReport'] as $base) {
    require_once __DIR__ . '/base/' . $base . '.php';
}

use App\Services\ItemStockService;
use App\Services\Jnt\HoldDownloadReport;
use App\Services\Jnt\HoldReport;
use App\Services\Jnt\RtsReport;
use App\Services\Jnt\SupplyReport;
use App\Services\SiteReads\Pages\Checker1\Checker1IdleSummaryRead;
use App\Services\SiteReads\Pages\EncodingTimetableRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\Reports\EncodingTimetableReport;
use App\Services\SiteReads\Pages\Shipping\HoldDownloadRead;
use App\Services\SiteReads\Pages\Shipping\HoldRead;
use App\Services\SiteReads\Pages\Shipping\RtsRead;
use App\Services\SiteReads\Pages\Shipping\SupplyRead;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S409\Base\BaseEncodingTimetableReport;
use Tests\Feature\Company\S409\Base\BaseHoldDownloadReport;
use Tests\Feature\Company\S409\Base\BaseHoldReport;
use Tests\Feature\Company\S409\Base\BaseRtsReport;
use Tests\Feature\Company\S409\Base\BaseSupplyReport;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;
use Tests\Feature\SiteReads\Shipping397\ShippingFixture;
use Tests\Feature\SiteReads\Shipping397\SignsPageReads;

/**
 * Spec 409: the six site reads over their limits on production give the same numbers as before and send fewer, indexed
 * statements.
 *
 * One dataset with both companies (spec 408's: the 397 shipping rows, orders whose macro_output_pages row decides the
 * company, a shared channel, a page of no company, an empty page, an order without ts_date, recent orders), plus J&T rows
 * of every host_scope form (NULL, '', the default company's token, the other company's) and case and blank variants for
 * the RTS table, Checker 1 events with several per order, and status logs for the idle summary. Each report runs as it
 * was on 2f116172 (tests/Feature/Company/409/base, the classes of then renamed, OrderPages too) and as it is now, for each
 * company, bot readers' teams and several filters, and the results must be equal (S-409.1). S-409.2: the statements.
 * S-409.3: limits, the later migration, the schedule, the supply build lock.
 */
class SiteReadSpeedTest extends SliceCTestCase
{
    use ShippingFixture;
    use SignsPageReads;

    private const TEAMS = [null, ['Shop L'], ['TELE 1', 'Shop I'], []];

    private const RTS_MIGRATION = '2026_12_16_409000_add_host_rts_index_to_from_jnts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeNow(); // 2026-12-10 12:00 Manila
        $this->seedShipping(true);
        $this->moreOrders();
        $this->moreJnt();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Spec 408's extra orders (S408\SiteReadSpeedTest::moreOrders). */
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
        $add('TELE 1', 'Orphan', '2026-12-04', 'T5');
        $add('Shop L', 'Cream', '2026-12-06', 'R1', 'incepxion');
        $add('Shop I', 'Lotion', '2026-12-06', 'R2', 'likha');
        $add('Old Page', 'Ghost', '2026-12-05', 'G1');
        $add('', 'Blank Page Item', '2026-12-05', 'B1');
        $add('Shop L', 'Soap', null, 'N1');
        $add('Shop L', 'Brand New', '2026-12-10', 'BN1');
        $add('Shop I', 'Secret Item', '2026-12-09', 'S9');
        $add('Shop L2', 'Fan', '2026-06-01', 'OLD1');
        $add('Shop L', 'Lotion', '2026-12-09', 'L9', null, 'CANNOT PROCEED');
        $add('Shop I', 'Secret Item', '2026-12-07', 'S7');
        $add('shop l', 'soap', '2026-12-07', 'C7');                             // the page and item in other letters
        DB::table('from_jnts')->insert(['waybill_number' => 'T2', 'sender' => 'Sender I', 'item_name' => 'Soap', 'status' => 'Delivered',
            'cod' => '350', 'submission_time' => '2026-12-04 10:00:00', 'receiver' => 'Buyer', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** J&T rows of every host_scope form, with case, NULL and blank variants of the RTS table's groups. */
    private function moreJnt(): void
    {
        $rows = [
            ['Sender I', 'Y1', 'Secret Item', '999', 'Delivered', 'incepxion', '2026-12-05 10:00:00'],
            ['Sender I', 'Y2', 'Secret Item', '999', 'RTS', 'incepxion', '2026-12-06 10:00:00'],
            ['Sender I', 'Y3', 'Soap', '350', 'Problematic', 'incepxion', '2026-11-20 10:00:00'],
            ['Sender L', 'Y4', 'Soap', '350', 'Delivered', '', '2026-12-04 11:00:00'],
            ['Sender L', 'Y5', 'Soap', '350', 'Returned', 'likha', '2026-12-04 12:00:00'],
            ['Sender L', 'Y6', null, null, 'In Transit', null, '2026-12-05 12:00:00'],
            ['Sender L', 'Y7', '', '', 'Delivered', null, '2026-12-05 13:00:00'],
            ['Sender L', 'Y8', 'Lotion ', '420', 'Detained', 'likha', '2026-12-06 13:00:00'],
            ['Sender L2', 'Y9', 'Fan', '899', 'Problematic', 'incepxion', '2026-12-06 14:00:00'],
            [null, 'Y10', 'Fan', '899', 'Delivered', null, '2026-12-07 14:00:00'],
            ['Sender L', 'Y11', 'Soap', '350', 'Delivered', null, '2026-10-01 10:00:00'],   // outside the short ranges
        ];
        foreach ($rows as [$sender, $wb, $item, $cod, $status, $host, $at]) {
            $this->putRow('from_jnts', ['waybill_number' => $wb, 'sender' => $sender, 'item_name' => $item, 'cod' => $cod, 'status' => $status,
                'submission_time' => $at, 'receiver' => 'Buyer', 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        }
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

    private function laterMigration(string $file): object
    {
        return require database_path('migrations/later/' . $file . '.php');
    }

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

    /** @return list<string> the statements of $log that read $table (schema lookups left out) */
    private static function reads(array $log, string $table): array
    {
        return array_values(array_filter(array_column($log, 'query'), fn ($q) => str_contains($q, '"' . $table . '"')
            && !str_contains($q, 'sqlite_master') && !str_contains($q, 'pragma')));
    }

    // ---- S-409.1: the same numbers --------------------------------------------------------------------------------------

    public function test_S_409_1_rts_gives_the_base_numbers_with_and_without_the_host_index(): void
    {
        $ranges = [['2026-11-01', '2026-12-10'], ['2026-12-04', '2026-12-06'], ['2026-09-15', '2026-12-10']];
        $groups = [];
        foreach (['without the index', 'with the index'] as $pass) {
            if ($pass === 'with the index') {
                $this->laterMigration(self::RTS_MIGRATION)->up();
                $this->assertTrue(Schema::hasIndex('from_jnts', RtsReport::HOST_INDEX));
            }
            foreach (['likha', 'incepxion'] as $co) {
                foreach (self::TEAMS as $team) {
                    foreach ($ranges as [$from, $to]) {
                        $base = Company::as($co, fn () => (new BaseRtsReport())->forTeam($team)->build($from, $to));
                        $now = Company::as($co, fn () => (new RtsReport())->forTeam($team)->build($from, $to));
                        $this->assertSame(self::norm($base), self::norm($now), "$pass $co " . json_encode($team) . " $from $to");
                        $groups[$co][] = count($base['results']);
                    }
                }
            }
        }
        $this->assertGreaterThan(3, max($groups['likha']));
        $this->assertGreaterThan(1, max($groups['incepxion']));
    }

    public function test_S_409_1_hold_gives_the_base_numbers_for_each_company_team_and_view(): void
    {
        $views = [
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10'],
            ['group' => 'item', 'per_date' => '1', 'lookback_days' => '5', 'as_of_date' => '2026-12-10'],
            ['group' => 'page', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-09'],
            ['group' => 'page', 'per_date' => '0', 'lookback_days' => '3', 'as_of_date' => '2026-12-09'],
            ['group' => 'item', 'per_date' => '0', 'lookback_days' => '3', 'as_of_date' => '2026-12-10'],
            ['group' => 'item_name', 'per_date' => '0', 'lookback_days' => '7', 'as_of_date' => '2026-12-10', 'q' => 'soap', 'include_blank' => '1'],
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'include_blank' => '1'],
            // The "within N days" window outside the range (its own statement) and a range of one day.
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'date_range' => '2026-11-01 to 2026-11-30'],
            ['group' => 'page', 'per_date' => '1', 'lookback_days' => '2', 'as_of_date' => '2026-12-08', 'date_range' => '2026-12-07 to 2026-12-07'],
        ];
        $holds = [];
        foreach (['likha', 'incepxion'] as $co) {
            foreach (self::TEAMS as $team) {
                foreach ($views as $v) {
                    $req = Request::create('/jnt/hold', 'GET', $v + ['q' => '', 'date_range' => '2026-11-01 to 2026-12-10']);
                    $base = Company::as($co, fn () => (new BaseHoldReport())->forTeam($team)->build($req));
                    $now = Company::as($co, fn () => (new HoldReport())->forTeam($team)->build($req));
                    $this->assertSame(self::norm($base), self::norm($now), $co . ' ' . json_encode($team) . ' ' . json_encode($v));
                    $holds[$co][] = $base['holdsCount'];
                }
            }
        }
        $this->assertGreaterThan(0, max($holds['likha']));
        $this->assertGreaterThan(0, max($holds['incepxion']));
    }

    public function test_S_409_1_hold_download_gives_the_base_list_total_pages_and_export(): void
    {
        $filters = [
            ['date_range' => '2026-11-01 to 2026-12-10'],
            ['date_range' => '2026-11-01 to 2026-12-10', 'PAGE' => 'Shop L'],
            ['date_range' => '2026-11-01 to 2026-12-10', 'PAGE' => 'shop l'],
            ['date_range' => '2026-11-01 to 2026-12-10', 'PAGE' => 'TELE 1', 'q' => 'soap'],
            ['date_range' => '2026-12-05 to 2026-12-07', 'q' => 'Buyer'],
            ['date_range' => '2026-11-01 to 2026-12-10', 'PAGE' => 'Nobody'],
            [],
        ];
        $totals = [];
        foreach (['likha', 'incepxion'] as $co) {
            foreach (self::TEAMS as $team) {
                foreach ($filters as $f) {
                    $req = Request::create('/jnt/hold/download', 'GET', $f);
                    foreach ([1, 2] as $p) {
                        $base = Company::as($co, fn () => (new BaseHoldDownloadReport())->forTeam($team)->page($req, $p));
                        $now = Company::as($co, fn () => (new HoldDownloadReport())->forTeam($team)->page($req, $p));
                        $this->assertSame(self::norm($base), self::norm($now), "$co p$p " . json_encode($team) . ' ' . json_encode($f));
                        $totals[$co][] = $base['totalHolds'];
                    }
                    $base = Company::as($co, fn () => (new BaseHoldDownloadReport())->forTeam($team)->csv($req));
                    $now = Company::as($co, fn () => (new HoldDownloadReport())->forTeam($team)->csv($req));
                    $this->assertSame($base, $now, "$co csv " . json_encode($team) . ' ' . json_encode($f));
                }
            }
        }
        $this->assertGreaterThan(0, max($totals['likha']));
        $this->assertGreaterThan(0, max($totals['incepxion']));
    }

    public function test_S_409_1_supply_gives_the_base_numbers_cold_cached_and_from_the_warm_copy(): void
    {
        $requests = [[], ['q' => 'soap', 'velocity_days' => '14', 'running_threshold' => '0.2', 'as_of_date' => '2026-12-09', 'recent_days' => '7'],
            ['as_of_date' => '2026-12-10', 'velocity_days' => '60'], ['as_of_date' => '2026-12-06', 'velocity_days' => '3', 'recent_days' => '2', 'q' => 'SECRET']];
        $items = 0;
        foreach (['likha', 'incepxion'] as $co) {
            $viewer = $this->user($co);
            foreach (self::TEAMS as $team) {
                foreach ($requests as $in) {
                    $req = Request::create('/jnt/supply', 'GET', $in);
                    $base = Company::as($co, fn () => (new BaseSupplyReport())->forTeam($team)->build($req, $viewer));
                    unset($base['itemDatesBuiltAt']);
                    foreach (['cold', 'cached'] as $pass) {
                        if ($pass === 'cold') Cache::flush();
                        $now = Company::as($co, fn () => (new SupplyReport())->forTeam($team)->build($req, $viewer));
                        unset($now['itemDatesBuiltAt']);
                        $this->assertSame(self::norm($base), self::norm($now), "$pass $co " . json_encode($team) . ' ' . json_encode($in));
                    }
                    $items += count($base['items']);
                }
            }
            Cache::flush();
            $this->assertSame(0, Artisan::call('supply:warm', $co === 'likha' ? [] : ['--company' => $co]));
            $this->assertStringContainsString('Built the supply item dates', Artisan::output());
            $req = Request::create('/jnt/supply', 'GET', []);
            $base = Company::as($co, fn () => (new BaseSupplyReport())->build($req, $viewer));
            $now = Company::as($co, fn () => (new SupplyReport())->build($req, $viewer));
            unset($base['itemDatesBuiltAt'], $now['itemDatesBuiltAt']);
            $this->assertSame(self::norm($base), self::norm($now), "warm $co");
        }
        $this->assertGreaterThan(0, $items);
    }

    public function test_S_409_1_encoding_timetable_gives_the_base_rows_for_each_company_and_team(): void
    {
        $users = ['likha' => [$this->user('likha')->id, $this->user('likha')->id], 'incepxion' => [$this->user('incepxion')->id]];
        $orders = DB::table('macro_output')->whereNotNull('ts_date')->where('ts_date', '>=', '2026-11-26')->orderBy('id')->get(['id', 'ts_date']);
        $this->assertGreaterThan(10, $orders->count());
        $n = 0;
        foreach ($orders as $o) {
            $n++;
            $day = Carbon::parse($o->ts_date)->addDay();
            // Several events per order (validate, edit, status), by different people, at different times.
            foreach (['checker.validate', 'checker.edit', 'checker.status'] as $i => $kind) {
                if ($i === 2 && $n % 2) continue;
                $by = ($n + $i) % 3 === 0 ? $users['incepxion'][0] : $users['likha'][($n + $i) % 2];
                DB::table('staff_events')->insert(['user_id' => $by, 'kind' => $kind, 'source' => 'checker_1', 'ref' => (string) $o->id,
                    'created_at' => $day->copy()->setTime(8 + $n % 9, 10 * $i + $n % 7)->toDateTimeString()]);
            }
        }
        // The same order under another ref string, two events at one finish time, and events the report leaves out.
        DB::table('staff_events')->insert(['user_id' => $users['likha'][0], 'kind' => 'checker.validate', 'source' => 'checker_1', 'ref' => '0' . $orders[3]->id, 'created_at' => '2026-12-03 23:59:00']);
        DB::table('staff_events')->insert(['user_id' => $users['likha'][1], 'kind' => 'checker.edit', 'source' => 'checker_1', 'ref' => (string) $orders[4]->id, 'created_at' => '2026-12-03 23:59:00']);
        DB::table('staff_events')->insert(['user_id' => $users['likha'][0], 'kind' => 'checker.validate', 'source' => 'other', 'ref' => (string) $orders[0]->id, 'created_at' => '2026-12-01 09:00:00']);
        DB::table('staff_events')->insert(['user_id' => $users['likha'][1], 'kind' => 'login', 'source' => null, 'ref' => null, 'created_at' => '2026-11-20 09:00:00']);
        DB::table('staff_events')->insert(['user_id' => $users['incepxion'][0], 'kind' => 'login', 'source' => null, 'ref' => null, 'created_at' => '2026-11-28 09:00:00']);

        $finishers = 0;
        foreach ([['2026-11-26', '2026-12-09'], ['2026-12-02', '2026-12-04'], ['2026-12-08', '2026-12-08']] as [$f, $t]) {
            [$from, $to] = [Carbon::parse($f), Carbon::parse($t)];
            foreach (['likha', 'incepxion'] as $co) {
                foreach (self::TEAMS as $team) {
                    $base = Company::as($co, fn () => BaseEncodingTimetableReport::build($from->copy(), $to->copy(), $team));
                    $now = Company::as($co, fn () => EncodingTimetableReport::build($from->copy(), $to->copy(), $team));
                    $this->assertSame(self::norm($base), self::norm($now), "$co $f $t " . json_encode($team));
                    $finishers += count(array_filter($now['rows'], fn ($r) => ($r['encoding']['finisher'] ?? null) !== null));
                }
            }
        }
        $this->assertGreaterThan(0, $finishers);
    }

    public function test_S_409_1_idle_summary_serves_the_warm_copy_of_the_same_read(): void
    {
        foreach ([['Shop L', 'likha'], ['Shop I', 'incepxion']] as $i => [$page, $co]) {
            $this->macro($page, ['ITEM_NAME' => 'Soap', 'ts_date' => '2026-12-08', 'TIMESTAMP' => '10:00 08-12-2026', 'STATUS' => 'PROCEED',
                'status_logs' => "2026-12-09 09:00:00|Ana$i|PROCEED\n2026-12-09 09:04:00|Ana$i|ODZ\n2026-12-10 10:00:00|Ben$i|PROCEED"]);
            $this->macro($page, ['ITEM_NAME' => 'Lotion', 'ts_date' => '2026-12-10', 'TIMESTAMP' => '10:00 10-12-2026', 'STATUS' => 'PROCEED',
                'status_logs' => "[2026-12-10 11:00:00] Ana$i changed STATUS: x\n2026-11-01 09:00:00|Old|PROCEED"]);
        }
        $read = new Checker1IdleSummaryRead();
        // As the site host of each company answers its reads (the company of the request).
        $at = fn (string $co, array $p, $viewer) => Company::as($co, fn () => $read->read($p, $viewer));
        foreach (['likha', 'incepxion'] as $co) {
            $viewer = $this->user($co);
            $live = $at($co, [], $viewer);
            $this->assertNull($live['copy_built_at'], 'no copy yet: read live');
            $this->assertNotEmpty($live['users'], $co);

            $this->assertSame(0, Artisan::call('checker1:idle-warm', $co === 'likha' ? [] : ['--company' => $co]));
            $this->assertStringContainsString('Built the Checker 1 idle summary', Artisan::output());
            $copy = $at($co, [], $viewer);
            $this->assertSame('2026-12-10 12:00:00', $copy['copy_built_at']);
            unset($live['copy_built_at'], $copy['copy_built_at']);
            $this->assertSame(self::norm($live), self::norm($copy), $co);

            // The same days asked for by date are read live (a change since the copy shows there only).
            $explicit = $at($co, ['start' => '2026-12-04', 'end' => '2026-12-10'], $viewer);
            $this->assertNull($explicit['copy_built_at']);
            unset($explicit['copy_built_at']);
            $this->assertSame(self::norm($live), self::norm($explicit), "$co explicit");
        }
        // A new log after the copy: the default range shows the copy, a range by date the live rows.
        $this->macro('Shop L', ['ITEM_NAME' => 'Fan', 'ts_date' => '2026-12-10', 'TIMESTAMP' => '11:00 10-12-2026', 'STATUS' => 'PROCEED',
            'status_logs' => '2026-12-10 11:30:00|Newcomer|PROCEED']);
        $viewer = $this->user('likha');
        $this->assertNotContains('Newcomer', $at('likha', [], $viewer)['users']);
        $this->assertContains('Newcomer', $at('likha', ['start' => '2026-12-04', 'end' => '2026-12-10'], $viewer)['users']);
        // Another day (the copy is of yesterday's range): live again.
        Carbon::setTestNow(Carbon::parse('2026-12-11 00:05:00', 'Asia/Manila'));
        $next = $at('likha', [], $viewer);
        $this->assertNull($next['copy_built_at']);
        $this->assertContains('Newcomer', $next['users']);
    }

    // ---- S-409.2: the statements ----------------------------------------------------------------------------------------

    public function test_S_409_2_rts_sends_one_statement_through_the_host_index(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $sql = self::reads($this->statements(fn () => Company::as($co, fn () => (new RtsReport())->build('2026-11-01', '2026-12-10'))), 'from_jnts');
            $this->assertCount(1, $sql, "$co without the index: one statement (397: three)");
            $this->assertStringContainsString('indexed by idx_from_jnts_rts_cover', $sql[0]);
        }
        $this->laterMigration(self::RTS_MIGRATION)->up();
        foreach (['likha' => 2, 'incepxion' => 1] as $co => $parts) {
            $log = $this->statements(fn () => Company::as($co, fn () => (new RtsReport())->build('2026-11-01', '2026-12-10')));
            $sql = self::reads($log, 'from_jnts');
            $this->assertCount(1, $sql, $co);
            $this->assertSame($parts, substr_count($sql[0], 'indexed by idx_from_jnts_rts_host'), $co . ': ' . $sql[0]);
            $this->assertSame($parts === 2 ? 1 : 0, substr_count($sql[0], 'union all'), $co);
            $this->assertStringNotContainsString('rts_reason', $sql[0]);
            // The plan: each part a range of the host index.
            $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $sql[0], $log[array_key_last(array_filter($log, fn ($l) => $l['query'] === $sql[0]))]['bindings']))->pluck('detail')->implode("\n");
            $this->assertSame($parts, preg_match_all('/SEARCH from_jnts USING (?:COVERING )?INDEX idx_from_jnts_rts_host \(host_default=\?/', $plan), $plan);
            $this->assertStringNotContainsString('SCAN from_jnts', $plan);
        }
        // The default company's own NULL / '' rows are one range of the index.
        $plan = collect(DB::select("EXPLAIN QUERY PLAN SELECT sender, item_name, cod, COUNT(*), SUM(rts_flags & 1) FROM from_jnts INDEXED BY idx_from_jnts_rts_host
            WHERE host_default = 1 AND submission_time BETWEEN '2026-11-01' AND '2026-12-10' GROUP BY sender, item_name, cod"))->pluck('detail')->implode("\n");
        // (SQLite computes the virtual rts_flags from the row; MySQL reads it from the index: the timing script's EXPLAIN.)
        $this->assertMatchesRegularExpression('/SEARCH from_jnts USING (?:COVERING )?INDEX idx_from_jnts_rts_host \(host_default=\? AND submission_time>\? AND submission_time<\?\)/', $plan);
    }

    public function test_S_409_2_hold_sends_one_order_statement_per_view(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            foreach (['item_name', 'item', 'page'] as $group) {
                $req = Request::create('/jnt/hold', 'GET', ['q' => '', 'date_range' => '2026-11-01 to 2026-12-10', 'group' => $group, 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10']);
                $sql = self::reads($this->statements(fn () => Company::as($co, fn () => (new HoldReport())->build($req))), 'macro_output');
                $this->assertCount(1, $sql, "$co $group: one pass (408: four)");
                $this->assertStringNotContainsString('or (not exists', $sql[0]);
            }
        }
    }

    public function test_S_409_2_hold_download_counts_once_and_lists_once(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            foreach ([[], ['PAGE' => 'Shop L']] as $f) {
                $req = Request::create('/jnt/hold/download', 'GET', ['date_range' => '2026-11-01 to 2026-12-10'] + $f);
                $sql = self::reads($this->statements(fn () => Company::as($co, fn () => (new HoldDownloadReport())->page($req, 1))), 'macro_output');
                $this->assertCount(2, $sql, "$co: the groups by page and the list page (397: count, pages, the paginator's count, the list)");
                $this->assertStringContainsString('group by "mo"."PAGE"', $sql[0]);
                foreach ($sql as $q) {
                    $this->assertStringNotContainsString('count(*) as aggregate', $q);
                    $this->assertStringNotContainsString('or (not exists', $q);
                }
            }
        }
    }

    public function test_S_409_2_supply_reads_the_orders_by_date_in_one_pass(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $viewer = $this->user($co);
            Company::as($co, fn () => (new SupplyReport())->warmItemDates());
            $req = Request::create('/jnt/supply');
            $orderReads = fn (array $log) => array_values(array_filter(self::reads($log, 'macro_output'),
                fn ($q) => !str_contains($q, 'AS page_label') && !str_starts_with($q, 'select max("ts_date")')));
            $base = $orderReads($this->statements(fn () => Company::as($co, fn () => (new BaseSupplyReport())->build($req, $viewer))));
            $now = $orderReads($this->statements(fn () => Company::as($co, fn () => (new SupplyReport())->build($req, $viewer))));
            $this->assertCount(count($base) - 4, $now, "$co: velocity, recent, previous, class and proceed in one pass\n" . implode("\n", $now));
            $holds = array_values(array_filter($now, fn ($q) => str_contains($q, '"from_jnts"')));
            $this->assertCount(1, $holds);
            $this->assertMatchesRegularExpression('/"mo"\."ts_date" >= \? and "mo"\."ts_date" <= \?/', $holds[0], 'the holds read has an upper bound');
        }
    }

    public function test_S_409_2_encoding_timetable_groups_the_events_by_order_first(): void
    {
        $id = (int) DB::table('macro_output')->where('ts_date', '2026-12-08')->value('id');
        foreach (['checker.validate', 'checker.edit'] as $i => $kind) {
            DB::table('staff_events')->insert(['user_id' => 1, 'kind' => $kind, 'source' => 'checker_1', 'ref' => (string) $id, 'created_at' => '2026-12-09 0' . ($i + 8) . ':00:00']);
        }
        foreach (['likha', 'incepxion'] as $co) {
            $sql = self::reads($this->statements(fn () => Company::as($co, fn () => EncodingTimetableReport::build(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-09')))), 'macro_output');
            $this->assertCount($co === 'likha' ? 2 : 1, $sql, $co . ': the groups (and the finishers when a day has encoding)');
            foreach ($sql as $q) {
                $this->assertStringNotContainsString('union all', $q, 'both company parts in one join');
                $this->assertStringContainsString('as "se" inner join "macro_output" as "mo"', $q);
            }
            $this->assertStringContainsString('group by "ref") as "se"', $sql[0]);
        }
    }

    public function test_S_409_2_stock_warm_sends_no_hold_read(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $log = $this->statements(fn () => Company::as($co, fn () => app(ItemStockService::class)->warmInputs()));
            foreach (array_column($log, 'query') as $q) {
                $this->assertDoesNotMatchRegularExpression('/left join "from_jnts".*"waybill_number" is null/s', $q, $q);
            }
            // A page call still reads the holds.
            $page = array_column($this->statements(fn () => Company::as($co, fn () => app(ItemStockService::class)->build('2026-11-01', '2026-12-10', false))), 'query');
            $this->assertNotEmpty(preg_grep('/left join "from_jnts".*"waybill_number" is null/s', $page));
        }
    }

    // ---- S-409.3: limits, the later index, the schedule, the supply build lock -------------------------------------------

    public function test_S_409_3_the_read_limits(): void
    {
        $idle = new Checker1IdleSummaryRead();
        $this->assertInstanceOf(PageReadLimits::class, $idle);
        $this->assertSame([12000, 2000], [$idle->limitMs(), $idle->maxRows()], 'raised from the 4 s default');
        $this->assertSame([8000, 8000, 8000, 15000, 12000], [(new RtsRead())->limitMs(), (new HoldRead())->limitMs(), (new HoldDownloadRead())->limitMs(),
            (new SupplyRead())->limitMs(), (new EncodingTimetableRead())->limitMs()], 'unchanged');
    }

    public function test_S_409_3_the_host_index_migration_up_down_and_rerun(): void
    {
        $migrator = app('migrator');
        $this->assertArrayNotHasKey(self::RTS_MIGRATION, $migrator->getMigrationFiles([database_path('migrations')]), 'a plain migrate does not run it');
        $m = $this->laterMigration(self::RTS_MIGRATION);
        $has = fn () => collect(Schema::getIndexes('from_jnts'))->firstWhere('name', RtsReport::HOST_INDEX);

        $this->assertNull($has());
        $rows = DB::table('from_jnts')->count();
        $m->up();
        $this->assertSame(['host_default', 'submission_time', 'sender', 'item_name', 'cod', 'rts_flags'], $has()['columns']);
        $this->assertSame($rows, DB::table('from_jnts')->count());
        $flags = DB::table('from_jnts')->whereIn('waybill_number', ['Y1', 'Y4', 'Y5', 'Y6'])->orderBy('waybill_number')->pluck('host_default', 'waybill_number')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(['Y1' => 0, 'Y4' => 1, 'Y5' => 0, 'Y6' => 1], $flags, "incepxion 0, '' 1, the default's token 0, NULL 1");
        $m->up(); // rerun: skipped
        $this->assertCount(1, array_filter(Schema::getIndexes('from_jnts'), fn ($i) => $i['name'] === RtsReport::HOST_INDEX));
        $m->down();
        $this->assertNull($has());
        $this->assertFalse(Schema::hasColumn('from_jnts', 'host_default'));
        $m->down(); // nothing to drop
        $m->up();
        $this->assertNotNull($has());
        $this->assertStringEndsWith('ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $this->assertStringContainsString('(`host_default`, `submission_time`, `sender`, `item_name`, `cod`, `rts_flags`)', $m->createSql());
        $this->assertStringContainsString("VIRTUAL", $m->addColumnSql());
    }

    public function test_S_409_3_the_idle_summary_warm_is_scheduled_every_ten_minutes_and_skips_while_a_build_runs(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'checker1:idle-warm'));
        $this->assertNotEmpty($events);
        foreach ($events as $e) $this->assertSame('2-59/10 * * * *', $e->expression);

        $lock = Cache::lock(Checker1IdleSummaryRead::warmKey() . ':lock', 60);
        $this->assertTrue($lock->get());
        $this->assertSame(0, Artisan::call('checker1:idle-warm'));
        $this->assertStringContainsString('Skipped', Artisan::output());
        $lock->release();
        $this->assertNull(Cache::get(Checker1IdleSummaryRead::warmKey()));
    }

    public function test_S_409_3_supply_builds_one_at_a_time_on_the_server(): void
    {
        $lk = Company::as('likha', fn () => SupplyReport::itemDatesKey());
        $ix = Company::as('incepxion', fn () => SupplyReport::itemDatesKey());
        $this->assertNotSame($lk, $ix);

        // Another company's build holds the server's build lock: the warm job waits for it, then (still held) is busy.
        $all = Cache::lock(SupplyReport::ITEM_DATES_BUILD_LOCK, 60);
        $this->assertTrue($all->get());
        $t = microtime(true);
        $r = Company::as('incepxion', fn () => (new SupplyReport())->warmItemDates(0.5));
        $this->assertTrue($r['busy']);
        $this->assertGreaterThanOrEqual(0.4, microtime(true) - $t, 'it waited');
        $this->assertNull(Cache::get($ix), 'nothing built beside the other build');
        $this->assertTrue(Cache::lock($ix . ':lock', 1)->get(), "the company's own lock is let go");
        Cache::lock($ix . ':lock')->forceRelease();
        $all->release();

        // Free: it builds.
        $r = Company::as('incepxion', fn () => (new SupplyReport())->warmItemDates(0.5));
        $this->assertFalse($r['busy']);
        $this->assertIsArray(Cache::get($ix));

        // The same company's build running: busy at once, without waiting.
        $own = Cache::lock($lk . ':lock', 60);
        $this->assertTrue($own->get());
        $t = microtime(true);
        $this->assertTrue(Company::as('likha', fn () => (new SupplyReport())->warmItemDates(5))['busy']);
        $this->assertLessThan(1, microtime(true) - $t);
        $own->release();

        // A page with its company's copy there reads it while another build holds the server's lock.
        $this->assertTrue($all->get());
        $viewer = $this->user('incepxion');
        $t = microtime(true);
        $page = Company::as('incepxion', fn () => (new SupplyReport())->build(Request::create('/jnt/supply'), $viewer));
        $this->assertLessThan(5, microtime(true) - $t);
        $this->assertSame('2026-12-10 12:00', $page['itemDatesBuiltAt']);
        $all->release();

        // The two warm entries of the schedule are on the same minute; the build lock is what keeps them apart.
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'supply:warm'));
        foreach ($events as $e) $this->assertSame('25 */2 * * *', $e->expression);
    }
}

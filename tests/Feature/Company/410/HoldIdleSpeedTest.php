<?php

namespace Tests\Feature\Company\S410;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';
require_once dirname(__DIR__, 2) . '/SiteReads/Shipping397/ShippingFixture.php';
require_once dirname(__DIR__, 2) . '/SiteReads/Shipping397/SignsPageReads.php';
foreach (['BaseHoldReport', 'BaseChecker1IdleSummaryRead'] as $base) {
    require_once __DIR__ . '/base/' . $base . '.php';
}

use App\Services\Checker1\Checker1IdleSummary;
use App\Services\Jnt\HoldCoverIndex;
use App\Services\Jnt\HoldReport;
use App\Services\SiteReads\Pages\Checker1\Checker1IdleSummaryRead;
use App\Support\Company;
use App\Support\IndexHint;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S410\Base\BaseChecker1IdleSummaryRead;
use Tests\Feature\Company\S410\Base\BaseHoldReport;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;
use Tests\Feature\SiteReads\Shipping397\ShippingFixture;
use Tests\Feature\SiteReads\Shipping397\SignsPageReads;

/**
 * Spec 410: hold and the Checker 1 idle summary's live read give the same numbers as on d3abd4b1 and send the new
 * statements.
 *
 * The dataset of spec 409's test (both companies: the 397 shipping rows, orders whose macro_output_pages row decides
 * the company, a shared channel, a page of no company, an empty page, an order without ts_date, J&T rows of every
 * host_scope form), plus J&T rows twice for one waybill and blank waybills for hold, and status logs for the idle
 * summary: both log formats, several people, logs outside the range, orders older than the window, orders in the window
 * with a low id, orders of the other company on the same pages. Each read runs as on d3abd4b1 (tests/Feature/Company/410/
 * base, the classes of then renamed) and as now, for each company, teams and several filters; the results must be equal
 * as JSON (S-410.1). S-410.2: the statements. S-410.3: the later index migration.
 */
class HoldIdleSpeedTest extends SliceCTestCase
{
    use ShippingFixture;
    use SignsPageReads;

    private const TEAMS = [null, ['Shop L'], ['TELE 1', 'Shop I'], []];

    private const COVER_MIGRATION = '2026_12_17_410000_add_hold_cover_index_to_macro_output';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeNow(); // 2026-12-10 12:00 Manila
        $this->seedShipping(true);
        $this->moreOrders();
        $this->moreJnt();
        $this->statusLogs();
        Cache::flush();
        IndexHint::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        IndexHint::flush();
        parent::tearDown();
    }

    /** Spec 409's extra orders (S409\SiteReadSpeedTest::moreOrders), and a waybill with two J&T rows. */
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
        // Spec 410: a waybill with two J&T rows (the old LEFT JOIN gave its order two rows), recent ones, blank waybills.
        $add('Shop L', 'Soap', '2026-12-08', 'DUP1', 'likha');
        $add('Shop I', 'Secret Item', '2026-12-08', 'DUP2', 'incepxion');
        $add('Shop L', 'Lotion', '2026-12-09', '   ', 'likha');
        $add('Shop I', 'Soap', '2026-12-09', null, 'incepxion');
        $add('Shop L2', 'Fan', '2026-12-07', 'NOJT1');
        DB::table('from_jnts')->insert(['waybill_number' => 'T2', 'sender' => 'Sender I', 'item_name' => 'Soap', 'status' => 'Delivered',
            'cod' => '350', 'submission_time' => '2026-12-04 10:00:00', 'receiver' => 'Buyer', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['DUP1', 'DUP1', 'DUP2', 'DUP2', 'DUP2'] as $i => $wb) {
            DB::table('from_jnts')->insert(['waybill_number' => $wb, 'sender' => 'Sender L', 'item_name' => 'Soap', 'status' => $i % 2 ? 'Delivered' : 'In Transit',
                'cod' => '350', 'submission_time' => '2026-12-09 10:00:00', 'receiver' => 'Buyer', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Spec 409's J&T rows of every host_scope form. */
    private function moreJnt(): void
    {
        $rows = [
            ['Sender I', 'Y1', 'Secret Item', '999', 'Delivered', 'incepxion', '2026-12-05 10:00:00'],
            ['Sender L', 'Y4', 'Soap', '350', 'Delivered', '', '2026-12-04 11:00:00'],
            ['Sender L', 'Y5', 'Soap', '350', 'Returned', 'likha', '2026-12-04 12:00:00'],
            ['Sender L', 'Y6', null, null, 'In Transit', null, '2026-12-05 12:00:00'],
            ['Sender L2', 'Y9', 'Fan', '899', 'Problematic', 'incepxion', '2026-12-06 14:00:00'],
        ];
        foreach ($rows as [$sender, $wb, $item, $cod, $status, $host, $at]) {
            $this->putRow('from_jnts', ['waybill_number' => $wb, 'sender' => $sender, 'item_name' => $item, 'cod' => $cod, 'status' => $status,
                'submission_time' => $at, 'receiver' => 'Buyer', 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Status logs for the idle summary. The orders of the fixtures above get logs too (they have low ids and dates in
     * the window); more orders of both companies, interleaved, on several days of October to December.
     */
    private function statusLogs(): void
    {
        $people = ['Ana', 'ben', 'Carla 2', 'Carla 10', 'Dino'];
        $ids = DB::table('macro_output')->orderBy('id')->pluck('id')->all();
        foreach ($ids as $n => $id) {
            $day = Carbon::parse('2026-11-01')->addDays(($n * 3) % 40);
            DB::table('macro_output')->where('id', $id)->update(['status_logs' => $n % 7 === 6 ? null : (
                $day->copy()->setTime(9, $n % 60)->format('Y-m-d H:i:s') . '|' . $people[$n % 5] . "|PROCEED\n"
                . '[' . $day->copy()->setTime(10, ($n * 7) % 60)->format('Y-m-d H:i:s') . '] ' . $people[($n + 2) % 5] . " changed STATUS: x\n"
                . $day->copy()->addDays(2)->setTime(11, 5)->format('Y-m-d H:i:s') . '|' . $people[($n + 1) % 5] . '|ODZ')]);
        }
        $pages = ['Shop L', 'Shop I', 'Shop L2', 'TELE 1', 'shop l ', 'Old Page'];
        for ($n = 0; $n < 90; $n++) {
            $page = $pages[$n % count($pages)];
            $day = Carbon::parse('2026-10-01')->addDays($n);                          // 2026-10-01 .. 2026-12-29
            $logDay = $day->copy()->addDays($n % 4);
            $id = $this->macro($page, ['ITEM_NAME' => 'Item ' . ($n % 4), 'ts_date' => $day->toDateString(), 'TIMESTAMP' => '09:00 ' . $day->format('d-m-Y'),
                'STATUS' => 'PROCEED', 'status_logs' => $n % 11 === 10 ? '' : (
                    $logDay->copy()->setTime(8 + $n % 9, $n % 60, $n % 3)->format('Y-m-d H:i:s') . '|' . $people[$n % 5] . "|PROCEED\r\n"
                    . $logDay->copy()->setTime(8 + $n % 9, $n % 60, $n % 3)->format('Y-m-d H:i:s') . '|' . $people[$n % 5] . "|PROCEED\n"   // a double click
                    . $logDay->copy()->setTime(15, 30)->format('Y-m-d H:i:s') . '|' . $people[($n + 3) % 5] . "|CANNOT PROCEED\nnot a log line")]);
            if ($n % 5 === 0) $this->stamp($id, $n % 2 ? 'likha' : 'incepxion');   // some orders the other company's by their row
        }
        // An order with a high id but an old ts_date (left out by the window) whose log is in every range.
        $this->macro('Shop L', ['ITEM_NAME' => 'Late', 'ts_date' => '2026-06-01', 'TIMESTAMP' => '09:00 01-06-2026', 'STATUS' => 'PROCEED',
            'status_logs' => "2026-12-09 09:00:00|Late Person|PROCEED"]);
    }

    /** Collections and objects as plain arrays (exact order kept: the comparison is of the JSON shown). */
    private static function asJson(mixed $v): string
    {
        return json_encode(self::plain($v), JSON_PRESERVE_ZERO_FRACTION);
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

    /** The idle read's rows of a range for a team (the class's collectRange, as its read calls it). */
    private static function collect(string $class, ?string $start, ?string $end, ?array $team): array
    {
        [$s, $e] = Checker1IdleSummary::range($start, $end);

        return (new \ReflectionMethod($class, 'collectRange'))->invoke(null, $s, $e, $team, 12000);
    }

    /** @return list<string> the statements of $log that read $table (schema lookups left out) */
    private static function reads(array $log, string $table): array
    {
        return array_values(array_filter($log, fn ($q) => str_contains($q, '"' . $table . '"')
            && !str_contains($q, 'sqlite_master') && !str_contains($q, 'pragma')));
    }

    // ---- S-410.1: the same numbers --------------------------------------------------------------------------------------

    public function test_S_410_1_hold_gives_the_base_numbers_for_each_company_team_and_view(): void
    {
        $views = [
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10'],
            ['group' => 'item', 'per_date' => '1', 'lookback_days' => '5', 'as_of_date' => '2026-12-10'],
            ['group' => 'page', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-09'],
            ['group' => 'page', 'per_date' => '0', 'lookback_days' => '3', 'as_of_date' => '2026-12-09'],
            ['group' => 'item', 'per_date' => '0', 'lookback_days' => '3', 'as_of_date' => '2026-12-10'],
            ['group' => 'item_name', 'per_date' => '0', 'lookback_days' => '7', 'as_of_date' => '2026-12-10', 'q' => 'soap', 'include_blank' => '1'],
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'include_blank' => '1'],
            ['group' => 'page', 'per_date' => '1', 'lookback_days' => '4', 'as_of_date' => '2026-12-10', 'include_blank' => '1'],
            ['group' => 'item', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'q' => 'DUP'],
            // The "within N days" window outside the range (its own statement), a range of one day, no range at all.
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'date_range' => '2026-11-01 to 2026-11-30'],
            ['group' => 'page', 'per_date' => '1', 'lookback_days' => '2', 'as_of_date' => '2026-12-08', 'date_range' => '2026-12-07 to 2026-12-07'],
            ['group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => '2026-12-10', 'date_range' => ''],
        ];
        $holds = [];
        foreach (['without the index', 'with the index'] as $pass) {
            if ($pass === 'with the index') $this->laterMigration(self::COVER_MIGRATION)->up();
            foreach (['likha', 'incepxion'] as $co) {
                foreach (self::TEAMS as $team) {
                    foreach ($views as $v) {
                        $req = Request::create('/jnt/hold', 'GET', $v + ['q' => '', 'date_range' => '2026-11-01 to 2026-12-10']);
                        $base = Company::as($co, fn () => (new BaseHoldReport())->forTeam($team)->build($req));
                        $now = Company::as($co, fn () => (new HoldReport())->forTeam($team)->build($req));
                        $this->assertSame(self::asJson($base), self::asJson($now), "$pass $co " . json_encode($team) . ' ' . json_encode($v));
                        $holds[$co][] = $base['holdsCount'];
                    }
                }
            }
        }
        $this->assertGreaterThan(2, max($holds['likha']));
        $this->assertGreaterThan(1, max($holds['incepxion']));
    }

    public function test_S_410_1_idle_summary_live_gives_the_base_answer_for_each_company_range_and_team(): void
    {
        $ranges = [[null, null], ['2026-12-04', '2026-12-10'], ['2026-11-10', '2026-12-10'], ['2026-12-10', '2026-11-10'],
            ['2026-10-02', '2026-10-08'], ['2026-11-30', '2026-11-30'], ['2027-01-01', '2027-01-03']];
        $people = [];
        foreach (['likha', 'incepxion'] as $co) {
            $viewer = $this->user($co);
            foreach ($ranges as [$s, $e]) {
                $p = $s === null ? [] : ['start' => $s, 'end' => $e];
                Cache::flush(); // no warm copy: both read live
                $base = Company::as($co, fn () => (new BaseChecker1IdleSummaryRead())->read($p, $viewer));
                $now = Company::as($co, fn () => (new Checker1IdleSummaryRead())->read($p, $viewer));
                $this->assertSame(self::asJson($base), self::asJson($now), "$co " . json_encode($p));
                $people[$co][] = count($base['users']);
                foreach (self::TEAMS as $team) {
                    $b = Company::as($co, fn () => self::collect(BaseChecker1IdleSummaryRead::class, $s, $e, $team));
                    $n = Company::as($co, fn () => self::collect(Checker1IdleSummaryRead::class, $s, $e, $team));
                    $this->assertSame(self::asJson($b), self::asJson($n), "$co " . json_encode($p) . ' ' . json_encode($team));
                }
            }
            // The warm build: the same rows as before.
            Cache::flush();
            $b = Company::as($co, fn () => BaseChecker1IdleSummaryRead::warm());
            $bCopy = Company::as($co, fn () => Cache::get(Checker1IdleSummaryRead::warmKey()));
            Cache::flush();
            $n = Company::as($co, fn () => Checker1IdleSummaryRead::warm());
            $nCopy = Company::as($co, fn () => Cache::get(Checker1IdleSummaryRead::warmKey()));
            $this->assertSame([$b['ok'], $b['rows']], [$n['ok'], $n['rows']], "$co warm");
            $this->assertSame(self::asJson($bCopy['data']), self::asJson($nCopy['data']), "$co warm copy");
        }
        $this->assertGreaterThan(3, max($people['likha']));
        $this->assertGreaterThan(3, max($people['incepxion']));
    }

    public function test_S_410_1_idle_summary_keeps_the_row_cap_and_its_flag(): void
    {
        $dates = Checker1IdleSummary::dates(...Checker1IdleSummary::range('2026-12-04', '2026-12-10'));
        $count = fn () => Company::as('likha', fn () => Checker1IdleSummary::rowsQuery($dates)
            ->whereBetween('ts_date', ['2026-11-03 00:00:00', '2026-12-10 23:59:59'])->count());
        // Rows of the other company between them, so the cap's rows are not one id run.
        $rows = [];
        for ($i = 0; $i < Checker1IdleSummaryRead::MAX_ROWS + 6000; $i++) {
            $rows[] = ['PAGE' => $i % 9 === 0 ? 'Shop I' : 'Shop L', 'ITEM_NAME' => 'Bulk', 'ts_date' => '2026-12-0' . (1 + $i % 9),
                'TIMESTAMP' => '09:00 0' . (1 + $i % 9) . '-12-2026', 'STATUS' => 'PROCEED',
                'status_logs' => '2026-12-0' . (4 + $i % 6) . ' ' . sprintf('%02d:%02d:%02d', 8 + $i % 10, $i % 60, intdiv($i, 60) % 60) . '|Bulk ' . ($i % 13) . '|PROCEED'];
            if (count($rows) === 500) {
                DB::table('macro_output')->insert($rows);
                $rows = [];
            }
        }
        if ($rows) DB::table('macro_output')->insert($rows);
        $this->assertGreaterThan(Checker1IdleSummaryRead::MAX_ROWS, $count());

        $check = function (bool $capped) {
            $b = Company::as('likha', fn () => self::collect(BaseChecker1IdleSummaryRead::class, '2026-12-04', '2026-12-10', null));
            $n = Company::as('likha', fn () => self::collect(Checker1IdleSummaryRead::class, '2026-12-04', '2026-12-10', null));
            $this->assertSame($capped, $b['capped']);
            $this->assertSame(self::asJson($b), self::asJson($n));
            $team = Company::as('likha', fn () => self::collect(Checker1IdleSummaryRead::class, '2026-12-04', '2026-12-10', ['Shop L']));
            $this->assertSame(self::asJson(Company::as('likha', fn () => self::collect(BaseChecker1IdleSummaryRead::class, '2026-12-04', '2026-12-10', ['Shop L']))), self::asJson($team));
        };
        $check(true);
        // Exactly MAX_ROWS rows: capped (before: the last full page reached the cap); one fewer: not capped.
        $extra = $count() - Checker1IdleSummaryRead::MAX_ROWS;
        $last = fn (int $n) => Company::as('likha', fn () => Checker1IdleSummary::rowsQuery($dates)
            ->whereBetween('ts_date', ['2026-11-03 00:00:00', '2026-12-10 23:59:59'])->orderByDesc('id')->limit($n)->pluck('id')->all());
        DB::table('macro_output')->whereIn('id', $last($extra))->delete();
        $this->assertSame(Checker1IdleSummaryRead::MAX_ROWS, $count());
        $check(true);
        DB::table('macro_output')->whereIn('id', $last(1))->delete();
        $check(false);
    }

    // ---- S-410.2: the statements ----------------------------------------------------------------------------------------

    public function test_S_410_2_hold_tests_the_jnt_rows_per_order_without_joining_them(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            foreach ([['group' => 'item_name', 'per_date' => '1'], ['group' => 'page', 'include_blank' => '1']] as $v) {
                $req = Request::create('/jnt/hold', 'GET', $v + ['q' => '', 'date_range' => '2026-11-01 to 2026-12-10', 'lookback_days' => '3', 'as_of_date' => '2026-12-10']);
                $sql = self::reads($this->sqlOf(fn () => Company::as($co, fn () => (new HoldReport())->build($req))), 'macro_output');
                $this->assertCount(1, $sql, "$co: one pass");
                $this->assertStringNotContainsString('join "from_jnts"', $sql[0]);
                $this->assertStringContainsString('EXISTS (SELECT 1 FROM from_jnts fj WHERE fj.waybill_number = mo.`waybill`)', $sql[0]);
                $this->assertSame(1, substr_count($sql[0], 'EXISTS (SELECT 1 FROM from_jnts'), 'the J&T test once per order');
                $this->assertStringNotContainsStringIgnoringCase('count(distinct', $sql[0]);
                $this->assertMatchesRegularExpression('/group by (.+) order by \1$/', $sql[0]);
                $this->assertStringNotContainsString('force index', $sql[0], 'no index hint off MySQL');
            }
        }
    }

    public function test_S_410_2_idle_summary_reads_the_window_ids_then_the_rows_by_id(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            foreach ([null, ['Shop L', 'TELE 1']] as $team) {
                $log = $this->sqlOf(fn () => Company::as($co, fn () => self::collect(Checker1IdleSummaryRead::class, '2026-12-04', '2026-12-10', $team)));
                $sql = self::reads($log, 'macro_output');
                $this->assertGreaterThanOrEqual(2, count($sql), $co);
                $this->assertStringStartsWith('select "id" from "macro_output" where', $sql[0]);
                $this->assertStringContainsString('"ts_date" between ? and ?', $sql[0]);
                $this->assertStringNotContainsString('status_logs', $sql[0], 'the ids only, from the index');
                if ($team !== null) $this->assertStringContainsString('LOWER(TRIM(COALESCE(PAGE,\'\'))) in', $sql[0]);
                foreach (array_slice($sql, 1) as $q) {
                    $this->assertStringContainsString('"id" in (', $q);
                    $this->assertStringContainsString('"status_logs" LIKE ?', $q);
                    $this->assertStringNotContainsString('limit', $q, 'no id walk');
                    $this->assertStringNotContainsString('"id" > ?', $q);
                }
                $ids = Company::as($co, fn () => (new \ReflectionMethod(Checker1IdleSummaryRead::class, 'candidateIds'))
                    ->invoke(null, '2026-11-03 00:00:00', '2026-12-10 23:59:59', $team, 12000));
                $this->assertSame((int) ceil(count($ids) / Checker1IdleSummaryRead::ID_CHUNK), count($sql) - 1);
                $sorted = $ids;
                sort($sorted);
                $this->assertSame($sorted, $ids);
            }
        }
    }

    // ---- S-410.3: the later index -----------------------------------------------------------------------------------------

    public function test_S_410_3_the_hold_cover_index_migration_up_down_and_rerun(): void
    {
        $migrator = app('migrator');
        $this->assertArrayNotHasKey(self::COVER_MIGRATION, $migrator->getMigrationFiles([database_path('migrations')]), 'a plain migrate does not run it');
        $m = $this->laterMigration(self::COVER_MIGRATION);
        $has = fn () => collect(Schema::getIndexes('macro_output'))->firstWhere('name', HoldCoverIndex::NAME);

        $this->assertNull($has());
        $rows = DB::table('macro_output')->count();
        $m->up();
        $this->assertSame(['ts_date', 'PAGE', 'ITEM_NAME', 'waybill', 'TIMESTAMP'], $has()['columns']);
        $this->assertSame($rows, DB::table('macro_output')->count());
        $m->up(); // rerun: skipped
        $this->assertCount(1, array_filter(Schema::getIndexes('macro_output'), fn ($i) => $i['name'] === HoldCoverIndex::NAME));
        $m->down();
        $this->assertNull($has());
        $m->down(); // nothing to drop
        $m->up();
        $this->assertNotNull($has());
        $this->assertSame('CREATE INDEX `idx_macro_output_hold_cover` ON `macro_output` (`ts_date`, `PAGE`, `ITEM_NAME`, `waybill`, `TIMESTAMP`) ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        // Off MySQL no hint is sent, with or without the index.
        $this->assertFalse(IndexHint::exists('macro_output', HoldCoverIndex::NAME));
    }
}

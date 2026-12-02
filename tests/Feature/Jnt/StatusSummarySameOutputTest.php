<?php

namespace Tests\Feature\Jnt;

use App\Http\Controllers\FromJntController;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Tests\Feature\Jnt\Legacy\StatusSummaryBefore350;
use Tests\TestCase;

/**
 * Spec 350: /jnt/status-summary and its two details endpoints give exactly what they gave before (the copy of the
 * base code in Legacy\StatusSummaryBefore350 is the standard): the same view data, key order and types included, and
 * the same HTML, for many dates and data shapes. Also the id range of S-350.2 and the inputs of S-350.5.
 */
class StatusSummarySameOutputTest extends TestCase
{
    private const DATE = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('from_jnts', function (Blueprint $t) {
            $t->id();
            // No index on submission_time here: MySQL reads the details query of the base by scanning the table in id order
            // (EXPLAIN on live-sized data, see the 350 result), and SQLite would otherwise list it in submission_time order.
            $t->dateTime('submission_time')->nullable();
            $t->string('waybill_number')->nullable()->index();
            foreach (['receiver', 'receiver_cellphone', 'sender', 'item_name', 'cod', 'remarks', 'province', 'city', 'barangay', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('signingtime')->nullable()->index();
            $t->longText('status_logs')->nullable();
            $t->text('address')->nullable();
            $t->timestamps();
            $t->index(['signingtime', 'status']);
            $t->index(['sender', 'item_name']);
        });
        $this->macroTable(false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** macro_output as the migrations leave it (`waybill`, not looked up), or with a jnt_mailno column the page does look up. */
    private function macroTable(bool $withMailno): void
    {
        Schema::dropIfExists('macro_output');
        Schema::create('macro_output', function (Blueprint $t) use ($withMailno) {
            $t->id();
            $t->string('PROVINCE')->nullable();
            $t->string('waybill')->nullable()->index();
            if ($withMailno) $t->string('jnt_mailno')->nullable()->index();
        });
    }

    // ---------------------------------------------------------------- helpers

    private function log(string $at, ?string $to, ?string $from = null): array
    {
        return ['batch_at' => $at, 'upload_log_id' => 1, 'from' => $from, 'to' => $to];
    }

    private static int $wb = 0;

    /** One from_jnts row; logs may be an array (JSON-encoded here) or a raw string. */
    private function row(array|string $logs, array $over = []): int
    {
        $row = $over + [
            'submission_time' => self::DATE . ' 09:00:00',
            'waybill_number'  => 'JT' . str_pad((string) ++self::$wb, 9, '0', STR_PAD_LEFT),
            'sender'          => 'Shop A',
            'item_name'       => 'ITEM 1',
            'province'        => 'CAVITE',
            'status'          => null,
            'signingtime'     => null,
            'status_logs'     => is_string($logs) ? $logs : json_encode($logs),
        ];
        if (array_key_exists('status_logs', $over)) $row['status_logs'] = $over['status_logs'];
        return DB::table('from_jnts')->insertGetId($row);
    }

    private function seedGenerated(int $total = 4000, float $noise = 20.0, int $seed = 350): void
    {
        $f = new StatusSummaryFixture(['total' => $total, 'window_first' => (int) round($total * 0.8262), 'noise' => $noise, 'seed' => $seed,
                                       'old_start' => '2026-07-01 00:00:00']);
        $rows = [];
        for ($id = 1; $id <= $total; $id++) {
            $rows[] = $f->row($id);
            if (count($rows) === 200) { DB::table('from_jnts')->insert($rows); $rows = []; }
        }
        if ($rows) DB::table('from_jnts')->insert($rows);
    }

    /** Edge rows around self::DATE (S-350.4's list). */
    private function seedEdges(): void
    {
        $d = self::DATE;
        $prev = '2026-11-30';
        $next = '2026-12-02';
        // Out of order, with a duplicate entry.
        $this->row([$this->log("$d 15:00:00", 'Delivering', 'In Transit'), $this->log("$d 08:00:00", 'In Transit', 'Picked Up'),
                    $this->log("$d 08:00:00", 'In Transit', 'Picked Up'), $this->log("$prev 18:00:00", 'Picked Up')]);
        // The same waybill in two rows.
        $this->row([$this->log("$d 08:00:00", 'In Transit')], ['waybill_number' => 'JTDUP1', 'province' => 'CEBU']);
        $this->row([$this->log("$d 10:00:00", 'Delivering'), $this->log("$d 12:00:00", 'For Return')], ['waybill_number' => 'JTDUP1', 'province' => 'LEYTE']);
        // For Return before the date: Delivering and For Return on the date don't count.
        $this->row([$this->log("$prev 12:00:00", 'For Return'), $this->log("$d 08:00:00", 'Delivering'), $this->log("$d 12:00:00", 'For Return')]);
        // For Return on the date, first ever; Returned after it.
        $this->row([$this->log("$d 12:00:00", 'For Return', 'Delivering'), $this->log("$d 18:00:00", 'Returned', 'For Return')], ['sender' => 'Shop B']);
        // For Return after the date only.
        $this->row([$this->log("$d 10:00:00", 'Delivering'), $this->log("$next 10:00:00", 'For Return')], ['sender' => 'Shop B', 'item_name' => 'ITEM 2']);
        // Two For Return logs on the date at the same time, and two at different times.
        $this->row([$this->log("$d 12:00:00", 'RTS'), $this->log("$d 12:00:00", 'For Return')], ['item_name' => 'ITEM 3']);
        $this->row([$this->log("$d 14:00:00", 'for return'), $this->log("$d 11:00:00", 'FOR  RETURN')], ['item_name' => 'ITEM 3']);
        // Not For Return: "Returned", "Not for return", "Return to sender".
        $this->row([$this->log("$d 12:00:00", 'Returned'), $this->log("$d 13:00:00", 'Not for return'), $this->log("$d 14:00:00", 'Return to sender')]);
        // Delivering after an earlier For Return on the same day.
        $this->row([$this->log("$d 08:00:00", 'For Return'), $this->log("$d 16:00:00", 'Delivering')], ['sender' => 'Shop C']);
        // "Delivering to customer", "Out for delivery" (no "delivering"), transit spellings.
        $this->row([$this->log("$d 08:00:00", 'Delivering to customer'), $this->log("$d 09:00:00", 'Out for delivery'), $this->log("$d 10:00:00", 'IN TRANSIT')]);
        // For Return text the RTS loop's LIKE filter doesn't see (escaped), and one it sees only in another field.
        $this->row("[{\"batch_at\":\"$d 12:00:00\",\"to\":\"\\u0046or Return\"}]", ['item_name' => 'ITEM 4']);
        $this->row("[{\"batch_at\":\"$d 12:00:00\",\"to\":\"For\\nReturn\"}]", ['item_name' => 'ITEM 4']);
        $this->row([$this->log("$d 12:00:00", 'Delivering', 'RTS check')], ['item_name' => 'ITEM 4', 'remarks' => 'x']);
        $this->row([['batch_at' => "$d 12:00:00", 'to' => 'In Transit', 'note' => 'for return later']], ['item_name' => 'ITEM 4']);
        // Missing, empty and date-only batch_at; non-array entries; a batch_at that is a number.
        $this->row([['to' => 'In Transit'], $this->log('', 'Delivering'), $this->log($d, 'In Transit'), 'junk', 7, null,
                    ['batch_at' => 20261201, 'to' => 'In Transit'], $this->log("$d 07:00:00", 'In Transit')]);
        // Empty and invalid JSON, and JSON that isn't a list.
        foreach (['', '[]', '{}', 'null', '"x"', '{not json ' . $d, '[' . json_encode($this->log("$d 08:00:00", 'In Transit'))] as $bad) {
            $this->row($bad);
        }
        $this->row([], ['status_logs' => null]);
        // Blank waybills.
        $this->row([$this->log("$d 08:00:00", 'In Transit')], ['waybill_number' => '']);
        $this->row([$this->log("$d 08:00:00", 'For Return')], ['waybill_number' => '   ']);
        $this->row([$this->log("$d 08:00:00", 'In Transit')], ['waybill_number' => null]);
        // Odd provinces.
        foreach (['NCR', 'national capital region', 'Cebu.', 'davao_del_sur', 'Metro  Manila', '', null, 'Atlantis', ' iloilo '] as $i => $p) {
            $this->row([$this->log("$d 0" . ($i % 9) . ":30:00", 'In Transit')], ['province' => $p]);
        }
        // Window edges: exactly 60 days, end of day, a second outside each.
        $start = Carbon::parse($d)->subDays(60)->toDateString();
        foreach (["$start 00:00:00", "$d 23:59:59"] as $edge) {
            $this->row([$this->log("$d 08:00:00", 'In Transit'), $this->log("$d 12:00:00", 'For Return')], ['submission_time' => $edge, 'sender' => 'Edge']);
        }
        foreach ([Carbon::parse("$start 00:00:00")->subSecond()->toDateTimeString(), "$next 00:00:00"] as $out) {
            $this->row([$this->log("$d 08:00:00", 'In Transit'), $this->log("$d 12:00:00", 'For Return')], ['submission_time' => $out, 'sender' => 'Outside']);
        }
        $this->row([$this->log("$d 08:00:00", 'In Transit')], ['submission_time' => null]);
        // Numeric group names (PHP turns "123" into an int key).
        $this->row([$this->log("$d 12:00:00", 'For Return')], ['sender' => '007', 'item_name' => '123']);
        $this->row([$this->log("$d 12:00:00", 'For Return')], ['sender' => '7', 'item_name' => ' 123 ']);
        // Batch times that aren't Y-m-d H:i:s.
        $this->row([$this->log("{$d}T08:00:00", 'In Transit'), $this->log("$d 8:05", 'Delivering'), $this->log("$d 23:59:59", 'In Transit')]);
        // Delivered rows (signingtime on the date), incl. "Undelivered", outside the window, and on the next day.
        foreach ([["$d 00:00:00", 'Delivered'], ["$d 08:30:00", 'DELIVERED'], ["$d 12:00:00", 'Undelivered'], ["$d 23:59:59", 'Delivered'],
                  ["$next 00:00:00", 'Delivered'], ["$d 13:00:00", 'Returned']] as [$st, $s]) {
            $this->row([$this->log("$d 06:00:00", 'Delivering'), $this->log($st, $s)], ['status' => $s, 'signingtime' => $st, 'sender' => 'Shop D']);
        }
        $this->row([$this->log("$d 06:00:00", 'Delivering')], ['status' => 'Delivered', 'signingtime' => "$d 10:00:00", 'submission_time' => "$next 01:00:00"]);
        $this->row([$this->log("$d 06:00:00", 'Delivering')], ['status' => 'Delivered', 'signingtime' => "$d 10:00:00", 'sender' => '007', 'item_name' => '123']);
    }

    private function baseCtl(): StatusSummaryBefore350
    {
        return new StatusSummaryBefore350();
    }

    private function headCtl(): FromJntController
    {
        return app(FromJntController::class);
    }

    /** Runs one method on base and head and returns [base, head], each [view data or null, status, html]. */
    private function both(string $method, array $input): array
    {
        $out = [];
        foreach (['base' => $this->baseCtl(), 'head' => $this->headCtl()] as $who => $c) {
            $res = $c->{$method}(Request::create('/x', 'GET', $input));
            $out[$who] = $res instanceof View
                ? ['data' => $res->getData(), 'status' => 200, 'html' => $res->render()]
                : ['data' => null, 'status' => $res->getStatusCode(), 'html' => $res->getContent()];
        }
        return [$out['base'], $out['head']];
    }

    private function assertSameOutput(string $method, array $input): array
    {
        [$b, $h] = $this->both($method, $input);
        $label = $method . ' ' . json_encode($input);
        $this->assertSame($b['status'], $h['status'], "$label: status");
        $this->assertSame($b['data'], $h['data'], "$label: view data");
        $this->assertSame($b['html'], $h['html'], "$label: html");
        return $b;
    }

    /** The page in all three groupings (and an unknown one), then every details link the page shows. */
    private function assertSamePageAndDetails(string $date): array
    {
        $counts = ['batches' => 0, 'rts' => 0, 'details' => 0];
        foreach (['sender_item', 'sender', 'item', 'bogus'] as $mode) {
            $page = $this->assertSameOutput('statusSummary', ['date' => $date, 'rts_group' => $mode])['data'];
            if ($mode === 'sender_item') {
                foreach ($page['batches'] as $batch) {
                    $counts['batches']++;
                    foreach (['delivering', 'in_transit', 'for_return'] as $metric) {
                        $this->assertSameOutput('statusSummaryDetails', ['date' => $date, 'batch_at' => $batch['batch_at'], 'metric' => $metric]);
                        $counts['details']++;
                    }
                    $this->assertSameOutput('statusSummaryDetails', ['date' => $date, 'batch_at' => $batch['batch_at'], 'metric' => 'delivered',
                        'range_start' => $batch['range_start'], 'range_end' => $batch['range_end']]);
                    $counts['details']++;
                }
            }
            if ($mode === 'bogus') continue;
            foreach ($page['rtsRows'] as $r) {
                $counts['rts']++;
                foreach (['delivered', 'for_return'] as $metric) {
                    $in = ['date' => $date, 'rts_group' => $mode, 'metric' => $metric];
                    $in += $mode === 'sender_item' ? ['sender' => $r['sender'], 'item_name' => $r['item_name']] : ['grp' => $r['label']];
                    $this->assertSameOutput('statusSummaryRtsDetails', $in);
                    $counts['details']++;
                }
            }
        }
        return $counts;
    }

    // ---------------------------------------------------------------- S-350.4

    public function test_edge_rows_give_the_same_page_and_details(): void
    {
        $this->seedEdges();
        $c = $this->assertSamePageAndDetails(self::DATE);
        // The data really reaches every part: batches, RTS rows and both kinds of details.
        $this->assertGreaterThan(15, $c['batches']);
        $this->assertGreaterThan(8, $c['rts']);
        $page = $this->headCtl()->statusSummary(Request::create('/x', 'GET', ['date' => self::DATE]))->getData();
        $this->assertGreaterThan(0, $page['totals']['delivering']);
        $this->assertGreaterThan(0, $page['totals']['for_return']);
        $this->assertGreaterThan(0, $page['totals']['delivered']);
        $this->assertGreaterThan(0, $page['rtsTotals']['for_return']);
        $this->assertGreaterThan(0, $page['inTransitBreakdown']['luzon'] * $page['inTransitBreakdown']['visayas'] * $page['inTransitBreakdown']['mindanao']);
    }

    public function test_edge_rows_on_other_dates(): void
    {
        $this->seedEdges();
        foreach (['2026-11-30', '2026-12-02', '2026-10-02', '2026-10-01', '2026-01-15', '2027-02-01'] as $date) {
            $this->assertSamePageAndDetails($date);
        }
    }

    public function test_generated_rows_give_the_same_page_on_many_dates(): void
    {
        $this->seedGenerated();
        $seen = 0;
        foreach (['2026-12-01', '2026-11-30', '2026-11-29', '2026-11-24', '2026-11-15', '2026-11-01', '2026-10-15', '2026-10-03', '2026-10-02',
                  '2026-10-01', '2026-09-01', '2026-12-02', '2026-12-03'] as $date) {
            foreach (['sender_item', 'sender', 'item'] as $mode) {
                $b = $this->assertSameOutput('statusSummary', ['date' => $date, 'rts_group' => $mode]);
                $seen += count($b['data']['batches']) + count($b['data']['rtsRows']);
            }
        }
        $this->assertGreaterThan(100, $seen);
    }

    public function test_generated_rows_give_the_same_details(): void
    {
        $this->seedGenerated(2500, 20.0, 351);
        $c = $this->assertSamePageAndDetails(self::DATE);
        $this->assertGreaterThan(20, $c['details']);
        $c = $this->assertSamePageAndDetails('2026-11-28');
        $this->assertGreaterThan(20, $c['details']);
    }

    public function test_the_macro_province_lookup_gives_the_same_breakdown(): void
    {
        $this->macroTable(true);
        $this->seedGenerated(1500, 5.0, 352);
        $this->seedEdges();
        $wbs = DB::table('from_jnts')->whereNotNull('waybill_number')->pluck('waybill_number')->all();
        $provs = ['CEBU', 'Davao del Sur', 'NCR', '', null, 'Atlantis', 'LAGUNA'];
        foreach ($wbs as $i => $wb) {
            if ($i % 3 === 0) continue;   // a third has no macro row: the from_jnts province is used
            DB::table('macro_output')->insert(['jnt_mailno' => $i % 11 === 0 ? " $wb " : $wb, 'PROVINCE' => $provs[$i % count($provs)]]);
            if ($i % 5 === 0) DB::table('macro_output')->insert(['jnt_mailno' => $wb, 'PROVINCE' => 'BOHOL']);
        }
        $b = $this->assertSameOutput('statusSummary', ['date' => self::DATE]);
        $this->assertGreaterThan(0, $b['data']['inTransitBreakdown']['visayas']);
    }

    public function test_dates_with_no_rows_and_an_empty_table(): void
    {
        foreach (['2026-12-01', '2020-01-01'] as $date) {
            $this->assertSameOutput('statusSummary', ['date' => $date]);
            $this->assertSameOutput('statusSummaryDetails', ['date' => $date, 'batch_at' => "$date 08:00:00", 'metric' => 'in_transit']);
            $this->assertSameOutput('statusSummaryRtsDetails', ['date' => $date, 'rts_group' => 'sender', 'metric' => 'for_return', 'grp' => 'Shop A']);
        }
        $this->seedEdges();
        $this->assertSameOutput('statusSummary', ['date' => '2020-01-01']);
    }

    public function test_an_array_in_a_log_fails_the_same_way(): void
    {
        $d = self::DATE;
        foreach ([['batch_at' => ['x'], 'to' => 'In Transit'], ['batch_at' => [], 'to' => 'In Transit'], ['batch_at' => "$d 09:00:00", 'to' => ['For Return']],
                  ['batch_at' => "$d 07:00:00", 'to' => 'For Return', 'from' => ['x']]] as $i => $odd) {
            DB::table('from_jnts')->delete();
            $this->row([$this->log("$d 08:00:00", 'Delivering'), $odd, $this->log("$d 10:00:00", 'For Return')]);
            $errors = [];
            foreach (['base' => $this->baseCtl(), 'head' => $this->headCtl()] as $who => $c) {
                try {
                    $c->statusSummary(Request::create('/x', 'GET', ['date' => $d]))->render();
                    $errors[$who] = null;
                } catch (\Throwable $e) {
                    $errors[$who] = get_class($e) . ': ' . $e->getMessage();
                }
            }
            $this->assertSame($errors['base'], $errors['head'], "odd log $i");
        }
        // An array batch_at that no day log is compared with still fails the same way (it is reached on the walk).
        DB::table('from_jnts')->delete();
        $this->row([['batch_at' => [], 'to' => 'In Transit'], $this->log("$d 08:00:00", 'Delivering')]);
        [$b, $h] = [null, null];
        try { $this->baseCtl()->statusSummary(Request::create('/x', 'GET', ['date' => $d])); } catch (\Throwable $e) { $b = $e->getMessage(); }
        try { $this->headCtl()->statusSummary(Request::create('/x', 'GET', ['date' => $d])); } catch (\Throwable $e) { $h = $e->getMessage(); }
        $this->assertNotNull($b);
        $this->assertSame($b, $h);
    }

    // ---------------------------------------------------------------- S-350.2

    public function test_ids_out_of_submission_order_lose_no_row(): void
    {
        $d = self::DATE;
        $fr = fn () => [$this->log("$d 08:00:00", 'In Transit'), $this->log("$d 12:00:00", 'For Return')];
        // A new submission with the lowest id, an old one with the highest id, and normal rows between.
        $low = $this->row($fr(), ['id' => 1, 'submission_time' => "$d 09:00:00", 'sender' => 'Low id, new']);
        for ($i = 0; $i < 5; $i++) $this->row([$this->log('2026-06-01 08:00:00', 'Delivered')], ['id' => 100 + $i, 'submission_time' => '2026-06-01 08:00:00']);
        $mid = $this->row($fr(), ['id' => 500, 'submission_time' => "$d 10:00:00", 'sender' => 'Middle']);
        $high = $this->row($fr(), ['id' => 900, 'submission_time' => '2026-05-01 10:00:00', 'sender' => 'High id, old']);
        $top = $this->row($fr(), ['id' => 950, 'submission_time' => '2026-10-02 00:00:00', 'sender' => 'Top id, window start']);
        $this->assertSame([1, 500, 900, 950], [$low, $mid, $high, $top]);

        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = [$q->sql, $q->bindings]; });
        $b = $this->assertSameOutput('statusSummary', ['date' => $d]);
        $groups = array_column($b['data']['rtsRows'], 'for_return', 'sender');
        $this->assertSame(['Low id, new' => 1, 'Middle' => 1, 'Top id, window start' => 1], $groups);
        $this->assertSame(3, $b['data']['totals']['in_transit']);

        // The head's main loop asks for ids 1 to 950 only: the range is the min and max over the window's rows.
        $main = array_values(array_filter($sql, fn ($s) => str_contains($s[0], 'rts_match')));
        $this->assertNotEmpty($main);
        $this->assertStringContainsString('"id" between ? and ?', $main[0][0]);
        $this->assertContains(1, $main[0][1]);
        $this->assertContains(950, $main[0][1]);

        $this->assertSamePageAndDetails($d);
    }

    public function test_the_highest_window_id_at_the_last_second_of_the_window_is_kept(): void
    {
        $d = self::DATE;
        $fr = fn () => [$this->log("$d 08:00:00", 'In Transit'), $this->log("$d 12:00:00", 'For Return')];
        $this->row($fr(), ['id' => 1, 'submission_time' => "$d 09:00:00", 'sender' => 'Morning']);
        $this->row($fr(), ['id' => 2, 'submission_time' => "$d 23:59:59", 'sender' => 'Last second']);
        $this->row($fr(), ['id' => 3, 'submission_time' => '2026-12-02 00:00:00', 'sender' => 'Past the window']);

        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = [$q->sql, $q->bindings]; });
        $b = $this->assertSameOutput('statusSummary', ['date' => $d]);
        $this->assertSame(['Morning' => 1, 'Last second' => 1], array_column($b['data']['rtsRows'], 'for_return', 'sender'));
        $this->assertSame(2, $b['data']['totals']['in_transit']);
        $main = array_values(array_filter($sql, fn ($s) => str_contains($s[0], 'rts_match')));
        $this->assertSame([1, 2], array_slice($main[0][1], -3, 2), 'id range 1..2');

        // Both details endpoints list the last-second row too.
        foreach ([['statusSummaryDetails', ['date' => $d, 'batch_at' => "$d 12:00:00", 'metric' => 'for_return']],
                  ['statusSummaryDetails', ['date' => $d, 'batch_at' => "$d 08:00:00", 'metric' => 'in_transit']],
                  ['statusSummaryRtsDetails', ['date' => $d, 'rts_group' => 'sender', 'metric' => 'for_return', 'grp' => 'Last second']]] as [$method, $in]) {
            $out = $this->assertSameOutput($method, $in);
            $this->assertContains('JT' . str_pad((string) (self::$wb - 1), 9, '0', STR_PAD_LEFT), array_column($out['data']['items'], 'waybill'), "$method " . json_encode($in));
        }
        $this->assertSamePageAndDetails($d);
    }

    public function test_the_details_list_is_read_in_id_order(): void
    {
        $d = self::DATE;
        $this->row([$this->log("$d 08:00:00", 'In Transit')]);
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $this->headCtl()->statusSummaryDetails(Request::create('/x', 'GET', ['date' => $d, 'batch_at' => "$d 08:00:00", 'metric' => 'in_transit']));
        $list = array_values(array_filter($sql, fn ($s) => str_contains($s, 'status_logs') && str_contains($s, 'like')));
        $this->assertCount(1, $list);
        $this->assertStringContainsString('"id" between ? and ?', $list[0]);
        $this->assertStringEndsWith('order by "id" asc', $list[0]);
    }

    public function test_the_id_range_also_drops_rows_past_the_window(): void
    {
        $d = '2026-10-15';
        $this->row([$this->log("$d 08:00:00", 'In Transit')], ['id' => 10, 'submission_time' => "$d 01:00:00"]);
        $this->row([$this->log("$d 09:00:00", 'In Transit')], ['id' => 20, 'submission_time' => '2026-12-01 01:00:00']);
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = [$q->sql, $q->bindings]; });
        $b = $this->assertSameOutput('statusSummary', ['date' => $d]);
        $this->assertSame(1, $b['data']['totals']['in_transit']);
        $main = array_values(array_filter($sql, fn ($s) => str_contains($s[0], 'rts_match')));
        $this->assertSame([10, 10], array_slice($main[0][1], -3, 2), 'id range 10..10');
    }

    // ---------------------------------------------------------------- S-350.5

    public function test_the_default_date_is_today_in_manila_and_inputs_are_handled_the_same(): void
    {
        $this->seedEdges();
        // 2026-12-01 16:30 UTC is 2026-12-02 00:30 in Manila.
        Carbon::setTestNow(Carbon::parse('2026-12-01 16:30:00', 'UTC'));
        $b = $this->assertSameOutput('statusSummary', []);
        $this->assertSame('2026-12-02', $b['data']['date']);
        $this->assertSame('sender_item', $b['data']['rtsGroup']);
        Carbon::setTestNow(Carbon::parse('2026-12-01 15:59:00', 'UTC'));
        $this->assertSame(self::DATE, $this->assertSameOutput('statusSummary', ['date' => ''])['data']['date']);

        foreach ([['date' => '2026-12-1'], ['date' => '12/01/2026'], ['date' => '2026-12-01 13:00'], ['date' => self::DATE, 'rts_group' => ''],
                  ['date' => self::DATE, 'rts_group' => 'SENDER'], ['date' => self::DATE, 'rts_group' => "item' OR 1=1"],
                  ['date' => '2026-12-01%'], ['date' => '2026-12-01_']] as $in) {
            $this->assertSameOutputOrSameError('statusSummary', $in);
        }

        $d = self::DATE;
        foreach ([[], ['date' => $d], ['date' => $d, 'batch_at' => "$d 12:00:00"], ['date' => $d, 'batch_at' => "$d 12:00:00", 'metric' => 'x'],
                  ['date' => $d, 'batch_at' => "$d 12:00:00", 'metric' => 'delivered'], ['date' => $d, 'batch_at' => '%', 'metric' => 'in_transit'],
                  ['date' => $d, 'batch_at' => "$d 12:00:00", 'metric' => 'delivered', 'range_start' => "$d 00:00:00", 'range_end' => "$d 23:59:59"]] as $in) {
            $this->assertSameOutputOrSameError('statusSummaryDetails', $in);
        }
        foreach ([[], ['date' => $d], ['date' => $d, 'metric' => 'x'], ['date' => $d, 'metric' => 'delivered', 'rts_group' => 'bogus'],
                  ['date' => $d, 'metric' => 'delivered'], ['date' => $d, 'metric' => 'delivered', 'sender' => 'Shop A'],
                  ['date' => $d, 'metric' => 'for_return', 'rts_group' => 'sender'], ['date' => $d, 'metric' => 'for_return', 'rts_group' => 'item', 'grp' => 'item 1'],
                  ['date' => $d, 'metric' => 'for_return', 'rts_group' => 'sender', 'grp' => 'SHOP B'],
                  ['date' => $d, 'metric' => 'for_return', 'sender' => ' shop a ', 'item_name' => 'ITEM 3']] as $in) {
            $this->assertSameOutputOrSameError('statusSummaryRtsDetails', $in);
        }
    }

    private function assertSameOutputOrSameError(string $method, array $input): void
    {
        $err = [];
        foreach (['base', 'head'] as $who) {
            try {
                $this->{$who . "Ctl"}()->{$method}(Request::create('/x', 'GET', $input));
                $err[$who] = null;
            } catch (\Throwable $e) {
                $err[$who] = get_class($e) . ': ' . $e->getMessage();
            }
        }
        $this->assertSame($err['base'], $err['head'], "$method " . json_encode($input));
        if ($err['base'] === null) $this->assertSameOutput($method, $input);
    }
}

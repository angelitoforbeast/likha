<?php

namespace Tests\Feature\Jnt;

use App\Http\Controllers\FromJntController;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Item\ReturnedQueryPerfTest;
use Tests\Feature\Jnt\Legacy\StatusSummaryBefore350;
use Tests\TestCase;

/**
 * Spec 350: the /jnt/status-summary profile on MySQL with made-up data shaped like Incepxion's (StatusSummaryFixture).
 * NOT part of the normal suite: skipped unless PERF_350=1 and every PERF_DB_* names a throwaway MySQL (same rules as
 * ReturnedQueryPerfTest: no defaults, never the app's own database). It drops and refills from_jnts and macro_output there.
 *
 * PERF_350_DIV: 1 = full size (2,538,690 ids), 4 = a quarter, ... PERF_350_KEEP=1 reuses rows already seeded at that size.
 * PERF_350_RUNS: counted runs (default 3), after one uncounted run; base and head take turns going first.
 * PERF_350_OUT: a file for the JSON results.
 */
class StatusSummaryPerfTest extends TestCase
{
    private const ENV = ['PERF_DB_HOST', 'PERF_DB_PORT', 'PERF_DB_USER', 'PERF_DB_PASSWORD', 'PERF_DB_DATABASE'];

    private ?array $events = null;

    private function usePerfDatabase(): void
    {
        if (getenv('PERF_350') !== '1') $this->markTestSkipped('perf only: set PERF_350=1 and every PERF_DB_*');
        $env = [];
        foreach (self::ENV as $name) $env[$name] = getenv($name);
        $target = ReturnedQueryPerfTest::perfTarget($env, (array) config('database.connections'));
        if (is_string($target)) $this->fail("Refusing the perf run: $target.");

        config(['database.connections.perf' => $target + [
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null,
        ]]);
        DB::setDefaultConnection('perf');
        DB::connection('perf')->disableQueryLog();
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) {
            if ($this->events !== null) $this->events[] = ['sql' => $q->sql, 'ms' => $q->time, 'end' => hrtime(true)];
        });
    }

    private function fixture(): StatusSummaryFixture
    {
        $div = max(1, (int) (getenv('PERF_350_DIV') ?: 1));
        return $div === 1 ? new StatusSummaryFixture() : StatusSummaryFixture::scaled($div);
    }

    private function seedFixture(StatusSummaryFixture $f): void
    {
        $total = $f->cfg['total'];
        if (getenv('PERF_350_KEEP') === '1' && Schema::hasTable('from_jnts') && (int) DB::table('from_jnts')->max('id') === $total) return;

        foreach (['from_jnts', 'macro_output'] as $t) DB::statement("DROP TABLE IF EXISTS $t");
        // The live columns of from_jnts (migrations up to 2026-11-29) and its indexes (spec 350's list).
        DB::statement("CREATE TABLE from_jnts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, submission_time DATETIME NULL, waybill_number VARCHAR(255) NULL,
            receiver VARCHAR(255) NULL, receiver_cellphone VARCHAR(255) NULL, sender VARCHAR(255) NULL, item_name VARCHAR(255) NULL,
            cod VARCHAR(255) NULL, remarks VARCHAR(255) NULL, province VARCHAR(255) NULL, city VARCHAR(255) NULL, barangay VARCHAR(255) NULL,
            total_shipping_cost DECIMAL(10,2) NULL, rts_reason VARCHAR(255) NULL, rider_name VARCHAR(255) NULL, rider_phone VARCHAR(30) NULL,
            status VARCHAR(255) NULL, signingtime DATETIME NULL, status_logs LONGTEXT NULL,
            last_uploaded_by_user_id BIGINT UNSIGNED NULL, last_upload_log_id BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
            address TEXT NULL, sender_phone VARCHAR(50) NULL, item_weight DECIMAL(10,3) NULL, valuation_fee DECIMAL(10,2) NULL, payment_method VARCHAR(50) NULL,
            sender_norm TEXT GENERATED ALWAYS AS (LOWER(TRIM(COALESCE(sender,'')))) VIRTUAL,
            INDEX from_jnts_waybill_number_index (waybill_number), INDEX idx_from_jnts_waybill (waybill_number),
            INDEX idx_from_jnts_submission_time (submission_time), INDEX idx_from_jnts_signingtime (signingtime),
            INDEX idx_from_jnts_status (status), INDEX idx_from_jnts_signing_status (signingtime, status),
            INDEX idx_from_jnts_sender_item (sender, item_name), INDEX idx_from_jnts_sender_norm_submission (sender_norm(64), submission_time)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // macro_output as the migrations leave it: its waybill column is `waybill`, which the page's lookup doesn't look for.
        DB::statement("CREATE TABLE macro_output (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `TIMESTAMP` VARCHAR(255) NULL, `FULL NAME` VARCHAR(255) NULL,
            `PROVINCE` VARCHAR(255) NULL, `CITY` VARCHAR(255) NULL, `ITEM` VARCHAR(255) NULL, `PAGE` VARCHAR(255) NULL,
            `STATUS` VARCHAR(255) NULL, waybill VARCHAR(100) NULL, INDEX macro_output_waybill_index (waybill)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $cols = StatusSummaryFixture::columns();
        $batch = [];
        $macro = [];
        $prov = StatusSummaryFixture::provinces();
        for ($id = 1; $id <= $total; $id++) {
            $row = $f->row($id);
            $batch[] = $row;
            if ($id >= $f->cfg['window_first'] && $id % 10 !== 0) {
                $macro[] = ['TIMESTAMP' => $row['submission_time'], 'FULL NAME' => $row['receiver'], 'PROVINCE' => $prov[$id % count($prov)],
                            'CITY' => $row['city'], 'ITEM' => $row['item_name'], 'PAGE' => 'Page ' . ($id % 40), 'STATUS' => 'PROCEED',
                            'waybill' => $row['waybill_number']];
            }
            if (count($batch) === 1000) { DB::table('from_jnts')->insert($batch); $batch = []; }
            if (count($macro) === 1000) { DB::table('macro_output')->insert($macro); $macro = []; }
        }
        if ($batch) DB::table('from_jnts')->insert($batch);
        if ($macro) DB::table('macro_output')->insert($macro);
        DB::statement('ANALYZE TABLE from_jnts, macro_output');
    }

    /** Names a query by what it is in the page. */
    private static function partOf(string $sql): string
    {
        $s = strtolower($sql);
        if (str_contains($s, 'information_schema') || str_contains($s, 'sqlite_master') || str_starts_with($s, 'show')) return 'schema lookups';
        if (str_contains($s, 'macro_output')) return 'macro lookup';
        if (str_contains($s, 'min(') && str_contains($s, 'max(')) return 'id bounds';
        if (str_contains($s, 'rts_match')) return 'main loop';
        if (str_contains($s, 'status_logs') && substr_count($s, ' like ') >= 5) return 'rts loop';
        if (str_contains($s, 'status_logs') && str_contains($s, 'like')) return 'main loop';
        if (str_contains($s, 'signingtime')) return str_contains($s, '`sender`') || str_contains($s, '"sender"') ? 'delivered rows' : 'delivered times';
        return 'other';
    }

    /**
     * One request's parts: every query, the PHP between them (named after the query before it) and the view.
     *
     * @return array{parts: array<string,float>, data: array, total: float}
     */
    private function profile(object $controller, string $method, array $input): array
    {
        $req = Request::create('/jnt/status-summary', 'GET', $input);
        $this->events = [];
        $t0 = hrtime(true);
        $view = $controller->{$method}($req);
        $t1 = hrtime(true);
        $html = $view->render();
        $t2 = hrtime(true);
        $events = $this->events;
        $this->events = null;

        $parts = [];
        $add = function (string $k, float $ms) use (&$parts) { $parts[$k] = ($parts[$k] ?? 0) + $ms; };
        $prevEnd = $t0;
        $prevPart = 'start';
        $seen = [];
        foreach ($events as $e) {
            $part = self::partOf($e['sql']);
            $start = $e['end'] - (int) ($e['ms'] * 1e6);
            $add("php after $prevPart", max(0, ($start - $prevEnd) / 1e6));
            $first = !isset($seen[$part]);
            $seen[$part] = ($seen[$part] ?? 0) + 1;
            if (in_array($part, ['main loop', 'rts loop'], true)) $add("$part: " . ($first ? 'first query' : 'other queries'), $e['ms']);
            else $add("$part: query", $e['ms']);
            $prevEnd = $e['end'];
            $prevPart = $part;
        }
        $add("php after $prevPart", ($t1 - $prevEnd) / 1e6);
        $add('view render', ($t2 - $t1) / 1e6);
        foreach ($seen as $p => $n) $parts["$p: queries"] = $n;
        $parts['total'] = ($t2 - $t0) / 1e6;

        return ['parts' => $parts, 'data' => $view->getData(), 'html' => strlen($html)];
    }

    public function test_profile_base_and_head(): void
    {
        $this->usePerfDatabase();
        $f = $this->fixture();
        $t = microtime(true);
        $this->seedFixture($f);
        fwrite(STDERR, sprintf("seeded/checked in %.1f s, max id %d\n", microtime(true) - $t, DB::table('from_jnts')->max('id')));

        $date = $f->cfg['date'];
        $cases = ['page' => ['statusSummary', ['date' => $date]]];
        // The busiest batch and group of the base page, for the details endpoints.
        $base = new StatusSummaryBefore350();
        $head = app(FromJntController::class);
        $first = $this->profile($base, 'statusSummary', ['date' => $date]);
        $busy = collect($first['data']['batches'])->sortByDesc(fn ($b) => $b['delivering'] + $b['in_transit'] + $b['for_return'])->keys()->first();
        $grp = $first['data']['rtsRows'][0];
        $cases['details in_transit'] = ['statusSummaryDetails', ['date' => $date, 'batch_at' => $busy, 'metric' => 'in_transit']];
        $cases['rts-details for_return'] = ['statusSummaryRtsDetails', ['date' => $date, 'rts_group' => 'sender_item', 'metric' => 'for_return',
                                             'sender' => $grp['sender'], 'item_name' => $grp['item_name']]];
        $cases['page, 30 days earlier'] = ['statusSummary', ['date' => date('Y-m-d', strtotime("$date -30 days"))]];

        $runs = max(1, (int) (getenv('PERF_350_RUNS') ?: 3));
        $out = ['fixture' => $f->cfg, 'runs' => $runs, 'cases' => []];
        foreach ($cases as $name => [$method, $input]) {
            $res = ['base' => [], 'head' => []];
            for ($r = 0; $r <= $runs; $r++) {
                $order = $r % 2 === 0 ? ['base', 'head'] : ['head', 'base'];
                $got = [];
                foreach ($order as $who) {
                    $p = $this->profile($who === 'base' ? $base : $head, $method, $input);
                    $got[$who] = $p;
                    if ($r > 0) $res[$who][] = $p['parts'];
                }
                $this->assertSame($got['base']['data'], $got['head']['data'], "$name: the same view data");
            }
            $sum = [];
            foreach ($res as $who => $list) {
                $keys = array_unique(array_merge(...array_map('array_keys', $list)));
                foreach ($keys as $k) {
                    $vals = array_map(fn ($p) => $p[$k] ?? 0, $list);
                    $sum[$who][$k] = ['avg' => round(array_sum($vals) / count($vals), 1), 'max' => round(max($vals), 1)];
                }
            }
            $out['cases'][$name] = $sum;
            fwrite(STDERR, "\n== $name\n" . self::table($sum));
        }
        if ($file = getenv('PERF_350_OUT')) file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT));
    }

    /**
     * The PHP inside the base main loop, step by step, on the rows the loop reads (all in memory, no database): the
     * same code as the base, with a clock around each step. "with spec 350 helpers" is the per-entry step with the
     * head's remembered For Return check and per-row For Return times.
     */
    public function test_php_parts_of_the_main_loop(): void
    {
        $this->usePerfDatabase();
        $f = $this->fixture();
        $this->seedFixture($f);
        $date = $f->cfg['date'];
        $ws = date('Y-m-d 00:00:00', strtotime("$date -60 days"));
        $we = "$date 23:59:59";
        $rows = [];
        DB::table('from_jnts')->whereNotNull('status_logs')->whereBetween('submission_time', [$ws, $we])
            ->where('status_logs', 'like', "%{$date}%")->select('id', 'waybill_number', 'status_logs')
            ->chunkById(5000, function ($chunk) use (&$rows) { foreach ($chunk as $r) $rows[] = $r; }, 'id');

        $norm = fn ($s) => preg_replace('/\s+/u', ' ', trim(mb_strtolower((string) $s)));
        $isFr = function (string $s) use ($norm, &$calls): bool {
            $calls['isForReturnStatus']++;
            $s = $norm($s);
            if (str_contains($s, 'not for return') || str_contains($s, 'returned')) return false;
            return str_contains($s, 'for return') || (bool) preg_match('/\brts\b/i', $s);
        };
        $hasBefore = function (array $all, string $at) use ($isFr, &$calls): bool {
            $calls['hasForReturnBefore']++;
            foreach ($all as $e) {
                if (!is_array($e)) continue;
                $ba = (string) ($e['batch_at'] ?? '');
                if ($ba === '' || !($ba < $at)) continue;
                $to = (string) ($e['to'] ?? '');
                if ($to !== '' && $isFr($to)) return true;
            }
            return false;
        };
        $memo = [];
        $isFrMemo = function (string $s) use ($isFr, &$memo): bool { return $memo[$s] ??= $isFr($s); };
        $beforeOf = function (array $all) use ($isFrMemo): \Closure {
            $times = [];
            foreach ($all as $e) {
                if (!is_array($e)) continue;
                $ba = (string) ($e['batch_at'] ?? '');
                $to = (string) ($e['to'] ?? '');
                if ($ba !== '' && $to !== '' && $isFrMemo($to)) $times[] = $ba;
            }
            return function (string $at) use ($times): bool { foreach ($times as $ba) if ($ba < $at) return true; return false; };
        };

        $out = [];
        $runs = max(1, (int) (getenv('PERF_350_RUNS') ?: 3));
        for ($run = 0; $run <= $runs; $run++) {
            $calls = ['isForReturnStatus' => 0, 'hasForReturnBefore' => 0];
            $t = ['json_decode' => 0, 'day filter + usort' => 0, 'day logs: base helpers' => 0, 'day logs: spec 350 helpers' => 0];
            $byLen = [];
            foreach ($rows as $row) {
                $a = hrtime(true);
                $logs = json_decode((string) $row->status_logs, true);
                $b = hrtime(true);
                $t['json_decode'] += $b - $a;
                if (!is_array($logs) || !$logs) continue;
                $day = [];
                foreach ($logs as $e) { $at = $e['batch_at'] ?? null; if ($at && substr((string) $at, 0, 10) === $date) $day[] = $e; }
                usort($day, fn ($x, $y) => strcmp((string) ($x['batch_at'] ?? ''), (string) ($y['batch_at'] ?? '')));
                $c = hrtime(true);
                $t['day filter + usort'] += $c - $b;
                if (!$day) continue;
                foreach ([0, 1] as $fast) {
                    $s = hrtime(true);
                    $before = $fast ? $beforeOf($logs) : fn (string $at) => $hasBefore($logs, $at);
                    $is = $fast ? $isFrMemo : $isFr;
                    $counted = false;
                    foreach ($day as $e) {
                        $at = (string) ($e['batch_at'] ?? '');
                        $to = (string) ($e['to'] ?? '');
                        $lc = strtolower(trim($to));
                        if (str_contains($lc, 'delivering') && !$before($at)) { /* delivering */ }
                        if (!$counted && $is($to)) { $before($at); $counted = true; }
                    }
                    $ns = hrtime(true) - $s;
                    $t[$fast ? 'day logs: spec 350 helpers' : 'day logs: base helpers'] += $ns;
                    if (!$fast) {
                        $k = count($logs) <= 3 ? '1-3' : (count($logs) <= 6 ? '4-6' : (count($logs) <= 10 ? '7-10' : '11+'));
                        $byLen[$k]['rows'] = ($byLen[$k]['rows'] ?? 0) + 1;
                        $byLen[$k]['ns'] = ($byLen[$k]['ns'] ?? 0) + $ns;
                    }
                }
            }
            if ($run === 0) continue;   // uncounted
            foreach ($t as $k => $ns) $out[$k][] = $ns / 1e6;
            foreach ($byLen as $k => $v) $out["base helpers, µs a row, $k entries ({$v['rows']} rows)"][] = $v['ns'] / 1e3 / $v['rows'];
            $out['calls'] = $calls;
        }
        $s = sprintf("%d rows read by the main loop\n", count($rows));
        foreach ($out as $k => $v) {
            $s .= $k === 'calls' ? "calls in one run: " . json_encode($v) . "\n"
                : sprintf("%-55s avg %8.1f  max %8.1f\n", $k, array_sum($v) / count($v), max($v));
        }
        fwrite(STDERR, $s);
        if ($file = getenv('PERF_350_OUT')) file_put_contents($file . '.php-parts.txt', $s);
        $this->assertNotEmpty($rows);
    }

    /**
     * One page request (PERF_350_WHO = base or head), timed, for running several at once from a shell: the live page
     * is opened by several people and reloaded, and a request nginx gave up on keeps running in PHP and MySQL.
     */
    public function test_one_request(): void
    {
        $this->usePerfDatabase();
        $who = getenv('PERF_350_WHO') ?: 'base';
        $c = $who === 'head' ? app(FromJntController::class) : new StatusSummaryBefore350();
        $date = getenv('PERF_350_DATE') ?: $this->fixture()->cfg['date'];
        $t = hrtime(true);
        $c->statusSummary(Request::create('/jnt/status-summary', 'GET', ['date' => $date]))->render();
        $ms = (hrtime(true) - $t) / 1e6;
        fwrite(STDERR, sprintf("REQUEST %s %s %.0f ms\n", $who, $date, $ms));
        $this->assertGreaterThan(0, $ms);
    }

    private static function table(array $sum): string
    {
        $keys = array_unique(array_merge(array_keys($sum['base'] ?? []), array_keys($sum['head'] ?? [])));
        $s = sprintf("%-42s %18s %18s\n", 'part (ms; queries = count)', 'base avg / max', 'head avg / max');
        foreach ($keys as $k) {
            $b = $sum['base'][$k] ?? null; $h = $sum['head'][$k] ?? null;
            $s .= sprintf("%-42s %18s %18s\n", $k, $b ? "{$b['avg']} / {$b['max']}" : '-', $h ? "{$h['avg']} / {$h['max']}" : '-');
        }
        return $s;
    }
}

<?php

namespace Tests\Feature\Chatblast;

use App\Http\Controllers\ChatblastController;
use App\Services\ChatblastHistory;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\Legacy\ChatblastHistoryBefore362;
use Tests\Feature\Chatblast\Support\HistoryFixture362;
use Tests\Feature\Item\ReturnedQueryPerfTest;
use Tests\TestCase;

/**
 * Spec 362 on MySQL. NOT part of the normal suite: skipped unless PERF_362=1 and every PERF_DB_* names a throwaway
 * MySQL (the guard of ReturnedQueryPerfTest: no defaults, never the app's own database). Both tests drop and refill
 * botcake_messages there.
 *
 * - test_same_output_and_migration_on_mysql: the HistoryFixture362 rows and filters, the base queries
 *   (Legacy\ChatblastHistoryBefore362) against this code, without and with the new indexes; the migration's up, second
 *   up, down, second down, and an index of another name on (status, sent_at) left alone. Refuses a botcake_messages of
 *   more than 100,000 rows, so it never empties the big table.
 * - test_timing: 1,150,000 made-up rows shaped like the second site (~12.5 k a day for 92 days across 250 pages,
 *   ~2.7 KB a row; PERF_362_KEEP=1 reuses them), base and this code for today / 7 / 31 / 92 days, Page = All and one
 *   page, each chip; EXPLAIN before and after; the migration's build time with writes running beside it; the index
 *   sizes; a cold-ish run with a small buffer pool. PERF_362_OUT: JSON file.
 */
class ChatblastHistoryPerfTest extends TestCase
{
    private const ENV = ['PERF_DB_HOST', 'PERF_DB_PORT', 'PERF_DB_USER', 'PERF_DB_PASSWORD', 'PERF_DB_DATABASE'];

    private const TOTAL = 1_150_000;

    private const PER_DAY = 12_500;

    /** Day 0 of the seed; the last day (91) is "today" in the timing. */
    private const FIRST_DAY = '2026-09-08';

    private const TODAY = '2026-12-08';

    private const COLUMNS = ['id', 'created_at', 'page_name', 'kind', 'day', 'version', 'fb_name', 'waybill', 'jnt_status', 'psid', 'text', 'status', 'reason', 'attempts', 'last_http', 'sent_at', 'is_test'];

    private array $out = [];

    private function usePerfDatabase(): void
    {
        if (getenv('PERF_362') !== '1') $this->markTestSkipped('perf only: set PERF_362=1 and every PERF_DB_*');
        $env = [];
        foreach (self::ENV as $name) $env[$name] = getenv($name);
        $target = ReturnedQueryPerfTest::perfTarget($env, (array) config('database.connections'));
        if (is_string($target)) $this->fail("Refusing the perf run: $target.");

        config(['database.connections.perf' => $target + [
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null,
        ]]);
        DB::setDefaultConnection('perf');
        DB::connection('perf')->disableQueryLog();
    }

    private function migration(): object
    {
        return require base_path(ChatblastHistoryIndexMigrationTest::MIGRATION);
    }

    /** botcake_messages with the live columns and the live index list (spec 362), without the two new indexes. */
    private function createLiveTable(): void
    {
        DB::statement('DROP TABLE IF EXISTS botcake_messages');
        DB::statement("CREATE TABLE botcake_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, page_name VARCHAR(255) NOT NULL, macro_output_id BIGINT UNSIGNED NULL,
            waybill VARCHAR(100) NOT NULL, kind VARCHAR(30) NOT NULL, campaign_id BIGINT UNSIGNED NULL, day SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            version VARCHAR(5) NULL, fb_name VARCHAR(255) NULL, psid VARCHAR(64) NULL, vars JSON NULL, text TEXT NULL, jnt_status VARCHAR(50) NULL,
            status VARCHAR(20) NOT NULL, reason VARCHAR(255) NULL, attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0, last_http SMALLINT UNSIGNED NULL,
            steps JSON NULL, is_test TINYINT(1) NOT NULL DEFAULT 0, test_of BIGINT UNSIGNED NULL, dedupe_key VARCHAR(140) NULL,
            queued_at TIMESTAMP NULL, sent_at TIMESTAMP NULL, created_by BIGINT UNSIGNED NULL, sent_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
            UNIQUE KEY botcake_messages_dedupe_key_unique (dedupe_key),
            INDEX botcake_messages_created_at_index (created_at), INDEX botcake_messages_status_created_at_index (status, created_at),
            INDEX botcake_messages_page_name_created_at_index (page_name, created_at), INDEX botcake_messages_waybill_kind_index (waybill, kind),
            INDEX botcake_messages_page_name_sent_at_index (page_name, sent_at),
            INDEX botcake_messages_page_name_status_sent_at_index (page_name, status, sent_at),
            INDEX botcake_messages_page_name_status_updated_at_index (page_name, status, updated_at),
            INDEX botcake_messages_sent_at_index (sent_at), INDEX botcake_messages_fb_name_index (fb_name),
            INDEX botcake_messages_campaign_id_index (campaign_id),
            INDEX botcake_messages_broadcast_index (campaign_id, page_name, status, queued_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function controller(): ChatblastController
    {
        return app(ChatblastController::class);
    }

    /** The controller's own History of a request, and its chip (private methods, read through reflection). */
    private function historyOf(Request $request): array
    {
        $c = $this->controller();
        $call = fn (string $m) => (new \ReflectionMethod($c, $m))->invoke($c, $request);

        return [$call('historyOf'), $call('historyChip')];
    }

    /** list()'s History part with this code: the same values the base copy returns. */
    private function headList(Request $request): array
    {
        /** @var ChatblastHistory $h */
        [$h, $chip] = $this->historyOf($request);
        $grouped = $h->grouped(ChatblastController::HISTORY);
        $sum = fn ($rows, string $key) => $rows->groupBy($key)->map(fn ($g) => (int) $g->sum('n'))->sortKeys()->all();
        $counts = $sum($grouped, 'status');
        $page = max(1, (int) mb_substr(trim((string) $request->input('p')), 0, 6));
        $rows = $h->rows($chip, $chip === ChatblastController::HISTORY_CHIPS['sent'] ? 'sent_at' : 'updated_at', ($page - 1) * 100, 100, self::COLUMNS);

        return [
            'grouped' => $grouped->map(fn ($g) => [$g->status, $g->kind, $g->page_name, (int) $g->n])->sort()->values()->all(),
            'counts' => $counts, 'total' => array_sum(array_intersect_key($counts, array_flip($chip))), 'page' => $page, 'ids' => $rows->pluck('id')->all(),
        ];
    }

    // ------------------------------------------------------------------ same output on MySQL

    public function test_same_output_and_migration_on_mysql(): void
    {
        $this->usePerfDatabase();
        if (Schema::hasTable('botcake_messages') && DB::table('botcake_messages')->count() > 100_000) {
            $this->fail('Refusing: botcake_messages here has the big timing table. Point PERF_DB_DATABASE at another throwaway database.');
        }
        Carbon::setTestNow(HistoryFixture362::NOW);
        $this->createLiveTable();
        $this->assertSame(2772, HistoryFixture362::seed());
        // 60,000 older rows outside every range, so each range is a small part of the table, as on live.
        DB::statement('SET SESSION cte_max_recursion_depth = 70000');
        DB::statement("INSERT INTO botcake_messages (page_name, waybill, kind, status, sent_at, updated_at, created_at)
            WITH RECURSIVE s(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM s WHERE n < 59999)
            SELECT ELT(1 + n % 3, 'Page A', 'Page B', 'Page Ç'), CONCAT('OLD-', n), ELT(1 + n % 3, 'delivering', 'in_transit', 'broadcast'),
                   ELT(1 + n % 7, 'sent', 'unknown', 'failed', 'field_mismatch', 'skipped', 'no_psid', 'no_config'),
                   TIMESTAMP('2026-03-01') + INTERVAL n * 60 SECOND, TIMESTAMP('2026-03-01') + INTERVAL n * 60 SECOND, TIMESTAMP('2026-03-01') FROM s");
        DB::statement('ANALYZE TABLE botcake_messages');

        $m = $this->migration();
        $this->compareAll('without the new indexes');

        // an index of another name with the same columns, as one added on the server by hand: up adds only the other.
        DB::statement('ALTER TABLE botcake_messages ADD INDEX hand_made_history_sent (status, sent_at, id, kind, page_name)');
        $m->up();
        $this->assertSame([], $this->indexColumns('botcake_messages_history_sent_index'), 'no second index with the same columns');
        $this->assertSame(['status', 'updated_at', 'id', 'kind', 'page_name'], $this->indexColumns('botcake_messages_history_updated_index'));
        $m->down();
        $this->assertSame(['status', 'sent_at', 'id', 'kind', 'page_name'], $this->indexColumns('hand_made_history_sent'), 'down leaves the hand-made index');
        $this->assertSame([], $this->indexColumns('botcake_messages_history_updated_index'));
        DB::statement('ALTER TABLE botcake_messages DROP INDEX hand_made_history_sent');

        $wait = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v;
        $m->up();
        $this->assertSame(['status', 'sent_at', 'id', 'kind', 'page_name'], $this->indexColumns('botcake_messages_history_sent_index'));
        $this->assertSame(['status', 'updated_at', 'id', 'kind', 'page_name'], $this->indexColumns('botcake_messages_history_updated_index'));
        $this->assertSame($wait, (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS v')->v, 'the lock wait is put back');
        $m->up();   // nothing to do
        $this->compareAll('with the new indexes');
        $m->down();
        $m->down(); // nothing left: still fine
        $this->assertSame([], $this->indexColumns('botcake_messages_history_sent_index'));
        $m->up();
        $this->compareAll('after down and up again');

        // The live types are checked before an index is built: a page_name wide enough to push the key past 3072 bytes
        // stops it with the reason (VARCHAR(740) still fits the table's older 3-column indexes).
        $m->down();
        DB::statement('ALTER TABLE botcake_messages MODIFY page_name VARCHAR(740) NOT NULL');
        try {
            $m->up();
            $this->fail('up should refuse a key over 3072 bytes');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('3072', $e->getMessage());
        }
        $this->assertSame([], $this->indexColumns('botcake_messages_history_sent_index'));
        DB::statement('ALTER TABLE botcake_messages MODIFY page_name VARCHAR(255) NOT NULL');
        $m->up();
        $this->assertSame(['status', 'sent_at', 'id', 'kind', 'page_name'], $this->indexColumns('botcake_messages_history_sent_index'), 'a second run builds it');
    }

    private function compareAll(string $state): void
    {
        $old = new ChatblastHistoryBefore362();
        $n = 0;
        foreach (HistoryFixture362::listQueries() as $query) {
            $req = Request::create('/chatblast/list', 'GET', $query);
            $this->assertSame($old->list($req), $this->headList($req), "$state: " . json_encode($query));
            $n++;
        }
        foreach ([HistoryFixture362::MAIN, HistoryFixture362::MAIN + ['page' => 'Page B'], []] as $filter) {
            $req = Request::create('/chatblast/retry-failed', 'POST', $filter);
            [$h] = $this->historyOf($req);
            $q = $h->queries(['failed', 'field_mismatch'])['updated_at'];
            $ids = [];
            $q->where('kind', '<>', \App\Services\Broadcast::KIND)->select('id')->chunkById(500, function ($rows) use (&$ids) { array_push($ids, ...$rows->pluck('id')->all()); });
            $this->assertSame($old->retryIds($req), $ids, "$state retry: " . json_encode($filter));
        }
        $this->out['same_output'][$state] = $n;
    }

    private function indexColumns(string $name): array
    {
        return collect(DB::select('SELECT COLUMN_NAME AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            ['botcake_messages', $name]))->pluck('c')->all();
    }

    // ------------------------------------------------------------------ timing

    /**
     * 1,150,000 rows over 92 days (2026-09-08 to 2026-12-08), 12,500 a day, 250 pages, 6 sequences. Statuses: sent 70 %,
     * unknown 3 %, failed 5 %, field_mismatch 1 %, skipped 8 %, no_psid 8 %, no_config 3 %, ready 1.5 %, queued 0.5 %.
     * Sent rows are sent 0-2 h after they are built; 3 % of the other rows change again 1-5 days later; half the unknown
     * have a sent_at. ~2.7 KB a row (text, vars and a steps log), so the table is ~3 GB like live.
     */
    private function seedBig(): void
    {
        if (getenv('PERF_362_KEEP') === '1' && Schema::hasTable('botcake_messages') && (int) DB::table('botcake_messages')->max('id') >= self::TOTAL) return; // (plus the rows an earlier run's writer added)

        $this->createLiveTable();
        DB::statement('DROP TABLE IF EXISTS seq362');
        DB::statement('CREATE TABLE seq362 (n INT UNSIGNED PRIMARY KEY)');
        DB::statement('SET SESSION cte_max_recursion_depth = 20000');
        DB::statement('INSERT INTO seq362 WITH RECURSIVE s(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM s WHERE n < 9999) SELECT n FROM s');

        $status = "ELT(1 + (CASE WHEN h < 700 THEN 0 WHEN h < 730 THEN 1 WHEN h < 780 THEN 2 WHEN h < 790 THEN 3 WHEN h < 870 THEN 4
                    WHEN h < 950 THEN 5 WHEN h < 980 THEN 6 WHEN h < 995 THEN 7 ELSE 8 END),
                  'sent', 'unknown', 'failed', 'field_mismatch', 'skipped', 'no_psid', 'no_config', 'ready', 'queued')";
        $steps = "JSON_ARRAY(JSON_OBJECT('step', 'send_flow', 'http', 200, 'body', REPEAT('r', 1900)), JSON_OBJECT('step', 'read_back', 'http', 200))";

        for ($hi = 0; $hi < intdiv(self::TOTAL, 10000); $hi += 10) {
            DB::statement("INSERT INTO botcake_messages (page_name, waybill, kind, campaign_id, day, version, fb_name, psid, vars, text, jnt_status,
                    status, reason, attempts, last_http, steps, is_test, dedupe_key, queued_at, sent_at, created_at, updated_at)
                SELECT CONCAT('Shop Page ', LPAD(p, 3, '0')), CONCAT('JT', LPAD(n, 13, '0')),
                    ELT(1 + k, 'in_transit', 'delivering', 'on_delivery', 'delivered', 'reminder', 'broadcast'), 1 + k, 1 + n % 3, ELT(1 + n % 2, 'A', 'B'),
                    CONCAT('Buyer Name ', n % 50000), IF(st = 'no_psid', NULL, CONCAT('psid', 7000000000000000 + n)),
                    JSON_OBJECT('name', CONCAT('Buyer Name ', n % 50000), 'item', 'Herbal Coffee 2 x 250ml', 'cod', '799', 'waybill', CONCAT('JT', LPAD(n, 13, '0'))),
                    CONCAT('Hi Buyer! Your order of Herbal Coffee is now with our rider. ', REPEAT('Please keep your phone open. ', 8)), 'On Delivery',
                    st, IF(st IN ('sent', 'ready', 'queued'), NULL, 'reason text for this status'), IF(st = 'sent', 1, 0), IF(st = 'sent', 200, NULL),
                    $steps, 0, CONCAT('JT', LPAD(n, 13, '0'), '|', ELT(1 + k, 'in_transit', 'delivering', 'on_delivery', 'delivered', 'reminder', 'broadcast'), '|', 1 + n % 3),
                    IF(st IN ('sent', 'unknown', 'failed', 'field_mismatch', 'queued'), t + INTERVAL 1 MINUTE, NULL),
                    sa, t,
                    CASE WHEN sa IS NOT NULL AND st = 'sent' THEN sa + INTERVAL 2 SECOND
                         WHEN h2 < 30 THEN t + INTERVAL (1 + h2 % 5) DAY + INTERVAL (h3 % 3600) SECOND
                         ELSE t + INTERVAL (h3 % 3600) SECOND END
                FROM (SELECT n, t, p, k, h, h2, h3, $status AS st,
                             CASE WHEN h < 700 OR (h < 730 AND h2 < 500) THEN t + INTERVAL (h3 % 7200) SECOND ELSE NULL END AS sa
                        FROM (SELECT n, TIMESTAMP('" . self::FIRST_DAY . "') + INTERVAL FLOOR(n / " . self::PER_DAY . ") DAY + INTERVAL FLOOR((n % " . self::PER_DAY . ") * 6.9) SECOND AS t,
                                     (n * 40503) % 250 AS p, (n * 7919) % 6 AS k, (n * 2654435761) % 1000 AS h,
                                     CRC32(CONCAT('u', n)) % 1000 AS h2, CRC32(CONCAT('v', n)) % 100000 AS h3
                                FROM (SELECT b.n * 10000 + a.n AS n FROM seq362 a JOIN seq362 b ON b.n BETWEEN $hi AND " . ($hi + 9) . ") x
                               WHERE n < " . self::TOTAL . ") y) z
                ORDER BY n");
        }
        DB::statement('DROP TABLE seq362');
        DB::statement('ANALYZE TABLE botcake_messages');
    }

    /** [label, from, to] timed; today is the busy day the page opens on. */
    private function ranges(): array
    {
        $to = self::TODAY;
        $minus = fn (int $d) => Carbon::parse($to)->subDays($d)->toDateString();

        return [['today', $to, $to], ['7 days', $minus(6), $to], ['31 days', $minus(30), $to], ['92 days (the cap)', $minus(92), $to]];
    }

    private const CHIPS = ['sent', 'failed', 'skipped', 'no_psid', 'no_config'];

    private const ONE_PAGE = 'Shop Page 123';

    private function ms(callable $fn): float
    {
        $t = hrtime(true);
        $fn();

        return round((hrtime(true) - $t) / 1e6, 1);
    }

    /** One uncounted run, then the median of three. */
    private function median(callable $fn): float
    {
        $fn();
        $r = [$this->ms($fn), $this->ms($fn), $this->ms($fn)];
        sort($r);

        return $r[1];
    }

    private function request(string $from, string $to, string $page, string $chip): Request
    {
        return Request::create('/chatblast/list', 'GET', ['view' => 'history', 'from' => $from, 'to' => $to, 'status' => $chip] + ($page === '' ? [] : ['page' => $page]));
    }

    /** Count and rows of the base code (copy) and of this code for a request, in ms. */
    private function timeBoth(Request $req, bool $base, bool $head, bool $cold = false): array
    {
        $old = new ChatblastHistoryBefore362();
        [$h, $chip] = $this->historyOf($req);
        $order = $chip === ChatblastController::HISTORY_CHIPS['sent'] ? 'sent_at' : 'updated_at';
        $run = $cold ? fn ($f) => $this->ms($f) : fn ($f) => $this->median($f);
        $out = [];
        if ($base) {
            $out['base_count_ms'] = $run(fn () => $old->countQuery($req)->get());
            $out['base_rows_ms'] = $run(fn () => $old->rowsQuery($req)->get());
        }
        if ($head) {
            $out['head_count_ms'] = $run(fn () => $h->grouped(ChatblastController::HISTORY));
            $out['head_rows_ms'] = $run(fn () => $h->rows($chip, $order, 0, 100, self::COLUMNS));
        }

        return $out;
    }

    private function explain($builder): array
    {
        return array_map(fn ($r) => array_intersect_key((array) $r, array_flip(['id', 'select_type', 'table', 'type', 'key', 'rows', 'filtered', 'Extra'])),
            DB::select('EXPLAIN ' . $builder->toSql(), $builder->getBindings()));
    }

    /** EXPLAIN of the count and the rows queries, base and this code, for a request. */
    private function explainBoth(Request $req): array
    {
        $old = new ChatblastHistoryBefore362();
        [$h, $chip] = $this->historyOf($req);
        $order = $chip === ChatblastController::HISTORY_CHIPS['sent'] ? 'sent_at' : 'updated_at';

        return [
            'base_count' => $this->explain($old->countQuery($req)),
            'base_rows' => $this->explain($old->rowsQuery($req)),
            'head_count' => array_map(fn ($q) => $this->explain($q), $h->countQueries(ChatblastController::HISTORY)),
            'head_rows' => $this->explain($h->rowsQuery($chip, $order, 0, 100, self::COLUMNS)),
        ];
    }

    /**
     * Index and table entries each query read (the session's Handler_read_* counters: key, next, prev, first, rnd,
     * rnd_next), base and this code. Unlike the time, it does not depend on the hardware or what is in memory.
     */
    private function rowsRead(Request $req): array
    {
        $old = new ChatblastHistoryBefore362();
        [$h, $chip] = $this->historyOf($req);
        $order = $chip === ChatblastController::HISTORY_CHIPS['sent'] ? 'sent_at' : 'updated_at';
        $count = function (callable $fn): int {
            DB::statement('FLUSH STATUS');
            $fn();
            return (int) collect(DB::select("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key', 'Handler_read_next', 'Handler_read_prev', 'Handler_read_first', 'Handler_read_rnd', 'Handler_read_rnd_next')"))->sum('Value');
        };

        // What FLUSH STATUS / SHOW STATUS read themselves, taken off each figure.
        $zero = $count(fn () => null);
        $count = fn (callable $fn) => $count($fn) - $zero;

        return [
            'base_count' => $count(fn () => $old->countQuery($req)->get()),
            'base_rows' => $count(fn () => $old->rowsQuery($req)->get()),
            'head_count' => $count(fn () => $h->grouped(ChatblastController::HISTORY)),
            'head_rows' => $count(fn () => $h->rows($chip, $order, 0, 100, self::COLUMNS)),
        ];
    }

    private function indexSizes(): array
    {
        DB::statement('ANALYZE TABLE botcake_messages');
        $rows = DB::select("SELECT index_name AS i, stat_value * @@innodb_page_size AS b FROM mysql.innodb_index_stats
                             WHERE database_name = DATABASE() AND table_name = 'botcake_messages' AND stat_name = 'size' ORDER BY index_name");
        $t = DB::selectOne("SELECT DATA_LENGTH AS d, INDEX_LENGTH AS x, TABLE_ROWS AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'botcake_messages'");

        return ['table' => ['data_mb' => round($t->d / 1048576), 'indexes_mb' => round($t->x / 1048576), 'rows_estimate' => (int) $t->r],
                'per_index_mb' => collect($rows)->mapWithKeys(fn ($r) => [$r->i => round($r->b / 1048576, 1)])->all()];
    }

    /**
     * Writes beside the index build: a second PHP process inserts and updates rows on its own connection while up()
     * runs, and reports how many it did and its slowest write.
     */
    private function startWriter(string $file): array
    {
        $c = config('database.connections.perf');
        $code = <<<'PHP'
            [$host, $port, $user, $pass, $db, $file] = array_slice($argv, 1);
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$db", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $n = 0; $max = 0.0; $errors = 0; $stop = $file . '.stop';
            while (!file_exists($stop)) {
                $t = microtime(true);
                try {
                    $pdo->exec("INSERT INTO botcake_messages (page_name, waybill, kind, status, created_at, updated_at) VALUES ('Writer Page', CONCAT('W', UUID_SHORT()), 'in_transit', 'ready', NOW(), NOW())");
                    $pdo->exec("UPDATE botcake_messages SET status = 'sent', sent_at = NOW(), updated_at = NOW() WHERE id = " . (1 + ($n * 7919) % 1100000) . " AND status = 'ready'");
                    $n++;
                } catch (Throwable $e) { $errors++; }
                $max = max($max, microtime(true) - $t);
                usleep(20000);
            }
            file_put_contents($file, json_encode(['writes' => $n * 2, 'errors' => $errors, 'slowest_ms' => round($max * 1000)]));
            PHP;
        @unlink($file);
        @unlink("$file.stop");
        $proc = proc_open([PHP_BINARY, '-r', $code, '--', $c['host'], $c['port'], $c['username'], $c['password'], $c['database'], $file], [], $pipes);

        return [$proc, $file];
    }

    private function stopWriter(array $writer): array
    {
        [$proc, $file] = $writer;
        file_put_contents("$file.stop", '1');
        proc_close($proc);
        $r = json_decode((string) @file_get_contents($file), true) ?: ['error' => 'no writer report'];
        @unlink($file);
        @unlink("$file.stop");

        return $r;
    }

    /**
     * EXPLAIN of the count and rows queries, base and this code, for every chip, today / 7 / 31 days, Page = All and one
     * page: before the migration (live indexes) and after. Needs the big table of test_timing (refuses a smaller one).
     * PERF_362_EXPLAIN_OUT: JSON file. Ends with the new indexes in place.
     */
    public function test_explain_every_chip(): void
    {
        $this->usePerfDatabase();
        if (!Schema::hasTable('botcake_messages') || (int) DB::table('botcake_messages')->count() < self::TOTAL) $this->markTestSkipped('run test_timing first: needs the big table');
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 18:00:00', 'Asia/Manila'));
        $m = $this->migration();
        $out = [];
        foreach (['before' => fn () => $m->down(), 'after' => fn () => $m->up()] as $state => $prepare) {
            $prepare();
            DB::statement('ANALYZE TABLE botcake_messages');
            foreach (array_slice($this->ranges(), 0, 3) as [$label, $from, $to]) {
                foreach (['All' => '', 'one page' => self::ONE_PAGE] as $pageLabel => $page) {
                    foreach (self::CHIPS as $chip) {
                        $req = $this->request($from, $to, $page, $chip);
                        $e = $this->explainBoth($req);
                        $e['rows_read'] = $this->rowsRead($req);
                        $out[$state]["$label | $pageLabel | $chip"] = $e;
                        if ($state !== 'after') continue;
                        foreach (array_merge($e['head_count'], [$e['head_rows']]) as $plan) {
                            foreach ($plan as $row) {
                                if (($row['table'] ?? '') === 'botcake_messages') $this->assertNotSame('ALL', $row['type'], "$label $pageLabel $chip: " . json_encode($row));
                            }
                        }
                        // Page = All: each count reads its own index alone.
                        if ($page === '') {
                            foreach ($e['head_count'] as $column => $plan) {
                                $this->assertSame(ChatblastHistory::INDEXES[$column], $plan[0]['key'], "$label $chip count on $column");
                                $this->assertStringContainsString('Using index', (string) $plan[0]['Extra'], "$label $chip count on $column");
                            }
                        }
                    }
                }
            }
        }
        if ($file = getenv('PERF_362_EXPLAIN_OUT')) file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->assertCount(30, $out['after']);
    }

    public function test_timing(): void
    {
        $this->usePerfDatabase();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 18:00:00', 'Asia/Manila'));
        DB::statement('SET SESSION max_execution_time = 600000');
        $t = hrtime(true);
        $this->seedBig();
        $this->out['seed_s'] = round((hrtime(true) - $t) / 1e9);
        $m = $this->migration();
        $m->down();
        $this->out['server'] = ['version' => DB::selectOne('SELECT VERSION() AS v')->v, 'buffer_pool_mb' => (int) DB::selectOne('SELECT @@innodb_buffer_pool_size AS v')->v >> 20];
        $this->out['sizes_before'] = $this->indexSizes();
        $this->out['rows_per_status'] = collect(DB::select('SELECT status, COUNT(*) AS n FROM botcake_messages GROUP BY status'))->pluck('n', 'status')->all();

        $explainCases = [['today', 'All', self::TODAY, self::TODAY, '', 'sent'], ['today', 'All', self::TODAY, self::TODAY, '', 'failed'],
                         ['31 days', 'All', '2026-11-08', self::TODAY, '', 'sent'], ['31 days', 'All', '2026-11-08', self::TODAY, '', 'skipped'],
                         ['31 days', 'one page', '2026-11-08', self::TODAY, self::ONE_PAGE, 'sent']];
        foreach ($explainCases as [$label, $pageLabel, $from, $to, $page, $chip]) {
            $this->out['explain_before']["$label, $pageLabel, $chip"] = $this->explainBoth($this->request($from, $to, $page, $chip));
        }

        // Before: base code on the live indexes; and this code before the migration (the minutes of a deploy in between).
        foreach ($this->ranges() as [$label, $from, $to]) {
            foreach (['All' => '', 'one page' => self::ONE_PAGE] as $pageLabel => $page) {
                foreach (self::CHIPS as $i => $chip) {
                    $req = $this->request($from, $to, $page, $chip);
                    // The count does not depend on the chip: timed once per range and page.
                    $r = $this->timeBoth($req, true, true);
                    if ($i > 0) unset($r['base_count_ms'], $r['head_count_ms']);
                    $this->out['before']["$label | $pageLabel | $chip"] = $r;
                    fwrite(STDERR, "before $label | $pageLabel | $chip " . json_encode($r) . "\n");
                }
            }
        }

        // The migration, with writes running beside it.
        $writer = $this->startWriter(sys_get_temp_dir() . '/perf362-writer.json');
        usleep(500_000);
        $t = hrtime(true);
        $m->up();
        $this->out['migration'] = ['up_s' => round((hrtime(true) - $t) / 1e9, 1)];
        usleep(500_000);
        $this->out['migration']['writes_beside_it'] = $this->stopWriter($writer);
        $t = hrtime(true);
        $m->up();
        $this->out['migration']['second_up_ms'] = round((hrtime(true) - $t) / 1e6);
        $this->out['sizes_after'] = $this->indexSizes();
        fwrite(STDERR, 'migration ' . json_encode($this->out['migration']) . "\n");

        foreach ($explainCases as [$label, $pageLabel, $from, $to, $page, $chip]) {
            $e = $this->explainBoth($this->request($from, $to, $page, $chip));
            $this->out['explain_after']["$label, $pageLabel, $chip"] = $e;
            foreach (array_merge($e['head_count'], [$e['head_rows']]) as $plan) {
                foreach ($plan as $row) {
                    if (($row['table'] ?? '') === 'botcake_messages') $this->assertNotSame('ALL', $row['type'], "$label $pageLabel $chip: " . json_encode($row));
                }
            }
        }

        foreach ($this->ranges() as [$label, $from, $to]) {
            foreach (['All' => '', 'one page' => self::ONE_PAGE] as $pageLabel => $page) {
                foreach (self::CHIPS as $i => $chip) {
                    $r = $this->timeBoth($this->request($from, $to, $page, $chip), $pageLabel === 'one page' || $label === 'today', true);
                    if ($i > 0) unset($r['base_count_ms'], $r['head_count_ms']);
                    $this->out['after']["$label | $pageLabel | $chip"] = $r;
                    fwrite(STDERR, "after $label | $pageLabel | $chip " . json_encode($r) . "\n");
                }
            }
        }

        $this->assertNotEmpty($this->out['after']);
    }

    protected function tearDown(): void
    {
        // Written even when a step fails, so a long run is never lost.
        if ($this->out !== [] && ($file = getenv('PERF_362_OUT'))) file_put_contents($file, json_encode($this->out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        parent::tearDown();
    }

    /**
     * Cold: ONE query on a server just restarted with an empty buffer pool (the shell restarts the container before
     * each run, with the pool dump turned off; InnoDB reads with O_DIRECT, so the OS cache holds nothing either).
     * PERF_362_COLD = "<query>|<range>", query one of base_count, head_count, base_rows_<chip>, head_rows_<chip>;
     * range one of today, 7, 31. Appends {case: ms} to PERF_362_COLD_OUT.
     */
    public function test_cold_one(): void
    {
        $this->usePerfDatabase();
        if (!($case = getenv('PERF_362_COLD'))) $this->markTestSkipped('set PERF_362_COLD');
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 18:00:00', 'Asia/Manila'));
        [$query, $range] = explode('|', $case);
        $from = ['today' => self::TODAY, '7' => '2026-12-02', '31' => '2026-11-08'][$range];
        $chip = preg_match('/_rows_(\w+)$/', $query, $mm) ? $mm[1] : 'sent';
        $req = $this->request($from, self::TODAY, '', $chip);
        $old = new ChatblastHistoryBefore362();
        [$h, $c] = $this->historyOf($req);
        $order = $c === ChatblastController::HISTORY_CHIPS['sent'] ? 'sent_at' : 'updated_at';
        $this->assertLessThan(20000, (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_buffer_pool_pages_data'")->Value, 'the pool is not empty: restart first');
        $fn = match (true) {
            $query === 'base_count' => fn () => $old->countQuery($req)->get(),
            $query === 'head_count' => fn () => $h->grouped(ChatblastController::HISTORY),
            str_starts_with($query, 'base_rows') => fn () => $old->rowsQuery($req)->get(),
            default => fn () => $h->rows($c, $order, 0, 100, self::COLUMNS),
        };
        $reads = (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_data_read'")->Value;
        $ms = $this->ms($fn);
        $bytes = (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_data_read'")->Value - $reads;
        $file = getenv('PERF_362_COLD_OUT');
        $all = $file && is_file($file) ? json_decode(file_get_contents($file), true) : [];
        $all[$case] = ['ms' => $ms, 'mb_from_disk' => round($bytes / 1048576)];
        if ($file) file_put_contents($file, json_encode($all, JSON_PRETTY_PRINT));
        fwrite(STDERR, "cold $case " . json_encode($all[$case]) . "\n");
    }
}

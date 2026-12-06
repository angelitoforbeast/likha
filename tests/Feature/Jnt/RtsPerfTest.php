<?php

namespace Tests\Feature\Jnt;

use App\Http\Controllers\FromJntController;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Tests\Feature\Item\ReturnedQueryPerfTest;
use Tests\Feature\Jnt\Legacy\RtsBefore357;
use Tests\TestCase;

/**
 * Spec 357 on MySQL. NOT part of the normal suite: skipped unless PERF_357=1 and every PERF_DB_* names a throwaway
 * MySQL (the guard of ReturnedQueryPerfTest: no defaults, never the app's own database). Both tests drop and refill
 * from_jnts there.
 *
 * - test_same_output_and_migration_on_mysql: the RtsFixture rows, base code (Legacy\RtsBefore357) against this code,
 *   with and without rts_flags, every RtsFixture range; rts_flags against the CASEs row by row; the migration's up,
 *   second up, down, down again and up. Refuses a from_jnts of more than 100,000 rows, so it never empties the big table.
 * - test_timing: 2,560,000 made-up rows shaped like the second site (PERF_357_KEEP=1 reuses them), the page's queries
 *   before and after the migration, warm (pool bigger than the table) and cold-ish (1.5 GB pool), EXPLAIN and EXPLAIN
 *   ANALYZE, the migration's build time with writes running beside it, and the index sizes. PERF_357_OUT: JSON file.
 */
class RtsPerfTest extends TestCase
{
    private const ENV = ['PERF_DB_HOST', 'PERF_DB_PORT', 'PERF_DB_USER', 'PERF_DB_PASSWORD', 'PERF_DB_DATABASE'];

    private const TOTAL = 2_560_000;

    /** Ranges timed: [label, from, to]. Densities follow the seed below. */
    private const RANGES = [
        ['default (Dec 1-6, ~104 k rows)', '2026-12-01', '2026-12-06'],
        ['one quiet month (Mar, ~124 k rows)', '2026-03-01', '2026-03-31'],
        ['one busy month (Nov, ~510 k rows)', '2026-11-01', '2026-11-30'],
        ['old default (Nov 1 - Dec 6, ~612 k rows)', '2026-11-01', '2026-12-06'],
        ['three busy months (Sep-Nov, ~1.12 M rows)', '2026-09-01', '2026-11-30'],
        ['the cap, 93 busiest days (Sep 5 - Dec 6, ~1.2 M rows)', '2026-09-05', '2026-12-06'],
    ];

    private ?array $events = null;

    private array $out = [];

    private function usePerfDatabase(): void
    {
        if (getenv('PERF_357') !== '1') $this->markTestSkipped('perf only: set PERF_357=1 and every PERF_DB_*');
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
            if ($this->events !== null) $this->events[] = ['sql' => $q->sql, 'bindings' => $q->bindings, 'ms' => $q->time];
        });
    }

    private function migration(): object
    {
        return require base_path(RtsTestCase::MIGRATION);
    }

    /** from_jnts with the live columns (migrations up to 2026-11-29) and the live indexes (spec 350's list). */
    private function createLiveTable(): void
    {
        DB::statement('DROP TABLE IF EXISTS from_jnts');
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
    }

    // ------------------------------------------------------------------ same output on MySQL

    public function test_same_output_and_migration_on_mysql(): void
    {
        $this->usePerfDatabase();
        if (Schema::hasTable('from_jnts') && DB::table('from_jnts')->count() > 100_000) {
            $this->fail('Refusing: from_jnts here has the big timing table. Point PERF_DB_DATABASE at another throwaway database.');
        }
        $this->createLiveTable();
        foreach (array_chunk(RtsFixture::rows(), 500) as $chunk) {
            DB::table('from_jnts')->insert(array_map(fn ($r) => $r + ['status_logs' => '[]'], $chunk));
        }
        // 60,000 older rows outside every range, so each range is a small part of the table and the base query reads it
        // through idx_from_jnts_submission_time as it does on live (EXPLAIN in the spec). On a table the range nearly
        // fills, MySQL reads the whole table in id order instead, and the base lists its groups in that order.
        DB::statement('SET SESSION cte_max_recursion_depth = 70000');
        DB::statement("INSERT INTO from_jnts (submission_time, sender, item_name, cod, status, rts_reason, status_logs)
            WITH RECURSIVE s(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM s WHERE n < 59999)
            SELECT TIMESTAMP('2025-01-01') + INTERVAL n * 360 SECOND, CONCAT('Old Shop ', n % 50), CONCAT('Old Item ', n % 70), '499',
                   ELT(1 + n % 4, 'Delivered', 'Returned', 'In Transit', 'Detained'), NULL, '[]' FROM s");
        DB::statement('ANALYZE TABLE from_jnts');

        $m = $this->migration();
        $this->compareAllRanges('without rts_flags');

        $m->up();
        $this->assertTrue($this->columnExists(), 'up adds rts_flags');
        $this->assertTrue($this->indexExists(), 'up adds the index');
        $this->assertSame(0, (int) DB::selectOne("SELECT COUNT(*) AS c FROM from_jnts WHERE rts_flags <> (
              (CASE WHEN LOWER(status) LIKE '%return%' OR LOWER(status) LIKE '%rts%' THEN 1
                    WHEN TRIM(COALESCE(rts_reason,'')) <> '' AND LOWER(status) NOT LIKE '%delivered%' AND LOWER(status) NOT LIKE '%returned%' THEN 1
                    ELSE 0 END)
            + 2 * (CASE WHEN LOWER(status) LIKE '%delivered%' THEN 1 ELSE 0 END)
            + 4 * (CASE WHEN LOWER(status) LIKE '%problem%' THEN 1 ELSE 0 END)
            + 8 * (CASE WHEN LOWER(status) LIKE '%detain%' THEN 1 ELSE 0 END))")->c, 'rts_flags equals the CASEs on every row');
        $this->assertSame(['submission_time', 'sender', 'item_name', 'cod', 'rts_flags'], $this->indexColumns());
        $this->compareAllRanges('with rts_flags');

        // The page's queries are read from the new index alone.
        $plans = $this->explainHead('2026-11-01', '2026-11-30');
        foreach ($plans as $label => $rows) {
            $this->assertSame('idx_from_jnts_rts_cover', $rows[0]['key'], "$label uses the covering index");
            $this->assertStringContainsString('Using index', (string) $rows[0]['Extra'], "$label reads only the index");
        }

        $m->up();   // nothing to do
        $this->assertSame(5, count($this->indexColumns()));
        $m->down();
        $this->assertFalse($this->columnExists());
        $this->assertFalse($this->indexExists());
        $this->assertTrue((bool) DB::selectOne("SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts' AND INDEX_NAME = 'idx_from_jnts_submission_time' LIMIT 1"), 'the old index stays');
        $m->down();  // nothing left: still fine
        $this->compareAllRanges('after down');
        $m->up();
        $this->assertTrue($this->indexExists());
        $this->compareAllRanges('after up again');

        // The live types are checked before the index is built: a column that would push the key past 3072 bytes stops it.
        $m->down();
        DB::statement('ALTER TABLE from_jnts MODIFY cod VARCHAR(300) NULL');
        try {
            $m->up();
            $this->fail('up should refuse a key over 3072 bytes');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('3072', $e->getMessage());
        }
        $this->assertTrue($this->columnExists(), 'the column step is done; the index waits');
        $this->assertFalse($this->indexExists());
        DB::statement('ALTER TABLE from_jnts MODIFY cod VARCHAR(255) NULL');
        $m->up();
        $this->assertTrue($this->indexExists(), 'a second run finishes the index');
    }

    private function compareAllRanges(string $state): void
    {
        foreach (RtsFixture::RANGES as [$from, $to]) {
            $req = fn () => Request::create('/jnt_rts', 'GET', ['from' => $from, 'to' => $to]);
            $before = (new RtsBefore357())->rtsView($req());
            $now = app(FromJntController::class)->rtsView($req());
            $this->assertInstanceOf(View::class, $before);
            $this->assertInstanceOf(View::class, $now);
            foreach (['results', 'full', 'projection', 'itemOptions', 'from', 'to'] as $k) {
                $b = $before->getData()[$k] ?? null;
                $n = $now->getData()[$k] ?? null;
                $this->assertSame($b instanceof \Illuminate\Support\Collection ? $b->all() : $b, $n instanceof \Illuminate\Support\Collection ? $n->all() : $n, "$state, $k, $from .. $to");
            }
        }
    }

    private function columnExists(): bool
    {
        return (bool) DB::selectOne("SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts' AND COLUMN_NAME = 'rts_flags'");
    }

    private function indexExists(): bool
    {
        return $this->indexColumns() !== [];
    }

    private function indexColumns(): array
    {
        return collect(DB::select("SELECT COLUMN_NAME AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts' AND INDEX_NAME = 'idx_from_jnts_rts_cover' ORDER BY SEQ_IN_INDEX"))->pluck('c')->all();
    }

    // ------------------------------------------------------------------ timing

    /** 2,560,000 rows: ~4 k a day from 2025-10-02, then Sep 2026 ~8 k, Oct ~12 k, Nov 1 - Dec 6 ~17 k a day (live: 621 k in 36 days). */
    private function seedBig(): void
    {
        if (getenv('PERF_357_KEEP') === '1' && Schema::hasTable('from_jnts') && (int) DB::table('from_jnts')->max('id') === self::TOTAL) return;

        $this->createLiveTable();
        DB::statement('DROP TABLE IF EXISTS seq357');
        DB::statement('CREATE TABLE seq357 (n INT UNSIGNED PRIMARY KEY)');
        DB::statement('SET SESSION cte_max_recursion_depth = 20000');
        DB::statement('INSERT INTO seq357 WITH RECURSIVE s(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM s WHERE n < 9999) SELECT n FROM s');

        $item = 'FLOOR(POW((CRC32(CONCAT(\'i\', n)) % 1000000) / 1000000, 2) * 800)';
        $time = "(CASE
                    WHEN n < 1336000 THEN TIMESTAMP('2025-10-02') + INTERVAL FLOOR(n * 21.6) SECOND
                    WHEN n < 1576000 THEN TIMESTAMP('2026-09-01') + INTERVAL FLOOR((n - 1336000) * 10.8) SECOND
                    WHEN n < 1948000 THEN TIMESTAMP('2026-10-01') + INTERVAL FLOOR((n - 1576000) * 7.2) SECOND
                    ELSE TIMESTAMP('2026-11-01') + INTERVAL FLOOR((n - 1948000) * 5.08) SECOND
                  END) + INTERVAL (CRC32(CONCAT('j', n)) % 3600) SECOND";
        $status = "ELT(1 + (CASE
                    WHEN h < 45 THEN 0 WHEN h < 55 THEN 1 WHEN h < 63 THEN 2 WHEN h < 68 THEN 3 WHEN h < 71 THEN 4
                    WHEN h < 73 THEN 5 WHEN h < 83 THEN 6 WHEN h < 88 THEN 7 WHEN h < 93 THEN 8 ELSE 9 END),
                  'Delivered', 'In Transit', 'Returned', 'For Return', 'Problematic Processing', 'Detained', 'Delivering', 'RTS', 'Out for Delivery', 'Pick Up')";
        $logs = "REPEAT('{\"batch_at\":\"2026-11-01 10:00:00\",\"upload_log_id\":1,\"from\":\"In Transit\",\"to\":\"In Transit\"},', 6)";

        for ($hi = 0; $hi < intdiv(self::TOTAL, 10000); $hi += 16) {
            DB::statement("INSERT INTO from_jnts (submission_time, waybill_number, receiver, receiver_cellphone, sender, item_name, cod, remarks,
                    province, city, barangay, total_shipping_cost, rts_reason, status, signingtime, status_logs, created_at, updated_at, address)
                SELECT t, CONCAT('JT', LPAD(n, 13, '0')), CONCAT('Receiver Name ', n % 5000), CONCAT('0917', LPAD(n % 10000000, 7, '0')),
                    CONCAT(ELT(1 + (i * 7 + CRC32(CONCAT('s', n)) % 3) % 12, 'Glowup', 'Herbalista', 'Purely', 'Kalusugan', 'Ganda', 'Lakas', 'Sigla', 'Bango', 'Linis', 'Tibay', 'Saya', 'Ligaya'),
                           ' ', ELT(1 + i % 5, 'Shop', 'Store', 'PH', 'Trading', 'Online'), ' ', i % 40),
                    CONCAT(1 + i % 3, ' x ', ELT(1 + i % 8, 'Herbal', 'Organic', 'Premium', 'Classic', 'Natural', 'Slim', 'Glow', 'Fresh'), ' ',
                           ELT(1 + (i DIV 8) % 10, 'Coffee', 'Soap', 'Serum', 'Tea', 'Lotion', 'Capsules', 'Oil', 'Cream', 'Juice', 'Powder'), ' ', i, 'ml'),
                    ELT(1 + i % 12, '499', '599', '699', '799', '899', '999', '1099', '1199', '1299', '1499', '1799', '1999'),
                    'Handle with care, call before delivery', 'Metro Manila', 'Quezon City', CONCAT('Barangay ', n % 900), 85.00,
                    IF(CRC32(CONCAT('r', n)) % 100 < 12, 'Refused to accept', NULL), $status,
                    IF(h < 45, t + INTERVAL 3 DAY, NULL), $logs, t, t,
                    CONCAT('Block ', n % 90, ' Lot ', n % 40, ', Sampaguita Street, Barangay ', n % 900, ', Quezon City, Metro Manila')
                FROM (SELECT n, $time AS t, $item AS i, CRC32(CONCAT('t', n)) % 100 AS h
                        FROM (SELECT b.n * 10000 + a.n AS n FROM seq357 a JOIN seq357 b ON b.n BETWEEN $hi AND " . ($hi + 15) . ") x
                       WHERE n < " . self::TOTAL . ") y
                ORDER BY n");
        }
        DB::statement('DROP TABLE seq357');
        DB::statement('ANALYZE TABLE from_jnts');
    }

    /** One run of the page's controller for a range: total ms and ms per query, by part. */
    private function runOnce(object $controller, string $from, string $to): array
    {
        $this->events = [];
        $t = hrtime(true);
        $view = $controller->rtsView(Request::create('/jnt_rts', 'GET', ['from' => $from, 'to' => $to]));
        $total = (hrtime(true) - $t) / 1e6;
        $parts = [];
        foreach ($this->events as $e) {
            if (!str_contains($e['sql'], 'from_jnts') || str_contains($e['sql'], 'information_schema')) continue;
            $name = str_contains($e['sql'], 'group by') ? 'table' : (str_contains($e['sql'], 'distinct') ? 'items' : 'donut');
            $parts[$name] = ($parts[$name] ?? 0) + $e['ms'];
        }
        $this->events = null;
        $this->assertInstanceOf(View::class, $view);

        return ['total' => $total, 'parts' => $parts, 'groups' => count($view->getData()['results'])];
    }

    /** One uncounted run, then $n counted: average and max of the total, average per query. */
    private function measure(object $controller, string $from, string $to, int $n): array
    {
        $this->runOnce($controller, $from, $to);
        $runs = [];
        for ($i = 0; $i < $n; $i++) $runs[] = $this->runOnce($controller, $from, $to);
        $parts = [];
        foreach (array_keys($runs[0]['parts']) as $p) $parts[$p] = round(array_sum(array_column(array_column($runs, 'parts'), $p)) / $n);

        return ['avg_ms' => round(array_sum(array_column($runs, 'total')) / $n), 'max_ms' => round(max(array_column($runs, 'total'))),
                'parts_avg_ms' => $parts, 'groups' => $runs[0]['groups']];
    }

    /** One run with a 1.5 GB buffer pool (the smallest this server accepts at 6 instances), which the 2.4 GB table doesn't fit in (pages of earlier runs may still be cached). */
    private function measureCold(object $controller, string $from, string $to): array
    {
        $this->setPool(1536 << 20);
        $r = $this->runOnce($controller, $from, $to);

        return ['ms' => round($r['total']), 'parts_ms' => array_map('round', $r['parts'])];
    }

    private function setPool(int $bytes): void
    {
        // MySQL rounds the size up to a multiple of chunk size × instances (here 128 MB × 6).
        $unit = (int) DB::selectOne('SELECT @@innodb_buffer_pool_chunk_size * @@innodb_buffer_pool_instances AS u')->u;
        $bytes = (int) (ceil($bytes / $unit) * $unit);
        DB::statement("SET GLOBAL innodb_buffer_pool_size = $bytes");
        for ($i = 0; $i < 600; $i++) {
            $code = DB::selectOne("SHOW STATUS LIKE 'Innodb_buffer_pool_resize_status_code'");
            if ((int) DB::selectOne('SELECT @@GLOBAL.innodb_buffer_pool_size AS v')->v === $bytes && (int) ($code->Value ?? 0) === 0) return;
            if ((int) ($code->Value ?? 0) === 7) {   // 7 = failed; 1-6 are the steps of a resize in progress
                $this->fail('buffer pool resize to ' . ($bytes >> 20) . ' MB failed: ' . DB::selectOne("SHOW STATUS LIKE 'Innodb_buffer_pool_resize_status'")->Value);
            }
            usleep(200_000);
        }
        $this->fail('buffer pool resize did not finish');
    }

    /** EXPLAIN of the three queries the page sends for a range (this code). */
    private function explainHead(string $from, string $to): array
    {
        return $this->explainOf(app(FromJntController::class), $from, $to);
    }

    private function explainOf(object $controller, string $from, string $to, bool $analyze = false): array
    {
        $this->events = [];
        $controller->rtsView(Request::create('/jnt_rts', 'GET', ['from' => $from, 'to' => $to]));
        $queries = array_values(array_filter($this->events, fn ($e) => str_contains($e['sql'], 'from_jnts') && !str_contains($e['sql'], 'information_schema')));
        $this->events = null;

        $out = [];
        foreach ($queries as $q) {
            $label = str_contains($q['sql'], 'group by') ? 'table' : (str_contains($q['sql'], 'distinct') ? 'items' : 'donut');
            $out[$label] = array_map(fn ($r) => (array) $r, DB::select('EXPLAIN ' . $q['sql'], $q['bindings']));
            if ($analyze) $out[$label . ' (analyze)'] = DB::selectOne('EXPLAIN ANALYZE ' . $q['sql'], $q['bindings'])->EXPLAIN ?? null;
        }

        return $out;
    }

    private function indexSizes(): array
    {
        DB::statement('ANALYZE TABLE from_jnts');
        $rows = DB::select("SELECT index_name AS i, stat_value * @@innodb_page_size AS b FROM mysql.innodb_index_stats
                             WHERE database_name = DATABASE() AND table_name = 'from_jnts' AND stat_name = 'size' ORDER BY index_name");
        $t = DB::selectOne("SELECT DATA_LENGTH AS d, INDEX_LENGTH AS x, TABLE_ROWS AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'from_jnts'");

        return ['indexes_mb' => collect($rows)->mapWithKeys(fn ($r) => [$r->i => round($r->b / 1048576, 1)])->all(),
                'data_mb' => round($t->d / 1048576), 'all_indexes_mb' => round($t->x / 1048576), 'rows_estimate' => (int) $t->r];
    }

    public function test_timing(): void
    {
        $this->usePerfDatabase();
        $runs = max(1, (int) (getenv('PERF_357_RUNS') ?: 3));
        $warmPool = 6 << 30;

        $t = hrtime(true);
        $this->seedBig();
        $this->out['seed_s'] = round((hrtime(true) - $t) / 1e9);
        if (getenv('PERF_357_SEED_ONLY') === '1') {
            fwrite(STDERR, json_encode($this->out + ['sizes' => $this->indexSizes()], JSON_PRETTY_PRINT) . "\n");
            $this->assertTrue(true);

            return;
        }
        $m = $this->migration();
        $m->down();   // base state: no rts_flags, no covering index
        $this->out['rows'] = (int) DB::table('from_jnts')->count();
        foreach (self::RANGES as [$label, $from, $to]) {
            $this->out['range_rows'][$label] = (int) DB::table('from_jnts')->whereBetween('submission_time', ["$from 00:00:00", "$to 23:59:59"])->count();
        }
        $this->out['sizes_before'] = $this->indexSizes();

        $base = new RtsBefore357();
        $head = app(FromJntController::class);

        // ---- before: base code, no covering index
        $this->out['explain_before'] = $this->explainOf($base, '2026-11-01', '2026-11-30', true);
        foreach (self::RANGES as [$label, $from, $to]) $this->out['cold_before'][$label] = $this->measureCold($base, $from, $to);
        $this->setPool($warmPool);
        foreach (self::RANGES as [$label, $from, $to]) $this->out['warm_before'][$label] = $this->measure($base, $from, $to, $runs);

        // ---- the migration, with writes going on beside it (an event inserting and updating rows every 0.1 s)
        DB::statement('DROP TABLE IF EXISTS write_probe');
        DB::statement('CREATE TABLE write_probe (id INT AUTO_INCREMENT PRIMARY KEY, at DATETIME(6), ms DECIMAL(10,3), what VARCHAR(10))');
        DB::unprepared('DROP EVENT IF EXISTS probe357');
        DB::unprepared("CREATE EVENT probe357 ON SCHEDULE EVERY 1 SECOND DO BEGIN
              DECLARE k INT DEFAULT 0; DECLARE t0 DATETIME(6); DECLARE rid BIGINT;
              WHILE k < 10 DO
                -- The id is worked out first: RAND() in the WHERE would be evaluated per row and scan the table.
                SET rid = 1 + FLOOR(RAND() * 2560000); SET t0 = SYSDATE(6);
                UPDATE from_jnts SET status = IF(status = 'In Transit', 'Delivered', 'In Transit') WHERE id = rid;
                INSERT INTO write_probe (at, ms, what) VALUES (t0, TIMESTAMPDIFF(MICROSECOND, t0, SYSDATE(6)) / 1000, 'update');
                SET t0 = SYSDATE(6);
                INSERT INTO from_jnts (submission_time, sender, item_name, cod, status) VALUES (NOW(), 'Probe Shop', '1 x Probe', '499', 'In Transit');
                INSERT INTO write_probe (at, ms, what) VALUES (t0, TIMESTAMPDIFF(MICROSECOND, t0, SYSDATE(6)) / 1000, 'insert');
                DO SLEEP(0.1); SET k = k + 1;
              END WHILE; END");
        DB::statement('SET GLOBAL event_scheduler = ON');
        sleep(3);
        $start = DB::selectOne('SELECT SYSDATE(6) AS t')->t;
        $t = hrtime(true);
        $m->up();
        $this->out['migration_s'] = round((hrtime(true) - $t) / 1e9, 1);
        $end = DB::selectOne('SELECT SYSDATE(6) AS t')->t;
        sleep(3);
        DB::unprepared('DROP EVENT probe357');
        sleep(2);
        foreach (['during' => [$start, $end]] as $k => [$a, $b]) {
            $this->out['writes_during_migration'] = array_map(fn ($r) => (array) $r, DB::select(
                "SELECT what, COUNT(*) AS n, ROUND(AVG(ms), 1) AS avg_ms, MAX(ms) AS max_ms FROM write_probe WHERE at BETWEEN ? AND ? GROUP BY what", [$a, $b]));
        }
        $this->out['writes_outside_migration'] = array_map(fn ($r) => (array) $r, DB::select(
            "SELECT what, COUNT(*) AS n, ROUND(AVG(ms), 1) AS avg_ms, MAX(ms) AS max_ms FROM write_probe WHERE at < ? OR at > ? GROUP BY what", [$start, $end]));
        DB::table('from_jnts')->where('sender', 'Probe Shop')->delete();
        DB::statement('DROP TABLE write_probe');
        $this->out['sizes_after'] = $this->indexSizes();

        // ---- after: this code, with the covering index
        $this->out['explain_after'] = $this->explainOf($head, '2026-11-01', '2026-11-30', true);
        foreach (self::RANGES as [$label, $from, $to]) $this->out['cold_after'][$label] = $this->measureCold($head, $from, $to);
        $this->setPool($warmPool);
        foreach (self::RANGES as [$label, $from, $to]) $this->out['warm_after'][$label] = $this->measure($head, $from, $to, $runs);
        // The base code once the index is there (a deploy whose code is older than the migration, or the reverse).
        $this->out['warm_base_with_index']['one busy month (Nov, ~510 k rows)'] = $this->measure($base, '2026-11-01', '2026-11-30', $runs);

        // ---- a second build of the index alone, without writes, for its time
        DB::statement('ALTER TABLE from_jnts DROP INDEX idx_from_jnts_rts_cover, ALGORITHM=INPLACE, LOCK=NONE');
        $t = hrtime(true);
        $m->up();
        $this->out['index_build_alone_s'] = round((hrtime(true) - $t) / 1e9, 1);

        $json = json_encode($this->out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($file = getenv('PERF_357_OUT')) file_put_contents($file, $json);
        fwrite(STDERR, $json . "\n");
        $this->assertTrue(true);
    }
}

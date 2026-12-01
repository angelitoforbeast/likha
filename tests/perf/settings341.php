<?php

/**
 * Spec 341: times /chatblast/page-settings with and without the customer count, on a throwaway local MySQL with made-up
 * rows. It shows what can be slow on this data, not the cause on a live site. It never reads .env, and it refuses any
 * database other than 127.0.0.1:3341, schema settings341, with its data folder in storage/framework/testing/mysql341.
 *
 * Start an installed MySQL by hand (no downloads), with nothing else on port 3341:
 *   mysqld --no-defaults --initialize-insecure --datadir=<root>/storage/framework/testing/mysql341
 *   mysqld --no-defaults --datadir=<same> --port=3341 --bind-address=127.0.0.1 --mysqlx=0 --skip-log-bin --innodb-buffer-pool-size=512M
 * Then: php tests/perf/settings341.php migrate | seed | orders | ready <pages> | same | explain | compare <case> <loads> | together <people> | size
 * Afterwards: mysqladmin --no-defaults -h127.0.0.1 -P3341 -uroot shutdown, and delete mysql341 and perf341 there.
 *
 * CODE341 is the folder whose app code runs, the default is this project. compare takes turns between the base, in
 * storage/framework/testing/base341 (the files of e6a12a31 and a copy of vendor), and this project. Every load is a whole
 * request (middleware, controller and view) in a new process. The cache is the file store.
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$base = $root . '/storage/framework/testing/base341';
$code = str_replace('\\', '/', getenv('CODE341') ?: $root);
$work = $root . '/storage/framework/testing/perf341';
if (!in_array($code, [$root, $base], true)) exit("Refusing to run: unknown code folder.\n");
$side = $code === $root ? 'head' : 'base';
foreach (['/cache', "/views-$side", '/env'] as $d) @mkdir($work . $d, 0777, true);

foreach ([
    'APP_ENV' => 'perf341', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'APP_DEBUG' => 'false',
    'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3341', 'DB_DATABASE' => 'settings341', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SOCKET' => '',
    'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'single',
    'GATEWAY_URL' => '', 'GATEWAY_URLS' => '', 'GATEWAY_TYPING' => 'false', 'GATEWAY_FAILOVER' => 'false', 'FORBEAST_SITE_KEY' => '', 'TELESMS_URL' => '',
] as $k => $v) {
    putenv($k . '=' . $v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $code . '/vendor/autoload.php';
$app = require $code . '/bootstrap/app.php';
$app->useEnvironmentPath($work . '/env'); // an empty folder: no .env is read
if (is_file($code . '/bootstrap/cache/config.php')) exit("Refusing to run: the config is cached.\n");
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.stores.file.path' => $work . '/cache', 'cache.stores.file.lock_path' => $work . '/cache',
    'logging.channels.single.path' => "$work/$side.log", 'view.compiled' => "$work/views-$side"]);
// The app already opened its cache while starting, in its default folder: open it again in this one, which both sides share.
Illuminate\Support\Facades\Cache::purge('file');
if (str_replace('\\', '/', Illuminate\Support\Facades\Cache::store('file')->getStore()->getDirectory()) !== $work . '/cache') exit("Refusing to run: not the perf341 cache folder.\n");

use App\Models\User;
use App\Services\PageSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();

// Only our own server: checked on a connection without a schema, before anything is created.
$c = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $c['host'] !== '127.0.0.1' || (string) $c['port'] !== '3341' || $c['database'] !== 'settings341') exit("Refusing to run: not the perf341 settings.\n");
$pdo = new PDO('mysql:host=127.0.0.1;port=3341', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dir = rtrim(str_replace('\\', '/', (string) $pdo->query('SELECT @@datadir')->fetchColumn()), '/');
if (strcasecmp($dir, $root . '/storage/framework/testing/mysql341') !== 0) exit("Refusing to run: not the perf341 data folder.\n");

const PAGES = 180;
const PSIDS = 2650000;        // the rows the slow query examined on Incepxion
const SETTINGS = 388000;      // spec 333: about 388,000 rows, 16,400 of them active
const ACTIVE = 16400;
const MESSAGES = 919000;      // spec 331: up to 919,000 rows read
const ORDERS = 473000;        // the size of spec 326's test data, 215,000 in the last 30 days
const RUNS = 30000;           // a guess, not a known size: one sync per page per night for about 5.5 months

const POLL_SINCE = 600;       // the poll of a page that has just synced

$cmd = $argv[1] ?? '';

if ($cmd === 'migrate') {
    $pdo->exec('DROP DATABASE IF EXISTS settings341');
    $pdo->exec('CREATE DATABASE settings341 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $failed = [];
    foreach (glob($root . '/database/migrations/*.php') as $file) {
        try {
            Artisan::call('migrate', ['--path' => $file, '--realpath' => true, '--force' => true]);
        } catch (Throwable $e) {
            $failed[] = basename($file) . ': ' . mb_substr(strtok($e->getMessage(), "\n"), 0, 140);
        }
    }
    echo 'MySQL ' . $pdo->query('SELECT VERSION()')->fetchColumn() . ', migrations skipped: ' . count($failed) . "\n  " . implode("\n  ", $failed) . "\n";
    exit;
}

// A trigger sets ts_date from the date at the end of TIMESTAMP. 215,000 orders are in the last 30 days, the rest before them.
$orders = function () {
    DB::statement("INSERT INTO macro_output (PAGE, fb_name, `TIMESTAMP`, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(FLOOR(" . PAGES . " * POW((n * 7919 MOD 10007) / 10007, 2)) + 1, 3, '0')), CONCAT('Buyer ', n),
            CONCAT('10:00 ', DATE_FORMAT(CURDATE() - INTERVAL IF(n < 215000, n MOD 30, 31 + n MOD 60) DAY, '%d-%m-%Y')), NOW(), NOW() FROM nums WHERE n < " . ORDERS);
};
$nums = function () {
    DB::statement('CREATE TABLE nums (n INT PRIMARY KEY)');
    $digits = implode(' UNION ALL ', array_map(fn ($d) => "SELECT $d AS d", range(0, 9)));
    $six = implode(' JOIN ', array_map(fn ($i) => "($digits) d$i", range(0, 5)));
    DB::statement('INSERT INTO nums SELECT ' . implode(' + ', array_map(fn ($i) => "d$i.d * " . 10 ** $i, range(0, 5))) . " FROM $six");
};

if ($cmd === 'orders') { // only the orders again
    $nums();
    DB::table('macro_output')->truncate();
    $orders();
    DB::statement('DROP TABLE nums');
    DB::select('ANALYZE TABLE macro_output');
    echo DB::table('macro_output')->count() . ' orders, in 30 days: ' . DB::table('macro_output')->where('ts_date', '>=', now('Asia/Manila')->subDays(30)->toDateString())->count() . "\n";
    Cache::flush();
    exit;
}

if ($cmd === 'ready') {
    // How many pages still need a real send to be Ready decides how much ChatblastReady reads from botcake_messages. The
    // seed leaves 135 of 180 that way; this leaves the first $argv[2] of them. The real share isn't known.
    $keep = (int) ($argv[2] ?? 9);
    $s = app(PageSettings::class);
    for ($p = 1, $left = 0; $p <= PAGES; $p++) {
        if ($p % 4 === 0) continue;
        if (++$left > $keep) $s->set(sprintf('Perf Page %03d', $p), 'botcake', 'test_ok', 'ok', false, null, true);
    }
    DB::select('ANALYZE TABLE page_settings');
    Cache::flush();
    echo 'pages without a test: ' . (PAGES - DB::table('page_settings')->where('active', true)->where('key', 'test_ok')->count()) . "\n";
    exit;
}

if ($cmd === 'seed') {
    $t0 = hrtime(true);
    $user = User::create(['name' => 'Perf CEO', 'email' => 'perf341@example.test', 'password' => 'perf341-local-only']);
    $user->employeeProfile()->update(['role' => 'CEO']);
    $done = function (string $what) use (&$t0) { echo $what . ': ' . round((hrtime(true) - $t0) / 1e9) . " s\n"; };

    $nums();

    // The settings of the pages: what the grid, Ready and the plan use, then other keys up to ACTIVE rows.
    $s = app(PageSettings::class);
    for ($p = 1; $p <= PAGES; $p++) {
        $page = sprintf('Perf Page %03d', $p);
        foreach (['page_id' => (string) (900000000 + $p), 'flow.shipping' => (string) (5000 + $p), 'field.message' => (string) (7000 + $p), 'template.shipping' => 'post_order'] as $k => $v) $s->set($page, 'botcake', $k, $v, false, null, true);
        $s->set($page, 'botcake', 'token', 'perf-token-' . $p, true, null, true);
        if ($p % 3) $s->set($page, 'botcake', 'token_status', 'ok 2026-11-30 09:00', false, null, true);
        if ($p % 4 === 0) $s->set($page, 'botcake', 'test_ok', 'ok', false, null, true);
    }
    $left = ACTIVE - DB::table('page_settings')->where('active', true)->count();
    DB::statement("INSERT INTO page_settings (page_name, provider, `key`, value, is_secret, active, created_by, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(n MOD " . PAGES . " + 1, 3, '0')), 'chatbot', CONCAT('content_', n DIV " . PAGES . "), REPEAT('Hello po, COD. ', 1 + n MOD 18), 0, 1, $user->id, NOW() - INTERVAL n MOD 900 HOUR, NOW() FROM nums WHERE n < $left");
    DB::statement("INSERT INTO page_settings (page_name, provider, `key`, value, is_secret, active, replaced_at, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(n MOD " . PAGES . " + 1, 3, '0')), IF(n MOD 5 = 0, 'botcake', 'chatbot'), IF(n MOD 5 = 0, 'image.check', CONCAT('content_', n MOD 90)), REPEAT('Old value po. ', 5 + n MOD 25), 0, 0, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL n MOD 2000 HOUR, NOW()
        FROM nums WHERE n < " . (SETTINGS - ACTIVE));
    $done('page_settings');

    // Customers: 1 in 10 has no page id, 1 in 50 has an unknown one, some have an old name or other spelling, 1 in 12 isn't available.
    for ($from = 0; $from < PSIDS; $from += 250000) {
        $to = min(PSIDS, $from + 250000) - $from;
        DB::statement("INSERT INTO botcake_psids (page, page_id, fb_name, psid, status, source, phone_numbers, botcake_customer_id, name_key, subscribed_at, last_interactive_at, created_at, updated_at)
            SELECT CASE WHEN x.i MOD 37 = 0 THEN CONCAT('Old Page ', LPAD(x.p, 3, '0')) WHEN x.i MOD 41 = 0 THEN CONCAT(' PERF PAGE ', LPAD(x.p, 3, '0')) ELSE CONCAT('Perf Page ', LPAD(x.p, 3, '0')) END,
                CASE WHEN x.i MOD 10 = 0 THEN NULL WHEN x.i MOD 50 = 1 THEN '123' ELSE 900000000 + x.p END,
                CONCAT('Customer ', x.i), 24000000000000000 + x.i, IF(x.i MOD 12 = 0, 'inactive', 'available'), 'api', '[\"09170000000\"]', CONCAT('c-', x.i, '-0123456789abcdef'),
                CONCAT('customer ', x.i), NOW() - INTERVAL x.i MOD 9000000 SECOND, NOW() - INTERVAL x.i MOD 4000000 SECOND, NOW(), NOW()
            FROM (SELECT n + $from AS i, (n * 7919) MOD " . PAGES . " + 1 AS p FROM nums WHERE n < $to) x");
        $done('botcake_psids ' . ($from + $to));
    }

    DB::statement("INSERT INTO botcake_messages (page_name, waybill, kind, day, psid, text, status, reason, steps, is_test, dedupe_key, queued_at, sent_at, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(n MOD " . PAGES . " + 1, 3, '0')), CONCAT('JT', n), 'in_transit', 1, n, REPEAT('Update po. ', 15),
            CASE WHEN n MOD 25 = 0 THEN 'failed' WHEN n MOD 9 = 0 THEN 'no_psid' ELSE 'sent' END, IF(n MOD 25 = 0, 'The flow was not sent (HTTP 400)', NULL),
            IF(n MOD 25 = 0, JSON_ARRAY(JSON_OBJECT('step', 'flow', 'http', 400, 'response', REPEAT('error ', 20))), NULL), 0, CONCAT('d', n),
            NOW() - INTERVAL n * 8 SECOND, NOW() - INTERVAL n * 8 SECOND, NOW() - INTERVAL n * 8 SECOND, NOW() FROM nums WHERE n < " . MESSAGES);
    $done('botcake_messages');

    $orders();
    $done('macro_output');

    // Syncs: one per page per night; a few failed or weren't finished.
    DB::statement("INSERT INTO botcake_psid_import_runs (source, status, page_name, stop_reason, read_kind, start_batch, batches_read, customers_new, customers_updated, stop_date, subscribed_oldest, subscribed_newest, created_at, updated_at)
        SELECT 'api', IF(x.n MOD 97 = 0, 'failed', 'done'), CONCAT('Perf Page ', LPAD(x.p, 3, '0')), IF(x.n MOD 97 = 0, 'error', IF(x.n MOD 31 = 0, 'time', 'date')), IF(x.d MOD 7 = 0, 'window', 'by_date'), 1, 20, 12, 30,
            CURDATE() - INTERVAL x.d + 2 DAY, CURDATE() - INTERVAL x.d + 2 DAY, CURDATE() - INTERVAL x.d DAY, NOW() - INTERVAL x.d DAY, NOW() - INTERVAL x.d DAY
        FROM (SELECT n, n MOD " . PAGES . " + 1 AS p, " . intdiv(RUNS, PAGES) . " - n DIV " . PAGES . " AS d FROM nums WHERE n < " . RUNS . ') x');
    DB::statement('DROP TABLE nums');
    foreach (['botcake_psids', 'page_settings', 'botcake_messages', 'macro_output', 'botcake_psid_import_runs'] as $table) {
        DB::select("ANALYZE TABLE $table");
        echo $table . ': ' . DB::table($table)->count() . " rows\n";
    }
    echo 'active settings: ' . DB::table('page_settings')->where('active', true)->count() . ', orders in 30 days: ' . DB::table('macro_output')->where('ts_date', '>=', now('Asia/Manila')->subDays(30)->toDateString())->count() . "\n";
    echo 'data: ' . round(DB::selectOne('SELECT SUM(data_length + index_length) AS b FROM information_schema.tables WHERE table_schema = DATABASE()')->b / 1048576) . " MB\n";
    Cache::flush();
    exit;
}

$page = '/chatblast/page-settings';
// What each case asks for, and which caches are empty. page: the Laravel caches are empty, as after 10 minutes without a visit.
$cases = [
    'page'   => ['GET', $page, true],
    'warm'   => ['GET', $page, false],
    'poll'   => ['GET', $page . '/grid?since=' . urlencode(now()->subSeconds(POLL_SINCE)->format('Y-m-d H:i:s')), false],
    'counts' => ['GET', $page . '/customer-counts', true],
    'cached' => ['GET', $page . '/customer-counts', false],
    // For together, which empties the caches once itself.
    'page1'   => ['GET', $page, false],
    'counts1' => ['GET', $page . '/customer-counts', false],
];

/** One request: [ms, status, bytes, queries (normalized SQL => [times, ms]), the response]. */
$send = function (string $case) use ($app, $cases, $page) {
    [$method, $uri, $empty] = $cases[$case];
    if ($empty) Cache::flush();
    if ($case === 'poll') DB::table('botcake_psid_import_runs')->where('id', DB::table('botcake_psid_import_runs')->max('id'))->update(['updated_at' => now()]);
    $queries = [];
    DB::listen(function ($e) use (&$queries) {
        $sql = preg_replace(['/\s+/', '/\?(, \?)+/'], [' ', '?…'], $e->sql);
        $queries[$sql] = [($queries[$sql][0] ?? 0) + 1, ($queries[$sql][1] ?? 0) + $e->time];
    });
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $request = Request::create('http://127.0.0.1' . $uri, $method, [], [], [], ['HTTP_ACCEPT' => $uri === $page ? 'text/html' : 'application/json']);
    $app->instance('request', $request);
    Auth::setUser(User::where('email', 'perf341@example.test')->firstOrFail());
    $queries = [];
    $t = hrtime(true);
    $response = $kernel->handle($request);
    $body = (string) $response->getContent();

    return [(hrtime(true) - $t) / 1e6, $response->getStatusCode(), strlen($body), $queries, $response];
};

if ($cmd === 'one') {
    [$ms, $status, $bytes, $queries] = $send($argv[2]);
    echo json_encode(['ms' => $ms, 'status' => $status, 'bytes' => $bytes, 'queries' => $queries]);
    exit;
}

/** "n loads, average …": the average first, then the maximum and how many took over 10, 30 and 60 s. */
$line = fn (array $ms) => sprintf('%d loads, average %.2f s, maximum %.2f s, over 10/30/60 s: %d/%d/%d', count($ms), array_sum($ms) / count($ms) / 1000, max($ms) / 1000,
    ...array_map(fn ($s) => count(array_filter($ms, fn ($v) => $v > $s * 1000)), [10, 30, 60]));
$start = fn (string $dir, array $args) => new Symfony\Component\Process\Process([PHP_BINARY, '-d', 'memory_limit=2G', __FILE__, ...$args], $root, ['CODE341' => $dir], null, 600);

if ($cmd === 'compare') {
    $case = $argv[2] ?? 'page';
    $loads = (int) ($argv[3] ?? 10);
    $sides = in_array($case, ['counts', 'cached'], true) ? ['head' => $root] : ['base' => $base, 'head' => $root];
    $run = function (string $dir) use ($start, $case) {
        $p = $start($dir, ['one', $case]);
        $p->mustRun();

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    };
    foreach ($sides as $dir) $run($dir); // not counted: the view is compiled, and the caches are filled when they aren't emptied
    $times = $sql = $bytes = $bad = [];
    for ($i = 0; $i < $loads; $i++) {
        foreach ($i % 2 ? array_reverse($sides, true) : $sides as $name => $dir) {
            $r = $run($dir);
            $times[$name][] = $r['ms'];
            $bytes[$name] = $r['bytes'];
            if ($r['status'] !== 200) $bad[] = "$name: HTTP " . $r['status'];
            foreach ($r['queries'] as $q => [$n, $ms]) $sql[$name][$q][] = [$n, $ms];
        }
    }
    echo "== $case\n";
    foreach ($times as $name => $ms) {
        echo "$name: " . $line($ms) . ', ' . round($bytes[$name] / 1048576, 2) . " MB, queries per load: " . round(array_sum(array_map(fn ($q) => array_sum(array_column($q, 0)), $sql[$name] ?? [])) / $loads, 1) . "\n";
        $sums = array_map(fn ($q) => [array_sum(array_column($q, 1)) / $loads, max(array_column($q, 1))], $sql[$name] ?? []);
        uasort($sums, fn ($a, $b) => $b[0] <=> $a[0]);
        foreach (array_slice($sums, 0, 12, true) as $q => [$avg, $max]) printf("  average %.1f ms, maximum %.1f ms: %s\n", $avg, $max, mb_substr($q, 0, 260));
    }
    echo $bad ? 'NOT 200: ' . implode(', ', array_unique($bad)) . "\n" : "every answer was 200\n";
    exit;
}

if ($cmd === 'together') {
    // People who open the page at the same moment with empty caches. On the base that is the page; here it's the page, then its counts.
    $people = (int) ($argv[2] ?? 5);
    foreach (['base' => [$base, ['page1']], 'head' => [$root, ['page1', 'counts1']]] as $name => [$dir, $steps]) {
        Cache::flush();
        $ran = 0; // from each process's own queries
        foreach ($steps as $step) {
            $all = [];
            for ($i = 0; $i < $people; $i++) ($all[] = $start($dir, ['one', $step]))->start();
            $ms = $status = [];
            foreach ($all as $p) {
                $p->wait();
                if (!$p->isSuccessful()) exit($p->getErrorOutput() . $p->getOutput());
                $r = json_decode($p->getOutput(), true);
                $ms[] = $r['ms'];
                $status[] = $r['status'];
                foreach ($r['queries'] as $q => [$n]) if (str_contains($q, 'COUNT(*) as n from `botcake_psids`')) $ran += $n;
            }
            sort($status);
            echo "$name $step, $people at once: " . $line($ms) . ', answers: ' . implode(' ', $status) . "\n";
        }
        echo "$name: the count query ran $ran time(s)\n";
    }
    exit;
}

if ($cmd === 'same') {
    // On MySQL (its own collation and TRIM): the new grid, plan and counts against the old code (the copy in the tests).
    Auth::setUser(User::where('email', 'perf341@example.test')->firstOrFail());
    Cache::flush();
    $old = app(Tests\Feature\PageSettings\OldPageSettingsGrid::class)->build();
    $counts = [];
    foreach ($old['rows'] as &$row) {
        $counts[$row['key']] = $row['info']['customers'];
        unset($row['info']['customers']);
    }
    unset($row);
    $new = app(App\Services\PageSettingsGrid::class)->build();
    unset($old['now'], $new['now']); // the time of each call
    echo 'the grid without the counts is ' . ($old === $new ? 'the same' : 'DIFFERENT') . ', ' . count($new['rows']) . " rows\n";
    $res = app(App\Services\PageSettingsGrid::class)->customers();
    $diff = array_filter($counts, fn ($n, $pk) => ($res['counts'][$pk] ?? 0) !== $n, ARRAY_FILTER_USE_BOTH);
    echo 'the counts are ' . ($res['status'] === 'ok' && !$diff ? 'the same' : 'DIFFERENT: ' . json_encode($diff)) . ', ' . array_sum($counts) . ' customers on ' . count($counts) . " pages of the grid\n";
    exit;
}

if ($cmd === 'explain') {
    $sql = "select LOWER(TRIM(page)) as pk, page_id as pid, COUNT(*) as n from `botcake_psids` where `source` = 'api' and `status` = 'available' group by LOWER(TRIM(page)), page_id";
    foreach (DB::select('EXPLAIN ' . $sql) as $row) echo json_encode($row) . "\n";
    exit;
}

if ($cmd === 'size') {
    // What makes the HTML large: the grid as JSON, by part, and the rest of the page.
    [, , $bytes, , $response] = $send('warm');
    $grid = $response->original->getData()['grid'];
    $len = fn ($v) => strlen(json_encode($v));
    $cells = $keys = $fields = [];
    foreach ($grid['rows'] as $row) {
        foreach ($row['cells'] as $key => $cell) {
            $n = $len($cell) + strlen($key) + 4;
            $cells[] = $n;
            $provider = strstr($key, '.', true);
            $keys[$provider] = ($keys[$provider] ?? 0) + $n;
            foreach ($cell as $field => $v) $fields[$field] = ($fields[$field] ?? 0) + strlen(json_encode($field)) + $len($v) + 2;
        }
    }
    arsort($keys);
    arsort($fields);
    $mb = fn ($n) => round($n / 1048576, 2) . ' MB';
    echo 'HTML ' . $mb($bytes) . ', of which the grid as JSON ' . $mb($len($grid)) . ', all cells ' . $mb(array_sum($cells)) . ' (' . count($cells) . ' cells in ' . count($grid['rows']) . " rows)\n";
    echo 'cells by provider: ' . json_encode(array_map($mb, $keys)) . "\ncells by field: " . json_encode(array_map($mb, $fields)) . "\n";
    exit;
}

echo "migrate | seed | orders | ready <pages> | same | explain | compare <page|warm|poll|counts|cached> <loads> | together <people> | size\n";

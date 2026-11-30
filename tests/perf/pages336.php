<?php

/**
 * Spec 336: times GET /chatbot/data with Ad-based pages on a throwaway local MySQL with made-up rows. It only shows what
 * can be slow on this data, not the cause on a live site. It never reads .env, and it refuses to run on any database
 * other than 127.0.0.1:3336, schema pages336, with its data folder in storage/framework/testing/mysql336.
 *
 * Start an installed MySQL by hand (no downloads), with nothing else on port 3336:
 *   mysqld --no-defaults --initialize-insecure --datadir=<root>/storage/framework/testing/mysql336
 *   mysqld --no-defaults --datadir=<same> --port=3336 --bind-address=127.0.0.1 --mysqlx=0 --skip-log-bin --innodb-buffer-pool-size=512M
 * Then: php tests/perf/pages336.php migrate | seed | load <cold|second|expired> [shapes] | cost <warm|cold> <loads>
 * Afterwards: mysqladmin --no-defaults -h127.0.0.1 -P3336 -uroot shutdown, and delete mysql336 and perf336 there.
 *
 * The cache is the file store, which serializes values as Redis does, but reads one file per key without a network call
 * (Redis answers many() in one network call).
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$work = $root . '/storage/framework/testing/perf336';
@mkdir($work . '/cache', 0777, true);

foreach ([
    'APP_ENV' => 'perf336', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'APP_DEBUG' => 'false',
    'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3336', 'DB_DATABASE' => 'pages336', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SOCKET' => '',
    'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'single',
    'GATEWAY_URL' => '', 'GATEWAY_URLS' => '', 'GATEWAY_TYPING' => 'false', 'GATEWAY_FAILOVER' => 'false', 'FORBEAST_SITE_KEY' => '', 'TELESMS_URL' => '',
] as $k => $v) {
    putenv($k . '=' . $v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->useEnvironmentPath($work); // an empty folder: no .env is read
if (is_file($root . '/bootstrap/cache/config.php')) exit("Refusing to run: the config is cached.\n");
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.stores.file.path' => $work . '/cache', 'cache.stores.file.lock_path' => $work . '/cache', 'logging.channels.single.path' => $work . '/perf.log']);

use App\Http\Controllers\ChatbotController;
use App\Models\ChatbotFlow;
use App\Models\User;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\PagesListTimer;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\Support\BaseChatbotData;

Http::preventStrayRequests();

// Only our own server: checked on a connection without a schema, before anything is created.
$c = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $c['host'] !== '127.0.0.1' || (string) $c['port'] !== '3336' || $c['database'] !== 'pages336') exit("Refusing to run: not the perf336 settings.\n");
$pdo = new PDO('mysql:host=127.0.0.1;port=3336', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dir = rtrim(str_replace('\\', '/', (string) $pdo->query('SELECT @@datadir')->fetchColumn()), '/');
if (strcasecmp($dir, $root . '/storage/framework/testing/mysql336') !== 0) exit("Refusing to run: not the perf336 data folder.\n");

const PAGES = 180;
const AD_EVERY = 3;        // 60 Ad-based pages
const ADS = 40;            // per Ad-based page
const CUSTOMERS = 2000;    // per Ad-based page
const AD_CHATS = 320000;   // chats with an ad id, all on Ad-based pages
const OTHER_CHATS = 100000;
const HISTORY = 420000;    // inactive page settings rows

$name = fn (int $p) => sprintf('Perf Page %03d', $p);
$cmd = $argv[1] ?? '';

if ($cmd === 'migrate') {
    $pdo->exec('DROP DATABASE IF EXISTS pages336');
    $pdo->exec('CREATE DATABASE pages336 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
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

if ($cmd === 'seed') {
    $t0 = hrtime(true);
    $user = User::create(['name' => 'Perf CEO', 'email' => 'perf336@example.test', 'password' => 'perf336-local-only']);
    $user->employeeProfile()->update(['role' => 'CEO']);

    $labels = ChatbotFields::defaults();
    $nodes = [['id' => 'n0', 'type' => 'start']];
    $n = 1;
    foreach ($labels as $key => $label) {
        if ($key !== 'flow') $nodes[] = ['id' => 'n' . $n++, 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => '{{' . $label . '}}']]]];
    }
    $flows = [];
    for ($f = 1; $f <= 20; $f++) {
        $flow = ChatbotFlow::create(['name' => 'Perf Flow ' . $f, 'graph' => FlowGraph::clean(['nodes' => array_slice($nodes, 0, 8 + $f * 2), 'edges' => []])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        $flows[] = $flow->fresh();
    }

    $s = app(PageSettings::class);
    $groups = app(AdGroups::class);
    $text = fn (int $i) => str_repeat('Hello po, available pa po ito. Free shipping nationwide, COD po tayo. ', 1 + $i % 8);
    $rows = [];
    for ($p = 1; $p <= PAGES; $p++) {
        $page = $name($p);
        foreach (['page_id' => (string) (900000000 + $p), 'token' => 'perf-token-' . $p, 'chat.key' => 'perf-key-' . $p] as $k => $v) $s->set($page, 'botcake', $k, $v, false, null, true);
        if ($p % 3 === 1) $s->set($page, 'botcake', 'keywords', 'none 2026-10-30 09:00:00', false, null, true);
        if ($p % 2 === 0) {
            $s->set($page, 'forbeast', 'token', 'perf-forbeast-' . $p, true, null, true);
            $s->set($page, 'forbeast', 'token_status', 'ok · connected', false, null, true);
        }
        app(ChatbotPage::class)->link($page, $flows[$p % 20]);
        $i = 0;
        foreach ($labels as $key => $label) {
            if (in_array($key, ['flow', 'shop_details'], true)) continue;
            $rows[] = ['page_name' => $page, 'provider' => 'chatbot', 'key' => $key, 'value' => match ($key) {
                'price' => (string) (299 + $p), 'quantity' => '1', default => $text($p + $i++),
            }, 'is_secret' => 0, 'active' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        if ($p % AD_EVERY === 0) {
            $groups->setMode($page, true);
            for ($g = 0; $g < 3; $g++) {
                $ads = [];
                for ($a = 0; $a < 6; $a++) $ads[] = (string) (120200000000000000 + $p * 1000 + $g * 6 + $a);
                $groups->save($page, null, 'Group ' . ($g + 1), $ads, ['main_flow' => $text($g), 'price' => (string) (399 + $g)]);
            }
        }
    }
    foreach (array_chunk($rows, 500) as $chunk) DB::table('page_settings')->insert($chunk);

    // The big tables are made in SQL from a number table, so the seeding does not take an hour.
    DB::statement('CREATE TABLE nums (n INT PRIMARY KEY)');
    $digits = implode(' UNION ALL ', array_map(fn ($d) => "SELECT $d AS d", range(0, 9)));
    $six = implode(' JOIN ', array_map(fn ($i) => "($digits) d$i", range(0, 5)));
    DB::statement('INSERT INTO nums SELECT ' . implode(' + ', array_map(fn ($i) => "d$i.d * " . 10 ** $i, range(0, 5))) . " FROM $six");

    // 30 days of chats. A customer keeps to one or two ads of the page.
    DB::statement("INSERT INTO botcake_chats (page_id, page_name, psid, name, message, message_id, payload, received_at)
        SELECT 900000000 + x.p, CONCAT('Perf Page ', LPAD(x.p, 3, '0')), CONCAT('ps', x.p, '-', x.cust), CONCAT('Customer ', x.cust), 'Hello po, how much?', CONCAT('m', x.n),
            JSON_OBJECT('ad_id', CAST(120200000000000000 + x.p * 1000 + (x.cust * 7 + x.n DIV 240000) MOD " . ADS . " AS CHAR), 'psid', CONCAT('ps', x.p, '-', x.cust), 'full_name', CONCAT('Customer ', x.cust), 'text', REPEAT('Hello po ', 40)),
            NOW() - INTERVAL (x.n * 7919) MOD 2590000 SECOND
        FROM (SELECT n, (n MOD 60 + 1) * " . AD_EVERY . ' AS p, (n DIV 60) MOD ' . CUSTOMERS . ' AS cust FROM nums WHERE n < ' . AD_CHATS . ') x');
    DB::statement("INSERT INTO botcake_chats (page_id, page_name, psid, name, message, message_id, payload, received_at)
        SELECT 900000000 + x.p, CONCAT('Perf Page ', LPAD(x.p, 3, '0')), CONCAT('px', x.p, '-', x.n DIV 360), 'Customer', 'Salamat po', CONCAT('o', x.n),
            JSON_OBJECT('psid', CONCAT('px', x.p, '-', x.n DIV 360), 'text', REPEAT('Hello po ', 40)), NOW() - INTERVAL (x.n * 7919) MOD 2590000 SECOND
        FROM (SELECT n, n MOD " . PAGES . ' + 1 AS p FROM nums WHERE n < ' . OTHER_CHATS . ') x');

    // The matching customers (1 in 20 has no page_id, so it is found by the page's name).
    DB::statement("INSERT INTO botcake_psids (page, page_id, fb_name, psid, status, source, ad_id, first_seen_at, last_interactive_at, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(x.p, 3, '0')), IF(x.cust MOD 20 = 0, NULL, 900000000 + x.p), CONCAT('Customer ', x.cust), CONCAT('ps', x.p, '-', x.cust), 'waiting', 'api',
            CAST(120200000000000000 + x.p * 1000 + (x.cust * 7) MOD " . ADS . " AS CHAR), NOW() - INTERVAL (x.n * 7919) MOD 2590000 SECOND, NOW() - INTERVAL (x.n * 104729) MOD 2590000 SECOND, NOW(), NOW()
        FROM (SELECT n, (n MOD 60 + 1) * " . AD_EVERY . ' AS p, n DIV 60 AS cust FROM nums WHERE n < 60 * ' . CUSTOMERS . ') x');

    // 60 days of ad reports for 40 ads of every page (4 of them started in the last 2 days), and their ad catalogue rows.
    DB::statement("INSERT INTO ads_manager_reports (page_name, day, campaign_name, campaign_id, ad_set_name, ad_set_id, ad_id, headline, campaign_delivery, ad_set_delivery, amount_spent_php, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(x.p, 3, '0')), CURDATE() - INTERVAL x.d DAY, CONCAT('Campaign ', x.ad MOD 4), 440000000000000000 + x.p * 1000 + x.ad MOD 4, CONCAT('Ad set ', x.ad MOD 10), 330000000000000000 + x.p * 1000 + x.ad MOD 10,
            120200000000000000 + x.p * 1000 + x.ad, 'Perf ad', IF(x.ad MOD 5 = 0, 'inactive', 'active'), 'active', 50 + x.ad, NOW(), NOW()
        FROM (SELECT n, n MOD " . ADS . ' AS ad, (n DIV ' . ADS . ') MOD 60 AS d, n DIV ' . (ADS * 60) . ' + 1 AS p FROM nums WHERE n < ' . (ADS * 60 * PAGES) . ') x
        WHERE NOT (x.ad >= 36 AND x.d > 1)');
    DB::statement("INSERT INTO ad_catalog (ad_id, ad_set_id, ad_set_name, campaign_id, campaign_name, page_name, first_started, created_at, updated_at)
        SELECT DISTINCT ad_id, ad_set_id, ad_set_name, campaign_id, campaign_name, page_name, CURDATE(), NOW(), NOW() FROM ads_manager_reports
        GROUP BY ad_id, ad_set_id, ad_set_name, campaign_id, campaign_name, page_name");

    // The history of page settings: inactive rows of the live pages and of 220 old ones.
    $keys = array_values(array_diff(array_keys($labels), ['flow', 'shop_details']));
    $case = implode(' ', array_map(fn ($k, $i) => "WHEN $i THEN " . DB::getPdo()->quote($k), $keys, array_keys($keys)));
    DB::statement("INSERT INTO page_settings (page_name, provider, `key`, value, is_secret, active, replaced_at, created_at, updated_at)
        SELECT CONCAT('Perf Page ', LPAD(n MOD 400 + 1, 3, '0')), 'chatbot', CASE (n DIV 400) MOD " . count($keys) . " $case END, REPEAT('Old value po. ', 5 + n MOD 25), 0, 0, NOW(), NOW() - INTERVAL n MOD 5000 HOUR, NOW()
        FROM nums WHERE n < " . HISTORY);
    DB::statement('DROP TABLE nums');
    foreach (['botcake_chats', 'botcake_psids', 'ads_manager_reports', 'ad_catalog', 'page_settings'] as $table) {
        DB::select("ANALYZE TABLE $table");
        echo $table . ': ' . DB::table($table)->count() . " rows\n";
    }
    echo 'chats with an ad id: ' . DB::table('botcake_chats')->whereNotNull('payload->ad_id')->count() . "\n";
    echo 'report ads on Ad-based pages: ' . DB::table('ads_manager_reports')->whereRaw('SUBSTRING(ad_id, -6, 3) MOD ' . AD_EVERY . ' = 0')->distinct()->count('ad_id') . "\n";
    echo 'active settings: ' . DB::table('page_settings')->where('active', true)->count() . "\n";
    echo 'data: ' . round(DB::selectOne('SELECT SUM(data_length + index_length) AS b FROM information_schema.tables WHERE table_schema = DATABASE()')->b / 1048576) . ' MB, seeded in ' . round((hrtime(true) - $t0) / 1e9) . " s\n";
    Cache::flush();
    exit;
}

// Every load starts like a new request: new services, so no settings are remembered from the one before.
Auth::setUser(User::where('email', 'perf336@example.test')->firstOrFail());
$fresh = function () use ($app) {
    $app->forgetScopedInstances();
    Auth::user()->unsetRelations();
};

if ($cmd === 'load') {
    $label = $argv[2] ?? 'cold';
    if ($label === 'cold') Cache::flush();
    $fresh();
    $timer = new PagesListTimer;
    $app->instance(PagesListTimer::class, $timer);
    $shapes = [];
    if (($argv[3] ?? '') === 'shapes') {
        DB::listen(function ($e) use (&$shapes) {
            $s = &$shapes[preg_replace(['/\s+/', '/\?(, \?)+/'], [' ', '?…'], $e->sql)];
            $s = [($s[0] ?? 0) + 1, ($s[1] ?? 0) + $e->time, max($s[2] ?? 0, $e->time)];
        });
    }
    $t = hrtime(true);
    $answer = $app->make(ChatbotController::class)->data();
    $ms = round((hrtime(true) - $t) / 1e6, 1);
    // The log line is written only from 10 s: here its content is read for every load.
    $context = (new ReflectionMethod(PagesListTimer::class, 'context'))->invoke($timer, null);
    $rows = json_decode($answer->getContent(), true)['rows'];
    echo $label . ' at ' . date('H:i:s') . ": $ms ms around data(), " . count($rows) . ' rows, ' . count(array_filter($rows, fn ($r) => $r['reply'] === 'ad')) . ' Ad-based, ad_new '
        . array_sum(array_column($rows, 'ad_new')) . ', ' . round(strlen($answer->getContent()) / 1024) . " KB\n" . json_encode($context) . "\n";
    uasort($shapes, fn ($a, $b) => $b[1] <=> $a[1]);
    foreach (array_slice($shapes, 0, 10, true) as $sql => [$n, $sum, $max]) printf("  %d x, total %.0f ms, longest %.1f ms: %s\n", $n, $sum, $max, mb_substr($sql, 0, 230));
    exit;
}

if ($cmd === 'cost') {
    $cold = ($argv[2] ?? 'warm') === 'cold';
    $loads = max(20, (int) ($argv[3] ?? 20));
    // Warm: the app's clock stands still, so no cache expires in the middle and lands on one side only. hrtime is real.
    if (!$cold) \Illuminate\Support\Carbon::setTestNow(now());
    $run = [
        'base' => fn () => BaseChatbotData::data($app->make(ChatbotController::class)),
        'timer' => fn () => $app->make(ChatbotController::class)->data(),
    ];
    foreach ($run as $f) { // one load each that is not counted: classes are loaded, and the caches are filled when warm
        $fresh();
        $f();
    }
    $times = ['base' => [], 'timer' => []];
    for ($i = 0; $i < $loads; $i++) {
        foreach ($i % 2 ? ['timer', 'base'] : ['base', 'timer'] as $which) {
            if ($cold) Cache::flush();
            $fresh();
            $t = hrtime(true);
            $run[$which]();
            $times[$which][] = (hrtime(true) - $t) / 1e6;
        }
    }
    foreach ($times as $which => $ms) {
        printf("%s %s: %d loads, average %.1f ms, maximum %.1f ms, over 10/30/60 s: %d/%d/%d\n", $cold ? 'cold' : 'warm', $which, count($ms), array_sum($ms) / count($ms), max($ms),
            ...array_map(fn ($s) => count(array_filter($ms, fn ($v) => $v > $s * 1000)), [10, 30, 60]));
    }
    $added = (array_sum($times['timer']) - array_sum($times['base'])) / $loads;
    printf("added on average: %.1f ms (%.2f%%)\n", $added, 100 * $added / (array_sum($times['base']) / $loads));
    exit;
}

echo "migrate | seed | load <cold|second|expired> | cost <warm|cold> <loads>\n";

<?php

/**
 * Spec 337: one process of the speed and load runs of the chatbot pages list, on the throwaway MySQL and made-up data of
 * pages336.php (start, migrate and seed it as that file says). It has the same safety checks: no .env is read, and only
 * 127.0.0.1:3336 with its data folder in this project's storage/framework/testing/mysql336 is used.
 *
 *   php tests/perf/pages337.php worker    reads one JSON command per line and answers with one JSON line (pages337.mjs)
 *   php tests/perf/pages337.php explain   the queries of the first answer, with their plans and the rows they read
 *   php tests/perf/pages337.php limits    the real MySQL time limit of the new ads: timeout, memory, restored limit
 *   php tests/perf/pages337.php waits     settings reads, lock tries and waits with a step of 2.5 s or 5 s
 *
 * PAGES337_CODE is the folder whose app code runs (the base commit in its own worktree); the default is this project.
 * The cache is the file store (serialized values, like Redis), with every call counted. A lock is a file here, and many()
 * reads one file per key, while Redis answers it in one network call.
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$code = str_replace('\\', '/', getenv('PAGES337_CODE') ?: $root);
$work = $root . '/storage/framework/testing/perf336';
@mkdir($work . '/cache', 0777, true);

foreach ([
    'APP_ENV' => 'perf336', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'APP_DEBUG' => 'false',
    'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3336', 'DB_DATABASE' => 'pages336', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SOCKET' => '',
    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null',
    'GATEWAY_URL' => '', 'GATEWAY_URLS' => '', 'GATEWAY_TYPING' => 'false', 'GATEWAY_FAILOVER' => 'false', 'FORBEAST_SITE_KEY' => '', 'TELESMS_URL' => '',
] as $k => $v) {
    putenv($k . '=' . $v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $code . '/vendor/autoload.php';

/** The file store, with every call counted. */
class Counted337 extends Illuminate\Cache\FileStore
{
    public static array $n = [];
    public static array $written = [];
    private bool $inMany = false;

    public static function reset(): void
    {
        self::$n = ['calls' => 0, 'keys_read' => 0, 'settings_calls' => 0, 'lock_tries' => 0];
    }

    private function call(string $key): void
    {
        self::$n['calls']++;
        if (str_starts_with($key, 'page-settings:')) self::$n['settings_calls']++;
    }

    public function get($key)
    {
        self::$n['keys_read']++;
        if (!$this->inMany) $this->call($key);

        return parent::get($key);
    }

    public function many(array $keys)
    {
        $this->call((string) reset($keys));
        $this->inMany = true;
        try {
            return parent::many($keys);
        } finally {
            $this->inMany = false;
        }
    }

    public function put($key, $value, $seconds)
    {
        $this->call($key);
        if (str_starts_with($key, 'chatbot-adgroups:')) self::$written[$key] = true;

        return parent::put($key, $value, $seconds);
    }

    public function add($key, $value, $seconds)
    {
        if (!str_contains($key, 'lock')) $this->call($key);
        if (str_starts_with($key, 'page-settings:fill:')) self::$n['lock_tries']++;

        return parent::add($key, $value, $seconds);
    }
}
Counted337::reset();

$app = require $code . '/bootstrap/app.php';
$app->useEnvironmentPath($work); // an empty folder: no .env is read
if (is_file($code . '/bootstrap/cache/config.php')) exit("Refusing to run: the config is cached.\n");
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Cache::extend('counted', fn ($app) => Illuminate\Support\Facades\Cache::repository(
    (new Counted337($app['files'], $work . '/cache'))->setLockDirectory($work . '/cache'), ['store' => 'counted']));
config(['cache.stores.counted' => ['driver' => 'counted', 'store' => 'counted'], 'cache.default' => 'counted']);

use App\Http\Controllers\ChatbotController;
use App\Models\User;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\FacebookName;
use App\Services\PageSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();

$c = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $c['host'] !== '127.0.0.1' || (string) $c['port'] !== '3336' || $c['database'] !== 'pages336') exit("Refusing to run: not the perf336 settings.\n");
$dir = rtrim(str_replace('\\', '/', (string) DB::selectOne('SELECT @@datadir AS d')->d), '/');
if (strcasecmp($dir, $root . '/storage/framework/testing/mysql336') !== 0) exit("Refusing to run: not the perf336 data folder.\n");

$user = User::where('email', 'perf336@example.test')->firstOrFail();
Auth::setUser($user);
$new = method_exists(ChatbotController::class, 'extra');
$examined = fn () => (int) DB::selectOne('SELECT COALESCE(SUM(SUM_ROWS_EXAMINED), 0) AS n FROM performance_schema.events_statements_summary_by_thread_by_event_name WHERE THREAD_ID = PS_CURRENT_THREAD_ID()')->n;
$names = fn () => app(PageSettings::class)->pagesWith('botcake', ['page_id', 'token']);
$adPages = fn () => array_values(array_filter($names(), fn ($p) => app(AdGroups::class)->adBased($p)));

$queries = [];
DB::listen(function ($e) use (&$queries) { $queries[] = [$e->sql, $e->time, $e->bindings]; });

// The new ads calculations of this process: [page, start, end], to see if two processes ever calculate one page at once.
// $slow->s: how long a page takes that isn't in the cache of seen ads yet (a slow database, without its load).
$calculated = new ArrayObject;
// $slow->preload: how much longer a preload() of a new ads request takes when a page's settings aren't in the shared cache
// ($slow->slept: how often). preload() never fills that cache, so it can happen in every request.
$slow = (object) ['s' => 0.0, 'preload' => 0.0, 'slept' => 0];
if ($new) {
    $app->scoped(PageSettings::class, fn () => new class($slow) extends PageSettings
    {
        public function __construct(private stdClass $slow)
        {
        }

        public function preload(array $pages): void
        {
            if ($this->slow->preload > 0 && array_filter($pages, fn ($p) => !Cache::has(self::cacheKey($p)))) {
                $this->slow->slept++;
                usleep((int) ($this->slow->preload * 1e6));
            }
            parent::preload($pages);
        }
    });
    $app->bind(AdGroups::class, fn ($app) => new class($app->make(PageSettings::class), $calculated, $slow) extends AdGroups
    {
        public function __construct(private PageSettings $own, private ArrayObject $calculated, private stdClass $slow)
        {
            parent::__construct($own);
        }

        public function newUnassignedWithin(string $page, Closure $beforeRead): int
        {
            $start = microtime(true);
            try {
                if ($this->slow->s > 0 && !Cache::has('chatbot-adgroups:seen:v3:' . sha1($this->own->pageKey($page)))) usleep((int) ($this->slow->s * 1e6));

                return parent::newUnassignedWithin($page, $beforeRead);
            } finally {
                $this->calculated[] = [$page, $start, microtime(true)];
            }
        }
    });
}

/** One request, as the controller answers it (no middleware). $what: full, first, stats, checks, or new_ads with pages. */
$request = function (string $what, array $pages = [], float $delay = 0) use ($app, $user, $examined, &$queries): array {
    $app->forgetScopedInstances();
    $user->unsetRelations();
    Auth::setUser($user);
    $req = Request::create($what === 'full' || $what === 'first' ? '/chatbot/data' : '/chatbot/data/extra', 'GET',
        match ($what) { 'full' => [], 'first' => ['first' => '1'], 'new_ads' => ['part' => $what, 'pages' => $pages], default => ['part' => $what] });
    $app->instance('request', $req);
    $app->offsetUnset(FacebookName::class);
    if ($delay > 0) {
        // A slow step between preload() and the rows.
        $real = $app->make(FacebookName::class);
        $app->bind(FacebookName::class, fn () => new class($real, $delay)
        {
            public function __construct(private object $real, private float $delay)
            {
            }

            public function overview(): array
            {
                usleep((int) ($this->delay * 1e6));

                return $this->real->overview();
            }
        });
    }
    $controller = $app->make(ChatbotController::class);
    $rows = $examined();
    gc_collect_cycles();
    memory_reset_peak_usage();
    Counted337::reset();
    $queries = [];
    $t = hrtime(true);
    $res = in_array($what, ['full', 'first'], true) ? $controller->data() : $controller->extra($req);
    $ms = (hrtime(true) - $t) / 1e6;
    $took = [...$queries];
    $n = Counted337::$n;
    $peak = memory_get_peak_usage(true) / 1048576;

    return ['ms' => round($ms, 1), 'status' => $res->getStatusCode(), 'queries' => count($took), 'query_ms' => round(array_sum(array_column($took, 1)), 1),
        // The read before and after is itself one small query on performance_schema.
        'rows' => $examined() - $rows, 'cache_calls' => $n['calls'], 'cache_keys' => $n['keys_read'], 'settings_calls' => $n['settings_calls'], 'fill_locks' => $n['lock_tries'],
        'settings_queries' => count(array_filter($took, fn ($q) => str_contains($q[0], 'union all'))), 'peak_mb' => round($peak, 1),
        'kb' => round(strlen($res->getContent()) / 1024), 'body' => $res->getContent()];
};

$keysFile = $work . '/adkeys.json';
$prepare = function (string $state) use ($keysFile) {
    if ($state === 'cold') Cache::flush();
    if ($state === 'expired') foreach (json_decode((string) @file_get_contents($keysFile), true) ?: [] as $k) Cache::forget($k);
};
$saveKeys = fn () => file_put_contents($keysFile, json_encode(array_values(array_unique([...(json_decode((string) @file_get_contents($keysFile), true) ?: []), ...array_keys(Counted337::$written)]))));

$cmd = $argv[1] ?? '';

if ($cmd === 'worker') {
    $answer = function (array $a): void {
        echo json_encode($a) . "\n";
        flush();
    };
    $answer(['ready' => true, 'new' => $new]);
    while (($line = fgets(STDIN)) !== false) {
        $in = json_decode($line, true);
        try {
            $answer(match ($in['do']) {
                'prepare' => [$prepare($in['state']), 'ok' => true],
                'keys' => [$saveKeys(), 'ok' => true],
                'ad_pages' => ['pages' => $adPages()],
                'calculated' => ['list' => $calculated->exchangeArray([])],
                'disconnect' => [DB::disconnect(), 'ok' => true],
                // What a killed process leaves behind: the lock of each page, which nobody releases.
                'lock' => ['ok' => array_map(fn ($p) => Cache::lock(App\Services\Chatbot\PagesNewAds::lockKey(app(PageSettings::class)->pageKey($p)), App\Services\Chatbot\PagesNewAds::LOCK_SECONDS)->get(), $in['pages'])],
                'flush_status' => [DB::statement('FLUSH STATUS'), 'ok' => true],
                'connections' => ['max' => (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Max_used_connections'")->Value],
                'request' => (function () use ($in, $request, $slow) {
                    $slow->s = (float) ($in['slow'] ?? 0);
                    $slow->preload = $in['what'] === 'new_ads' ? (float) ($in['preload'] ?? 0) : 0.0;
                    $slow->slept = 0;
                    if ($in['hold'] ?? 0) {
                        DB::select('SELECT 1'); // a request that hangs has its connection open
                        usleep((int) ($in['hold'] * 1e6));
                    }
                    $r = $request($in['what'], $in['pages'] ?? [], (float) ($in['delay'] ?? 0));
                    if (($in['disconnect'] ?? false)) DB::disconnect();
                    // The browser's part needs the answers; of the list, only each page's name and Reply values.
                    $body = in_array($in['what'], ['first', 'full'], true) ? null : json_decode($r['body']);
                    $list = $in['what'] === 'first' ? array_map(fn ($x) => [$x['page'], $x['reply']], json_decode($r['body'], true)['rows']) : null;
                    unset($r['body']);

                    return $r + ['answer' => $body, 'list' => $list, 'slept' => $slow->slept];
                })(),
            });
        } catch (Throwable $e) {
            $answer(['error' => $e::class . ': ' . mb_substr($e->getMessage(), 0, 300)]);
        }
    }
    exit;
}

if ($cmd === 'explain') {
    foreach (['cold', 'warm'] as $round) {
        if ($round === 'cold') Cache::flush();
        $r = $request('first');
        $all = [];
        foreach ($queries as $q) $all[] = $q;
        echo "== first answer, $round: {$r['ms']} ms, " . count($all) . " queries\n";
        if ($round === 'warm') break;
        $seen = [];
        foreach ($all as [$sql, $ms, $bindings]) {
            if (str_contains($sql, 'performance_schema')) continue;
            $shape = preg_replace('/\?(, \?)+/', '?…', $sql);
            if (isset($seen[$shape])) {
                $seen[$shape]['n']++;
                continue;
            }
            $seen[$shape] = ['n' => 1, 'ms' => $ms, 'sql' => $sql, 'bindings' => $bindings];
        }
        foreach ($seen as $shape => $q) {
            echo "\n-- {$q['n']} x, {$q['ms']} ms\n" . $shape . "\n";
            if (!preg_match('/^\(?select/i', $q['sql'])) continue;
            foreach (DB::select('EXPLAIN ' . $q['sql'], $q['bindings']) as $p) {
                echo '   ' . implode(' | ', array_map(fn ($k) => $k . '=' . ($p->{$k} ?? '-'), ['table', 'type', 'key', 'rows', 'filtered', 'Extra'])) . "\n";
            }
            $before = $examined();
            DB::select($q['sql'], $q['bindings']);
            echo '   rows examined: ' . ($examined() - $before) . "\n";
        }
    }
    exit;
}

if ($cmd === 'waits') {
    $page = fn (int $i) => sprintf('Perf Page %03d', $i);
    foreach ([0, 2.5, 5] as $delay) {
        Cache::flush();
        $r = $request('full', [], $delay);
        echo ($new ? 'new' : 'base') . " full, cold, a step of $delay s: " . json_encode(array_diff_key($r, ['body' => 1])) . "\n";
    }
    if ($new) {
        foreach ([0, 2.5, 5] as $delay) {
            Cache::flush();
            $r = $request('first', [], $delay);
            echo "new first, cold, a step of $delay s: " . json_encode(array_diff_key($r, ['body' => 1])) . "\n";
        }
    }
    // Another process holds the fill locks of three pages while a step takes 2.5 s.
    Cache::flush();
    foreach ([1, 2, 3] as $i) Cache::lock('page-settings:fill:' . sha1(app(PageSettings::class)->pageKey($page($i))), 120)->get();
    $r = $request($new ? 'first' : 'full', [], 2.5);
    echo ($new ? 'new first' : 'base full') . ", cold, a step of 2.5 s, three fill locks held: " . json_encode(array_diff_key($r, ['body' => 1])) . "\n";
    Cache::flush();
    exit;
}

if ($cmd === 'limits') {
    if (!$new) exit("Only for the new code.\n");
    $limit = fn () => (int) DB::selectOne('SELECT @@SESSION.max_execution_time AS n')->n;
    $make = fn (?Closure $clock) => new class($app->make(AdGroups::class), $app->make(PageSettings::class), $clock) extends App\Services\Chatbot\PagesNewAds
    {
        private int $calls = 0;

        public function __construct(AdGroups $groups, PageSettings $settings, private ?Closure $clock)
        {
            parent::__construct($groups, $settings);
        }

        protected function clock(): float
        {
            return $this->clock ? ($this->clock)($this->calls++) : parent::clock();
        }
    };
    $ads = array_slice($adPages(), 0, 2);
    Cache::flush();
    echo 'limit before: ' . $limit() . "\n";

    // The real query against a real limit of 1 ms: the page's 10 s are nearly gone at its first read (clock calls 0 to 2 come
    // from of() and count(), the next one is the first read).
    $q = [];
    DB::listen(function ($e) use (&$q) { $q[] = [$e->sql, $e->time]; });
    $t = microtime(true);
    $out = $make(fn (int $n) => $n < 3 ? 0.0 : 9.9999)->of([$ads[0]]);
    echo 'a. 1 ms limit: ' . json_encode($out) . ' in ' . round((microtime(true) - $t) * 1000) . " ms, limit after: " . $limit() . "\n";
    echo '   limits set: ' . json_encode(array_values(array_filter(array_column($q, 0), fn ($s) => str_starts_with($s, 'SET')))) . "\n";

    // The same query on its own with the same limit, to show the error code.
    try {
        App\Services\Chatbot\ResponseSpeed::withBudget(0.001, fn () => DB::select('SELECT COUNT(*) FROM botcake_chats a JOIN botcake_chats b ON a.psid = b.psid'));
        echo "   no timeout?\n";
    } catch (Illuminate\Database\QueryException $e) {
        echo '   MySQL error ' . $e->errorInfo[1] . ', isTimeout: ' . json_encode(App\Services\Chatbot\ResponseSpeed::isTimeout($e)) . ', limit after: ' . $limit() . "\n";
    }

    $out = $make(null)->of($ads);
    echo 'b. right after it (the first page is remembered, the other answers): ' . json_encode($out) . ', limit after: ' . $limit() . "\n";
    Cache::forget('chatbot:new-ads:slow:' . sha1(app(PageSettings::class)->pageKey($ads[0])));
    echo 'c. when the mark ends: ' . json_encode($make(null)->of($ads)) . ', limit after: ' . $limit() . "\n";

    // An exception in the middle of a page.
    $app->bind(AdGroups::class, fn ($app) => new class($app->make(PageSettings::class)) extends AdGroups
    {
        public function newUnassignedWithin(string $page, Closure $beforeRead): int
        {
            $beforeRead();
            throw new RuntimeException('made-up failure');
        }
    });
    Illuminate\Support\Facades\Exceptions::fake();
    echo 'd. an exception: ' . json_encode($make(null)->of([$ads[0]])) . ', limit after: ' . $limit() . ', lock free: ' . json_encode(Cache::lock(App\Services\Chatbot\PagesNewAds::lockKey(app(PageSettings::class)->pageKey($ads[0])), 1)->get()) . "\n";
    Cache::flush();
    exit;
}

echo "worker | explain | limits | waits\n";

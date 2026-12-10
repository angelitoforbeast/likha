<?php

/*
 * Spec 357 race tests: one child process of the app, sharing a sqlite file as its database and its "database" cache
 * store with the other children, so the nonce, the rate limits and the Results queue are tested across processes the
 * way two web servers share one database. Never touches a real database: the file is a temporary one the test made.
 *
 * argv: 1 = base path, 2 = sqlite file, 3 = start time (unix float), 4 = mode, 5 = JSON payload.
 * Prints one JSON line with the results.
 */

[$_, $base, $db, $start, $mode, $payload] = $argv;
$payload = json_decode($payload, true);

require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config([
    'app.url' => $payload['app_url'] ?? 'https://likhaaitech.com',
    // Spec 368-1: the server's company and the first two companies (the parent test's config does not reach this process).
    'company.default' => 'likha',
    'company.list' => ['likha' => ['name' => 'Likha', 'url' => 'https://likhaaitech.com'], 'incepxion' => ['name' => 'Incepxion', 'url' => 'https://incepxion.pro']],
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $db,
    'database.connections.sqlite.busy_timeout' => 20000,
    'database.connections.sqlite.journal_mode' => 'wal',
    'cache.default' => 'database', 'cache.limiter' => 'database',
    'cache.stores.database.connection' => 'sqlite', 'cache.stores.database.lock_connection' => 'sqlite',
    'logging.default' => getenv('RACE_LOG') ?: 'null',
    'services.gateway.url' => 'https://gateway.test', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => 'test-root-secret',
    'services.incepxionbot.url' => '', 'services.incepxionbot.site_key' => '', 'services.incepxionbot.site_secret' => '',
]);
App\Support\Company::reset();

// sqlite's default (deferred) transactions answer SQLITE_BUSY at once when two processes both read and then write, where
// MySQL's SELECT ... FOR UPDATE (DatabaseStore::increment) would wait. Taking the write lock at BEGIN gives the waiting
// behaviour of the live database here.
final class ImmediatePdo extends PDO
{
    private bool $open = false;

    public function beginTransaction(): bool
    {
        $this->exec('BEGIN IMMEDIATE');

        return $this->open = true;
    }

    public function commit(): bool
    {
        $this->exec('COMMIT');
        $this->open = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->exec('ROLLBACK');
        $this->open = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->open;
    }
}
$pdo = new ImmediatePdo('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 20]);
$pdo->exec('PRAGMA busy_timeout = 20000');
Illuminate\Support\Facades\DB::connection('sqlite')->setPdo($pdo)->setReadPdo($pdo);

if ($mode === 'setup') {
    Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true, '--path' => [
        'database/migrations/0001_01_01_000001_create_cache_table.php',
        'database/migrations/2026_04_10_000003_create_app_settings_table.php',
        'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php',
        'database/migrations/2026_11_27_100000_add_nav_sections_and_pins.php',
    ]]);
    Illuminate\Support\Facades\DB::table('app_settings')->insert(['key' => 'site_read.actors', 'value' => $payload['actors'], 'created_at' => now(), 'updated_at' => now()]);
    echo json_encode(['ok' => true]), "\n";
    exit(0);
}

if ($mode === 'prefill') {
    Illuminate\Support\Facades\Cache::put(App\Services\Chatbot\ChatbotResults::WANTED, $payload['wanted'], 3600);
    echo json_encode(['ok' => true]), "\n";
    exit(0);
}
if ($mode === 'wanted') {
    echo json_encode(array_keys(app(App\Services\Chatbot\ChatbotResults::class)->wanted())), "\n";
    exit(0);
}

while (microtime(true) < (float) $start) usleep(500);

$out = [];
if ($mode === 'requests') {
    $http = $app->make(Illuminate\Contracts\Http\Kernel::class);
    foreach ($payload['requests'] as $req) {
        $request = Illuminate\Http\Request::create('https://likhaaitech.com' . $req['uri'], 'GET', [], [], [], ['REMOTE_ADDR' => $req['ip'] ?? '10.0.0.1']);
        foreach ($req['headers'] as $name => $value) $request->headers->set($name, $value);
        $response = $http->handle($request);
        $out[] = $response->getStatusCode();
        $http->terminate($request, $response);
    }
} elseif ($mode === 'want') {
    $results = app(App\Services\Chatbot\ChatbotResults::class);
    foreach ($payload['sets'] as $in) {
        $out[] = $results->wantIfRoom($in, fn () => App\Services\SiteRead\ResultsRead::claimNewSet(), 3.0);
    }
} elseif ($mode === 'slots') {
    for ($i = 0; $i < $payload['tries']; $i++) $out[] = App\Services\SiteRead\ResultsRead::claimNewSet();
}

echo json_encode($out), "\n";

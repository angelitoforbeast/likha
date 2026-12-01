<?php

/**
 * Spec 338: the flow editor on the throwaway SQLite file of Seed338Test.php, for browser338.mjs, which starts and stops it:
 *   php -S 127.0.0.1:8338 -t public tests/perf/serve338.php
 * It reads no .env, uses only that file, and makes no outside call. Every request is made by the made-up CEO of that file,
 * so nobody signs in. Never use it anywhere else.
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') exit('Local only.');
if ($path !== '/' && is_file($root . '/public' . $path)) return false;

$work = $root . '/storage/framework/testing/338';
foreach (['/sessions', '/cache', '/views'] as $d) @mkdir($work . $d, 0777, true);
foreach ([
    'APP_ENV' => 'check338', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1:8338',
    'DB_CONNECTION' => 'sqlite', 'DB_URL' => '', 'DB_DATABASE' => $work . '/db.sqlite',
    'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'file', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'single',
    'GATEWAY_URL' => '', 'GATEWAY_URLS' => '', 'GATEWAY_TYPING' => 'false', 'GATEWAY_FAILOVER' => 'false', 'FORBEAST_SITE_KEY' => '', 'TELESMS_URL' => '',
] as $k => $v) {
    putenv($k . '=' . $v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->useEnvironmentPath($work); // no .env here
if (is_file($root . '/bootstrap/cache/config.php')) exit('Refusing to run: the config is cached.');
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['cache.stores.file.path' => $work . '/cache', 'cache.stores.file.lock_path' => $work . '/cache', 'session.files' => $work . '/sessions',
    'logging.channels.single.path' => $work . '/serve.log', 'view.compiled' => $work . '/views']);
if (str_replace('\\', '/', (string) Illuminate\Support\Facades\DB::connection()->getDatabaseName()) !== $work . '/db.sqlite') exit('Refusing to run: not the database of spec 338.');

// As in the tests: no office IP check, and no numbers of this computer on the page.
$app->bind(App\Http\Middleware\AllowedIpMiddleware::class, fn () => new class {
    public function handle($request, Closure $next)
    {
        return $next($request);
    }
});
$app->instance(App\Services\ServerStorage::class, new class extends App\Services\ServerStorage {
    public function disk(): ?array
    {
        return null;
    }

    public function serverStats(): array
    {
        return self::emptyServerStats();
    }
});
Illuminate\Support\Facades\Http::preventStrayRequests();
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request); // the session guard needs it
Illuminate\Support\Facades\Auth::setUser(App\Models\User::where('email', 'ceo@example.test')->firstOrFail());
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

<?php

/**
 * Spec 337: the chatbot pages screen on the throwaway MySQL and made-up data of pages336.php, for browser337.mjs:
 *   php -S 127.0.0.1:8337 -t public tests/perf/serve337.php
 * It has the same safety checks as pages336.php (no .env is read, only its own database is used). Every request is made by
 * the made-up CEO of that data, so nobody signs in. Never use it anywhere else.
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$code = str_replace('\\', '/', getenv('PAGES337_CODE') ?: $root); // or the base commit's folder, to compare
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') exit('Local only.');
if ($path !== '/' && is_file($code . '/public' . $path)) return false;

$work = $root . '/storage/framework/testing/perf336';
@mkdir($work . '/sessions', 0777, true);
foreach ([
    'APP_ENV' => 'perf336', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1:8337',
    'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3336', 'DB_DATABASE' => 'pages336', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SOCKET' => '',
    'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'file', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'single',
    'GATEWAY_URL' => '', 'GATEWAY_URLS' => '', 'GATEWAY_TYPING' => 'false', 'GATEWAY_FAILOVER' => 'false', 'FORBEAST_SITE_KEY' => '', 'TELESMS_URL' => '',
] as $k => $v) {
    putenv($k . '=' . $v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $code . '/vendor/autoload.php';
$app = require $code . '/bootstrap/app.php';
$app->useEnvironmentPath($work); // no .env here
if (is_file($code . '/bootstrap/cache/config.php')) exit('Refusing to run: the config is cached.');
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['cache.stores.file.path' => $work . '/cache', 'cache.stores.file.lock_path' => $work . '/cache', 'session.files' => $work . '/sessions',
    'logging.channels.single.path' => $work . '/serve.log', 'view.compiled' => $work . '/views' . md5($code)]);
@mkdir($work . '/views' . md5($code), 0777, true);

$c = config('database.connections.mysql');
$dir = $c['host'] === '127.0.0.1' && (string) $c['port'] === '3336' && $c['database'] === 'pages336'
    ? rtrim(str_replace('\\', '/', (string) Illuminate\Support\Facades\DB::selectOne('SELECT @@datadir AS d')->d), '/') : '';
if (strcasecmp($dir, $root . '/storage/framework/testing/mysql336') !== 0) exit('Refusing to run: not the perf336 database.');

Illuminate\Support\Facades\Http::preventStrayRequests();
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request); // the session guard needs it
Illuminate\Support\Facades\Auth::setUser(App\Models\User::where('email', 'perf336@example.test')->firstOrFail());
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

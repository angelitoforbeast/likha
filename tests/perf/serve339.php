<?php

/**
 * Spec 339: the app on the throwaway SQLite file and made-up data of Seed339Test.php, for browser339.mjs. No .env is
 * read, and all caches, sessions, views and logs go to the folder in W339_WORK. People sign in on the real login page
 * with the made-up accounts. APP_ENV is "local", so the allowed-IP check lets them in. Never use it anywhere else.
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$work = rtrim(str_replace('\\', '/', (string) getenv('W339_WORK')), '/');
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') exit('Local only.');
if (basename($work) !== 'w339' || !is_file("$work/db.sqlite")) exit('Refusing to run: no throwaway database.');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path !== '/' && is_file($root . '/public' . $path)) return false;

foreach (['sessions', 'cache', 'views', 'env'] as $dir) if (!is_dir("$work/run/$dir")) mkdir("$work/run/$dir", 0777, true);
foreach ([
    'APP_ENV' => 'local', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1:8339',
    'DB_CONNECTION' => 'sqlite', 'DB_URL' => '', 'DB_DATABASE' => "$work/db.sqlite", 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'null',
    'SESSION_DRIVER' => 'file', 'SESSION_SECURE_COOKIE' => 'false', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'single',
    'GATEWAY_URL' => '', 'GATEWAY_URLS' => '', 'FORBEAST_SITE_KEY' => '', 'TELESMS_URL' => '',
] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->useEnvironmentPath("$work/run/env"); // no .env here
if (is_file($root . '/bootstrap/cache/config.php')) exit('Refusing to run: the config is cached.');
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['cache.stores.file.path' => "$work/run/cache", 'cache.stores.file.lock_path' => "$work/run/cache", 'session.files' => "$work/run/sessions",
    'logging.channels.single.path' => "$work/run/serve.log", 'view.compiled' => "$work/run/views"]);
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== "$work/db.sqlite") exit('Refusing to run: not the throwaway database.');

Illuminate\Support\Facades\Http::preventStrayRequests();
$request = Illuminate\Http\Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

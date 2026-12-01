<?php

/**
 * Spec 339, amendment 2 (C3): do overlapping saves of the column settings bring back an unticked Claude Action?
 * It runs the real controller in separate PHP processes, so on separate connections, against a throwaway MySQL with
 * made-up data. It refuses anything other than 127.0.0.1:3340, schema lock339, with its data folder in <work>/mysql.
 *
 *   mysqld --no-defaults --initialize-insecure --datadir=<work>/mysql
 *   mysqld --no-defaults --datadir=<work>/mysql --port=3340 --bind-address=127.0.0.1 --mysqlx=0 --skip-log-bin
 *   php tests/perf/lock339.php <work> [old OwnerColumnSettingsController.php, to compare]
 *
 * <work> is a folder named w339. A step is held just before it writes, until the other steps are done or 1.5 s passed
 * (a step that waits for a lock can't be done yet). Then it goes on, and the saved rows are read.
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$work = rtrim(str_replace('\\', '/', $argv[1] ?? ''), '/');
$code = $argv[2] ?? '';
if (basename($work) !== 'w339' || !is_dir("$work/mysql")) exit("Refusing to run: no <work>/mysql.\n");
foreach ([
    'APP_ENV' => 'lock339', 'APP_KEY' => 'base64:VVvUiS3qw3zt5eRUlZFUn/3twiQXv9WDMBv373TmXjg=', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3340', 'DB_DATABASE' => 'lock339', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SOCKET' => '', 'CACHE_STORE' => 'array',
    'QUEUE_CONNECTION' => 'null', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null',
] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}
require $root . '/vendor/autoload.php';
if ($code !== '') require $code; // the old class, before the autoloader can load the new one
$app = require $root . '/bootstrap/app.php';
@mkdir("$work/lockenv");
$app->useEnvironmentPath("$work/lockenv"); // no .env here
if (is_file($root . '/bootstrap/cache/config.php')) exit("Refusing to run: the config is cached.\n");
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\OwnerColumnSettingsController as Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$c = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $c['host'] !== '127.0.0.1' || (string) $c['port'] !== '3340' || $c['database'] !== 'lock339') exit("Refusing to run: not the lock339 settings.\n");
$pdo = new PDO('mysql:host=127.0.0.1;port=3340', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dir = rtrim(str_replace('\\', '/', (string) $pdo->query('SELECT @@datadir')->fetchColumn()), '/');
if (strcasecmp($dir, "$work/mysql") !== 0) exit("Refusing to run: the data folder is $dir.\n");

const COLS = 'owner_private_cols', DEF = 'owner_private_cols_default', TICK = 'claude_action:ticked';
$value = fn (bool $ticked) => json_encode(['order' => ['action', 'orders'], 'hidden' => [], 'visible_by_role' => ['Marketing' => $ticked ? ['orders', TICK] : ['orders'], 'Marketing - OIC' => []]]);

// ── One step, in its own process: lock339.php <work> <code> step <name> <id> [hold] ──
if (($argv[3] ?? '') === 'step') {
    [, , , , $name, $id] = $argv;
    if (($argv[6] ?? '') === 'hold') {
        $held = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$held, $work, $id) {
            if ($held || !preg_match('/^(update|insert).*app_settings/i', $sql)) return;
            $held = true;
            touch("$work/sig/$id.held");
            for ($end = microtime(true) + 20; !file_exists("$work/sig/$id.go") && microtime(true) < $end;) { usleep(10000); clearstatcache(); }
        });
    }
    $user = new App\Models\User(['name' => 'Made-up CEO']);
    $user->setRelation('employeeProfile', tap(new App\Models\EmployeeProfile(), fn ($p) => $p->role = 'CEO'));
    Illuminate\Support\Facades\Auth::setUser($user);
    $json = fn (array $data) => Request::create('/owner/column-settings/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
    try {
        $s = new Settings();
        match ($name) {
            'order'   => $s->save($json(['table' => 'owner_private', 'order' => ['orders', 'action']])),
            'untick'  => $s->save($json(['table' => 'owner_private', 'visible_by_role' => ['Marketing' => ['orders'], 'Marketing - OIC' => ['action']]])),
            'other'   => $s->save($json(['table' => 'campaigns', 'order' => ['name']])),
            'rates'   => DB::table('app_settings')->updateOrInsert(['key' => 'made_up_setting'], ['value' => (string) microtime(true)]),
            'default' => $s->saveAsDefault('owner_private'),
            'reset'   => $s->resetToDefault('owner_private'),
        };
        $out = 'ok';
    } catch (Throwable $e) {
        $out = 'error ' . ($e instanceof PDOException ? $e->errorInfo[1] ?? $e->getCode() : get_class($e) . ' ' . $e->getMessage());
    }
    touch("$work/sig/$id.done");
    echo $out;
    exit;
}

$pdo->exec('DROP DATABASE IF EXISTS lock339');
$pdo->exec('CREATE DATABASE lock339 CHARACTER SET utf8mb4');
(require $root . '/database/migrations/2026_04_10_000003_create_app_settings_table.php')->up();
if (!Illuminate\Support\Facades\Schema::hasTable('app_settings')) exit("No app_settings table.\n");

$start = function (string $name, string $id, bool $hold = false) use ($work, $code): array {
    $cmd = [PHP_BINARY, __FILE__, $work, $code, 'step', $name, $id];
    if ($hold) $cmd[] = 'hold';
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    return ['p' => $p, 'out' => $pipes[1], 'err' => $pipes[2], 'id' => $id, 'name' => $name];
};
$wait = function (string $file, float $seconds) use ($work): bool {
    for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(10000)) {
        clearstatcache();
        if (file_exists("$work/sig/$file")) return true;
    }

    return false;
};
$end = function (array $s): string {
    $out = stream_get_contents($s['out']) . stream_get_contents($s['err']);
    proc_close($s['p']);

    return "{$s['name']}: " . trim(substr($out, 0, 160));
};
$ticks = function (string $key): string {
    $v = DB::table('app_settings')->where('key', $key)->value('value');

    return $v === null ? 'no row' : (str_contains($v, TICK) ? 'TICKED' : 'not ticked');
};

/** The first step is held just before its write; the others start in order, each after the one before is done (or 1.5 s). */
$run = function (string $title, ?bool $live, ?bool $default, string $held, array $others) use ($start, $wait, $end, $ticks, $value, $work) {
    @mkdir("$work/sig");
    array_map('unlink', glob("$work/sig/*"));
    DB::table('app_settings')->delete();
    foreach ([[COLS, $live], [DEF, $default]] as [$key, $on]) if ($on !== null) DB::table('app_settings')->insert(['key' => $key, 'value' => $value($on)]);

    $a = $start($held, 'a', true);
    if (!$wait('a.held', 15)) exit("$title: the first step never reached its write: " . $end($a) . "\n");
    $steps = [];
    $waited = [];
    foreach ($others as $i => $name) {
        $steps[] = $start($name, "b$i");
        $waited[] = $name . ($wait("b$i.done", 1.5) ? ' ran at once' : ' waited');
    }
    touch("$work/sig/a.go");
    $answers = array_map($end, [$a, ...$steps]);
    echo $title, "\n   while the first was held: ", implode(', ', $waited), "\n   answers: ", implode(' | ', $answers),
        "\n   saved row: ", $ticks(COLS), '; default: ', $ticks(DEF), "\n";
};

echo $code === '' ? "The code of this worktree\n" : "The old code: $code\n", 'MySQL ', $pdo->query('SELECT VERSION()')->fetchColumn(), ', ', DB::selectOne('SELECT @@transaction_isolation AS i')->i, "\n\n";
$run('1. A dragged column (order only) overlaps an untick', true, null, 'order', ['untick']);
$run('2. An untick overlaps a dragged column', true, null, 'untick', ['order']);
$run('3. A Reset overlaps an untick, then Save as default', true, true, 'reset', ['untick', 'default']);
$run('4. A Save as default overlaps an untick, then another Save as default', true, true, 'default', ['untick', 'default']);
$run('5. Other settings while a save is held: another table, and another setting', true, null, 'order', ['other', 'rates']);
$run('6. Two first saves at the same time (no row yet)', null, null, 'order', ['order']);
$run('7. Two first saves of the default (a live row, no default row yet)', true, null, 'default', ['default']);
$run('8. The first saves of two different tables at the same time (neither row exists)', null, null, 'order', ['other']);
$run('9. A first save, and the first value of another setting, at the same time', null, null, 'order', ['rates']);

$pdo->exec('DROP DATABASE lock339');
array_map('unlink', glob("$work/sig/*"));

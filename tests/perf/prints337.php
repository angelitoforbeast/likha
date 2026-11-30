<?php

/**
 * Spec 337: why the whole-site ChatbotPageCheck::prints() can't be saved per page with the page's generation. It uses only
 * the throwaway MySQL and the made-up data of pages336.php (and its safety checks). Run it after "pages336.php seed":
 *   php tests/perf/prints337.php
 * It uses only made-up names that start with "Cafe" or "Café", and deletes their rows at the end.
 */

$argv[1] = 'none'; // pages336.php only starts the app and checks the database
ob_start();
require __DIR__ . '/pages336.php';
ob_end_clean();

use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$settings = fn () => app(PageSettings::class);
$gen = fn (string $page) => (int) Cache::get(PageSettings::genKey($page));
$cafe = fn () => array_filter(app(ChatbotPageCheck::class)->prints()['pages'], fn ($k) => str_starts_with($k, 'caf'), ARRAY_FILTER_USE_KEY);
$names = fn () => DB::table('page_settings')->where('page_name', 'like', 'caf%')->orderBy('id')->get(['id', 'page_name', 'provider', 'key', 'active'])
    ->map(fn ($r) => "#{$r->id} {$r->page_name} {$r->provider}.{$r->key} active={$r->active}")->all();
$clean = function () {
    DB::table('page_settings')->where('page_name', 'like', 'caf%')->delete();
    Cache::flush();
};
$show = fn (string $label, mixed $v) => print($label . ': ' . json_encode($v, JSON_UNESCAPED_UNICODE) . "\n");

$clean();
$show('isolation', DB::selectOne('SELECT @@transaction_isolation AS i')->i);

echo "\n1. Only PageSettings::set(): a transaction that started before another connection saved the page\n";
DB::beginTransaction();
DB::table('page_settings')->where('id', 1)->value('id'); // the transaction's view starts here
config(['database.connections.other' => config('database.connections.mysql')]);
DB::connection('other')->table('page_settings')->insert(['page_name' => 'Cafe Nova', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '9001', 'is_secret' => 0, 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
PageSettings::forget('Cafe Nova'); // what set() in the other process does after its commit
$settings()->set('Café Nova', 'chatbot', 'price', '100');
DB::commit();
$show('rows', $names());
$show('keys', ['cafe nova' => PageSettings::genKey('Cafe Nova') === PageSettings::genKey('Café Nova') ? 'same generation key' : 'different generation keys']);

echo "\n2. A live write to one spelling changes the print that is under the other spelling's key\n";
$before = [$cafe(), $gen('Cafe Nova'), $gen('Café Nova')];
$row = PageSetting::whereRaw('BINARY page_name = ?', ['Café Nova'])->where('active', true)->firstOrFail();
sleep(1);
$settings()->deactivate($row); // the same call as clearing a cell
$after = [$cafe(), $gen('Cafe Nova'), $gen('Café Nova')];
$show('print before', $before[0]);
$show('print after ', $after[0]);
$show('generation of "cafe nova" before/after', [$before[1], $after[1]]);
$show('generation of "café nova" before/after', [$before[2], $after[2]]);

echo "\n3. A new spelling that is inserted directly (what csv:import does) changes no generation\n";
$clean();
$settings()->set('Cafe Sol', 'chatbot', 'price', '100');
$before = [$cafe(), $gen('Cafe Sol')];
DB::table('page_settings')->insert(['page_name' => 'Cafe Sol', 'provider' => 'chatbot', 'key' => 'quantity', 'value' => '1', 'is_secret' => 0, 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
$show('print and generation before', $before);
$show('print and generation after ', [$cafe(), $gen('Cafe Sol')]);

$clean();
$show("\nleft", $names());

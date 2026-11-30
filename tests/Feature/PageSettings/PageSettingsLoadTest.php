<?php

namespace Tests\Feature\PageSettings;

use App\Http\Controllers\PsidCoverageController;
use App\Models\PageSetting;
use App\Services\BotcakeAccounts;
use App\Services\Chatbot\ChatbotAiKeys;
use App\Services\Chatbot\WebhookDestinations;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Tests\Feature\Botcake\BotcakeApiTestCase;

/**
 * Spec 333 S-333.1 hanggang S-333.3: ang page ay hinahanap sa mga naitalang page_name (walang function sa column), ang sulat
 * ay iisa ang panalo, at iisang proseso ang nagpupuno ng cache ng page. Ang "ibang proseso" ay ginagaya: hawak ng test ang
 * lock nito, at ang gagawin nito ay tumatakbo sa unang pagtulog ng mambabasa o manunulat (Sleep::fake).
 */
class PageSettingsLoadTest extends BotcakeApiTestCase
{
    private const PAGE = 'Supply Corner';

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function nextRequest(): void
    {
        app()->forgetScopedInstances();
    }

    private static function fillLock(string $page): Lock
    {
        return Cache::lock('page-settings:fill:' . sha1((new PageSettings)->pageKey($page)), 60);
    }

    private static function writeLock(string $page, string $provider, string $key): Lock
    {
        return Cache::lock('page-settings:write:' . sha1(implode("\0", [(new PageSettings)->pageKey($page), $provider, $key])), 60);
    }

    private static function row(string $page, string $provider, string $key, string $value, bool $active = true, bool $secret = false): int
    {
        return DB::table('page_settings')->insertGetId(['page_name' => $page, 'provider' => $provider, 'key' => $key,
            'value' => $secret ? Crypt::encryptString($value) : $value, 'is_secret' => $secret, 'active' => $active,
            'replaced_at' => $active ? null : '2026-11-01 08:00:00', 'created_at' => '2026-11-01 07:00:00', 'updated_at' => '2026-11-01 07:00:00']);
    }

    /** @return \ArrayObject<int, string> ang SQL ng bawat query na may page_settings, habang tumatakbo ang test */
    private function listenSettings(): \ArrayObject
    {
        $sql = new \ArrayObject();
        DB::listen(function ($q) use ($sql) {
            if (str_contains($q->sql, 'page_settings')) $sql[] = $q->sql;
        });

        return $sql;
    }

    /** Ang gagawin ng "ibang proseso" sa unang pagtulog ng code. Walang totoong paghihintay. */
    private function onFirstSleep(\Closure $other): void
    {
        Sleep::fake();
        $done = false;
        Sleep::whenFakingSleep(function () use (&$done, $other) {
            if ($done) return;
            $done = true;
            $other();
        });
    }

    /** Ang kabuuang tulog (ms) sa Sleep::fake(). */
    private static function sleptMs(): float
    {
        return (float) collect((new \ReflectionProperty(Sleep::class, 'sequence'))->getValue())->sum(fn ($d) => $d->totalMilliseconds);
    }

    // ---- S-333.1 ----

    /** @return array<int, string> mga naitalang baybay */
    private static function stored(): array
    {
        // Ang tatlong nakalaang pahina ng site ay iisang pangalan ngayon ("_all").
        return array_values(array_unique(['Page Uno', 'PAGE UNO', ' Page Uno', 'Page Uno  ', '   page uno ', 'Page  Uno', 'Page Dos', ' page  dos ',
            'Café Luna', 'CAFÉ LUNA', 'Cafe Luna', 'Ñandu', 'ñandu', 'ÑANDU', ' ÑAndu', '', '   ', "Tab\tPage", '123', '0123',
            ChatblastSetupCheck::ALL_PAGE, ' _ALL ', ChatbotAiKeys::PAGE, BotcakeAccounts::PAGE, WebhookDestinations::PAGE]));
    }

    /** @return array<int, string> mga tanong: ang mga naitala, at ang ibang pagkakasulat ng bawat isa */
    private static function asked(): array
    {
        $out = ['Page Tres', 'pagE', '%', 'page_uno', "page uno' or 1=1 --"];
        foreach (self::stored() as $s) {
            array_push($out, $s, mb_strtoupper($s, 'UTF-8'), mb_strtolower($s, 'UTF-8'), '  ' . $s . ' ', str_replace(' ', '  ', $s), "\t" . $s . "\n");
        }

        return array_values(array_unique($out));
    }

    private function seedAll(): void
    {
        foreach (self::stored() as $i => $name) {
            foreach ([['botcake', 'page_id', false], ['botcake', 'token', true], ['chatbot', 'price', false], ['chatbot', 'Prompt_1', false], ['forbeast', 'token', true]] as $j => [$provider, $key, $secret]) {
                if (($i + $j) % 4 === 0) continue;
                self::row($name, $provider, $key, 'old ' . $i . '.' . $j, false, $secret);
                self::row($name, $provider, $key, 'value ' . $i . '.' . $j, true, $secret);
            }
            if ($i % 5 === 0) self::row($name, 'chatbot', 'price', 'second active ' . $i);
        }
    }

    public function test_S_333_1_1_every_read_gives_the_same_rows_as_the_old_code(): void
    {
        $this->seedAll();
        $old = new OldPageSettingsReads();
        $found = 0;

        foreach (self::asked() as $page) {
            $label = json_encode($page, JSON_UNESCAPED_UNICODE);
            $this->assertSame($old->pageQuery($page)->orderBy('id')->pluck('id')->all(),
                $this->settings()->pageQuery($page)->orderBy('id')->pluck('id')->all(), 'pageQuery ' . $label);

            Cache::flush();
            $this->nextRequest();
            $map = $old->oldMap($page);
            $found += count($map);
            foreach (['botcake', 'chatbot', 'forbeast'] as $provider) {
                $want = [];
                foreach ($map as $full => $r) {
                    if (!str_starts_with($full, $provider . '.')) continue;
                    $want[substr($full, strlen($provider) + 1)] = ['value' => $r[1] ? Crypt::decryptString($r[0]) : $r[0], 'id' => $r[2]];
                }
                $this->assertSame($want, $this->settings()->allWithIds($page, $provider), 'allWithIds ' . $label . ' ' . $provider);
                $this->assertSame(array_map(fn ($r) => $r['value'], $want), $this->settings()->all($page, $provider), 'all ' . $label);
                foreach (['page_id', 'token', 'price', 'prompt_1', 'none'] as $key) {
                    $this->assertSame($want[$key]['value'] ?? null, $this->settings()->get($page, $provider, $key), "get $label $provider.$key");
                }
            }
            $this->assertSame($old->oldApiPageName($old->pageKey($page)), app(PsidCoverageController::class)->apiPageName($old->pageKey($page)), 'apiPageName ' . $label);
        }
        $this->assertGreaterThan(100, $found, 'the set really finds rows');

        foreach ([['botcake', ['page_id', 'token']], ['chatbot', ['price']], ['forbeast', ['token']]] as [$provider, $keys]) {
            $this->assertSame($old->oldPagesWith($provider, $keys), $this->settings()->pagesWith($provider, $keys));
        }
    }

    public function test_S_333_1_1_preload_keeps_the_same_maps_as_the_old_code(): void
    {
        $this->seedAll();
        $old = new OldPageSettingsReads();
        foreach ([self::asked(), ['Page Uno'], ['page  DOS', 'Café Luna', 'ÑANDU', '123'], ['Page Tres']] as $pages) {
            Cache::flush();
            $this->nextRequest();
            $s = $this->settings();
            $s->preload($pages);
            $memo = array_map(fn ($m) => $m[1], (new \ReflectionProperty(PageSettings::class, 'memo'))->getValue($s));
            $want = $old->oldPreload($pages);
            ksort($memo, SORT_STRING);
            ksort($want, SORT_STRING);
            $this->assertSame($want, $memo);
        }
    }

    /** Ang mga inaasahan ay isinulat nang mano-mano: ang lumang tuntunin sa SQLite (ang LOWER nito ay ASCII lang). */
    public function test_S_333_1_2_case_spaces_accents_and_the_reserved_pages(): void
    {
        $ids = [];
        foreach (self::stored() as $name) $ids[$name] = self::row($name, 'chatbot', 'price', 'p');
        $find = function (string $page) use ($ids): array {
            $hit = $this->settings()->pageQuery($page)->pluck('id')->all();
            $names = array_map('strval', array_keys(array_filter($ids, fn ($id) => in_array($id, $hit))));
            sort($names);

            return $names;
        };
        $names = function (string ...$n): array {
            sort($n);

            return $n;
        };

        $uno = $names('Page Uno', 'PAGE UNO', ' Page Uno', 'Page Uno  ', '   page uno ');
        foreach (['Page Uno', 'page uno', '  PAGE UNO ', 'Page  Uno', "Page\tUno"] as $asked) $this->assertSame($uno, $find($asked), $asked);
        $this->assertSame(['Page Dos'], $find(' page  dos '), 'a stored name with repeated spaces inside is never found');
        $this->assertSame($names('Café Luna'), $find('café luna'));
        $this->assertSame([], $find("Cafe\u{0301} Luna"), 'another byte form of the accent');
        $this->assertSame(['Cafe Luna'], $find('cafe luna'), 'on SQLite the accent counts (MySQL finds both)');
        $this->assertSame(['ñandu'], $find('ÑANDU'), 'the LOWER of SQLite leaves Ñ as it is');
        $this->assertSame($names('', '   '), $find(''));
        $this->assertSame($names('', '   '), $find(" \t "));
        $this->assertSame($names(ChatblastSetupCheck::ALL_PAGE, ' _ALL '), $find('_all'));
        foreach ([ChatbotAiKeys::PAGE, BotcakeAccounts::PAGE, WebhookDestinations::PAGE] as $reserved) {
            $this->assertContains($reserved, $find(mb_strtoupper($reserved)), $reserved);
        }
        $this->assertSame(['123'], $find('123'), 'a name of digits stays text');
        $this->assertSame([], $find('%'));
    }

    /** Sa MySQL: ang page key mismo (ang collation ang bahala sa case, accent at espasyo sa dulo), at ang may espasyo sa harap kapag mayroon. */
    public function test_S_333_1_2_on_mysql_the_key_and_only_the_leading_spaces_that_exist_are_asked_for(): void
    {
        $db = $this->fakeMySql();

        (new PageSettings)->pageQuery('  Café  LUNA ')->where('active', true)->get();
        $this->assertSame([
            ['sql' => 'select `page_name` from `page_settings` where `page_name` like ? group by `page_name`', 'bindings' => [' %']],
            ['sql' => 'select * from `page_settings` where `page_name` in (?) and `active` = ?', 'bindings' => ['café luna', 1]],
        ], $db->selects);

        $db->stored = [' Page Uno', '   Café Luna', ' Other', "\u{00A0}Page"];
        $db->selects = [];
        (new PageSettings)->pageQuery('CAFÉ LUNA')->get();
        $this->assertSame(['café luna', ' café luna', '   café luna'], $db->selects[1]['bindings']);

        // Ang basa ng buong page: iisang query; ang pangalawa ay kapag may pangalang may espasyo sa harap lang.
        $db->stored = [];
        $db->selects = [];
        Cache::flush();
        $this->assertNull((new PageSettings)->get('Page Uno', 'botcake', 'page_id'));
        $this->assertCount(1, $db->selects);
        $this->assertSame(['page uno', 1, ' %'], $db->selects[0]['bindings']);

        $db->stored = ['  Page Uno'];
        $db->selects = [];
        Cache::flush();
        (new PageSettings)->get('Page Uno', 'botcake', 'page_id');
        $this->assertCount(2, $db->selects);
        $this->assertSame(['  page uno', 1], $db->selects[1]['bindings']);
        (new PageSettings)->preload(['Page Uno', '123']);
        $this->assertSame(['123', 1, ' %'], $db->selects[2]['bindings'], 'a page of digits is bound as text, never as a number');

        foreach ($db->selects as $q) $this->assertNoFunction($q['sql']);
    }

    private function fakeMySql(): FakeMySqlConnection
    {
        $fake = null;
        DB::extend('fake_mysql', function ($config) use (&$fake) {
            return $fake ??= new FakeMySqlConnection(fn () => throw new \LogicException('no server'), 'fake', '', $config);
        });
        config(['database.connections.fake_mysql' => ['driver' => 'mysql', 'name' => 'fake_mysql', 'database' => 'fake', 'prefix' => ''],
            'database.default' => 'fake_mysql']);
        $this->beforeApplicationDestroyed(fn () => config(['database.default' => 'sqlite']));

        return DB::connection('fake_mysql');
    }

    public function test_S_333_1_3_a_page_or_spelling_from_another_process_is_found_by_the_next_read(): void
    {
        $this->assertNull($this->settings()->get('New Page', 'chatbot', 'price'));
        $this->assertSame(0, $this->settings()->pageQuery('New Page')->count());

        self::row('NEW page ', 'chatbot', 'price', '100');
        $this->assertSame(1, $this->settings()->pageQuery('New Page')->count(), 'pageQuery keeps no list');
        PageSettings::forget('New Page');
        $this->assertSame('100', (new PageSettings)->get('New Page', 'chatbot', 'price'));

        self::row('  new Page', 'chatbot', 'price', '200');
        PageSettings::forget('New Page');
        $this->assertSame('200', (new PageSettings)->get('New Page', 'chatbot', 'price'), 'another spelling of the same page');
        $this->assertSame(2, (new PageSettings)->pageQuery('new page')->count());

        DB::table('page_settings')->update(['page_name' => ' Renamed PAGE']);
        PageSettings::forget('New Page');
        PageSettings::forget('Renamed Page');
        $this->assertNull((new PageSettings)->get('New Page', 'chatbot', 'price'));
        $this->assertSame('200', (new PageSettings)->get('Renamed Page', 'chatbot', 'price'));
        Cache::flush();
        (new PageSettings)->preload(['renamed page']);
        $this->assertSame('200', (new PageSettings)->get('renamed page', 'chatbot', 'price'));
    }

    private function assertNoFunction(string $sql): void
    {
        $this->assertDoesNotMatchRegularExpression('/\b(lower|upper|b?trim|ltrim|rtrim|replace|coalesce|cast|convert|concat)\s*\(/i', $sql);
    }

    public function test_S_333_1_4_no_read_by_page_has_a_function_around_page_name_and_the_lookup_reads_page_name_only(): void
    {
        self::row(' PAGE Uno', 'botcake', 'page_id', '1001');
        self::row('Page Uno', 'chatbot', 'price', '100');
        Cache::flush();
        $this->nextRequest();
        $sql = $this->listenSettings();

        $s = $this->settings();
        $this->assertSame('1001', $s->get('page uno', 'botcake', 'page_id'));
        $s->pageQuery('Page Uno')->get();
        $this->nextRequest();
        Cache::flush();
        $this->settings()->preload(['Page Uno', 'Page Dos']);
        app(PsidCoverageController::class)->apiPageName('page uno');
        $s->set('Page Uno', 'chatbot', 'price', '200');
        $s->set('Page Uno', 'chatbot', 'price', '200');

        $this->assertGreaterThan(5, count($sql));
        $lookups = 0;
        foreach ($sql as $q) {
            $this->assertNoFunction($q);
            if (!str_contains($q, 'group by "page_name"')) continue;
            $lookups++;
            $this->assertMatchesRegularExpression('/select (null as "id", null as "provider", null as "key", null as "value", null as "is_secret", )?"page_name" from "page_settings" group by "page_name"\)?$/', $q);
        }
        $this->assertGreaterThan(0, $lookups);
    }

    public function test_S_333_1_4_a_hit_makes_one_cache_read_and_a_miss_one_query(): void
    {
        self::row('Page Uno', 'chatbot', 'price', '100');
        Cache::flush();
        $this->nextRequest();
        $calls = new \ArrayObject();
        Event::listen([RetrievingManyKeys::class, RetrievingKey::class, KeyWritten::class], function ($e) use ($calls) {
            $calls[] = class_basename($e);
        });
        $sql = $this->listenSettings();

        $this->assertSame('100', $this->settings()->get('Page Uno', 'chatbot', 'price'));
        $this->assertCount(1, $sql, 'a miss: the page and the spellings in one query');

        $this->nextRequest();
        $calls->exchangeArray([]);
        $this->assertSame('100', $this->settings()->get('Page Uno', 'chatbot', 'price'));
        $this->assertSame('100', $this->settings()->get('PAGE uno', 'chatbot', 'price'));
        $this->assertSame(['RetrievingManyKeys'], $calls->getArrayCopy(), 'a hit: one cache call, as before');
        $this->assertCount(1, $sql);
    }

    // ---- S-333.2 ----

    public function test_S_333_2_1_set_deactivate_and_the_history_behave_as_before_with_the_first_saved_spelling(): void
    {
        $first = self::row(' SUPPLY corner', 'botcake', 'page_id', '7001', false);
        $s = $this->settings();

        $a = $s->set(self::PAGE, 'chatbot', 'price', '100', userId: 5);
        $this->assertSame(['created', ' SUPPLY corner'], [$a['status'], $a['setting']->page_name], 'the first saved spelling, even from an inactive row');
        $b = $s->set('supply  CORNER', 'chatbot', 'price', '200');
        $this->assertSame(['replaced', ' SUPPLY corner'], [$b['status'], $b['setting']->page_name]);
        $c = $s->set(self::PAGE, 'chatbot', 'price', '200');
        $this->assertSame(['unchanged', $b['setting']->id], [$c['status'], $c['setting']->id]);
        $this->assertSame('created', $s->set(self::PAGE, 'botcake', 'token', 'tok-1')['status']);
        $this->assertSame('unchanged', $s->set(self::PAGE, 'botcake', 'token', 'tok-1')['status']);
        $this->assertSame('tok-1', $s->get(self::PAGE, 'botcake', 'token'));

        $s->deactivate($b['setting']->fresh());
        $this->assertNull($s->get(self::PAGE, 'chatbot', 'price'));
        $rows = $s->pageQuery(self::PAGE)->where('key', 'price')->orderBy('id')->get();
        $this->assertSame([['100', false, true], ['200', false, true]], $rows->map(fn ($r) => [$r->value, $r->active, $r->replaced_at !== null])->all());
        $this->assertGreaterThan($first, $a['setting']->id);

        $this->assertSame('New One', $s->set('  New   One ', 'chatbot', 'price', '1')['setting']->page_name, 'a new page: the clean name');

        // Dalawang active (sira): ang set() ay nag-iiwan ng isa, gaya ng dati.
        self::row('Page Dos', 'chatbot', 'price', '9');
        self::row('page dos ', 'chatbot', 'price', '9');
        $this->assertSame('replaced', $s->set('Page Dos', 'chatbot', 'price', '9')['status']);
        $this->assertSame(1, $s->pageQuery('Page Dos')->where('key', 'price')->where('active', true)->count());
    }

    public static function writers(): array
    {
        return ['a key that exists' => [['Supply Corner', 'other'], '50', 'replaced'], 'a new key' => [['Supply Corner', 'other'], null, 'replaced'],
            'a new page' => [[], null, 'replaced'], 'a new key, the same value' => [[], null, 'unchanged']];
    }

    /**
     * Ang ibang manunulat ay may hawak ng lock ng page at key, at nagsusulat bago ito bitawan. Kung walang lock, mababasa ng
     * set() na wala pang active na row, at dalawa ang magiging active.
     *
     * @dataProvider writers
     */
    public function test_S_333_2_2_the_second_writer_waits_and_one_row_stays_active(array $other, ?string $old, string $status): void
    {
        if ($other) self::row($other[0], 'chatbot', $other[1], 'x');
        $oldId = $old === null ? null : self::row(self::PAGE, 'chatbot', 'price', $old);
        $mine = $status === 'unchanged' ? '100' : '200';
        $lock = self::writeLock(self::PAGE, 'chatbot', 'price');
        $this->assertTrue($lock->get());
        $this->onFirstSleep(function () use ($lock, $oldId) {
            if ($oldId) DB::table('page_settings')->where('id', $oldId)->update(['active' => false, 'replaced_at' => now()]);
            self::row('SUPPLY Corner', 'chatbot', 'price', '100');
            $lock->release();
        });

        $r = (new PageSettings)->set(self::PAGE, 'chatbot', 'price', $mine);

        $this->assertSame($status, $r['status']);
        $active = DB::table('page_settings')->where('key', 'price')->where('active', true)->get();
        $this->assertSame([$mine], $active->pluck('value')->all(), 'exactly one active row');
        if (!$other) $this->assertSame(['SUPPLY Corner'], $active->pluck('page_name')->all(), 'the spelling the first writer saved');
        $this->assertTrue(self::writeLock(self::PAGE, 'chatbot', 'price')->get(), 'the lock is free again');
    }

    public function test_S_333_2_2_the_lock_is_held_from_before_the_read_until_after_the_commit(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $seen = [];
        $probe = function (string $at) use (&$seen) {
            $lock = self::writeLock(self::PAGE, 'chatbot', 'price');
            if ($free = $lock->get()) $lock->release();
            $seen[$at] = ($seen[$at] ?? true) && !$free;
        };
        DB::listen(function ($q) use ($probe, &$seen) {
            if (!str_contains($q->sql, 'page_settings')) return;
            $at = str_starts_with($q->sql, 'insert') ? 'insert' : (str_contains($q->sql, 'group by') ? 'lookup' : 'read');
            if ($at === 'lookup') $this->assertSame(0, DB::transactionLevel(), 'the spellings are read before the transaction: no old read view');
            $probe($at);
        });
        Event::listen(TransactionCommitted::class, fn () => $probe('commit'));

        $this->settings()->set(self::PAGE, 'chatbot', 'price', '200');

        ksort($seen);
        $this->assertSame(['commit' => true, 'insert' => true, 'lookup' => true, 'read' => true], $seen);
        $free = self::writeLock(self::PAGE, 'chatbot', 'price');
        $this->assertTrue($free->get(), 'free after the write');
        $free->release();

        $broken = true;
        PageSetting::creating(function () use (&$broken) {
            if ($broken) throw new \RuntimeException('disk full');
        });
        try {
            $this->settings()->set(self::PAGE, 'chatbot', 'price', '300');
            $this->fail('the error must come out');
        } catch (\RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }
        $broken = false;
        $this->assertTrue(self::writeLock(self::PAGE, 'chatbot', 'price')->get(), 'free after a failed write');
        $this->assertSame('200', (new PageSettings)->get(self::PAGE, 'chatbot', 'price'));
    }

    public function test_S_333_2_2_another_key_or_page_never_waits_and_a_stuck_lock_only_delays_the_write(): void
    {
        $lock = self::writeLock(self::PAGE, 'chatbot', 'price');
        $this->assertTrue($lock->get());
        Sleep::fake();

        $this->settings()->set(self::PAGE, 'chatbot', 'prompt_1', 'a');
        $this->settings()->set('Page Dos', 'chatbot', 'price', 'b');
        Sleep::assertNeverSlept();

        $this->assertSame('created', $this->settings()->set(self::PAGE, 'chatbot', 'price', '100')['status']);
        $this->assertGreaterThan(0, self::sleptMs());
        $this->assertLessThanOrEqual(5000, self::sleptMs());
    }

    public function test_S_333_2_2_inside_an_open_transaction_a_write_never_waits_for_the_lock(): void
    {
        $this->assertTrue(self::writeLock(self::PAGE, 'chatbot', 'price')->get());
        Sleep::fake();

        DB::transaction(fn () => $this->assertSame('created', $this->settings()->set(self::PAGE, 'chatbot', 'price', '100')['status']));

        Sleep::assertNeverSlept();
        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
    }

    // ---- S-333.3 ----

    private function entry(string $page, array $values, ?int $gen = null): array
    {
        $map = [];
        foreach ($values as $full => $v) $map[$full] = [$v, false, 1];

        return ['g' => $gen ?? (int) Cache::get(PageSettings::genKey($page)), 'm' => $map];
    }

    public function test_S_333_3_1_a_reader_takes_the_result_of_the_process_that_is_filling(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $lock = self::fillLock(self::PAGE);
        $this->assertTrue($lock->get());
        $this->onFirstSleep(function () use ($lock) {
            Cache::put(PageSettings::cacheKey(self::PAGE), $this->entry(self::PAGE, ['chatbot.price' => 'from the filler']), 600);
            $lock->release();
        });
        $sql = $this->listenSettings();

        $this->assertSame('from the filler', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertCount(0, $sql, 'no query of its own');
        $this->assertLessThanOrEqual(200, self::sleptMs(), 'a short wait');
    }

    public function test_S_333_3_1_a_reader_that_gets_the_lock_after_the_filler_finished_still_makes_no_query(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $done = false;
        // Sa pagitan ng miss at ng pagkuha ng lock, natapos ang ibang proseso.
        Event::listen(CacheMissed::class, function (CacheMissed $e) use (&$done) {
            if ($done || !str_contains($e->key, 'page-settings:')) return;
            $done = true;
            Cache::put(PageSettings::cacheKey(self::PAGE), $this->entry(self::PAGE, ['chatbot.price' => 'from the filler'], 0), 600);
        });
        Sleep::fake();
        $sql = $this->listenSettings();

        $this->assertSame('from the filler', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertCount(0, $sql);
        Sleep::assertNeverSlept();
        $this->assertTrue(self::fillLock(self::PAGE)->get(), 'the lock is free again');
    }

    public function test_S_333_3_2_a_filler_that_never_finishes_costs_at_most_two_seconds(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $this->assertTrue(self::fillLock(self::PAGE)->get());
        $sql = $this->listenSettings();

        $start = microtime(true); // ang totoong orasan
        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $took = microtime(true) - $start;

        $this->assertGreaterThan(1.0, $took, 'it waited for the filler');
        $this->assertLessThan(2.3, $took);
        $this->assertCount(1, $sql, 'then it read for itself, once');
        $this->nextRequest();
        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertCount(1, $sql, 'and the others read its result from the cache');
        $this->assertFalse(self::fillLock(self::PAGE)->get(), 'the lock of the other process is not released');
    }

    public function test_S_333_3_2_a_frozen_clock_does_not_make_the_wait_endless(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $this->travelTo('2026-11-30 10:00:00');
        $this->assertTrue(self::fillLock(self::PAGE)->get());
        Sleep::fake();

        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertGreaterThan(0, self::sleptMs());
        $this->assertLessThanOrEqual(2000, self::sleptMs());
    }

    public function test_S_333_3_2_a_filler_that_dies_hands_over_at_once(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $lock = self::fillLock(self::PAGE);
        $this->assertTrue($lock->get());
        $this->onFirstSleep(fn () => $lock->release()); // nag-expire o nabitawan, walang nailagay sa cache
        $sql = $this->listenSettings();

        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertCount(1, $sql);
        $this->assertLessThanOrEqual(100, self::sleptMs(), 'the rest of the two seconds is not waited');
        $this->assertTrue(Cache::has(PageSettings::cacheKey(self::PAGE)));
    }

    public static function brokenLocks(): array
    {
        return ['taking the lock fails' => [false], 'releasing the lock fails' => [true]];
    }

    /** @dataProvider brokenLocks */
    public function test_S_333_3_2_a_failing_lock_store_never_stops_a_read_or_a_write(bool $taken): void
    {
        Cache::extend('broken_locks', fn () => Cache::repository(new class($taken) extends ArrayStore {
            public function __construct(private bool $taken)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                if (!$this->taken) throw new \RuntimeException('lock store down');

                return new class($this, $name, $seconds, $owner) extends \Illuminate\Cache\ArrayLock {
                    public function release()
                    {
                        throw new \RuntimeException('lock store down');
                    }
                };
            }
        }));
        config(['cache.stores.broken_locks' => ['driver' => 'broken_locks'], 'cache.default' => 'broken_locks']);
        Exceptions::fake();
        Sleep::fake();

        $this->assertSame('created', $this->settings()->set(self::PAGE, 'chatbot', 'price', '100')['status']);
        $this->nextRequest();
        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->nextRequest();
        $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertTrue(Cache::has(PageSettings::cacheKey(self::PAGE)), 'still cached');
        Sleep::assertNeverSlept();
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'lock store down');
    }

    public function test_S_333_3_3_a_write_during_the_fill_leaves_no_old_value_in_the_cache_or_the_memo(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', 'old');
        $armed = true;
        DB::listen(function ($q) use (&$armed) {
            if (!$armed || !str_contains($q->sql, 'from "page_settings"') || !str_contains($q->sql, '"is_secret"')) return;
            $armed = false;
            (new PageSettings)->set(self::PAGE, 'chatbot', 'price', 'new');
        });

        $this->assertSame('old', $this->settings()->get(self::PAGE, 'chatbot', 'price'), 'this read began before the write');
        $this->assertFalse($armed);
        $cached = Cache::get(PageSettings::cacheKey(self::PAGE));
        $this->assertNotSame('old', $cached['m']['chatbot.price'][0] ?? null, 'the old value was not stored');
        $this->assertSame('new', $this->settings()->get(self::PAGE, 'chatbot', 'price'), 'the same process reads the new value at once');
        $this->nextRequest();
        $this->assertSame('new', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->assertTrue(self::fillLock(self::PAGE)->get(), 'the lock is free again');
    }

    public function test_S_333_3_3_a_waiting_reader_never_takes_a_map_of_an_older_generation(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', 'old');
        $lock = self::fillLock(self::PAGE);
        $this->assertTrue($lock->get());
        $old = $this->entry(self::PAGE, ['chatbot.price' => 'old']);
        $this->onFirstSleep(function () use ($lock, $old) {
            // Ang sulat ay pumasok habang nagbabasa ang nagpupuno; saka ito (lumang code) naglagay ng lumang map.
            (new PageSettings)->set(self::PAGE, 'chatbot', 'price', 'new');
            Cache::put(PageSettings::cacheKey(self::PAGE), $old, 600);
            $lock->release();
        });

        $this->assertSame('new', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
        $this->nextRequest();
        $this->assertSame('new', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
    }

    public function test_S_333_3_4_inside_a_transaction_a_read_neither_waits_nor_locks_nor_stores(): void
    {
        self::row(self::PAGE, 'chatbot', 'price', '100');
        $lock = self::fillLock(self::PAGE);
        $this->assertTrue($lock->get());
        Sleep::fake();

        DB::transaction(function () {
            $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price'));
            $this->assertFalse(Cache::has(PageSettings::cacheKey(self::PAGE)));
        });
        Sleep::assertNeverSlept();

        $lock->release();
        $this->nextRequest();
        DB::listen(function ($q) {
            if (str_contains($q->sql, 'page_settings')) $this->assertTrue(($free = self::fillLock(self::PAGE))->get() && $free->release(), 'not even taken');
        });
        DB::transaction(fn () => $this->assertSame('100', $this->settings()->get(self::PAGE, 'chatbot', 'price')));
        Sleep::assertNeverSlept();
    }

    public function test_S_333_3_4_the_lock_names_never_hold_the_page_or_a_value(): void
    {
        $names = new \ArrayObject();
        Cache::extend('seen_locks', fn () => Cache::repository(new class($names) extends ArrayStore {
            public function __construct(private \ArrayObject $names)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                $this->names[] = $name;

                return parent::lock($name, $seconds, $owner);
            }
        }));
        config(['cache.stores.seen_locks' => ['driver' => 'seen_locks'], 'cache.default' => 'seen_locks']);

        $this->settings()->set(self::PAGE, 'botcake', 'token', 'tok-secret-333');
        $this->settings()->get(self::PAGE, 'botcake', 'token');

        $this->assertCount(2, $names);
        foreach ($names as $name) $this->assertMatchesRegularExpression('/^page-settings:(fill|write):[0-9a-f]{40}$/', $name);
    }
}

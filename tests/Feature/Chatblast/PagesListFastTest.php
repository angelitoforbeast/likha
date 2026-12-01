<?php

namespace Tests\Feature\Chatblast;

use App\Http\Controllers\ChatbotController;
use App\Models\BotcakeChat;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\PagesListTimer;
use App\Services\Chatbot\PagesNewAds;
use App\Services\PageSettings;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\Feature\Chatblast\Support\BaseChatbotData;
use Throwable;

/**
 * Spec 337 S-337.1 at S-337.2 (server): ang unang sagot ng /chatbot/data?first=1 na walang mabagal na bahagi, at ang mga
 * bahaging kinukuha pagkatapos nito (/chatbot/data/extra). Ang totoong timeout ng MySQL ay nasa tests/perf/pages337.php.
 */
class PagesListFastTest extends ChatblastTestCase
{
    private const URL = '/chatbot/data/extra';
    private const LATE = ['today', 'last_chat', 'check', 'ad_new'];

    /** Ang pekeng orasan ng PagesNewAds: segundo. */
    private \stdClass $time;
    /** @var array<int, array> ang mga linya ng mabagal na bahagi */
    private array $lines = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2025_07_15_232022_create_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_222429_add_headline_and_body_to_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_224216_rename_body_to_body_ad_settings_in_ads_manager_reports_table.php',
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
        ]]);
        $this->travelTo('2026-10-20 10:00:00');
        $this->time = (object) ['s' => 100.0];
        $time = $this->time;
        $this->app->bind(PagesNewAds::class, fn ($app) => new class($time, $app->make(AdGroups::class), $app->make(PageSettings::class)) extends PagesNewAds
        {
            public function __construct(private \stdClass $time, AdGroups $groups, PageSettings $settings)
            {
                parent::__construct($groups, $settings);
            }

            protected function clock(): float
            {
                return $this->time->s;
            }
        });
        config(['logging.default' => 'null']);
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            if ($e->message === 'Chatbot pages list part slow') $this->lines[] = [$e->level, $e->context];
        });
        $this->actingAs($this->user());
    }

    /** Page Uno at Dos ay Ad-based (Dos: may group ang 701), Page Tres ay Page-based. */
    private function pages(): void
    {
        $s = app(PageSettings::class);
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Page Tres' => '1003'] as $page => $id) $this->page($page, $id);
        $s->set('Page Dos', 'chatbot', 'price', '499');
        $groups = app(AdGroups::class);
        foreach (['Page Uno', 'Page Dos'] as $page) $groups->setMode($page, true);
        $groups->save('Page Dos', null, 'Serum', ['701'], []);
        foreach ([['1001', '801'], ['1002', '701'], ['1002', '702'], ['1003', '901']] as $i => [$pageId, $ad]) $this->chat($pageId, $ad, 'ps' . $i);
        app(ChatbotPageCheck::class)->check('Page Tres');
        $this->fresh();
    }

    private function chat(string $pageId, string $ad, string $psid): void
    {
        BotcakeChat::create(['page_id' => $pageId, 'page_name' => 'P', 'psid' => $psid, 'name' => 'C', 'message' => 'Hi',
            'payload' => ['ad_id' => $ad], 'received_at' => now()->subHour()]);
    }

    /**
     * Ang susunod na request: walang naiwang memo. Pati ang controller: sa test, itinatago ito ng Route kasama ang PageSettings
     * ng naunang request (sa site, bagong app ang bawat request).
     */
    private function fresh(): void
    {
        $this->app->forgetScopedInstances();
        foreach (['/chatbot/data', self::URL] as $url) {
            try {
                \Illuminate\Support\Facades\Route::getRoutes()->match(request()->create($url))->flushController();
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            }
        }
    }

    private function cold(): void
    {
        Cache::flush();
        $this->fresh();
    }

    private function full(string $query = ''): array
    {
        $this->fresh();

        return $this->getJson('/chatbot/data' . $query)->assertOk()->json();
    }

    private function part(string $part, array $pages = []): \Illuminate\Testing\TestResponse
    {
        $this->fresh();

        return $this->getJson(self::URL . '?' . http_build_query(['part' => $part] + ($pages ? ['pages' => $pages] : [])));
    }

    /** @return array{0: array<int, string>, 1: array<int, string>} ang mga query at ang mga key ng cache habang tumatakbo ang $work */
    private function watch(Closure $work): array
    {
        $sql = $keys = [];
        DB::listen(function ($e) use (&$sql) { $sql[] = $e->sql; });
        Event::listen([RetrievingKey::class, KeyWritten::class], function ($e) use (&$keys) { $keys[] = $e->key; });
        Event::listen(RetrievingManyKeys::class, function ($e) use (&$keys) { array_push($keys, ...$e->keys); });
        $work();

        return [$sql, $keys];
    }

    private function newAdsOf(Closure $work): void
    {
        $this->app->bind(AdGroups::class, function ($app) use ($work) {
            $m = \Mockery::mock(AdGroups::class, [$app->make(PageSettings::class)])->makePartial();
            $m->shouldReceive('newUnassignedWithin')->andReturnUsing($work);

            return $m;
        });
    }

    private static function timeout(): QueryException
    {
        $pdo = new \PDOException('Query execution was interrupted, SECRET-SQL');
        $pdo->errorInfo = ['HY000', 3024, 'maximum statement execution time exceeded'];

        return new QueryException('mysql', 'select SECRET-SQL', [], $pdo);
    }

    // S-337.1: ang unang sagot

    public function test_S_337_1_1_the_first_answer_is_todays_without_the_four_keys_and_runs_none_of_the_slow_parts(): void
    {
        $this->pages();
        $full = $this->full();
        $this->cold();
        $first = null;
        [$sql, $keys] = $this->watch(function () use (&$first) { $first = $this->full('?first=1'); });

        $want = $full;
        foreach ($want['rows'] as &$r) $r = array_diff_key($r, array_flip(self::LATE));
        unset($r);
        $this->assertSame($want + ['later' => true], $first);
        $this->assertSame(['ad', 'page', 'ad'], array_column($first['rows'], 'reply'), 'both kinds of page are compared');
        foreach ($first['rows'] as $r) foreach (self::LATE as $k) $this->assertArrayNotHasKey($k, $r);

        foreach (['botcake_chats', 'max(replaced_at)', 'chatbot_content_answers', 'ads_manager_reports', 'botcake_psids'] as $part) {
            $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains(strtolower($q), $part) && !str_contains($q, 'sqlite_master'))), $part);
        }
        foreach (['chatbot:chat-stats', 'chatbot:page-check:', 'chatbot-adgroups:'] as $prefix) {
            $this->assertSame([], array_values(array_filter($keys, fn ($k) => str_starts_with($k, $prefix))), $prefix);
        }
    }

    public function test_S_337_1_2_without_first_the_bytes_are_the_base_codes_cold_and_warm(): void
    {
        $this->pages();
        foreach (['cold', 'warm'] as $round) {
            if ($round === 'cold') $this->cold();
            $this->fresh();
            $base = BaseChatbotData::data(app(ChatbotController::class))->getContent();
            if ($round === 'cold') $this->cold();
            $this->fresh();
            $this->assertSame($base, BaseChatbotData::withoutCopyFields($this->getJson('/chatbot/data')->assertOk()->getContent()), $round);
        }
    }

    public function test_S_337_1_5_no_page_one_page_180_pages_odd_names_and_another_value_of_first(): void
    {
        $this->assertSame(['rows' => [], 'later' => true], array_intersect_key($this->full('?first=1'), ['rows' => 1, 'later' => 1]));
        foreach (['stats', 'checks'] as $part) $this->assertSame('{}', $this->part($part)->assertOk()->getContent(), $part);

        // Walang malaking Ñ: ang LOWER ng SQLite ay ASCII lang (spec 333), kaya hindi nito nakikita ang naitalang "Ñ".
        $odd = ['123', '__proto__', 'Café <b>"x"</b> & \'y\'', "ñandú\u{1F600}", 'A/B?c=d#e'];
        foreach ($odd as $i => $p) $this->page($p, (string) (2000 + $i));
        foreach ($odd as $p) app(AdGroups::class)->setMode($p, true);
        $names = array_column($this->full('?first=1')['rows'], 'page');
        $this->assertEqualsCanonicalizing($odd, $names);
        $this->assertEqualsCanonicalizing($odd, array_map('strval', array_keys($this->part('stats')->json())));
        $got = $this->part('new_ads', $odd)->assertOk()->json();
        foreach ($odd as $p) $this->assertSame(['status' => 'ok', 'ad_new' => 0], $got[$p], $p);

        for ($i = 6; $i <= 180; $i++) $this->page(sprintf('Page %03d', $i), (string) (5000 + $i));
        $this->assertCount(180, $this->full('?first=1')['rows']);
        foreach (['0', '2', 'true', '01', ''] as $v) {
            $full = $this->full('?first=' . $v);
            $this->assertArrayNotHasKey('later', $full, 'first=' . $v);
            $this->assertArrayHasKey('today', $full['rows'][0]);
        }
        $this->assertArrayNotHasKey('later', $this->full('?first[]=1'));
    }

    // S-337.2: ang mga bahagi

    public function test_S_337_2_1_the_parts_together_are_the_full_answer(): void
    {
        $this->pages();
        $full = $this->full();
        $this->cold();
        app(ChatbotPageCheck::class)->check('Page Tres');
        $first = $this->full('?first=1');
        $stats = $this->part('stats')->assertOk()->json();
        $checks = $this->part('checks')->assertOk()->json();
        $ads = $this->part('new_ads', ['Page Uno', 'Page Dos'])->assertOk()->json();
        unset($first['later']);
        foreach ($first['rows'] as &$r) {
            $p = $r['page'];
            $r += $stats[$p] + ['check' => $checks[$p], 'ad_new' => $r['reply'] === 'ad' ? $ads[$p]['ad_new'] : null];
            $this->assertSame($p === 'Page Tres', is_array($r['check']), $p);
        }
        unset($r);
        $this->assertEquals($full, $first);
        $this->assertSame(['Page Dos' => ['last_chat' => '2026-10-20 09:00', 'today' => 2], 'Page Tres' => ['last_chat' => '2026-10-20 09:00', 'today' => 1],
            'Page Uno' => ['last_chat' => '2026-10-20 09:00', 'today' => 1]], $stats);
    }

    public function test_S_337_2_2_none_some_page_based_and_changed_in_between(): void
    {
        $this->pages();
        $this->assertSame(['Page Uno' => ['status' => 'ok', 'ad_new' => 1], 'Page Dos' => ['status' => 'ok', 'ad_new' => 1], 'Page Tres' => ['status' => 'not_ad']],
            $this->part('new_ads', ['Page Uno', 'Page Dos', 'Page Tres'])->assertOk()->json());

        app(AdGroups::class)->save('Page Uno', null, 'All', ['801'], []);
        $this->assertSame(['status' => 'ok', 'ad_new' => 0], $this->part('new_ads', ['Page Uno'])->json('Page Uno'));

        $this->assertSame('ad', collect($this->full('?first=1')['rows'])->firstWhere('page', 'Page Uno')['reply']);
        app(AdGroups::class)->setMode('Page Uno', false);
        $this->assertSame(['status' => 'not_ad'], $this->part('new_ads', ['Page Uno'])->json('Page Uno'));
    }

    public function test_S_337_2_3_no_access_signed_out_or_bad_input_calculates_nothing(): void
    {
        $this->pages();
        $ran = 0;
        $this->newAdsOf(function () use (&$ran) { $ran++; return 1; });
        $names = ['Page Uno', 'Page Dos', 'Page Tres'];
        $get = fn (string $query) => $this->getJson(self::URL . $query);

        foreach (['', '?part=', '?part=all', '?part=STATS', '?part[]=stats', '?part=new_ads&part=x'] as $q) $get($q)->assertStatus(422);
        $bad = ['none' => [], 'six' => [...$names, 'a', 'b', 'c'], 'the same twice' => ['Page Uno', 'Page Uno'], 'the same page in another spelling' => ['Page Uno', ' page  UNO'],
            'one unknown' => ['Page Uno', 'No such page'], 'nested' => [['Page Uno']], 'not a list' => ['x' => 'Page Uno'], 'empty' => ['']];
        foreach ($bad as $what => $pages) $this->assertSame(422, $this->part('new_ads', $pages)->status(), $what);
        $get('?part=new_ads&pages=Page%20Uno')->assertStatus(422);
        $get('?part=new_ads&pages[]=%FF%FE')->assertStatus(422);
        $get('?part=new_ads&pages[]=' . str_repeat('a', 3000))->assertStatus(422);

        $this->actingAs($this->user('Encoder', 'encoder@example.test'));
        $this->assertSame($this->getJson('/chatbot/data')->status(), $this->part('stats')->status());
        foreach (['stats', 'checks', 'new_ads', 'other'] as $part) $this->part($part, ['Page Uno'])->assertForbidden();

        app('auth')->forgetGuards();
        $this->assertSame($this->getJson('/chatbot/data')->status(), $this->part('stats')->status());
        $this->part('new_ads', ['Page Uno'])->assertUnauthorized();
        $this->assertSame(0, $ran);
        $this->assertSame([], array_filter(array_keys((new \ReflectionProperty(ArrayStore::class, 'storage'))->getValue(Cache::getStore())),
            fn ($k) => str_contains($k, 'chatbot:new-ads')));
        $route = \Illuminate\Support\Facades\Route::getRoutes()->match(request()->create(self::URL));
        $this->assertNotEmpty(preg_grep('/^throttle:\d+,1,chatbot-data-extra$/', $route->gatherMiddleware()), 'its own throttle');
        $this->assertSame(array_values(array_diff($route->gatherMiddleware(), preg_grep('/^throttle:/', $route->gatherMiddleware()))),
            array_values(\Illuminate\Support\Facades\Route::getRoutes()->match(request()->create('/chatbot/data'))->gatherMiddleware()));
    }

    public function test_S_337_2_3_the_new_ads_make_no_outside_call(): void
    {
        $this->pages();
        Http::fake();
        $this->cold();
        // Ang ad 801 ay wala sa ad_catalog o reports: sa takbo ng bot, ito ang itinatanong sa Meta.
        app(AdGroups::class)->save('Page Uno', null, 'Set', ['55555'], []);
        $this->part('new_ads', ['Page Uno', 'Page Dos'])->assertOk();
        Http::assertNothingSent();
    }

    public function test_S_337_2_4_one_request_calculates_a_page_and_the_others_get_pending(): void
    {
        $this->pages();
        $ran = [];
        $inner = null;
        $this->newAdsOf(function (string $page) use (&$ran, &$inner) {
            $ran[] = $page;
            // Ang pangalawang request habang tumatakbo pa ang una.
            $inner ??= app(PagesNewAds::class)->of(['Page Uno', 'Page Dos']);

            return 3;
        });
        $this->assertSame(['status' => 'ok', 'ad_new' => 3], $this->part('new_ads', ['Page Uno'])->json('Page Uno'));
        $this->assertSame(['Page Uno' => ['status' => 'pending'], 'Page Dos' => ['status' => 'ok', 'ad_new' => 3]], $inner);
        $this->assertSame(['Page Uno', 'Page Dos'], $ran);

        // Ang lock na hindi binitawan (patay ang proseso) ay nagtatapos nang kusa, mas matagal kaysa sa hangganan ng page.
        $this->assertGreaterThan(PagesNewAds::PAGE_SECONDS, PagesNewAds::LOCK_SECONDS);
        $this->assertTrue(Cache::lock(PagesNewAds::lockKey('page uno'), PagesNewAds::LOCK_SECONDS)->get());
        $this->assertSame(['status' => 'pending'], $this->part('new_ads', ['Page Uno'])->json('Page Uno'));
        $this->travel(PagesNewAds::LOCK_SECONDS + 1)->seconds();
        $this->assertSame(['status' => 'ok', 'ad_new' => 3], $this->part('new_ads', ['Page Uno'])->json('Page Uno'));
    }

    #[DataProvider('brokenStores')]
    public function test_S_337_2_4_a_failing_lock_or_cache_gives_failed_and_never_calculates(string $fails): void
    {
        $this->pages();
        $ran = 0;
        $this->newAdsOf(function () use (&$ran) { $ran++; return 1; });
        Cache::extend('broken', fn () => Cache::repository(new class($fails) extends ArrayStore
        {
            public function __construct(private string $fails)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($this->fails === 'lock' && str_contains($name, 'new-ads')) throw new RuntimeException('SECRET lock store down');

                return parent::lock($name, $seconds, $owner);
            }

            public function get($key)
            {
                if ($this->fails === 'cache' && str_contains($key, 'new-ads:slow')) throw new RuntimeException('SECRET cache down');

                return parent::get($key);
            }
        }));
        config(['cache.stores.broken' => ['driver' => 'broken'], 'cache.default' => 'broken']);
        Exceptions::fake();
        $out = app(PagesNewAds::class)->of(['Page Uno', 'Page Dos']);
        $this->assertSame(['Page Uno' => ['status' => 'failed'], 'Page Dos' => ['status' => 'failed']], $out);
        $this->assertSame(0, $ran);
        foreach (Exceptions::reported() as $e) $this->assertStringNotContainsString('SECRET', $e->getMessage() . $e->getPrevious()?->getMessage());
    }

    public static function brokenStores(): array
    {
        return ['the lock store' => ['lock'], 'the cache' => ['cache']];
    }

    public function test_S_337_2_5_no_page_starts_after_3_seconds(): void
    {
        $this->pages();
        $ran = [];
        $this->newAdsOf(function (string $page) use (&$ran) {
            $ran[] = $page;
            $this->time->s += 2.999;

            return 1;
        });
        $this->assertSame(['Page Uno' => ['status' => 'ok', 'ad_new' => 1], 'Page Dos' => ['status' => 'ok', 'ad_new' => 1], 'Page Tres' => ['status' => 'pending']],
            app(PagesNewAds::class)->of(['Page Uno', 'Page Dos', 'Page Tres']));
        $this->assertSame(['Page Uno', 'Page Dos'], $ran, 'the second started at 2.999 s, the third would start at 5.998 s');

        $this->newAdsOf(function () { $this->time->s += 3; return 1; });
        $this->assertSame(['ok', 'pending'], array_column(app(PagesNewAds::class)->of(['Page Uno', 'Page Dos']), 'status'), 'exactly 3 s');
    }

    public function test_S_337_2_5_all_reads_of_a_page_share_one_10_second_budget_and_a_timeout_is_remembered_for_60_seconds(): void
    {
        $this->pages();
        $this->cold();
        // Bawat basa ng database ay 4 s: ang ikatlo ay nagsisimula sa 8 s, at ang ikaapat ay hindi na.
        $left = [];
        $reads = 0;
        $this->app->bind(AdGroups::class, function ($app) use (&$left, &$reads) {
            return new class($app->make(PageSettings::class), $this->time, $left, $reads) extends AdGroups
            {
                public function __construct(PageSettings $s, private \stdClass $time, private array &$left, private int &$reads)
                {
                    parent::__construct($s);
                }

                public function newUnassignedWithin(string $page, \Closure $beforeRead): int
                {
                    if ($page !== 'Page Uno') return parent::newUnassignedWithin($page, $beforeRead);

                    return parent::newUnassignedWithin($page, function () use ($beforeRead) {
                        $this->left[] = $this->time->s;
                        $beforeRead();
                        $this->reads++;
                        $this->time->s += 4;
                    });
                }
            };
        });
        $start = $this->time->s;
        Exceptions::fake();
        $out = app(PagesNewAds::class)->of(['Page Uno']);
        $this->assertSame(['Page Uno' => ['status' => 'failed']], $out);
        $this->assertSame([3, [0.0, 4.0, 8.0, 12.0]], [$reads, array_map(fn ($s) => $s - $start, $left)]);
        Exceptions::assertNothingReported(); // ang timeout ay inaasahan

        // 60 s: hindi inuulit kahit may bagong orasan; ang ibang page ay sumasagot.
        $reads = 0;
        $this->travel(59)->seconds();
        $this->assertSame(['failed', 'ok'], array_column($this->part('new_ads', ['Page Uno', 'Page Dos'])->json(), 'status'));
        $this->assertSame(0, $reads);
        $this->travel(2)->seconds();
        $this->part('new_ads', ['Page Uno']);
        $this->assertGreaterThan(0, $reads, 'asked again after 60 s');
    }

    public function test_S_337_2_5_a_database_timeout_is_failed_and_is_not_saved_as_a_missing_table(): void
    {
        $this->pages();
        $this->cold();
        // Ang timeout sa parentsMany() ay hindi dapat maging "walang table" (mali ang bilang, at naka-cache nang 5 minuto).
        $at = null;
        DB::connection()->beforeExecuting(function ($sql) use (&$at) {
            if ($at !== null && str_contains($sql, $at)) throw self::timeout();
        });
        foreach (['ad_catalog', 'ads_manager_reports', 'botcake_chats'] as $table) {
            $this->cold();
            $at = '"' . $table . '"';
            $this->assertSame(['Page Uno' => ['status' => 'failed']], app(PagesNewAds::class)->of(['Page Uno']), $table);
            $at = null;
            $this->assertSame(['failed'], array_column(app(PagesNewAds::class)->of(['Page Uno']), 'status'), 'remembered');
            $this->travel(61)->seconds();
            $this->assertSame([['status' => 'ok', 'ad_new' => 1]], array_values(app(PagesNewAds::class)->of(['Page Uno'])), $table . ': right once the database answers');
        }

        // Ibang mali ng database: failed, hindi tinatandaan; ang lumang data() ay gaya ng dati (walang hangganan, walang itinatapon).
        $this->newAdsOf(fn () => throw new RuntimeException('SECRET-MESSAGE'));
        Exceptions::fake();
        $this->assertSame(['failed'], array_column(app(PagesNewAds::class)->of(['Page Uno']), 'status'));
        $body = $this->part('new_ads', ['Page Uno'])->assertOk()->getContent();
        $this->assertStringNotContainsString('SECRET', $body);
        foreach (Exceptions::reported() as $e) $this->assertStringNotContainsString('SECRET', $e->getMessage() . $e->getPrevious()?->getMessage());
        $this->newAdsOf(fn () => 5);
        $this->assertSame([['status' => 'ok', 'ad_new' => 5]], array_values(app(PagesNewAds::class)->of(['Page Uno'])));
    }

    public function test_S_337_2_6_the_next_load_is_right_after_a_change_and_no_cache_keeps_a_count(): void
    {
        $this->pages();
        $this->assertSame(1, $this->part('new_ads', ['Page Dos'])->json('Page Dos.ad_new'));
        // Ang group ay binago sa pagitan: bagong bilang agad, gaya ng buong sagot.
        $groups = app(AdGroups::class)->groups('Page Dos');
        app(AdGroups::class)->save('Page Dos', array_key_first($groups), 'Serum', ['701', '702'], []);
        $this->assertSame(0, $this->part('new_ads', ['Page Dos'])->json('Page Dos.ad_new'));
        $this->assertSame(0, collect($this->full()['rows'])->firstWhere('page', 'Page Dos')['ad_new']);

        $this->cold();
        [, $keys] = $this->watch(fn () => app(PagesNewAds::class)->of(['Page Dos', 'Page Uno']));
        $this->assertNotEmpty($keys);
        foreach ($keys as $k) $this->assertMatchesRegularExpression('/^(page-settings:|chatbot-adgroups:(seen|parents-many|status):|chatbot:new-ads:slow:[0-9a-f]{40}$)/', $k, 'no new count cache');

        // Ang Check na nagbago ang settings ay wala na sa saved, gaya ng buong sagot.
        app(ChatbotPageCheck::class)->check('Page Tres');
        $this->assertNotNull($this->part('checks')->json('Page Tres'));
        app(PageSettings::class)->set('Page Tres', 'chatbot', 'price', '1');
        $this->assertNull($this->part('checks')->json('Page Tres'));
    }

    // Ang linya sa log ng mabagal na bahagi

    /** @return array<string, array{0: string}> */
    public static function parts(): array
    {
        return ['stats' => ['stats'], 'checks' => ['checks'], 'new_ads' => ['new_ads']];
    }

    #[DataProvider('parts')]
    public function test_S_337_timer_one_line_per_part_from_10_seconds_at_most_every_60_seconds(string $part): void
    {
        $this->pages();
        $ms = 9999;
        $this->app->bind(PagesListTimer::class, function () use (&$ms) {
            return new class($ms) extends PagesListTimer
            {
                private int $calls = 0;

                public function __construct(private int $ms)
                {
                }

                protected function clock(): int
                {
                    return $this->calls++ === 0 ? 0 : $this->ms * 1_000_000;
                }
            };
        });
        $pages = $part === 'new_ads' ? ['Page Uno', 'Page Tres'] : [];
        $expected = $this->part($part, $pages)->assertOk()->getContent();
        $this->assertSame([], $this->lines);

        $ms = 10000;
        $this->assertSame($expected, $this->part($part, $pages)->assertOk()->getContent());
        $this->part($part, $pages)->assertOk();
        $this->assertCount(1, $this->lines);
        $want = ['part' => $part, 'total_ms' => 10000.0, 'pages' => $part === 'new_ads' ? 2 : 3]
            + ($part === 'new_ads' ? ['statuses' => ['ok' => 1, 'not_ad' => 1, 'pending' => 0, 'failed' => 0]] : []);
        $this->assertSame(['warning', $want], $this->lines[0]);
        $other = $part === 'stats' ? 'checks' : 'stats';
        $this->part($other)->assertOk();
        $this->assertCount(2, $this->lines, 'each part has its own 60 s');
        $this->travel(61)->seconds();
        $this->part($part, $pages)->assertOk();
        $this->assertCount(3, $this->lines);
        $this->assertStringNotContainsString('Page Uno', json_encode($this->lines));
    }

    public function test_S_337_timer_the_first_answer_has_the_same_steps_and_zero_for_those_that_did_not_run(): void
    {
        $this->pages();
        $context = function (string $url): array {
            $this->cold();
            $timer = new PagesListTimer;
            $this->app->instance(PagesListTimer::class, $timer);
            $this->getJson($url)->assertOk();

            return (new ReflectionMethod($timer, 'context'))->invoke($timer, null);
        };
        $full = $context('/chatbot/data');
        $first = $context('/chatbot/data?first=1');
        $this->assertSame(PagesListTimer::STEPS, array_keys($first['steps']));
        $this->assertSame(array_keys($full), array_keys($first));
        foreach (['chat_stats', 'check_prints', 'cached_checks', 'new_ads'] as $step) {
            $this->assertGreaterThan(0, $full['steps'][$step]['ms'], $step);
            $this->assertEquals([0, 0, 0], [$first['steps'][$step]['ms'], $first['steps'][$step]['queries'], $first['steps'][$step]['query_ms']], $step);
        }
        $this->assertSame([3, 3], [$full['pages'], $first['pages']]);
    }

    public function test_S_337_timer_an_exception_passes_through_with_only_its_class_and_a_failing_log_changes_nothing(): void
    {
        $now = (object) ['ns' => 0];
        $timer = fn () => new class($now) extends PagesListTimer
        {
            public function __construct(private \stdClass $now)
            {
            }

            protected function clock(): int
            {
                return $this->now->ns;
            }
        };
        $e = new \DomainException('SECRET-MESSAGE');
        $slow = fn (Closure $then) => function (Closure $note) use ($then, $now) {
            $note(7);
            $now->ns += 12_000_000_000;

            return $then();
        };
        try {
            $timer()->part('stats', $slow(fn () => throw $e));
            $this->fail('the exception must reach the caller');
        } catch (Throwable $got) {
            $this->assertSame($e, $got);
        }
        $this->assertSame([['warning', ['part' => 'stats', 'total_ms' => 12000.0, 'pages' => 7, 'exception' => 'DomainException']]], $this->lines);

        config(['logging.default' => 'single', 'logging.channels.single.path' => storage_path('framework')]);
        Log::forgetChannel('single');
        $this->assertSame(['x'], $timer()->part('checks', $slow(fn () => ['x'])));
        Log::forgetChannel('single');
        config(['logging.default' => 'null']);
        Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
        $this->assertSame(['y'], $timer()->part('checks', $slow(fn () => ['y'])));
    }

    // Amendment 1, seksyon C

    public function test_S_337_C15_a_status_that_is_not_text_never_stops_the_answer(): void
    {
        $now = (object) ['ns' => 0];
        $timer = fn () => new class($now) extends PagesListTimer
        {
            public function __construct(private \stdClass $now)
            {
            }

            protected function clock(): int
            {
                return $this->now->ns;
            }
        };
        foreach (['new_ads', 'checks', 'stats'] as $part) {
            $answer = ['A' => ['status' => ['not text']], 'B' => ['status' => 1.5], 'C' => ['status' => 'ok'], 'D' => null];
            $this->assertSame($answer, $timer()->part($part, function (Closure $count) use ($now, $answer) {
                $count(4);
                $now->ns += 11_000_000_000;

                return $answer;
            }), $part);
        }
        $this->assertSame(['new_ads', 'checks', 'stats'], array_map(fn ($l) => $l[1]['part'], $this->lines), 'and the line is still written');
        $this->assertSame(['ok' => 1, 'not_ad' => 0, 'pending' => 0, 'failed' => 0], $this->lines[0][1]['statuses']);
        $this->assertArrayNotHasKey('statuses', $this->lines[1][1]);
    }

    public function test_S_337_C16_a_failing_preload_marks_the_pages_failed_and_calculates_nothing(): void
    {
        $this->pages();
        $ran = 0;
        $this->newAdsOf(function () use (&$ran) { $ran++; return 1; });
        // Ang store ay pumapalya sa unang basa ng settings lang (ang preload): kapag nagpatuloy ang code pagkatapos nito, gumagana
        // na ang settings, kaya kukuha ito ng lock at magkukuwenta. Ang listahan ng mga lock ay isang object, hindi kopya.
        $seen = (object) ['locks' => [], 'failed' => 0];
        Cache::extend('no-settings', fn () => Cache::repository(new class($seen) extends ArrayStore
        {
            public function __construct(private \stdClass $seen)
            {
                parent::__construct();
            }

            public function many(array $keys)
            {
                if ($this->seen->failed === 0 && str_starts_with((string) reset($keys), 'page-settings:')) {
                    $this->seen->failed++;
                    throw new \LogicException('SECRET settings cache down');
                }

                return parent::many($keys);
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                if (str_contains($name, 'new-ads')) $this->seen->locks[] = $name;

                return parent::lock($name, $seconds, $owner);
            }
        }));
        config(['cache.stores.no-settings' => ['driver' => 'no-settings'], 'cache.default' => 'no-settings']);
        Exceptions::fake();
        $res = $this->part('new_ads', ['Page Uno', 'Page Dos']);
        $this->assertSame(1, $seen->failed, 'preload failed');
        $this->assertSame([], $seen->locks, 'no lock is taken');
        $this->assertSame(0, $ran, 'nothing is calculated');
        $this->assertSame(200, $res->status(), 'not a 500');
        $this->assertSame(['Page Uno' => ['status' => 'failed'], 'Page Dos' => ['status' => 'failed']], $res->json());
        // Ang store na ito ay nakakakuha talaga ng lock kapag gumagana na ang settings.
        $this->assertSame(['ok', 'ok'], array_column($this->part('new_ads', ['Page Uno', 'Page Dos'])->json(), 'status'));
        $this->assertSame([PagesNewAds::lockKey('page uno'), PagesNewAds::lockKey('page dos')], $seen->locks);
        $reported = array_map(fn ($e) => $e->getMessage(), Exceptions::reported());
        $this->assertContains('Chatbot pages list: new ads failed (LogicException)', $reported);
        foreach (Exceptions::reported() as $e) $this->assertStringNotContainsString('SECRET', $e->getMessage() . $e->getPrevious()?->getMessage());
    }

    /** Ang settings na ang preload() ay $seconds ang tagal sa pekeng orasan. */
    private function slowPreload(float $seconds): void
    {
        $this->app->scoped(PageSettings::class, fn () => new class($this->time, $seconds) extends PageSettings
        {
            public function __construct(private \stdClass $time, private float $seconds)
            {
            }

            public function preload(array $pages): void
            {
                $this->time->s += $this->seconds;
                parent::preload($pages);
            }
        });
        $this->fresh();
    }

    public function test_S_337_C6_the_first_page_always_starts_however_slow_the_preload_is(): void
    {
        $this->pages();
        foreach ([3.0, 3.5, 60.0] as $seconds) {
            $this->slowPreload($seconds);
            $this->assertSame(['Page Uno' => ['status' => 'ok', 'ad_new' => 1], 'Page Dos' => ['status' => 'pending']],
                $this->part('new_ads', ['Page Uno', 'Page Dos'])->assertOk()->json(), $seconds . ' s');
        }
        // Mas maikli sa 3 s: gaya ng dati, at ang hangganan ay binibilang mula sa simula, kasama ang preload.
        $this->slowPreload(2.9);
        $this->assertSame(['ok', 'ok'], array_column($this->part('new_ads', ['Page Uno', 'Page Dos'])->json(), 'status'));
    }

    public function test_S_337_C6_with_a_slow_preload_every_request_finishes_a_page_unless_one_is_locked_or_failed(): void
    {
        $this->pages();
        $names = ['Page Uno', 'Page Dos', 'Page Tres'];
        foreach (['Page Cuatro' => '1004', 'Page Cinco' => '1005'] as $p => $id) {
            $this->page($p, $id);
            app(AdGroups::class)->setMode($p, true);
            $names[] = $p;
        }
        $this->slowPreload(3.5);
        $left = $names;
        $requests = 0;
        while ($left && $requests < 20) {
            $requests++;
            $got = $this->part('new_ads', $left)->assertOk()->json();
            $done = array_keys(array_filter($got, fn ($a) => in_array($a['status'], ['ok', 'not_ad'], true)));
            $this->assertNotEmpty($done, 'request ' . $requests . ' finished nothing: ' . json_encode($got));
            $left = array_values(array_diff($left, $done));
        }
        $this->assertSame([[], 5], [$left, $requests], 'one page in each request');

        // Ang unang page na naka-lock o pumalya ay ang tanging dahilan ng sagot na walang natapos; ang susunod na request na
        // may ibang una ay may natatapos ulit.
        $lock = Cache::lock(PagesNewAds::lockKey('page uno'), 25);
        $this->assertTrue($lock->get());
        $this->assertSame(['pending', 'pending'], array_column($this->part('new_ads', ['Page Uno', 'Page Dos'])->json(), 'status'));
        $this->assertSame(['ok', 'pending'], array_column($this->part('new_ads', ['Page Dos', 'Page Uno'])->json(), 'status'));
    }

    public function test_S_337_C17_a_listed_name_with_invisible_characters_at_its_ends_is_found_and_two_matches_are_refused(): void
    {
        $this->pages();
        $s = app(PageSettings::class);
        $odd = "\u{200B}Page Siete\u{FEFF}";
        $this->page($odd, '1007');
        app(AdGroups::class)->setMode($odd, true);
        $this->assertContains($odd, array_column($this->full('?first=1')['rows'], 'page'), 'the listed name keeps the invisible characters');
        $this->assertSame([$odd => ['status' => 'ok', 'ad_new' => 0]], $this->part('new_ads', [$odd])->assertOk()->json());
        $this->assertSame([422, 422], [$this->part('new_ads', [$odd, 'Page Siete'])->status(), $this->part('new_ads', ['Page Ocho'])->status()]);

        // Dalawang nakalistang page na iisa ang tugma: hindi hinuhulaan. Ang ibang page ay sumasagot pa rin.
        $this->page('Page Siete', '1008');
        $this->assertCount(2, array_filter(array_column($this->full('?first=1')['rows'], 'page'), fn ($p) => str_contains($p, 'Siete')));
        $this->assertSame([422, 422], [$this->part('new_ads', [$odd])->status(), $this->part('new_ads', ['Page Siete'])->status()]);
        $this->assertSame(['Page Uno' => ['status' => 'ok', 'ad_new' => 1]], $this->part('new_ads', ['Page Uno'])->assertOk()->json());
    }

    public function test_S_337_C18_a_caller_without_a_limit_still_treats_a_timeout_as_a_missing_table(): void
    {
        $this->pages();
        $this->cold();
        $on = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$on) {
            if ($on && str_contains($sql, '"ad_catalog"')) throw self::timeout();
        });
        $on = true;
        $groups = app(AdGroups::class);
        $this->assertSame(1, $groups->newUnassigned('Page Uno'), 'as today: the table is skipped');
        // Pagkatapos ng tawag na may hangganan (na itinatapon ang timeout), ang walang hangganan ay gaya pa rin ng dati.
        $this->cold();
        $groups = app(AdGroups::class);
        try {
            $groups->newUnassignedWithin('Page Uno', fn () => null);
            $this->fail('with a limit, the timeout is thrown on');
        } catch (QueryException $e) {
            $this->assertTrue(\App\Services\Chatbot\ResponseSpeed::isTimeout($e));
        }
        $this->assertSame(1, $groups->newUnassigned('Page Uno'));
    }

    public function test_S_337_C18_empty_objects_stay_objects_in_the_first_answer_compared_as_raw_json(): void
    {
        $this->pages();
        $this->page('Page Blank', '1009'); // walang cell
        $this->cold();
        $full = $this->getJson('/chatbot/data')->assertOk()->getContent();
        $this->fresh();
        $first = $this->getJson('/chatbot/data?first=1')->assertOk()->getContent();
        // Ang buong sagot, inaalis lang ang apat na key sa mismong text: walang json_decode na pinagpapalit ang {} at [].
        $want = preg_replace('/"last_chat":(?:null|"[^"]*"),"today":\d+,"check":(?:null|\{(?:[^{}]|\{[^{}]*\})*\}),/', '', $full, -1, $a);
        $want = preg_replace('/"ad_new":(?:null|\d+),/', '', $want, -1, $b);
        $this->assertSame([4, 4], [$a, $b], 'every row');
        $this->assertSame(substr($want, 0, -1) . ',"later":true}', $first);
        $this->assertStringContainsString('"from_forbeast":{}', $first);
        $this->assertStringNotContainsString('"from_forbeast":[]', $first);
        $this->assertStringNotContainsString('"cells":[]', $first);
    }

    // S-337.4 sa buong listahan

    public function test_S_337_4_1_the_whole_list_and_the_parts_make_the_same_settings_reads_with_a_slow_clock_and_leave_no_snapshot(): void
    {
        $this->pages();
        $count = function (bool $slow, string $url): array {
            $this->cold();
            $this->app->offsetUnset(\App\Services\Chatbot\ChatbotConnections::class);
            $n = ['cache' => 0, 'queries' => 0];
            $memo = new \ReflectionProperty(PageSettings::class, 'memo');
            $events = [];
            $listen = function (string $event, Closure $f) use (&$events) { Event::listen($event, $f); $events[] = $event; };
            $listen(RetrievingManyKeys::class, function ($e) use (&$n) { if (str_starts_with((string) ($e->keys[0] ?? ''), 'page-settings:')) $n['cache']++; });
            $listen(KeyWritten::class, function ($e) use (&$n) { if (str_starts_with($e->key, 'page-settings:')) $n['cache']++; });
            DB::listen(function ($e) use (&$n, $slow, $memo) {
                if (str_contains($e->sql, 'union all')) $n['queries']++;
            });
            // Sa pagitan ng bawat page: lampas na sa MEMO_TTL ang memo.
            if ($slow) $this->app->bind(\App\Services\Chatbot\ChatbotConnections::class, function ($app) use ($memo) {
                $m = \Mockery::mock(\App\Services\Chatbot\ChatbotConnections::class, [$app->make(PageSettings::class), $app->make(\App\Services\Chatbot\ForbeastPageSetup::class)])->makePartial();
                $m->shouldReceive('connected')->andReturnUsing(function () use ($memo) {
                    $s = app(PageSettings::class);
                    $memo->setValue($s, array_map(fn ($e) => [$e[0] - 60, $e[1]], $memo->getValue($s)));

                    return [];
                });

                return $m;
            });
            $this->getJson($url)->assertOk();
            foreach (array_unique($events) as $e) app('events')->forget($e);
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);

            return $n;
        };
        foreach (['/chatbot/data', '/chatbot/data?first=1'] as $url) $this->assertSame($count(false, $url), $count(true, $url), $url);

        // Pagkatapos ng sagot, at ng tanggi: walang naiwang kopya.
        $depth = fn () => (new \ReflectionProperty(PageSettings::class, 'snapshots'))->getValue(app(PageSettings::class));
        $this->assertSame(0, $depth());
        $this->actingAs($this->user('Encoder', 'encoder@example.test'));
        foreach (['/chatbot/data', self::URL . '?part=stats'] as $url) {
            $this->getJson($url)->assertForbidden();
            $this->assertSame(0, $depth());
        }
    }
}

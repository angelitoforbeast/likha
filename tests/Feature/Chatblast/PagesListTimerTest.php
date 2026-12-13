<?php

namespace Tests\Feature\Chatblast;

use App\Http\Controllers\ChatbotController;
use App\Models\BotcakeChat;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\FacebookName;
use App\Services\Chatbot\PagesListTimer;
use App\Services\PageSettings;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Chatblast\Support\BaseChatbotData;
use Throwable;

/**
 * Spec 336: ang sukat ng /chatbot/data. Parehong sagot ng lumang code (Support/BaseChatbotData), tamang bilang kada
 * hakbang, isang linya sa log kapag 10 s o higit, at walang pangalan, key, SQL o value sa log. Ang orasan ay peke.
 */
class PagesListTimerTest extends ChatblastTestCase
{
    private const EVENTS = [QueryExecuted::class, CacheHit::class, CacheMissed::class, KeyWritten::class];
    private const LIMIT_KEY = 'chatbot:pages-list-slow';
    private const STEP_KEYS = ['ms', 'queries', 'query_ms', 'query_max_ms', 'outside_query_ms'];
    private const PAGE_KEYS = ['page_max_ms', 'pages_over_100ms', 'pages_over_1s'];

    /** Ang pekeng orasan: ns, at kung pumapalya ito. */
    private \stdClass $time;
    /** @var array<int, array{0: string, 1: string, 2: array}> ang mga linyang isinulat sa log: level, message, context */
    private array $lines = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2025_07_15_232022_create_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_222429_add_headline_and_body_to_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_224216_rename_body_to_body_ad_settings_in_ads_manager_reports_table.php',
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
        ]]);
        $this->travelTo('2026-10-20 10:00:00');
        $this->time = (object) ['ns' => 5_000_000_000, 'fails' => false];
        $this->app->bind(PagesListTimer::class, fn () => $this->timer());
        config(['logging.default' => 'null']);
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            if ($e->message === 'Chatbot pages list slow') $this->lines[] = [$e->level, $e->message, $e->context];
        });
    }

    private function timer(): PagesListTimer
    {
        return new class($this->time) extends PagesListTimer
        {
            public function __construct(private \stdClass $time)
            {
            }

            protected function clock(): int
            {
                if ($this->time->fails) throw new RuntimeException('clock');

                return $this->time->ns;
            }
        };
    }

    private function tick(float $ms): void
    {
        $this->time->ns += (int) round($ms * 1e6);
    }

    /** Isang query na may alam na tagal. */
    private function query(float $ms, ?Connection $connection = null): void
    {
        event(new QueryExecuted('select ?', ['binding'], $ms, $connection ?? DB::connection()));
    }

    /** Ang context ng linya ng isang takbo ng timer na 10 s o higit, kahit may linya na sa huling 60 s. */
    private function measure(Closure $work): array
    {
        Cache::forget(self::LIMIT_KEY);
        $before = count($this->lines);
        $this->timer()->run($work);
        $this->assertCount($before + 1, $this->lines);

        return $this->lines[$before][2];
    }

    /** Ang mga listener ng mga event na pinakikinggan ng timer. */
    private function listeners(): array
    {
        return array_intersect_key(app('events')->getRawListeners(), array_flip(self::EVENTS));
    }

    /** Tatlong page: dalawang Ad-based (isa may group), dalawang address ng gateway at isang alam na comment permission. */
    private function pages(): void
    {
        config(['services.gateway.url' => 'https://gw.example.test/api', 'services.gateway.key' => 'gw_global_key',
            'services.gateway.urls' => 'incepxion=https://incepxion.example.test/api', 'services.incepxionbot.url' => '']);
        $s = app(PageSettings::class);
        foreach (['Page Uno' => '1001', 'Page Dos' => '1002', 'Page Tres' => '1003'] as $page => $id) $this->page($page, $id);
        foreach (['token' => 'fbp_token', 'webhook_secret' => 'hook'] as $k => $v) $s->set('Page Uno', 'forbeast', $k, $v, true, null, true);
        $s->set('Page Uno', 'forbeast', 'token_status', 'ok · connected', false, null, true);
        $s->set('Page Uno', 'forbeast', 'comments', '{"forbeast":"no_permission","incepxion":"no_permission"}', false, null, true);
        $s->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $s->set('Page Dos', 'chatbot', 'price', '499');
        $groups = app(AdGroups::class);
        foreach (['Page Uno', 'Page Dos'] as $page) $groups->setMode($page, true);
        $groups->save('Page Dos', null, 'Serum', ['701'], []);
        foreach ([['1001', '801'], ['1002', '701'], ['1002', '702'], ['1003', '901']] as $i => [$pageId, $ad]) {
            BotcakeChat::create(['page_id' => $pageId, 'page_name' => 'P', 'psid' => 'ps' . $i, 'name' => 'C', 'message' => 'Hi',
                'payload' => ['ad_id' => $ad], 'received_at' => now()->subHour()]);
        }
        DB::table('ads_manager_reports')->insert(['page_name' => 'P', 'day' => '2026-10-19', 'ad_id' => '702', 'ad_set_id' => '31', 'campaign_id' => '41',
            'amount_spent_php' => 5, 'campaign_delivery' => 'active', 'ad_set_delivery' => 'active']);
    }

    /** Ang hakbang ng mga pangalan sa Facebook: $work muna, saka ang karaniwang sagot nito. */
    private function inFacebookStep(Closure $work): void
    {
        $this->app->offsetUnset(FacebookName::class);
        $names = app(FacebookName::class)->overview();
        $this->app->bind(FacebookName::class, function () use ($work, $names) {
            $mock = \Mockery::mock(FacebookName::class)->makePartial();
            $mock->shouldReceive('overview')->andReturnUsing(function () use ($work, $names) {
                $work();

                return $names;
            });

            return $mock;
        });
    }

    private function slow(float $ms): void
    {
        $this->inFacebookStep(fn () => $this->tick($ms));
    }

    /** @return array{0: string, 1: int, 2: array} ang sagot: JSON, status at headers (maliban sa Date at cookies) */
    private function answer(string $url): array
    {
        $this->app->forgetInstance(PageSettings::class);
        $r = $this->getJson($url);
        $headers = $r->headers->all();
        unset($headers['date'], $headers['set-cookie']);

        return [BaseChatbotData::withoutCopyFields($r->getContent()), $r->getStatusCode(), $headers];
    }

    /** Ang lumang code sa parehong middleware. */
    private function baseRoute(): string
    {
        Route::middleware(Route::getRoutes()->match(request()->create('/chatbot/data'))->gatherMiddleware())
            ->get('/base-336', fn () => BaseChatbotData::data(app(ChatbotController::class)));

        return '/base-336';
    }

    private function clearCaches(): void
    {
        Cache::flush();
        $this->app->forgetInstance(PageSettings::class);
    }

    // S-336.1: parehong sagot

    public function test_S_336_1_1_a_fast_request_gives_the_same_bytes_status_and_headers_and_logs_nothing(): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $base = $this->baseRoute();
        foreach (['cold', 'warm'] as $round) {
            if ($round === 'cold') $this->clearCaches();
            $old = $this->answer($base);
            if ($round === 'cold') $this->clearCaches();
            $new = $this->answer('/chatbot/data');
            $this->assertSame(200, $new[1]);
            $this->assertSame($old, $new, $round);
        }
        $rows = collect(json_decode($new[0], true)['rows'])->keyBy('page');
        $this->assertSame(['ad', 'ad', 'page'], [$rows['Page Uno']['reply'], $rows['Page Dos']['reply'], $rows['Page Tres']['reply']]);
        $this->assertSame([1, 1, null], [$rows['Page Uno']['ad_new'], $rows['Page Dos']['ad_new'], $rows['Page Tres']['ad_new']]);
        $this->assertSame('no_permission', $rows['Page Uno']['comment_permission']);
        $this->assertArrayHasKey('route_apps', $rows['Page Tres']);

        $this->actingAs($this->user('Encoder', 'encoder@example.test'));
        $this->assertSame($this->answer($base)[1], $this->answer('/chatbot/data')[1]);
        $this->getJson('/chatbot/data')->assertForbidden();
        $this->assertSame([], $this->lines);
    }

    #[DataProvider('boundary')]
    public function test_S_336_1_2_a_slow_request_gives_the_same_answer_and_one_line_from_10_000_ms(float $ms, int $lines): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $this->slow($ms);
        $old = $this->answer($this->baseRoute());
        $this->assertSame(200, $old[1]);
        $this->assertSame($old, $this->answer('/chatbot/data'));

        $this->assertCount($lines, $this->lines);
        if ($lines) {
            [$level, , $c] = $this->lines[0];
            $this->assertSame(['warning', 10000.0, 3, 2], [$level, $c['total_ms'], $c['pages'], $c['ad_based_pages']]);
            $this->assertSame(10000.0, $c['steps']['facebook']['ms']);
            $this->assertArrayNotHasKey('exception', $c);
        }
    }

    public static function boundary(): array
    {
        return ['9,999 ms' => [9999, 0], '10,000 ms' => [10000, 1]];
    }

    public function test_S_336_1_3_one_line_every_60_seconds_and_a_failing_cache_still_writes_it(): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $this->slow(12000);
        $this->getJson('/chatbot/data')->assertOk();
        $this->travel(59)->seconds();
        $this->getJson('/chatbot/data')->assertOk();
        $this->assertCount(1, $this->lines);
        $this->travel(2)->seconds();
        $this->getJson('/chatbot/data')->assertOk();
        $this->assertCount(2, $this->lines);

        Cache::extend('no-add', fn () => Cache::repository(new class extends ArrayStore
        {
            public function add($key, $value, $seconds)
            {
                throw new RuntimeException('cache down ' . $key);
            }
        }));
        config(['cache.stores.no-add' => ['driver' => 'no-add'], 'cache.default' => 'no-add']);
        $old = $this->answer($this->baseRoute());
        $this->assertSame(200, $old[1]);
        $this->assertSame($old, $this->answer('/chatbot/data'));
        $this->assertCount(3, $this->lines);
    }

    public function test_S_336_1_4_an_exception_reaches_the_caller_unchanged_and_the_line_has_only_its_class(): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $before = $this->listeners();
        $caught = function (): ?Throwable {
            try {
                app(ChatbotController::class)->data();
            } catch (Throwable $e) {
                return $e;
            }

            return null;
        };
        $fails = fn (float $ms, Throwable $e) => $this->inFacebookStep(function () use ($ms, $e) {
            $this->tick($ms);
            throw $e;
        });

        $fast = new RuntimeException('SECRET-MESSAGE');
        $fails(9999, $fast);
        $this->assertSame($fast, $caught());
        $this->assertSame([], $this->lines);
        $this->assertSame($before, $this->listeners());

        $slow = new \DomainException('SECRET-MESSAGE', 7, $fast);
        $fails(10000, $slow);
        $this->assertSame($slow, $caught());
        $this->assertSame(['SECRET-MESSAGE', 7, $fast], [$slow->getMessage(), $slow->getCode(), $slow->getPrevious()]);
        $this->assertSame($before, $this->listeners());
        $this->assertCount(1, $this->lines);
        $this->assertSame('DomainException', $this->lines[0][2]['exception']);
        $this->assertSame(10000.0, $this->lines[0][2]['steps']['facebook']['ms']);

        // Ang pangalan ng anonymous class ay may path ng file: ang bahagi bago ang @ lang ang isinusulat.
        Cache::forget(self::LIMIT_KEY);
        $odd = new class('SECRET-MESSAGE') extends RuntimeException {};
        try {
            $this->timer()->run(function () use ($odd) {
                $this->tick(10000);
                throw $odd;
            });
        } catch (RuntimeException $e) {
            $this->assertSame($odd, $e);
        }
        $this->assertSame('RuntimeException', $this->lines[1][2]['exception']);
        $this->assertStringNotContainsString('SECRET', json_encode($this->lines));
    }

    public function test_S_336_1_4_a_failing_log_or_clock_never_changes_the_answer(): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $this->slow(12000);
        $before = $this->listeners();
        $old = $this->answer($this->baseRoute());
        $this->assertSame(200, $old[1]);

        // Ang file ng log ay isang folder: hindi ito mabuksan.
        config(['logging.default' => 'single', 'logging.channels.single.path' => storage_path('framework')]);
        Log::forgetChannel('single');
        $this->assertSame($old, $this->answer('/chatbot/data'));
        $this->assertTrue(Cache::has(self::LIMIT_KEY), 'the line was tried');
        $this->assertSame($before, $this->listeners());
        Cache::forget(self::LIMIT_KEY);
        $fails = new RuntimeException('the work failed');
        try {
            $this->timer()->run(function () use ($fails) {
                $this->tick(10000);
                throw $fails;
            });
            $this->fail('the exception must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame($fails, $e);
        }
        Log::forgetChannel('single');

        config(['logging.default' => 'null']);
        $this->lines = [];
        Cache::forget(self::LIMIT_KEY);
        $this->time->fails = true;
        $this->assertSame($old, $this->answer('/chatbot/data'));
        $this->time->fails = false;
        // Pumalya ang orasan sa gitna: tuloy ang gawa, walang linya (mali ang mga bilang) at walang naiwang listener.
        $this->assertSame('done', $this->timer()->run(function (PagesListTimer $t) {
            $t->step('columns');
            $this->tick(20000);
            $this->time->fails = true;

            return $t->time('flows', fn () => 'done');
        }));
        $this->time->fails = false;
        // Hindi mabasa ang mga listener (kaya hindi rin matatanggal): walang idinadagdag, walang linya, tuloy ang gawa.
        $events = app('events');
        $this->app->instance('events', \Mockery::mock(\Illuminate\Contracts\Events\Dispatcher::class));
        try {
            $this->assertSame('done', $this->timer()->run(function (PagesListTimer $t) {
                $t->step('columns');
                $this->tick(20000);

                return 'done';
            }));
        } finally {
            $this->app->instance('events', $events);
        }
        $this->assertSame([], $this->lines);
        $this->assertSame($before, $this->listeners());
    }

    // S-336.2: tamang bilang

    public function test_S_336_2_1_every_number_belongs_to_its_step_and_the_steps_add_up_to_the_total(): void
    {
        $page = 'Page X';
        Cache::put(PageSettings::cacheKey($page), 'x', 600);
        Cache::put('chatbot:page-check:abc', 'x', 600);
        $c = $this->measure(function (PagesListTimer $t) use ($page) {
            $this->tick(5); // bago ang unang hakbang: walang hakbang
            $this->query(3);
            Cache::get('chatbot:chat-stats');
            $t->step('columns');
            $this->tick(100);
            $this->query(30);
            $this->query(45.5);
            Cache::get(PageSettings::cacheKey($page));
            Cache::get(PageSettings::genKey($page));
            $t->step('cached_checks');
            $this->tick(200);
            Cache::get('chatbot:page-check:abc');
            $got = $t->time('check_prints', function () use ($t) {
                $this->tick(40);
                $this->query(10);
                $t->time('flows', fn () => $this->tick(7));
                $this->tick(2);

                return 'prints';
            });
            $this->assertSame('prints', $got);
            $this->tick(1);
            Cache::put('chatbot-adgroups:seen:v3:a', 1, 60);
            Cache::remember('chatbot-adgroups:parents-many:a', 60, fn () => 1);
            Cache::get('chatbot-adgroups:parents:1');
            Cache::get('chatbot-adgroups:status:a');
            Cache::get('chatbot:chat-stats');
            Cache::get('chatbot-ai-site');
            $t->step('not a known step');
            $this->tick(9);
            $t->step('json');
            $this->tick(10000);
        });

        $this->assertSame(10364.0, $c['total_ms']);
        $this->assertSame(14.0, $c['unexplained_ms']);
        $this->assertSame([0, 0], [$c['pages'], $c['ad_based_pages']]);
        $this->assertSame(['ms' => 100.0, 'queries' => 2, 'query_ms' => 75.5, 'query_max_ms' => 45.5, 'outside_query_ms' => 24.5,
            'cache' => ['page_settings' => ['hits' => 1, 'misses' => 1, 'writes' => 0]]], $c['steps']['columns']);
        $this->assertSame(201.0, $c['steps']['cached_checks']['ms']);
        $this->assertSame(['ms' => 42.0, 'queries' => 1, 'query_ms' => 10.0, 'query_max_ms' => 10.0, 'outside_query_ms' => 32.0], $c['steps']['check_prints']);
        $this->assertSame(7.0, $c['steps']['flows']['ms']);
        $cache = $c['steps']['cached_checks']['cache'];
        ksort($cache);
        $this->assertSame([
            'ad_group_seen' => ['hits' => 0, 'misses' => 0, 'writes' => 1],
            'ad_parents' => ['hits' => 0, 'misses' => 2, 'writes' => 1],
            'ad_status' => ['hits' => 0, 'misses' => 1, 'writes' => 0],
            'chat_stats' => ['hits' => 0, 'misses' => 1, 'writes' => 0],
            'other' => ['hits' => 0, 'misses' => 1, 'writes' => 0],
            'page_check' => ['hits' => 1, 'misses' => 0, 'writes' => 0],
        ], $cache);
        $this->assertSame(PagesListTimer::STEPS, array_keys($c['steps']));
        $this->assertEqualsWithDelta($c['total_ms'], array_sum(array_column($c['steps'], 'ms')) + $c['unexplained_ms'], 0.05 * (count($c['steps']) + 2));
    }

    public function test_S_336_2_1_the_controller_uses_every_step_and_the_real_keys_have_their_family(): void
    {
        preg_match_all("/\\\$t->(?:step|time|page)\\('([a-z_]+)'/", (string) file_get_contents(app_path('Http/Controllers/ChatbotController.php')), $m);
        $this->assertEqualsCanonicalizing(PagesListTimer::STEPS, array_values(array_unique($m[1])));

        // Malamig ang cache: ang totoong mga key ng settings, stats, Check at bagong ad ay nasa tamang pamilya.
        $this->pages();
        $this->actingAs($this->user());
        $this->slow(10000);
        $this->clearCaches();
        $this->getJson('/chatbot/data')->assertOk();
        $steps = $this->lines[0][2]['steps'];
        foreach (['ad_group_seen', 'ad_parents', 'ad_status'] as $family) {
            $this->assertGreaterThan(0, $steps['new_ads']['cache'][$family]['misses'], $family);
            $this->assertSame($steps['new_ads']['cache'][$family]['misses'], $steps['new_ads']['cache'][$family]['writes'], $family);
        }
        $this->assertGreaterThan(0, $steps['new_ads']['queries']);
        $this->assertSame(['hits' => 0, 'misses' => 1, 'writes' => 1], $steps['chat_stats']['cache']['chat_stats']);
        $this->assertSame(['hits' => 0, 'misses' => 6, 'writes' => 0], $steps['preload']['cache']['page_settings']);
        $this->assertSame(['hits' => 0, 'misses' => 3, 'writes' => 0], $steps['cached_checks']['cache']['page_check']);
    }

    public function test_S_336_2_2_per_page_sums_maximum_and_slow_pages_with_no_one_and_many_pages(): void
    {
        $run = fn (array $pages) => $this->measure(function (PagesListTimer $t) use ($pages) {
            foreach ($pages as [$cells, $new]) {
                $t->page('cells');
                $this->tick($cells);
                $t->step('row_rest');
                $this->tick(1);
                if ($new !== null) {
                    $t->time('new_ads', function () use ($new) {
                        $this->query($new / 2);
                        $this->tick($new);
                    });
                }
                $this->tick(1);
            }
            $t->step('ai_load');
            $this->tick(10000);
        });
        $pick = fn (array $c, string $step) => array_values(array_intersect_key($c['steps'][$step], array_flip(['ms', ...self::PAGE_KEYS])));

        $none = $run([]);
        $this->assertSame([0, 0], [$none['pages'], $none['ad_based_pages']]);
        $this->assertSame([0.0, 0.0, 0, 0], $pick($none, 'cells'));

        $one = $run([[100, 1000]]); // eksaktong 100 ms at 1 s: hindi lampas
        $this->assertSame([1, 1], [$one['pages'], $one['ad_based_pages']]);
        $this->assertSame([100.0, 100.0, 0, 0], $pick($one, 'cells'));
        $this->assertSame([1000.0, 1000.0, 1, 0], $pick($one, 'new_ads'));
        $this->assertSame([2.0, 2.0, 0, 0], $pick($one, 'row_rest'));

        // Page-based (null) at Ad-based; kasama ang huling page.
        $many = $run([[10, null], [150, 1001], [101, null], [1500, 20], [1, 3000]]);
        $this->assertSame([5, 3], [$many['pages'], $many['ad_based_pages']]);
        $this->assertSame([1762.0, 1500.0, 3, 1], $pick($many, 'cells'));
        $this->assertSame([4021.0, 3000.0, 2, 2], $pick($many, 'new_ads'));
        $this->assertSame([3, 2010.5, 1500.0], [$many['steps']['new_ads']['queries'], $many['steps']['new_ads']['query_ms'], $many['steps']['new_ads']['query_max_ms']]);
        $this->assertSame([10.0, 2.0, 0, 0], $pick($many, 'row_rest'));
        $this->assertArrayNotHasKey('page_max_ms', $many['steps']['ai_load']);
    }

    public function test_S_336_2_3_queries_are_counted_once_with_other_listeners_and_connections_and_only_inside(): void
    {
        config(['database.connections.second' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $seen = 0;
        DB::listen(function () use (&$seen) { $seen++; });
        DB::listen(function () use (&$seen) { $seen++; });
        $this->query(5);
        $c = $this->measure(function (PagesListTimer $t) {
            $t->step('columns');
            DB::select('select 1');
            DB::connection('second')->select('select 2');
            $this->query(8, DB::connection('second'));
            $this->tick(10000);
        });
        $this->query(5);
        $this->assertSame(3, $c['steps']['columns']['queries']);
        $this->assertSame(3, array_sum(array_column($c['steps'], 'queries')));
        $this->assertSame(8.0, $c['steps']['columns']['query_max_ms']);
        $this->assertSame(10, $seen, 'the other listeners heard all five queries: before, during and after');
    }

    #[DataProvider('stores')]
    public function test_S_336_2_3_cache_many_counts_every_key_once_whatever_the_driver_sends(string $store): void
    {
        Artisan::call('migrate', ['--path' => 'database/migrations/0001_01_01_000001_create_cache_table.php']);
        $dir = storage_path('framework/testing/cache336');
        config(['cache.stores.file.path' => $dir, 'cache.stores.file.lock_path' => $dir, 'cache.stores.through' => ['driver' => 'through', 'store' => 'through']]);
        // Isang store na dumadaan sa ibang store: parehong nagpapadala ng event ang dalawa.
        Cache::extend('through', fn ($app, array $config) => Cache::repository(new class extends ArrayStore
        {
            public function get($key)
            {
                return Cache::store('array')->get($key);
            }

            public function many(array $keys)
            {
                return Cache::store('array')->many($keys);
            }

            public function put($key, $value, $seconds)
            {
                return Cache::store('array')->put($key, $value, $seconds);
            }
        }, $config));
        config(['cache.default' => $store]);
        $many = 0;
        Event::listen(RetrievingManyKeys::class, function () use (&$many) { $many++; });
        try {
            Cache::put('page-settings:v3:a', 1, 60);
            Cache::put('12345', 1, 60);
            $c = $this->measure(function (PagesListTimer $t) {
                $t->step('preload');
                Cache::many(['page-settings:v3:a', 'page-settings:gen:a', '12345', 'chatbot:page-check:b']);
                Cache::putMany(['chatbot:page-check:c' => 1, 'chatbot:page-check:d' => 1], 60);
                Cache::get('page-settings:v3:a');
                $this->tick(10000);
            });
        } finally {
            File::deleteDirectory($dir);
        }
        $this->assertGreaterThan(0, $many);
        $cache = $c['steps']['preload']['cache'];
        ksort($cache);
        $this->assertSame([
            'other' => ['hits' => 1, 'misses' => 0, 'writes' => 0],
            'page_check' => ['hits' => 0, 'misses' => 1, 'writes' => 2],
            'page_settings' => ['hits' => 2, 'misses' => 1, 'writes' => 0],
        ], $cache);
    }

    public static function stores(): array
    {
        return ['array' => ['array'], 'file' => ['file'], 'database' => ['database'], 'one store through another' => ['through']];
    }

    public function test_S_336_2_4_two_requests_in_one_process_share_no_numbers_and_leave_no_listener(): void
    {
        $order = [];
        Event::listen(QueryExecuted::class, function () use (&$order) { $order[] = 'first'; });
        Event::listen(QueryExecuted::class, function () use (&$order) { $order[] = 'second'; });
        Event::listen(CacheHit::class, fn () => null);
        $before = $this->listeners();
        $counts = fn (array $listeners) => array_map(fn ($e) => count($listeners[$e] ?? []), self::EVENTS);
        $during = [];
        $work = function (int $queries) use ($counts, &$during) {
            return function (PagesListTimer $t) use ($queries, $counts, &$during) {
                $during[] = $counts($this->listeners());
                $t->page('cells');
                for ($i = 0; $i < $queries; $i++) $this->query(1);
                Cache::get('chatbot:chat-stats');
                $this->tick(10000);
            };
        };

        $first = $this->measure($work(3));
        $this->assertSame($before, $this->listeners());
        $second = $this->measure($work(1));
        $this->assertSame($before, $this->listeners());
        $more = array_map(fn ($n) => $n + 1, $counts($before));
        $this->assertSame([$more, $more], $during);
        foreach ([[$first, 3], [$second, 1]] as [$c, $n]) {
            $this->assertSame([1, $n, 10000.0, 1], [$c['pages'], $c['steps']['cells']['queries'], $c['total_ms'], $c['steps']['cells']['cache']['chat_stats']['misses']]);
        }

        // Ang iisang timer na ginamit ulit ay nagsisimula sa zero; ang listener na idinagdag habang sumusukat ay naiiwan.
        $timer = $this->timer();
        $added = fn () => null;
        Cache::forget(self::LIMIT_KEY);
        $timer->run($work(2));
        Cache::forget(self::LIMIT_KEY);
        $timer->run(function (PagesListTimer $t) use ($work, $added) {
            Event::listen(QueryExecuted::class, $added);
            $work(4)($t);
        });
        $this->assertSame([2, 4], [$this->lines[2][2]['steps']['cells']['queries'], $this->lines[3][2]['steps']['cells']['queries']]);
        $this->assertSame([...$before[QueryExecuted::class], $added], $this->listeners()[QueryExecuted::class]);
        $order = [];
        $this->query(1);
        $this->assertSame(['first', 'second'], $order, 'the other listeners keep their order');
    }

    // S-336.3: privacy

    public function test_S_336_3_1_the_line_has_only_allowed_fields_and_numbers_and_none_of_the_secrets(): void
    {
        $this->pages();
        $s = app(PageSettings::class);
        $this->page('SENTINEL-PAGE', '99887766554433');
        $s->set('SENTINEL-PAGE', 'chatbot', 'main_flow', 'SENTINEL-VALUE');
        $s->set('SENTINEL-PAGE', 'botcake', 'chat.key', 'SENTINEL-TOKEN', true, null, true);
        $this->actingAs($this->user('CEO', 'sentinel-user@example.test'));

        $file = storage_path('framework/testing/timer336.log');
        @unlink($file);
        config(['logging.default' => 'single', 'logging.channels.single.path' => $file]);
        Log::forgetChannel('single');
        $this->inFacebookStep(function () {
            $this->tick(10000);
            Cache::put('SENTINEL-KEY', 'SENTINEL-CACHED', 60);
            Cache::get('SENTINEL-KEY');
            DB::select('select ? as "SENTINEL-SQL"', ['SENTINEL-BINDING']);
            throw new RuntimeException('SENTINEL-MESSAGE');
        });
        try {
            $this->getJson('/chatbot/data')->assertStatus(500);
            $logged = array_values(array_filter(explode("\n", (string) file_get_contents($file)), fn ($l) => str_contains($l, 'Chatbot pages list slow')));
        } finally {
            Log::forgetChannel('single');
            @unlink($file);
        }
        $this->assertCount(1, $logged);
        $this->assertCount(1, $this->lines);
        $context = json_encode($this->lines[0][2]);
        foreach (['SENTINEL', 'sentinel', '99887766554433', 'Page Uno', 'select', 'page-settings:', 'chatbot:', '.php'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged[0], $secret);
            $this->assertStringNotContainsString($secret, $context, $secret);
        }

        $c = $this->lines[0][2];
        $this->assertSame('RuntimeException', $c['exception']);
        $this->assertSame(['hits' => 1, 'misses' => 0, 'writes' => 1], $c['steps']['facebook']['cache']['other']);
        $this->assertAllowed($c);

        // At ang linya ng buong takbo na may mga Ad-based na page (walang exception).
        Cache::forget(self::LIMIT_KEY);
        config(['logging.default' => 'null']);
        $this->slow(10000);
        $this->getJson('/chatbot/data')->assertOk();
        $this->assertCount(2, $this->lines);
        $this->assertSame([4, 2], [$this->lines[1][2]['pages'], $this->lines[1][2]['ad_based_pages']]);
        $this->assertAllowed($this->lines[1][2]);
    }

    /** Mga nakatakdang pangalan at numero lang; ang exception ay pangalan ng class. */
    private function assertAllowed(array $c): void
    {
        $number = fn ($v, string $at) => $this->assertTrue(is_int($v) || is_float($v), $at . ' is a number');
        $top = ['total_ms', 'pages', 'ad_based_pages', 'peak_memory_mb', 'unexplained_ms'];
        $this->assertSame([...$top, ...(isset($c['exception']) ? ['exception'] : []), 'steps'], array_keys($c));
        foreach ($top as $k) $number($c[$k], $k);
        if (isset($c['exception'])) $this->assertMatchesRegularExpression('/^[A-Za-z0-9_\\\\]+$/', $c['exception']);
        $this->assertSame(PagesListTimer::STEPS, array_keys($c['steps']));
        foreach ($c['steps'] as $name => $step) {
            $cache = $step['cache'] ?? [];
            unset($step['cache']);
            $this->assertSame([...self::STEP_KEYS, ...(in_array($name, PagesListTimer::PAGE_STEPS, true) ? self::PAGE_KEYS : [])], array_keys($step), $name);
            foreach ($step as $k => $v) $number($v, $name . '.' . $k);
            foreach ($cache as $family => $counts) {
                $this->assertContains($family, ['page_settings', 'ad_group_seen', 'ad_parents', 'ad_status', 'chat_stats', 'page_check', 'other']);
                $this->assertSame(['hits', 'misses', 'writes'], array_keys($counts));
                foreach ($counts as $k => $v) $this->assertIsInt($v, $k);
            }
        }
    }

    // S-336.4: gastos (ang oras nito ay nasa result ng spec)

    public function test_S_336_4_1_the_timer_adds_no_query_and_no_cache_call_but_the_limit_of_a_slow_request(): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $store = new class extends ArrayStore
        {
            public array $calls = [];

            public function add($key, $value, $seconds)
            {
                $this->calls[] = 'add ' . $key;
                if (parent::get($key) !== null) return false;

                return parent::put($key, $value, $seconds);
            }

            public function get($key)
            {
                $this->calls[] = 'get ' . $key;

                return parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                $this->calls[] = 'put ' . $key;

                return parent::put($key, $value, $seconds);
            }
        };
        Cache::extend('counted', fn ($app, array $config) => Cache::repository($store, $config));
        config(['cache.stores.counted' => ['driver' => 'counted', 'store' => 'counted'], 'cache.default' => 'counted']);
        $queries = [];
        DB::listen(function ($e) use (&$queries) { $queries[] = $e->sql; });
        $run = function (Closure $work) use (&$queries, $store): array {
            $this->clearCaches();
            [$queries, $store->calls] = [[], []];
            $work();

            // Spec 377 reads its analysis row in the same settings query (one more provider and key in its IN lists): the
            // queries are compared by shape, in the same order.
            return [array_map(fn ($s) => preg_replace('/\(\?(?:, \?)*\)/', '(?)', $s), $queries), $store->calls];
        };
        // Spec 337: ang mga key na ginagamit ay binabasa nang isang beses, hindi dalawa (ChatbotFields::columns()): ang
        // pangalawang basa ng lumang code lang ang inaalis; ang lahat ng iba ay pareho, sa parehong ayos.
        $base = function () use (&$queries) {
            BaseChatbotData::data(app(ChatbotController::class));
            $twice = array_keys($queries, 'select distinct "key" from "page_settings" where "provider" = ? and "active" = ?', true);
            $this->assertCount(2, $twice);
            array_splice($queries, $twice[1], 1);
        };
        $now = fn () => app(ChatbotController::class)->data();

        $this->assertNotSame([[], []], $run($base));
        $this->assertSame($run($base), $run($now));
        $this->slow(10000);
        [$oldQueries, $oldCalls] = $run($base);
        [$newQueries, $newCalls] = $run($now);
        $this->assertSame($oldQueries, $newQueries);
        $this->assertSame([...$oldCalls, 'add ' . self::LIMIT_KEY], $newCalls);
        $this->assertCount(1, $this->lines);
    }

    public function test_S_336_4_3_the_query_counts_agree_with_a_listener_of_the_whole_call(): void
    {
        $this->pages();
        $this->actingAs($this->user());
        $this->slow(10000);
        $this->clearCaches();
        $seen = 0;
        DB::listen(function () use (&$seen) { $seen++; });
        app(ChatbotController::class)->data();
        $steps = $this->lines[0][2]['steps'];
        $this->assertGreaterThan(10, $seen);
        $this->assertSame($seen, array_sum(array_column($steps, 'queries')));
        $this->assertGreaterThan(0, $steps['new_ads']['queries']);
    }
}

<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Jobs\HandleGatewayEvent;
use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Services\BotcakeChatGuard;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\BotHealth;
use App\Services\Chatbot\ChatbotAiChain;
use App\Services\Chatbot\ChatbotAiPool;
use App\Services\Chatbot\ChatbotAiQueue;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\MetaReplySpeed;
use App\Services\Chatbot\ResponseSpeed;
use App\Services\Chatbot\TicketPool;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\CompanyConfig;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Chatblast\ChatbotAiProviderTestCase;

/**
 * Spec 368c #21: one pool process serves every active company. A gateway event, a bot reply ticket (botcake:send-pool) and
 * an AI ticket (chatbot:ai-pool) run as their page's company: its gateway and OpenAI keys, its counts. Refused (bot off),
 * the Meta reply time and the health problem cache are per company. D9: a page with no company is only counted, and its
 * ticket is never sent. One company: the SQL of the same work equals the base (fixture recorded before the change).
 *
 * Page Uno (1001) is likha, the server's default company; Tech Flask Ph (1002) is incepxion.
 */
class BotPoolsCompanyTest extends ChatbotAiProviderTestCase
{
    private const GW = 'https://gw.example.test';
    private const FIXTURE = __DIR__ . '/fixtures/bot-pools-one-company.json';
    /** @var array<int, array{req: RequestInterface, p: Promise}> */
    private array $calls = [];

    protected function extraMigrations(): array
    {
        return [...parent::extraMigrations(),
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-11 10:00:00');
        config(['services.botcake.async_sends' => true, 'services.chatbot.ai_async' => true, 'services.chatbot.ai_concurrency' => 50,
            'services.gateway.url' => self::GW, 'services.gateway.key' => 'gw_likha_key_not_real', 'services.gateway.timeout' => 10,
            'services.gateway.failover.enabled' => false, 'services.openai.key' => 'sk-likha-not-real']);
        Cache::flush();
        ChatbotAiChain::forget();
    }

    private function twoCompanies(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
        $this->companyOf('Page Uno', 'likha');
        $this->companyOf(self::TECH, 'incepxion');
        $this->credential('incepxion', 'services.gateway.key', 'gw_incepxion_key_not_real');
        $this->credential('incepxion', 'services.openai.key', 'sk-incepxion-not-real');
        Company::flush();
        BotcakeChat::forgetPageMap();
    }

    private function companyOf(string $page, string $co): void
    {
        \Tests\Feature\Company\ActiveCompanies::activate($co); // spec 368c D6: activated before the tag (the tag guard)
        PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        Company::flush();
    }

    private function credential(string $co, string $key, string $value): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey($key, $co)], ['value' => CompanyConfig::secret($key) ? Crypt::encryptString($value) : $value]);
    }

    private function onGateway(string $page): void
    {
        $s = app(PageSettings::class);
        // No page token: the gateway's own key (services.gateway.key, a company credential) goes with each send.
        $s->set($page, 'chatbot', 'provider', 'gateway', false, null, true);
        PageSetting::where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
    }

    /** A published flow on $page that sends one text. */
    private function sendFlow(string $page): void
    {
        $flow = \App\Models\ChatbotFlow::create(['name' => 'Send ' . $page, 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'Hello from ' . $page]]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(\App\Services\Chatbot\ChatbotPage::class)->link($page, $flow->fresh());
    }

    private function capture(): \Closure
    {
        return function (RequestInterface $req, array $options) {
            $p = new Promise();
            $this->calls[] = ['req' => $req, 'p' => $p];

            return $p;
        };
    }

    /** @return array<int, array{0: string, 1: string}> [the URL's page id or host, the bearer] of each call, in order */
    private function sentWith(): array
    {
        return array_map(fn ($c) => [preg_match('#/pages/(\d+)/#', (string) $c['req']->getUri(), $m) ? $m[1] : $c['req']->getUri()->getHost(),
            trim(substr($c['req']->getHeaderLine('Authorization'), 7))], $this->calls);
    }

    private function gatewayEvent(string $pageId, string $psid, string $mid): HandleGatewayEvent
    {
        return new HandleGatewayEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 'e-' . $mid, 'type' => 'message', 'page_id' => $pageId,
            'psid' => $psid, 'mid' => $mid, 'text' => 'hi', 'timestamp' => 1765418400000]));
    }

    private function handle(HandleGatewayEvent $job): void
    {
        $job->handle(app(PageSettings::class), app(BotcakeChatGuard::class));
    }

    private function refusedOff(): ?int
    {
        $m = new \ReflectionMethod(ResponseSpeed::class, 'refusedOff');

        return $m->invoke(app(ResponseSpeed::class), '2026-12-11');
    }

    public function test_the_ai_pool_calls_each_page_with_its_company_openai_key(): void
    {
        $this->twoCompanies();
        $this->live('Page Uno');
        $this->live(self::TECH);
        $pool = new ChatbotAiPool($this->capture());
        $this->assertTrue($pool->start());
        $this->says('hello', 'Page Uno', '7001');
        $this->says('hello', self::TECH, '7002');
        $this->assertSame(2, DB::table(ChatbotAiQueue::TABLE)->where('status', 'pending')->count());

        $pool->tick();

        $this->assertSame([['api.openai.com', 'sk-likha-not-real'], ['api.openai.com', 'sk-incepxion-not-real']], $this->sentWith());
        $this->assertSame('likha', Company::current(), 'the pool is back in its own company');
        $this->assertSame('sk-likha-not-real', config('services.openai.key'));
        foreach ($this->calls as $c) $c['p']->resolve(new Response(200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => 'ok']]]])));
        $pool->tick(false);
        $this->assertSame(0, DB::table(ChatbotAiQueue::TABLE)->whereIn('status', ['pending', 'sending'])->count(), 'both answers handled');
    }

    public function test_the_send_pool_sends_each_gateway_reply_with_its_company_gateway_key(): void
    {
        $this->twoCompanies();
        foreach (['Page Uno', self::TECH] as $page) {
            $this->onGateway($page);
            $this->sendFlow($page);
        }
        $pool = new BotcakeSendPool($this->capture(), $this->clock);
        $this->assertTrue($pool->start());
        foreach ([['Page Uno', '1001', '7001'], [self::TECH, '1002', '7002']] as [$page, $id, $psid]) {
            $pool->beat();
            $chat = BotcakeChat::create(['page_id' => $id, 'page_name' => $page, 'psid' => $psid, 'name' => 'Ana', 'message' => 'hi', 'payload' => ['source' => 'gateway'], 'received_at' => now()]);
            app(\App\Services\Chatbot\ChatbotRunner::class)->handle($chat->id);
        }
        $this->assertSame(2, DB::table(BotcakeSendQueue::TABLE)->where('status', 'pending')->count());

        $pool->tick();

        $this->assertSame([['1001', 'gw_likha_key_not_real'], ['1002', 'gw_incepxion_key_not_real']], $this->sentWith());
        $this->assertSame('likha', Company::current());
        $this->assertSame('gw_likha_key_not_real', config('services.gateway.key'));
    }

    public function test_a_ticket_whose_page_lost_its_company_is_never_sent(): void
    {
        $this->twoCompanies();
        $this->onGateway(self::TECH);
        $this->sendFlow(self::TECH);
        $pool = new BotcakeSendPool($this->capture(), $this->clock);
        $this->assertTrue($pool->start());
        $pool->beat();
        $chat = BotcakeChat::create(['page_id' => '1002', 'page_name' => self::TECH, 'psid' => '7002', 'name' => 'Ana', 'message' => 'hi', 'payload' => ['source' => 'gateway'], 'received_at' => now()]);
        app(\App\Services\Chatbot\ChatbotRunner::class)->handle($chat->id);
        $this->assertSame(1, DB::table(BotcakeSendQueue::TABLE)->where('status', 'pending')->count());
        PageSetting::where('page_name', self::TECH)->where('provider', Company::PROVIDER)->delete();
        Company::flush();

        $pool->tick();

        $this->assertSame([], $this->calls, 'D9: nothing sent for a page with no company');
        $this->assertSame(TicketPool::NO_COMPANY, DB::table(BotcakeSendQueue::TABLE)->value('error'));
        $this->assertNotContains(DB::table(BotcakeSendQueue::TABLE)->value('status'), ['pending', 'sending']);
    }

    public function test_a_gateway_event_runs_as_its_page_company_and_refused_bot_off_is_per_company(): void
    {
        $this->twoCompanies();
        $this->onGateway(self::TECH);
        app(PageSettings::class)->set(self::TECH, 'chatbot', 'active', '0', false, null, true);

        $this->handle($this->gatewayEvent('1002', '7002', 'm.1'));

        $this->assertSame('likha', Company::current());
        $this->assertSame(1, (int) Cache::get('gateway-events:2026-12-11:bot_off:incepxion'));
        $this->assertNull(Cache::get('gateway-events:2026-12-11:bot_off'), 'the default company counted nothing');
        $this->assertSame(1, Company::as('incepxion', fn () => $this->refusedOff()));
        $this->assertNull($this->refusedOff(), 'likha refused nothing');

        // Botcake's webhook counts the bot-off chat for its page's company too.
        app(BotcakeChatGuard::class)->count('bot_off', 'incepxion');
        $this->assertSame(2, Company::as('incepxion', fn () => $this->refusedOff()));
        $this->assertNull($this->refusedOff());
    }

    public function test_d9_an_event_of_a_page_with_no_company_is_only_counted(): void
    {
        $this->twoCompanies();
        $this->page('Shop X', '3001'); // a page id, but no company row
        BotcakeChat::forgetPageMap();

        $this->handle($this->gatewayEvent('3001', '7003', 'm.2'));
        $this->handle($this->gatewayEvent('9999', '7004', 'm.3'));

        $this->assertSame(0, BotcakeChat::count());
        $this->assertSame(1, (int) Cache::get('gateway-events:2026-12-11:no_company'));
        $this->assertSame(1, (int) Cache::get('gateway-events:2026-12-11:unknown_page'));
    }

    public function test_the_meta_reply_time_is_asked_and_cached_per_company(): void
    {
        $this->twoCompanies();
        config(['services.forbeast_site.key' => 'fbs_likha_key', 'services.forbeast_site.secret' => 'likha-secret']);
        $this->credential('incepxion', 'services.forbeast_site.key', 'fbs_incepxion_key');
        $this->credential('incepxion', 'services.forbeast_site.secret', 'incepxion-secret');
        Company::flush();
        $asked = [];
        Http::swap(new \Illuminate\Http\Client\Factory()); // the base case's catch-all stub would answer first
        Http::fake(function (HttpRequest $r) use (&$asked) {
            $asked[] = $r->header('Authorization')[0] ?? $r->header('X-Site-Key')[0] ?? '';
            $total = ['messages' => 1, 'bot_answered' => 1, 'person_answered' => 0, 'unanswered' => 0, 'avg_s' => count($asked) * 1.5, 'median_s' => 1, 'p90_s' => 1, 'max_s' => 1, 'meta_to_forbeast_avg_s' => 1];

            return Http::response(['date' => '2026-12-11', 'page_id' => null, 'timezone' => 'Asia/Manila', 'total' => $total,
                'hours' => array_map(fn ($h) => ['hour' => $h] + $total, range(0, 10)), 'generated_at' => '2026-12-11T02:00:00Z']);
        });

        $likha = app(MetaReplySpeed::class)->todayAverage(null);
        $incepxion = Company::as('incepxion', fn () => app(MetaReplySpeed::class)->todayAverage(null));
        $again = app(MetaReplySpeed::class)->todayAverage(null);

        $this->assertCount(2, $asked, 'one call per company; the second read of likha is cached');
        $this->assertNotSame($asked[0], $asked[1], 'each company asked with its own site key');
        $this->assertSame([1.5, 3.0, 1.5], [$likha['seconds'], $incepxion['seconds'], $again['seconds']]);
    }

    public function test_saving_the_thresholds_clears_every_company_problem_cache(): void
    {
        $this->twoCompanies();
        Cache::put(BotHealth::PROBLEM_CACHE, ['likha'], 60);
        Cache::put(BotHealth::PROBLEM_CACHE . ':incepxion', ['incepxion'], 60);
        $user = $this->user('CEO');
        \App\Models\AppSetting::set(Company::USER_PREFIX . $user->id, 'likha');
        Company::flush();

        $this->actingAs($user)->post('/chatbot/health/thresholds', ['t' => [array_key_first(BotHealth::LIGHTS) => ['amber' => 1, 'red' => 2]]])->assertRedirect();

        $this->assertNull(Cache::get(BotHealth::PROBLEM_CACHE));
        $this->assertNull(Cache::get(BotHealth::PROBLEM_CACHE . ':incepxion'));
    }

    private function deactivateIncepxion(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey('incepxion')], ['value' => '0']);
        Company::flush();
        BotcakeChat::forgetPageMap();
        $this->assertFalse(Company::isActive('incepxion'));
    }

    public function test_d6_an_event_of_an_inactive_company_page_is_only_counted(): void
    {
        $this->twoCompanies();
        $this->onGateway(self::TECH);
        $this->deactivateIncepxion();

        $this->handle($this->gatewayEvent('1002', '7002', 'm.4'));

        $this->assertSame(0, BotcakeChat::count());
        $this->assertSame(1, (int) Cache::get('gateway-events:2026-12-11:inactive_company'));
    }

    public function test_d6_a_ticket_of_an_inactive_company_page_is_never_sent(): void
    {
        $this->twoCompanies();
        $this->live(self::TECH);
        $pool = new ChatbotAiPool($this->capture());
        $this->assertTrue($pool->start());
        $this->says('hello', self::TECH, '7002');
        $this->assertSame(1, DB::table(ChatbotAiQueue::TABLE)->where('status', 'pending')->count());
        $this->deactivateIncepxion();

        $pool->tick();

        $this->assertSame([], $this->calls, 'no AI call for an inactive company');
        $this->assertSame(TicketPool::NO_COMPANY, DB::table(ChatbotAiQueue::TABLE)->value('error'));
        $this->assertSame(2, \App\Services\Chatbot\PageCompany::counts()[\App\Services\Chatbot\PageCompany::INACTIVE], 'the pool, then the resume of the failed ticket');
    }

    /** One company (with and without company rows): the page check reads nothing and counts nothing. */
    public function test_one_company_the_page_check_runs_no_query(): void
    {
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) {
                Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
                $this->companyOf('Page Uno', 'likha');
            }
            Company::flush();
            BotcakeChat::forgetPageMap();
            [Company::ofPage('Page Uno'), Company::ofPageId('1001'), Company::isActive('likha')]; // the caches a running server has
            DB::flushQueryLog();
            DB::enableQueryLog();
            $out = [\App\Services\Chatbot\PageCompany::of('Page Uno'), \App\Services\Chatbot\PageCompany::ofId('1001'), \App\Services\Chatbot\PageCompany::of('Shop Z')];
            $sql = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertSame(['likha', 'likha', 'likha'], $out, $rows ? 'rows on' : 'rows off');
            $this->assertSame([], $sql);
        }
        $this->assertSame(['no_company' => 0, 'inactive_company' => 0], \App\Services\Chatbot\PageCompany::counts());
    }
    /**
     * One company: a gateway event, a bot reply through botcake:send-pool and an AI ticket through chatbot:ai-pool run
     * the same SQL as before spec 368c (fixtures recorded at the commit before #21), without company rows and with the
     * company rows on (every page the server's own company).
     */
    public function test_one_company_the_sql_of_the_pools_and_the_event_equals_the_base(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->sameSqlAsBase(self::FIXTURE);
    }

    public function test_one_company_with_company_rows_the_sql_equals_the_base(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
        $this->companyOf('Page Uno', 'likha');
        $this->companyOf(self::TECH, 'likha');
        BotcakeChat::forgetPageMap();
        $this->assertTrue(Company::single());
        $this->sameSqlAsBase(str_replace('.json', '-rows.json', self::FIXTURE));
    }

    private function sameSqlAsBase(string $fixture): void
    {
        $this->onGateway('Page Uno');
        $this->sendFlow('Page Uno');
        $this->live(self::TECH);
        app(PageSettings::class)->set(self::TECH, 'chatbot', 'provider', 'botcake', false, null, true);
        $send = new BotcakeSendPool($this->capture(), $this->clock);
        $ai = new ChatbotAiPool($this->capture());
        $this->assertTrue($send->start());
        $this->assertTrue($ai->start());
        $send->beat();
        // Warm caches (page map, company rows) as a running server has them; then the measured work.
        $this->handle($this->gatewayEvent('1001', '7009', 'm.8'));
        $send->tick();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->handle($this->gatewayEvent('1001', '7001', 'm.9'));
        $send->tick();
        $this->says('hello', self::TECH, '7002');
        $ai->tick();
        $sql = array_map(fn ($q) => $q['query'], DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertNotEmpty($this->calls, 'the replies and the AI call went out');
        if (getenv('S2_RECORD_FIXTURE') === '1') {
            if (!is_dir(dirname($fixture))) mkdir(dirname($fixture), 0777, true);
            file_put_contents($fixture, json_encode($sql, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents($fixture), true), $sql);
    }
}

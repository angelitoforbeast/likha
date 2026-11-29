<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\ForbeastWatch;
use App\Services\Chatbot\GatewayFailover;
use App\Services\PageSettings;
use Carbon\Carbon;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * Spec 324 on the live path of a Botcake page: the flow's replies go through the botcake:send-pool there, not the outbox.
 * The probe still goes through the gateway (FlowEngine skips the pool for it), and Botcake failures recorded by the pool
 * count toward the way back. Faked gateway HTTP, a pool with promises we answer, frozen clock.
 */
class GatewayFailoverPoolTest extends ChatblastTestCase
{
    private const GW = 'https://gw.example.test';
    private const PSID = '6012345678901234';
    private array $calls = [];
    private BotcakeSendPool $pool;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ]]);
        config(['services.chatbot.replies_enabled' => true, 'services.botcake.async_sends' => true,
            'services.gateway.url' => self::GW, 'services.gateway.key' => 'gw_test_key_1q2w3e4r', 'services.gateway.timeout' => 10,
            'services.gateway.failover.enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-28 21:23:00'));
        Http::fake([self::GW . '/v1/pages/*/messages' => Http::response(['status' => 'queued'], 202)]);
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'forbeast', 'token', 'fbp_test_token_1001', true, null, true);
        app(PageSettings::class)->set('Page Uno', 'forbeast', 'token_status', 'ok · Forbeast connected', false, null, true);
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'You said: {{last_input}}']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(ChatbotPage::class)->link('Page Uno', $flow->fresh());
        // On the gateway, then moved to Botcake by the watcher for send failures.
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        PageSetting::where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
        app(ForbeastWatch::class)->switch('Page Uno', GatewayFailover::CONDITION, 'Meta #2022 subcode 1404132: 5 failed in a row over 3 min', [], [], 'forbeast');
        $this->assertSame('botcake', ChatbotProvider::name('Page Uno'));
        $this->pool = new BotcakeSendPool(function (RequestInterface $req, array $options) {
            $p = new Promise();
            $this->calls[] = ['req' => $req, 'p' => $p];

            return $p;
        }, $this->clock);
        $this->assertTrue($this->pool->start());
    }

    private function says(string $message): void
    {
        $this->pool->beat(); // the live pool beats all the time; the test's clock jumps
        $chat = BotcakeChat::create(['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => self::PSID, 'name' => 'Ana Cruz', 'message' => $message, 'payload' => [], 'received_at' => now()]);
        app(ChatbotRunner::class)->handle($chat->id);
    }

    /** One pool round: every Botcake call still open gets $status/$body. */
    private function botcakeAnswers(int $status = 200, array $body = ['success' => true]): void
    {
        $this->clock->sleep(10); // past the page's lane gap on the pool's own clock
        $this->pool->tick();
        foreach ($this->calls as $c) if ($c['p']->getState() === 'pending') $c['p']->resolve(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
        $this->pool->tick(false);
    }

    private function gatewaySends(): int
    {
        return collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/messages'))->count();
    }

    public function test_S_324_4_1_the_probe_goes_through_the_gateway_even_when_the_botcake_pool_sends_the_replies(): void
    {
        $this->says('hi');
        $this->botcakeAnswers();
        $this->assertSame(0, $this->gatewaySends(), 'before 30 min: the pool (Botcake)');
        $this->assertCount(1, $this->calls);

        $this->travel(31)->minutes();
        $this->says('still there?');
        $this->assertSame(1, $this->gatewaySends(), 'the probe skipped the pool');
        $this->assertSame(0, DB::table('botcake_send_requests')->where('status', 'pending')->count());
        $this->assertSame(1, ChatbotReply::where('via', 'forbeast')->where('client_ref', 'like', GatewayFailover::PROBE_REF . '%')->count());

        $this->says('hello?');
        $this->botcakeAnswers();
        $this->assertSame(1, $this->gatewaySends(), 'the next reply in the interval: the pool again');
        $this->assertCount(2, $this->calls);
    }

    public function test_S_324_5_2_botcake_failures_recorded_by_the_pool_count_toward_the_way_back(): void
    {
        $this->travel(31)->minutes();
        $this->says('hi'); // the probe
        $probe = ChatbotReply::where('client_ref', 'like', GatewayFailover::PROBE_REF . '%')->firstOrFail();
        app(\App\Services\Chatbot\SendStatus::class)->receive(\App\Jobs\HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 77, 'type' => 'send_status',
            'page_id' => '1001', 'psid' => self::PSID, 'send' => ['client_ref' => $probe->client_ref, 'status' => 'sent', 'accepted_at' => now()->toIso8601String(),
                'sent_at' => now()->toIso8601String(), 'message_count' => 1, 'sent_count' => 1, 'error_code' => null, 'error_subcode' => null, 'error' => null]]));

        for ($i = 0; $i < 5; $i++) {
            $this->travel(20)->seconds();
            $this->says('message ' . $i);
            $this->botcakeAnswers(400, ['success' => false, 'message' => '(#200) Requires pages_messaging permission']);
        }

        $this->assertSame('gateway', ChatbotProvider::name('Page Uno'));
        $back = PageSetting::where('provider', 'chatbot')->where('key', ForbeastWatch::KEY)->orderByDesc('id')->get()
            ->map(fn ($s) => json_decode((string) $s->plainValue(), true))->firstWhere('result', 'switched_back');
        $this->assertSame('botcake_failures', $back['condition']);
    }
}

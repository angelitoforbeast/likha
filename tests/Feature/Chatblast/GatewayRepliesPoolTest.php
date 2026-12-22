<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\DecidePageBlock;
use App\Jobs\GatewayAfterSend;
use App\Jobs\HandleGatewayEvent;
use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\GatewayFailover;
use App\Services\Chatbot\GatewayProvider;
use App\Services\Chatbot\PageRestriction;
use App\Services\Chatbot\SendStatus;
use App\Services\Chatbot\CustomerFields;
use App\Services\PageSettings;
use Carbon\Carbon;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;

/**
 * Spec 361: a live reply on a gateway page is a botcake:send-pool ticket, like a Botcake page's. The job never waits on the
 * gateway: the pool sends it (same body, client_ref, RESPONSE), keeps the connect retry with the same client_ref, fails
 * over to Botcake in the page's Botcake lane and the run goes on with Botcake's result (spec 324, as in BotcakeOutbox::send).
 * A pool with promises we answer (no real HTTP), frozen clock, Http::fake to catch any direct send.
 */
class GatewayRepliesPoolTest extends ChatblastTestCase
{
    private const GW = 'https://gw.example.test';
    private const GW_SEND = self::GW . '/v1/pages/1001/messages';
    private const PSID = '6012345678901234';
    private const PAGE_TOKEN = 'fbp_test_token_1001';
    /** @var array<int, array{req: RequestInterface, p: Promise}> */
    private array $calls = [];
    private BotcakeSendPool $pool;
    private ChatbotFlow $flow;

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
            'services.gateway.failover.enabled' => true, 'services.gateway.auto_switch.connect_retry_ms' => 300]);
        $this->travelTo(Carbon::parse('2026-12-08 12:17:00'));
        // Any direct gateway send (the old path) would show here.
        Http::fake([self::GW . '/v1/pages/*/messages' => Http::response(['status' => 'queued'], 202), 'botcake.io/*' => Http::response(['success' => true])]);
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'forbeast', 'token', self::PAGE_TOKEN, true, null, true);
        app(PageSettings::class)->set('Page Uno', 'forbeast', 'token_status', 'ok · Forbeast connected', false, null, true);
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        PageSetting::where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
        $this->assertSame('gateway', ChatbotProvider::name('Page Uno'));
        // start → n2 "You said: {{last_input}}" → n3 sets done = yes (the run continued).
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'You said: {{last_input}}']]]],
            ['id' => 'n3', 'type' => 'set', 'config' => ['ops' => [['op' => 'set', 'field' => 'done', 'value' => 'yes']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'continue', 'to' => 'n3']]])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        $this->flow = $flow->fresh();
        app(ChatbotPage::class)->link('Page Uno', $this->flow);
        $this->pool = $this->newPool();
        $this->assertTrue($this->pool->start());
    }

    private function newPool(): BotcakeSendPool
    {
        return new BotcakeSendPool(function (RequestInterface $req, array $options) {
            $p = new Promise();
            $this->calls[] = ['req' => $req, 'p' => $p];

            return $p;
        }, $this->clock);
    }

    private function says(string $message, bool $run = true, bool $beat = true, string $psid = self::PSID, string $pageId = '1001', string $page = 'Page Uno'): BotcakeChat
    {
        if ($beat) $this->pool->beat(); // the live pool beats all the time; the test's clock jumps
        $chat = BotcakeChat::create(['page_id' => $pageId, 'page_name' => $page, 'psid' => $psid, 'name' => 'Ana Cruz', 'message' => $message,
            'payload' => ['source' => 'gateway'], 'received_at' => now()]);
        if ($run) app(ChatbotRunner::class)->handle($chat->id);

        return $chat;
    }

    /** @return array<int, array{req: RequestInterface, p: Promise}> the gateway calls (or Botcake's) the pool made */
    private function calls(bool $gateway = true): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_starts_with((string) $c['req']->getUri(), $gateway ? self::GW : 'https://botcake.io')));
    }

    private static function body(array $call): array
    {
        return json_decode((string) $call['req']->getBody(), true);
    }

    private function answer(array $call, int $status, array $body): void
    {
        $call['p']->resolve(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
        $this->pool->tick(false);
    }

    private function noAnswer(array $call, int $errno, string $error): void
    {
        $call['p']->reject(new ConnectException('cURL error ' . $errno . ': ' . $error . ' (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for ' . self::GW_SEND,
            $call['req'], null, ['errno' => $errno, 'error' => $error, 'connect_time' => 0.0, 'total_time' => 10.0]));
        $this->pool->tick(false);
    }

    /** Past the page's Botcake lane gap on the pool's own clock, and one round. */
    private function round(): void
    {
        $this->clock->sleep(10);
        $this->pool->tick();
    }

    /** @return array<int, array{0: ?string, 1: string, 2: ?string}> [via, status, client_ref] of every reply row */
    private function rows(): array
    {
        return ChatbotReply::orderBy('id')->get()->map(fn ($r) => [$r->via, $r->status, $r->client_ref])->all();
    }

    private function done(): ?string
    {
        return (new CustomerFields(1001, (int) self::PSID))->get('done');
    }

    private function directSends(): int
    {
        return count(Http::recorded());
    }

    // ---- S-361.1 A gateway reply doesn't hold the worker ----

    public function test_S_361_1_1_a_gateway_reply_is_a_ticket_and_the_pool_sends_it_through_the_gateway_with_the_same_body_and_ref(): void
    {
        $this->says('hi');

        $this->assertSame(0, $this->directSends(), 'the job made no HTTP call');
        $ticket = DB::table(BotcakeSendQueue::TABLE)->sole();
        $this->assertSame(['chatbot', 'pending', 'n2'], [$ticket->kind, $ticket->status, $ticket->node_id]);
        $this->assertSame(BotcakeSendQueue::MARK . $ticket->request_id, (new CustomerFields(1001, (int) self::PSID))->get(CustomerFields::AI), 'the customer waits on it');
        $this->assertNull($this->done(), 'the run waits for the result');

        $this->round();
        $this->assertCount(1, $gw = $this->calls());
        $this->assertSame([], $this->calls(false));
        $this->assertSame(self::GW_SEND, (string) $gw[0]['req']->getUri());
        $this->assertSame('Bearer ' . self::PAGE_TOKEN, $gw[0]['req']->getHeaderLine('Authorization'));
        $body = self::body($gw[0]);
        // The same body GatewayProvider builds for the old direct send, with this send's client_ref.
        $expected = (new GatewayProvider())->request('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'You said: hi', 'ai' => false]], $body['client_ref']);
        $this->assertSame($expected['body'], $body);
        $this->assertSame('RESPONSE', $body['messaging_type']);
        $this->assertStringStartsWith('likha-', $body['client_ref']);

        $this->answer($gw[0], 202, ['id' => 'snd_01', 'status' => 'queued']);

        $this->assertSame([['forbeast', 'sent', $body['client_ref']]], $this->rows());
        $this->assertSame('forbeast', ChatbotReply::sole()->route);
        $this->assertSame(202, ChatbotReply::sole()->http);
        $this->assertSame('yes', $this->done(), 'ResumeChatbotSend continued the run');
        $this->assertSame('resumed', DB::table(BotcakeSendQueue::TABLE)->value('status'));
        $this->assertSame(0, $this->directSends());
    }

    public function test_S_361_1_2_no_answer_retries_once_on_connect_with_the_same_ref_then_fails_over_to_botcake_in_the_same_run(): void
    {
        $this->says('hi');
        $this->round();
        $this->noAnswer($this->calls()[0], 7, 'Failed to connect to gw.example.test port 443 after 3 ms: Could not connect to server');
        $this->assertCount(1, $this->calls(), 'the retry waits connect_retry_ms');

        $this->clock->sleep(1);
        $this->pool->tick(false);
        $this->assertCount(2, $gw = $this->calls(), 'one more try: nothing reached the gateway');
        $this->assertSame(self::body($gw[0])['client_ref'], self::body($gw[1])['client_ref'], 'the retry keeps the client_ref');
        $this->noAnswer($gw[1], 28, 'Operation timed out after 10001 milliseconds with 0 bytes received');

        // The same reply on Botcake from the pool, in the page's Botcake lane.
        $this->round();
        $this->assertCount(1, $bc = $this->calls(false));
        $this->assertStringContainsString('/pages/1001/flows/send_content', (string) $bc[0]['req']->getUri());
        $this->assertSame('You said: hi', self::body($bc[0])['data']['content']['messages'][0]['text']);
        $this->assertNull($this->done(), 'the run waits for Botcake');
        $this->answer($bc[0], 200, ['success' => true]);

        $ref = self::body($gw[0])['client_ref'];
        $id = ChatbotReply::where('client_ref', $ref)->value('id');
        $this->assertSame([['forbeast', 'failed', $ref], ['botcake', 'sent', 'likha-fb-' . $id . '-1']], $this->rows());
        $this->assertStringStartsWith('Gateway did not answer (HTTP 0) · cURL error 28: Operation timed out', ChatbotReply::find($id)->error);
        $this->assertSame('sent', json_decode(DB::table(BotcakeSendQueue::TABLE)->value('result'), true)['status'], 'the run went on with the Botcake send');
        $this->assertSame('yes', $this->done());
        $this->assertSame(1, DB::table(BotcakeSendQueue::TABLE)->count(), 'no flow retry of a gateway ticket');
        $this->assertSame(0, $this->directSends(), 'no worker waited on the gateway or Botcake');
    }

    public function test_S_361_1_3_a_refusal_with_a_meta_code_is_recorded_and_labelled_as_today_and_the_watcher_gets_it_as_a_response(): void
    {
        Queue::fake([GatewayAfterSend::class]);
        $this->says('hi');
        $this->round();
        $refusal = ['error' => ['code' => 551, 'error_subcode' => 1545041, 'message' => "(#551) This person isn't available right now."]];
        $this->answer($this->calls()[0], 400, $refusal);

        $today = GatewayProvider::outcome(['http' => 400, 'body' => $refusal], self::PAGE_TOKEN, 'forbeast');
        $row = ChatbotReply::sole();
        $this->assertSame(['forbeast', 'failed', $today['error'], 400, $today['raw']], [$row->via, $row->status, $row->error, $row->http, $row->raw]);
        $this->assertSame([], $this->calls(false), 'a customer-side refusal is not sent on Botcake (spec 324 class)');
        $this->assertSame('yes', $this->done(), 'the failed send continues, as today');
        $this->assertSame(1, DB::table(BotcakeSendQueue::TABLE)->count(), 'no flow retry');
        Queue::assertPushed(GatewayAfterSend::class, fn (GatewayAfterSend $j) => $j->queue === 'chatbot-high' && $j->type === 'RESPONSE' && $j->gateway === 'forbeast'
            && $j->outcome['status'] === 'failed' && $j->body === $refusal);
    }

    public function test_S_361_1_4_a_test_run_a_sequence_step_and_a_run_started_by_a_person_keep_todays_path(): void
    {
        $this->pool->beat();
        $run = fn (bool $test = false) => new FlowRun(1, [], 'Page Uno', '1001', [], new CustomerFields(1001, (int) self::PSID), 1, 'hi', 'Ana Cruz', now('Asia/Manila')->format('Y-m-d H:i'), $test);
        $outbox = app(BotcakeOutbox::class);
        $this->assertTrue(BotcakeSendQueue::async($run(), $outbox), 'a live reply on a gateway page');

        $test = $run(true);
        $sequence = $run();
        $sequence->startedBy = 'sequence Welcome step 2';
        $person = $run();
        $person->startedBy = 'Ana (Inbox)';
        foreach (['test' => $test, 'sequence' => $sequence, 'person' => $person] as $what => $r) $this->assertFalse(BotcakeSendQueue::async($r, $outbox), $what);
    }

    public function test_S_361_1_5_with_the_pool_switched_off_or_not_alive_the_reply_is_sent_directly_as_today(): void
    {
        config(['services.botcake.async_sends' => false]);
        $this->says('one');
        $this->assertSame(0, DB::table(BotcakeSendQueue::TABLE)->count());
        $this->assertSame(1, $this->directSends());

        config(['services.botcake.async_sends' => true]);
        $this->travel(11)->seconds(); // no heartbeat: the pool is not alive
        $this->says('two', beat: false);
        $this->assertSame(0, DB::table(BotcakeSendQueue::TABLE)->count());
        $this->assertSame(2, $this->directSends());
        $this->assertSame([], $this->calls);
        $this->assertSame(['sent', 'sent'], ChatbotReply::orderBy('id')->pluck('status')->all());
    }

    // ---- S-361.2 No double reply ----

    public function test_S_361_2_1_a_pool_crash_after_the_gateway_call_never_calls_again(): void
    {
        $this->says('hi');
        $this->round();
        $this->assertCount(1, $gw = $this->calls());
        $ref = self::body($gw[0])['client_ref'];
        $this->assertNotNull(DB::table(BotcakeSendQueue::TABLE)->value('called_at'), 'called before the HTTP request');

        // The pool dies with the call open; a new pool starts after the heartbeat went stale.
        $this->travel(11)->seconds();
        $this->pool = $this->newPool();
        $this->assertTrue($this->pool->start());
        $this->round();

        $this->assertCount(1, $this->calls(), 'never called again');
        $this->assertSame([['forbeast', 'failed', $ref]], $this->rows(), 'recorded on the gateway it went to, with its client_ref');
        $this->assertSame('Gateway did not answer (HTTP 0)', ChatbotReply::sole()->error);
        $this->assertSame(1, DB::table(BotcakeSendQueue::TABLE)->count(), 'no flow retry with a new ref');
        $this->assertSame('yes', $this->done());
    }

    public function test_S_361_2_2_a_retry_keeps_the_client_ref_and_the_gateways_duplicate_answer_counts_as_sent(): void
    {
        // The gateway mock: a client_ref it has seen gets 200 duplicate:true with the first send (Forbeast's SendController).
        $seen = [];
        $gatewayAnswers = function (array $call, ?string $lost = null) use (&$seen) {
            $ref = self::body($call)['client_ref'];
            if (isset($seen[$ref])) {
                $this->answer($call, 200, ['duplicate' => true] + $seen[$ref]);
                return;
            }
            $seen[$ref] = ['id' => 'snd_' . count($seen), 'status' => 'queued', 'client_ref' => $ref];
            // $lost: it arrived, but the answer was lost on the way back.
            $lost !== null ? $this->noAnswer($call, 28, $lost) : $this->answer($call, 202, $seen[$ref]);
        };
        $this->says('hi');
        $this->round();
        $gatewayAnswers($this->calls()[0], 'Connection timed out after 5001 milliseconds');
        $this->clock->sleep(1);
        $this->pool->tick(false);

        $this->assertCount(2, $gw = $this->calls());
        $ref = self::body($gw[0])['client_ref'];
        $this->assertSame($ref, self::body($gw[1])['client_ref']);
        $gatewayAnswers($gw[1]);

        $this->assertCount(1, $seen, 'the gateway has the message once');
        $this->assertSame([['forbeast', 'sent', $ref]], $this->rows(), 'the duplicate answer is the first send: sent');
        $this->assertSame(200, ChatbotReply::sole()->http);
        $this->assertSame([], $this->calls(false), 'nothing on Botcake');
        $this->assertSame('yes', $this->done());
    }

    // ---- S-361.4 Order and the customer lock ----

    public function test_S_361_4_a_customers_second_chat_waits_for_the_first_gateway_send_and_goes_out_after_it(): void
    {
        $earlier = $this->says('earlier', run: false);
        (new CustomerFields(1001, (int) self::PSID))->set(CustomerFields::LAST_CHAT, (string) $earlier->id); // a known customer: both new chats run
        $this->says('first', run: false);
        $second = $this->says('second', run: false);

        $this->assertSame('locked', app(ChatbotRunner::class)->handle($second->id), 'the newer chat waits while the first send is out');
        $this->assertSame(1, DB::table(BotcakeSendQueue::TABLE)->count());
        $this->round();
        $this->assertSame('locked', app(ChatbotRunner::class)->handle($second->id), 'and keeps waiting while the gateway has not answered');
        $this->assertCount(1, $this->calls());
        $this->answer($this->calls()[0], 202, ['status' => 'queued']);

        $this->assertSame('done', app(ChatbotRunner::class)->handle($second->id));
        $this->round();
        $this->assertSame(['You said: first', 'You said: second'], array_map(fn ($c) => self::body($c)['messages'][0]['text'], $this->calls()));
        $this->answer($this->calls()[1], 202, ['status' => 'queued']);
        $this->assertSame(['sent', 'sent'], ChatbotReply::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, $this->directSends());
    }
    // ---- Review hardening (spec 361) ----

    public function test_S_361_1_6_an_error_after_a_not_set_up_gateway_fails_the_ticket_not_the_pool(): void
    {
        config(['services.gateway.url' => '']); // not set up: no call, the failure as today
        $this->says('hi');
        \Illuminate\Support\Facades\Schema::drop('chatbot_replies'); // the record fails (a database error in the pool)

        $this->round(); // the pool goes on

        $this->assertSame([], $this->calls);
        $this->assertSame('failed', DB::table(BotcakeSendQueue::TABLE)->value('status'), 'the ticket failed, nothing left sending');
        $this->pool->tick();
    }

    public function test_S_361_1_7_hanging_gateway_calls_never_take_the_places_of_a_botcake_page_reply(): void
    {
        config(['services.botcake.send_concurrency' => 2, 'services.gateway.pool_in_flight' => 3]);
        $this->page('Page Dos', '1002');
        app(ChatbotPage::class)->link('Page Dos', $this->flow);
        $this->assertSame('botcake', ChatbotProvider::name('Page Dos'));
        foreach (['7001', '7002', '7003'] as $psid) $this->says('hi ' . $psid, psid: $psid);
        $this->says('hello', psid: '7101', pageId: '1002', page: 'Page Dos');

        $this->round(); // the gateway calls never answer

        $this->assertCount(3, $this->calls(), 'every gateway reply went out (its own places)');
        $bc = $this->calls(false);
        $this->assertCount(1, $bc, 'and the Botcake page reply still went out');
        $this->assertStringContainsString('/pages/1002/flows/send_content', (string) $bc[0]['req']->getUri());

        $this->says('hi again', psid: '7004');
        $this->round();
        $this->assertCount(3, $this->calls(), 'the 4th gateway reply waits for a gateway place (pool_in_flight 3)');
    }

    public function test_S_361_1_8_the_failover_reads_the_botcake_token_fresh_not_the_pools_10_s_copy(): void
    {
        $this->says('hi');
        $this->round();
        // The pool's 10 s copy of the page's Botcake token says none (read before the owner set it).
        (fn () => $this->tokens['Page Uno'] = ['', $this->clock->now()])->call($this->pool);
        $this->answer($this->calls()[0], 400, ['error' => ['code' => 190, 'message' => '(#190) Error validating access token']]);

        $this->round();
        $this->assertCount(1, $bc = $this->calls(false), 'the claimed attempt goes out on Botcake');
        $this->answer($bc[0], 200, ['success' => true]);
        $id = ChatbotReply::where('via', 'forbeast')->value('id');
        $this->assertSame([['forbeast', 'failed'], ['botcake', 'sent']], ChatbotReply::orderBy('id')->get()->map(fn ($r) => [$r->via, $r->status])->all());
        $this->assertSame(1, ChatbotReply::where('client_ref', 'likha-fb-' . $id . '-1')->count());
    }

    // ---- Spec 460: a slow gateway answer is not a page block (the pool path: fallback / finish) ----

    /** A reply that the gateway did not answer in time and whose Botcake copy, sent by the pool, is refused as a block. @return string client_ref */
    private function slowAndRefused(string $message, string $psid = self::PSID): string
    {
        [$g, $b] = [count($this->calls()), count($this->calls(false))];
        $this->says($message, psid: $psid);
        $this->round();
        $gw = $this->calls()[$g];
        $this->noAnswer($gw, 28, 'Operation timed out after 10001 milliseconds with 0 bytes received');
        $this->round();
        $this->answer($this->calls(false)[$b], 200, ['success' => false, 'message' => '(#2022) Permission Error']);

        return self::body($gw)['client_ref'];
    }

    private function pageBlockAlerts(): int
    {
        return PageSetting::where('provider', 'chatbot')->where('key', GatewayFailover::ALERT_KEY)->get()
            ->filter(fn ($s) => (json_decode((string) $s->plainValue(), true)['alert'] ?? null) === 'page_block')->count();
    }

    public function test_S_460_12_the_pools_refused_copy_after_a_timeout_waits_and_a_gateway_delivery_means_no_block(): void
    {
        Queue::fake([DecidePageBlock::class]);
        $ref = $this->slowAndRefused('hi');
        $this->assertSame([['forbeast', 'failed'], ['botcake', 'failed']], array_map(fn ($r) => array_slice($r, 0, 2), $this->rows()));
        $this->assertSame('yes', $this->done(), 'the run went on as before');
        $this->assertNull(app(PageRestriction::class)->until('1001'), 'not recorded at once');
        Queue::assertPushed(DecidePageBlock::class, 1);

        $this->travel(15)->seconds();
        app(SendStatus::class)->receive(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 5, 'type' => 'send_status', 'page_id' => '1001', 'psid' => self::PSID,
            'send' => ['client_ref' => $ref, 'status' => 'sent', 'accepted_at' => now()->toIso8601String(), 'sent_at' => now()->toIso8601String(), 'message_count' => 1, 'sent_count' => 1]]));
        $this->travel(45)->seconds();
        app()->call([Queue::pushed(DecidePageBlock::class)->first(), 'handle']);

        $this->assertNull(app(PageRestriction::class)->until('1001'));
        $this->assertSame(0, PageSetting::where('key', PageRestriction::UNTIL_KEY)->count());
        $this->assertSame(0, $this->pageBlockAlerts());
    }

    public function test_S_460_12_the_pools_refused_copies_without_a_gateway_delivery_are_one_block_and_one_alert_after_the_wait(): void
    {
        Queue::fake([DecidePageBlock::class]);
        foreach (['6012345678901234', '6012345678901235', '6012345678901236'] as $i => $psid) $this->slowAndRefused('hi ' . $i, $psid);
        $this->assertNull(app(PageRestriction::class)->until('1001'));
        Queue::assertPushed(DecidePageBlock::class, 1);

        $this->travel(60)->seconds();
        app()->call([Queue::pushed(DecidePageBlock::class)->first(), 'handle']);

        $this->assertSame(now()->addMinutes(30)->format('Y-m-d H:i'), app(PageRestriction::class)->until('1001')?->format('Y-m-d H:i'));
        $this->assertSame(1, $this->pageBlockAlerts());
        Queue::assertPushed(DecidePageBlock::class, 1);
    }
}

<?php

namespace Tests\Feature\Meta;

use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Services\Bookings\BookingMessenger;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\GatewayTyping;
use App\Services\Meta\MediaDownload;
use App\Services\Meta\MetaProvider;
use App\Services\PageSettings;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Spec 454 S-06 / S-08 / S-09 / S-10 / S-11 / S-14: a meta page's sends go straight to Meta. */
class MetaSendTest extends MetaTestCase
{
    private const SEND = self::GRAPH . '1001/messages';

    protected function setUp(): void
    {
        parent::setUp();
        $this->metaApp();
        $this->metaPage();
        Sleep::fake();
    }

    private function chat(string $message = 'Hello'): BotcakeChat
    {
        return BotcakeChat::create(['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => self::PSID, 'name' => 'Ana Cruz',
            'message' => $message, 'message_id' => 'm_in_' . uniqid(), 'payload' => ['source' => 'gateway', 'gateway' => 'meta', '_via' => 'meta'], 'received_at' => now()]);
    }

    private function runFlow(string $message = 'Hello'): BotcakeChat
    {
        $chat = $this->chat($message);
        app(ChatbotRunner::class)->handle($chat->id);

        return $chat;
    }

    private static function ok(string $mid, ?string $attachment = null): array
    {
        return ['recipient_id' => self::PSID, 'message_id' => $mid] + ($attachment !== null ? ['attachment_id' => $attachment] : []);
    }

    private static function metaError(int $code, ?int $sub = null, int $http = 400, string $message = 'An error'): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['error' => array_filter(['message' => $message, 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $sub, 'fbtrace_id' => 'AbCdEf123'])], $http);
    }

    /** The Graph sends of the test, in order (sender actions left out). @return list<array> */
    private function sends(): array
    {
        return Http::recorded(fn (HttpRequest $r) => $r->url() === self::SEND && !isset($r->data()['sender_action']))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    public function test_S_454_06_1_a_flow_on_a_meta_page_sends_to_meta_and_confirms_the_reply_at_once(): void
    {
        Http::fake([self::SEND => Http::response(self::ok('m_out1'))]);
        $flow = $this->greeting();

        $chat = $this->runFlow('Hi po');

        Http::assertSent(function (HttpRequest $r) {
            $d = $r->data();
            return $r->url() === self::SEND && $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer ' . self::PAGE_TOKEN)
                && $d['recipient'] === ['id' => self::PSID] && $d['messaging_type'] === 'RESPONSE' && $d['message'] === ['text' => 'You said: Hi po']
                && $d['appsecret_proof'] === hash_hmac('sha256', self::PAGE_TOKEN, self::SECRET) && !str_contains($r->url(), self::PAGE_TOKEN);
        });
        $reply = ChatbotReply::sole();
        $this->assertSame([$chat->id, $flow->id, 'send', 'sent', null, 'meta', 'sent', ['m_out1']],
            [$reply->chat_id, $reply->flow_id, $reply->kind, $reply->status, $reply->error, $reply->via, $reply->confirmed_status, $reply->message_ids]);
        $this->assertNotNull($reply->confirmed_at);
        $this->assertMatchesRegularExpression('/^likha-/', (string) $reply->client_ref);
    }

    public function test_S_454_06_2_buttons_quick_replies_and_media_go_in_order_and_media_is_reused_by_id(): void
    {
        Http::fake([self::SEND => Http::sequence()->push(self::ok('m_1'))->push(self::ok('m_2', '7788990011'))->push(self::ok('m_3'))->push(self::ok('m_4'))]);
        $this->greeting('Page Uno', [
            ['type' => 'text', 'value' => 'Pick one', 'buttons' => [['title' => 'Order', 'type' => 'postback', 'payload' => 'ORDER'], ['title' => 'Site', 'type' => 'web_url', 'url' => 'https://shop.example.test']]],
            ['type' => 'image', 'value' => 'https://img.example.test/p1.jpg', 'quick_replies' => [['title' => 'Yes', 'payload' => 'YES']]],
        ]);

        $this->runFlow('a');
        $this->runFlow('b');

        $s = $this->sends();
        $this->assertSame(['attachment' => ['type' => 'template', 'payload' => ['template_type' => 'button', 'text' => 'Pick one', 'buttons' => [
            ['type' => 'postback', 'title' => 'Order', 'payload' => 'ORDER'], ['type' => 'web_url', 'title' => 'Site', 'url' => 'https://shop.example.test']]]]], $s[0]['message']);
        $this->assertSame(['attachment' => ['type' => 'image', 'payload' => ['url' => 'https://img.example.test/p1.jpg', 'is_reusable' => true]],
            'quick_replies' => [['content_type' => 'text', 'title' => 'Yes', 'payload' => 'YES']]], $s[1]['message']);
        // The second send of the same picture goes by Meta's id: Meta never downloads it again.
        $this->assertSame(['type' => 'image', 'payload' => ['attachment_id' => '7788990011']], $s[3]['message']['attachment']);
        $this->assertCount(4, $s);
        $this->assertSame([['m_1', 'm_2'], ['m_3', 'm_4']], ChatbotReply::orderBy('id')->get()->map(fn ($r) => $r->message_ids)->all());
        // Sent with the buttons: no left_out mark.
        $this->assertArrayNotHasKey('left_out', ChatbotReply::orderBy('id')->first()->content[0]);
    }

    public function test_S_454_06_3_a_link_meta_can_not_fetch_is_tried_once_more_then_uploaded_and_sent_by_id(): void
    {
        $refused = self::metaError(100, 2018047, 400, 'Upload attachment failure');
        Http::fake([
            self::GRAPH . '1001/message_attachments' => Http::response(['attachment_id' => '5544332211']),
            self::SEND => Http::sequence()->pushResponse($refused)->pushResponse($refused)->push(self::ok('m_up')),
        ]);
        app()->instance(MediaDownload::class, new MediaDownload(new MockHandler([new GuzzleResponse(200, ['Content-Type' => 'image/jpeg', 'Content-Length' => '4'], 'jpeg')])));

        $o = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'image', 'url' => 'https://img.example.test/p2.jpg']], 'likha-test-up', 'UPDATE');

        $this->assertSame(['sent', ['m_up']], [$o['status'], $o['message_ids']]);
        $this->assertSame(['attachment_id' => '5544332211'], $this->sends()[2]['message']['attachment']['payload']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::GRAPH . '1001/message_attachments' && $r->isMultipart());
    }

    public function test_S_454_08_4_a_rate_limit_is_tried_again_after_2_10_30_and_60_s_at_most_5_tries(): void
    {
        Http::fake([self::SEND => Http::sequence()->pushResponse(self::metaError(613))->pushResponse(self::metaError(4))->push(self::ok('m_late'))]);

        $o = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'Hi']], 'likha-test-rl');

        $this->assertSame('sent', $o['status']);
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(10)->seconds()]);

        Http::fake([self::GRAPH . '1002/messages' => self::metaError(613, null, 400, 'Calls to this api have exceeded the rate limit.')]);
        $this->metaPage('Page Dos', '1002', 'EAAPageDos');
        $o = app(MetaProvider::class)->send('Page Dos', '1002', self::PSID, [['type' => 'text', 'text' => 'Hi']], 'likha-test-rl2');

        $this->assertSame('failed', $o['status']);
        $this->assertStringContainsString('(#613)', $o['error']);
        Http::assertSentCount(5); // the second fake starts a new record: 5 tries, then failed
    }

    public function test_S_454_08_5_a_timeout_is_never_tried_again_the_send_is_unconfirmed_and_the_rest_wait(): void
    {
        $n = 0;
        Http::fake([self::SEND => function () use (&$n) {
            if (++$n === 1) return Http::response(self::ok('m_first'));
            throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received');
        }]);
        $this->greeting('Page Uno', [['type' => 'text', 'value' => 'One'], ['type' => 'text', 'value' => 'Two'], ['type' => 'text', 'value' => 'Three']]);

        $this->runFlow();

        $this->assertSame(2, $n); // the first, and the one that timed out; the third never went
        $reply = ChatbotReply::sole();
        $this->assertSame(['sent', null, ['m_first']], [$reply->status, $reply->confirmed_status, $reply->message_ids]);
        $this->assertStringStartsWith('Unconfirmed', (string) $reply->error);
        Sleep::assertNeverSlept();
    }

    public function test_S_454_08_6_meta_codes_become_the_bots_words_with_the_code_and_one_failure_after_a_send_is_partial(): void
    {
        Http::fake([self::SEND => Http::sequence()->push(self::ok('m_ok'))->pushResponse(self::metaError(551, 1545041, 400, 'This person isn\'t available right now.'))
            ->pushResponse(self::metaError(100, 33, 400, 'Unsupported post request.'))]);

        $partial = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'A'], ['type' => 'text', 'text' => 'B']], 'likha-test-551');
        $unmapped = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'C']], 'likha-test-100');

        $this->assertSame(['partial', ['m_ok']], [$partial['status'], $partial['message_ids']]);
        $this->assertSame('Meta said "This person isn\'t available right now." (#551) subcode 1545041', $partial['error']);
        $this->assertSame(551, json_decode($partial['raw'], true)['error']['code']);
        $this->assertSame('failed', $unmapped['status']);
        $this->assertStringContainsString('(#100) subcode 33', $unmapped['error']);
        $this->assertSame(1, Http::recorded()->count() - 2); // no retry of a mapped or unmapped refusal
    }

    public function test_S_454_08_7_a_failed_flow_reply_keeps_metas_code_and_marks_the_customer_unreachable(): void
    {
        Http::fake([self::SEND => self::metaError(551, 1545041, 400, 'This person isn\'t available right now.')]);
        $this->greeting();

        $this->runFlow();

        $reply = ChatbotReply::sole();
        $this->assertSame(['failed', 551, 'failed'], [$reply->status, (int) $reply->error_code, $reply->confirmed_status]);
        $this->assertNull($reply->confirmed_at);
        $this->assertNotNull(\App\Services\Chatbot\CustomerReach::skipReason('1001', self::PSID));
    }

    public function test_S_454_08_8_one_message_id_per_message_and_a_send_of_the_same_ref_is_never_sent_twice(): void
    {
        Http::fake([self::SEND => Http::sequence()->push(self::ok('m_a'))->push(self::ok('m_b'))]);
        $msgs = [['type' => 'text', 'text' => 'A'], ['type' => 'text', 'text' => 'B']];

        $first = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, $msgs, 'likha-test-once');
        $again = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, $msgs, 'likha-test-once');

        $this->assertSame(['m_a', 'm_b'], $first['message_ids']);
        $this->assertSame(['m_a', 'm_b'], $again['message_ids']);
        Http::assertSentCount(2);
    }

    public function test_S_454_11_2_a_reconnect_error_marks_the_page_only_when_the_probe_is_refused_too(): void
    {
        Http::fake([
            self::GRAPH . 'me*' => Http::sequence()->push(['id' => '1001'])->pushResponse(self::metaError(190, 460, 400, 'Error validating access token')),
            self::SEND => self::metaError(190, 460, 400, 'Error validating access token'),
        ]);

        $kept = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'A']], 'likha-test-p1');
        $this->assertSame('ok', app(PageSettings::class)->get('Page Uno', 'meta', 'token_status'));
        $this->travel(61)->seconds(); // the probe's minute is over
        app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'A']], 'likha-test-p2');

        $this->assertSame('reconnect_needed', app(PageSettings::class)->get('Page Uno', 'meta', 'token_status'));
        $this->assertStringContainsString('reconnecting', $kept['error']);
        $before = Http::recorded()->count();
        $none = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'A']], 'likha-test-p3');
        $this->assertSame(['failed', $before], [$none['status'], Http::recorded()->count()]);
    }

    public function test_S_454_06_4_the_inbox_sends_once_without_waits_and_a_booking_message_goes_to_meta(): void
    {
        Http::fake([self::SEND => Http::sequence()->pushResponse(self::metaError(613))->push(self::ok('m_booking'))]);

        $inbox = ChatbotProvider::for('Page Uno', true);
        $this->assertInstanceOf(MetaProvider::class, $inbox);
        $this->assertSame('failed', $inbox->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'Manual']], ChatbotProvider::ref())['status']);
        Sleep::assertNeverSlept();

        $r = app(BookingMessenger::class)->message('Page Uno', '1001', self::PSID, 'See you at 3 PM', [['title' => 'OK', 'payload' => 'BOOK_OK']]);
        $this->assertSame('sent', $r['status']);
        $d = $this->sends()[1];
        $this->assertSame(['UPDATE', 'See you at 3 PM', 'BOOK_OK'], [$d['messaging_type'], $d['message']['text'], $d['message']['quick_replies'][0]['payload']]);
    }

    public function test_S_454_06_5_a_meta_page_never_uses_the_send_pool_even_when_it_is_alive(): void
    {
        config(['services.botcake.async_sends' => true]);
        Cache::put(BotcakeSendPool::BEAT, ['owner' => 'pool-test', 'at' => now()->getTimestamp()], 60);
        Http::fake([self::SEND => Http::response(self::ok('m_inline'))]);
        $this->greeting();

        $this->runFlow();

        $this->assertSame(0, DB::table('botcake_send_requests')->count());
        $this->assertSame('sent', ChatbotReply::sole()->status);
    }

    public function test_S_454_06_7_a_pool_ticket_queued_before_the_page_moved_to_meta_goes_straight_to_meta_once(): void
    {
        config(['services.botcake.async_sends' => true]);
        $calls = 0;
        $pool = new BotcakeSendPool(function () use (&$calls) {
            $calls++;
            return new \GuzzleHttp\Promise\Promise();
        }, $this->clock);
        $this->assertTrue($pool->start());
        $pool->beat();
        Http::fake([self::SEND => Http::response(self::ok('m_pool'))]);
        $this->greeting();
        // Queued while the page was on Botcake (its token set), then the page moved to meta.
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'botcake', false, null, true);
        $this->runFlow();
        $this->assertSame(1, DB::table('botcake_send_requests')->where('status', 'pending')->count());
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'meta', false, null, true);

        $pool->tick();
        $pool->tick();

        $this->assertSame(0, $calls); // nothing went to Botcake
        $this->assertCount(1, $this->sends());
        $r = ChatbotReply::sole();
        $this->assertSame(['sent', 'meta', 'sent', ['m_pool']], [$r->status, $r->via, $r->confirmed_status, $r->message_ids]);
        $this->assertSame('resumed', DB::table('botcake_send_requests')->value('status')); // finished, and the run went on
    }

    public function test_S_454_06_8_a_rate_limited_meta_page_never_holds_up_a_gateway_page_in_the_same_pool(): void
    {
        config(['services.botcake.async_sends' => true, 'services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gw_test_key_1q2w3e4r',
            'services.gateway.timeout' => 10, 'services.gateway.failover.enabled' => false]);
        $calls = [];
        $pool = new BotcakeSendPool(function (\Psr\Http\Message\RequestInterface $req) use (&$calls) {
            $calls[] = ['url' => (string) $req->getUri(), 'at' => $this->clock->now()];
            return new \GuzzleHttp\Promise\Promise();
        }, $this->clock);
        $this->assertTrue($pool->start());
        $pool->beat();
        Http::fake([self::SEND => self::metaError(4, null, 400, 'Application request limit reached'), 'https://gw.example.test/*' => Http::response(['status' => 'queued'], 202)]);
        // Page Uno: queued while on Botcake, then moved to meta (Meta answers "rate limited" every time).
        $this->greeting();
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'botcake', false, null, true);
        $this->runFlow();
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'meta', false, null, true);
        // Page Dos: a gateway page with a reply waiting in the same pool.
        $this->page('Page Dos', '1002');
        app(PageSettings::class)->set('Page Dos', 'forbeast', 'token', 'fbp_test_token_1002', true, null, true);
        app(PageSettings::class)->set('Page Dos', 'forbeast', 'token_status', 'ok', false, null, true);
        app(PageSettings::class)->set('Page Dos', 'chatbot', 'provider', 'gateway');
        DB::table('page_settings')->where('page_name', 'Page Dos')->where('provider', 'chatbot')->update(['created_at' => now()->subHours(3)]);
        $this->greeting('Page Dos');
        $dos = BotcakeChat::create(['page_id' => '1002', 'page_name' => 'Page Dos', 'psid' => self::PSID, 'name' => 'Ben Reyes', 'message' => 'Hi',
            'payload' => ['source' => 'gateway'], 'received_at' => now()]);
        app(ChatbotRunner::class)->handle($dos->id);
        $this->assertSame(2, DB::table('botcake_send_requests')->where('status', 'pending')->count());
        $start = $this->clock->now();

        $pool->tick();
        $pool->tick();

        // The gateway reply went out at once; the meta try was made once and handed back, with no wait in the loop.
        $gw = array_values(array_filter($calls, fn ($c) => str_starts_with($c['url'], 'https://gw.example.test/')));
        $this->assertCount(1, $gw);
        $this->assertSame($start, $gw[0]['at']);
        $this->assertCount(1, $this->sends());
        $this->assertSame([], $this->clock->sleeps);
        Sleep::assertNeverSlept();
        $this->assertSame(0, ChatbotReply::where('page_id', '1001')->count()); // not finished: waiting in its lane

        // Each try after its backoff (2, 10, 30, 60 s); after the 5th the reply fails with Meta's reason.
        foreach ([2, 10, 30, 60] as $wait) {
            $this->clock->time += $wait - 0.5;
            $pool->tick();
            $this->clock->time += 0.5;
            $pool->tick();
        }
        $this->assertCount(5, $this->sends());
        $r = ChatbotReply::where('page_id', '1001')->sole();
        $this->assertSame(['failed', 'meta'], [$r->status, $r->via]);
        $this->assertStringContainsString('(#4)', (string) $r->error);
        Sleep::assertNeverSlept();
    }

    public function test_S_454_08_9_one_send_never_waits_more_than_the_cap_in_all(): void
    {
        config(['services.meta_app.send_max_wait_seconds' => 40]);
        Http::fake([self::SEND => self::metaError(613, null, 400, 'Calls to this api have exceeded the rate limit')]);

        $o = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'Hi']], 'likha-cap-1');

        Sleep::assertSlept(fn ($d) => true, 2); // 2 s then 10 s; the next (30 s) would pass 40 s in all
        $this->assertSame('failed', $o['status']);
        $this->assertStringContainsString('gave up: Meta asked to wait longer than 40 s in one send', $o['error']);
        $this->assertCount(3, $this->sends());
    }

    public function test_S_454_09_1_the_echo_delivery_and_read_of_a_direct_send_mark_its_reply(): void
    {
        Http::fake([self::SEND => Http::response(self::ok('m_life1'))]);
        $this->greeting();
        $this->runFlow();
        $ms = now()->getTimestampMs();

        $this->inbound(self::delivery([
            ['sender' => ['id' => '1001'], 'recipient' => ['id' => self::PSID], 'timestamp' => $ms, 'message' => ['mid' => 'm_life1', 'text' => 'You said: Hello', 'is_echo' => true, 'app_id' => (int) self::APP_ID]],
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'timestamp' => $ms + 10, 'delivery' => ['mids' => ['m_life1'], 'watermark' => $ms + 5]],
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'timestamp' => $ms + 20, 'read' => ['watermark' => $ms + 15]],
        ]));

        $r = ChatbotReply::sole();
        $this->assertNotNull($r->echoed_at);
        $this->assertNotNull($r->delivered_at);
        $this->assertNotNull($r->seen_at);
        $this->assertSame(0, DB::table('chatbot_replies')->where('kind', 'echo')->count());
    }

    public function test_S_454_06_6_typing_goes_to_meta_once_per_customer_and_never_stops_the_run(): void
    {
        config(['services.meta_app.typing' => true]);
        Http::fake([self::SEND => Http::response(['recipient_id' => self::PSID])]);

        GatewayTyping::start('Page Uno', '1001', self::PSID);
        GatewayTyping::start('Page Uno', '1001', self::PSID);

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r->data()['sender_action'] === 'typing_on' && $r->data()['recipient'] === ['id' => self::PSID]);
        Http::fake([self::SEND => fn () => throw new ConnectionException('cURL error 28: timed out')]);
        GatewayTyping::start('Page Uno', '1001', '6011111111111111'); // no exception
    }

    public function test_S_454_14_2_a_page_waits_for_a_slot_of_its_send_limit(): void
    {
        config(['services.meta_app.page_sends_per_window' => 2]);
        Sleep::fake(syncWithCarbon: true);
        \Illuminate\Support\Carbon::setTestNow(now());
        Http::fake([self::SEND => Http::response(self::ok('m_x'))]);

        $o = app(MetaProvider::class)->send('Page Uno', '1001', self::PSID, [['type' => 'text', 'text' => 'A'], ['type' => 'text', 'text' => 'B'], ['type' => 'text', 'text' => 'C']], 'likha-test-limit');

        $this->assertSame('sent', $o['status']);
        Http::assertSentCount(3);
        Sleep::assertSlept(fn ($d) => $d->totalMilliseconds > 0 && $d->totalMilliseconds <= 1100, 1);
    }

    public function test_S_454_10_4_a_page_moved_from_meta_to_the_gateway_sends_through_the_gateway(): void
    {
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gw_test_key']);
        Http::fake(['https://gw.example.test/v1/pages/1001/messages' => Http::response(['id' => '01k', 'status' => 'queued'], 202), self::SEND => Http::response(self::ok('m_no'))]);
        $this->greeting();
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');

        $this->runFlow();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://gw.example.test/v1/pages/1001/messages');
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::GRAPH));
        $this->assertSame('forbeast', ChatbotReply::sole()->via);
    }

    public function test_S_454_10_5_with_no_meta_app_a_meta_page_sends_through_botcake_as_any_other_page(): void
    {
        $this->metaApp(false);
        $this->page('Page Uno', '1001');
        Http::fake(['https://botcake.io/api/public_api/v1/pages/1001/flows/send_content' => Http::response(['success' => true])]);
        $this->greeting();

        $this->runFlow();

        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://graph.facebook.com'));
        $this->assertSame(['sent', 'botcake'], [ChatbotReply::sole()->status, ChatbotReply::sole()->via]);
    }
}

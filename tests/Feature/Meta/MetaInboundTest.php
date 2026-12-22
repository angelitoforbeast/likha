<?php

namespace Tests\Feature\Meta;

use App\Jobs\HandleGatewayEvent;
use App\Jobs\MarkChatbotReplied;
use App\Jobs\RunChatbotFlow;
use App\Models\BotcakeChat;
use App\Models\BotcakePsid;
use App\Services\Meta\EventNormalizer;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Spec 454 S-04 / S-05 / S-13: Meta's own events become the site's flat gateway events and run as before. */
class MetaInboundTest extends MetaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->metaApp();
        $this->metaPage();
    }

    /** What the bot forwards to the site for the same Meta item (its EventNormalizer + Inbound body): the gateway fixture. */
    private static function botBody(array $payload): array
    {
        return ['kind' => 'event', 'event_id' => 18342] + $payload + ['received_at' => '2026-12-21T08:00:00+00:00', 'attempt' => 1];
    }

    private const NO_COMPARE = ['event_id', 'queued_at', 'gateway', 'name'];

    public static function shapes(): array
    {
        $psid = self::PSID;
        $base = ['page_id' => '1001', 'psid' => $psid, 'standby' => false, 'standby_of' => null, 'timestamp' => 1761037200123, 'attachments' => [],
            'quick_reply_payload' => null, 'reply_to_mid' => null, 'postback' => null, 'referral' => null, 'is_echo' => false, 'app_id' => null,
            'echo_metadata' => null, 'delivery' => null, 'read' => null];

        return [
            'text with a quick reply' => [
                ['sender' => ['id' => $psid], 'recipient' => ['id' => '1001'], 'timestamp' => 1761037200123,
                    'message' => ['mid' => 'm_AbC1', 'text' => 'Yes po 😊', 'quick_reply' => ['payload' => 'QR_YES']]],
                ['type' => 'message', 'mid' => 'm_AbC1', 'text' => 'Yes po 😊', 'quick_reply_payload' => 'QR_YES'] + $base],
            'attachments only' => [
                ['sender' => ['id' => $psid], 'recipient' => ['id' => '1001'], 'timestamp' => 1761037200123,
                    'message' => ['mid' => 'm_Img2', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/p.jpg']]]]],
                ['type' => 'message', 'mid' => 'm_Img2', 'text' => null, 'attachments' => [['type' => 'image', 'url' => 'https://scontent.xx.fbcdn.net/v/p.jpg', 'title' => null, 'sticker_id' => null]]] + $base],
            'postback with a referral' => [
                ['sender' => ['id' => $psid], 'recipient' => ['id' => '1001'], 'timestamp' => 1761037200123,
                    'postback' => ['title' => 'Order now', 'payload' => 'ORDER', 'referral' => ['ad_id' => '6045246247433', 'source' => 'ADS', 'type' => 'OPEN_THREAD']]],
                ['type' => 'postback', 'mid' => null, 'text' => null, 'postback' => ['title' => 'Order now', 'payload' => 'ORDER'],
                    'referral' => ['ad_id' => '6045246247433', 'ref' => null, 'source' => 'ADS', 'type' => 'OPEN_THREAD']] + $base],
            'referral from an ad' => [
                ['sender' => ['id' => $psid], 'recipient' => ['id' => '1001'], 'timestamp' => 1761037200123,
                    'referral' => ['ad_id' => '6045246247433', 'ref' => 'summer', 'source' => 'ADS', 'type' => 'OPEN_THREAD']],
                ['type' => 'referral', 'mid' => null, 'text' => null, 'referral' => ['ad_id' => '6045246247433', 'ref' => 'summer', 'source' => 'ADS', 'type' => 'OPEN_THREAD']] + $base],
            'echo of another app' => [
                ['sender' => ['id' => '1001'], 'recipient' => ['id' => $psid], 'timestamp' => 1761037200123,
                    'message' => ['mid' => 'm_Echo3', 'text' => 'Hello from the page', 'is_echo' => true, 'app_id' => 263902037430900]],
                ['type' => 'echo', 'mid' => 'm_Echo3', 'text' => 'Hello from the page', 'is_echo' => true, 'app_id' => '263902037430900'] + $base],
        ];
    }

    /** @dataProvider shapes */
    public function test_S_454_04_1_each_meta_item_gives_the_same_fields_as_the_bots_forwarded_event(array $item, array $botPayload): void
    {
        $flat = EventNormalizer::flat(self::delivery([$item]));
        $this->assertCount(1, $flat);

        $mine = array_diff_key(HandleGatewayEvent::fields($flat[0], 'meta'), array_flip(self::NO_COMPARE));
        $bot = array_diff_key(HandleGatewayEvent::fields(self::botBody($botPayload)), array_flip(self::NO_COMPARE));

        $this->assertSame($bot, $mine);
        $this->assertSame('meta', HandleGatewayEvent::fields($flat[0], 'meta')['gateway']);
        $this->assertArrayNotHasKey('gateway', HandleGatewayEvent::fields(self::botBody($botPayload)));
    }

    public function test_S_454_04_2_a_comment_gives_the_same_fields_as_the_bots_and_never_its_text(): void
    {
        $change = ['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => '555_777', 'post_id' => '1001_555',
            'parent_id' => '1001_555', 'message' => 'How much?', 'created_time' => 1761037200, 'from' => ['id' => self::PSID, 'name' => 'Ana Cruz']]];
        $flat = EventNormalizer::flat(['object' => 'page', 'entry' => [['id' => '1001', 'time' => 1, 'changes' => [$change]]]]);
        $bot = self::botBody(['page_id' => '1001', 'type' => 'comment', 'comment_id' => '555_777', 'post_id' => '1001_555', 'parent_id' => '1001_555',
            'message' => 'How much?', 'created_time' => 1761037200, 'from_id' => self::PSID, 'from_name' => 'Ana Cruz', 'is_reply' => false, 'is_page_author' => false]);

        $mine = HandleGatewayEvent::fields($flat[0], 'meta');
        $this->assertSame(array_diff_key(HandleGatewayEvent::fields($bot), array_flip(self::NO_COMPARE)), array_diff_key($mine, array_flip(self::NO_COMPARE)));
        $this->assertSame(['comment', '555_777', null], [$mine['type'], $mine['comment_id'], $mine['text']]);
    }

    public function test_S_454_04_3_delivery_and_read_carry_the_watermark_and_mids_where_the_site_reads_them(): void
    {
        $flat = EventNormalizer::flat(self::delivery([
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'delivery' => ['mids' => ['m_S1', 'm_S2'], 'watermark' => 1761037200999]],
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'read' => ['watermark' => 1761037201999]],
        ]));
        $d = HandleGatewayEvent::fields($flat[0], 'meta');
        $r = HandleGatewayEvent::fields($flat[1], 'meta');

        $this->assertSame(['delivery', 1761037200999, ['m_S1', 'm_S2']], [$d['type'], $d['watermark'], $d['mids']]);
        $this->assertSame(['read', 1761037201999], [$r['type'], $r['watermark']]);
        // Each has an event id of its own, the same on Meta's next copy of the same item.
        $again = EventNormalizer::flat(self::delivery([['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'delivery' => ['mids' => ['m_S1', 'm_S2'], 'watermark' => 1761037200999]]]));
        $this->assertSame($flat[0]['event_id'], $again[0]['event_id']);
        $this->assertNotSame($flat[0]['event_id'], $flat[1]['event_id']);
    }

    public function test_S_454_04_4_a_message_on_a_meta_page_is_stored_like_a_gateway_chat_and_runs_the_flow_once(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        Http::fake([self::GRAPH . '*' => Http::response(['first_name' => 'Ana', 'last_name' => 'Cruz'])]);
        $this->greeting();

        $this->inbound(self::delivery([self::message('m_AbC1', 'Available pa po?')]));

        $chat = BotcakeChat::sole();
        $this->assertSame(['1001', 'Page Uno', self::PSID, 'Ana Cruz', 'Available pa po?', 'm_AbC1'],
            [$chat->page_id, $chat->page_name, $chat->psid, $chat->name, $chat->message, $chat->message_id]);
        $this->assertSame(['source' => 'gateway', 'gateway' => 'meta', '_via' => 'meta'], $chat->payload);
        Queue::assertPushed(RunChatbotFlow::class, fn ($j) => $j->chatId === $chat->id);
        Queue::assertPushed(RunChatbotFlow::class, 1);
        // The name came from Meta's profile with the page token (Bearer and appsecret_proof, never in the URL).
        Http::assertSent(fn ($r) => str_starts_with($r->url(), self::GRAPH . self::PSID . '?') && $r->hasHeader('Authorization', 'Bearer ' . self::PAGE_TOKEN)
            && !str_contains($r->url(), self::PAGE_TOKEN) && str_contains($r->url(), 'appsecret_proof='));
    }

    public function test_S_454_04_5_a_known_name_wins_and_an_unreadable_profile_is_no_name_never_a_crash(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();
        Http::fake([self::GRAPH . '*' => Http::response(['error' => ['code' => 100, 'message' => 'Unsupported get request']], 400)]);

        $this->inbound(self::delivery([self::message('m_1', '👍🏻🔥')]));
        BotcakePsid::create(['page' => 'Page Uno', 'fb_name' => 'Ana Known', 'psid' => '6099999999999999', 'status' => 'available', 'source' => 'api']);
        $this->inbound(self::delivery([self::message('m_2', 'Hi', [], '6099999999999999')]));

        $this->assertSame([null, 'Ana Known'], BotcakeChat::orderBy('id')->pluck('name')->all());
        $this->assertSame('👍🏻🔥', BotcakeChat::orderBy('id')->first()->message);
        Queue::assertPushed(RunChatbotFlow::class, 2);
    }

    public function test_S_454_04_6_attachments_only_postbacks_and_ad_opens_are_stored_and_an_ad_open_is_not_answered(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();
        \App\Models\AppSetting::set(\App\Services\Chatbot\ChatAttachments::SETTING, \App\Services\Chatbot\ChatAttachments::REPLY);

        $this->inbound(self::delivery([
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'timestamp' => 1, 'message' => ['mid' => 'm_Img', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/p.jpg']]]]],
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'timestamp' => 2, 'postback' => ['title' => 'Order now', 'payload' => 'ORDER']],
            ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'timestamp' => 3, 'referral' => ['ad_id' => '6045246247433', 'source' => 'ADS', 'type' => 'OPEN_THREAD']],
        ]));

        $chats = BotcakeChat::orderBy('id')->get();
        $this->assertSame(['[Photo]', 'Order now', null], $chats->pluck('message')->all());
        $this->assertSame('ORDER', $chats[1]->payload['postback']);
        $this->assertTrue($chats[2]->payload['_ad_open']);
        $this->assertStringStartsWith('gw-meta-event-', $chats[1]->message_id);
        Queue::assertPushed(RunChatbotFlow::class, 2);
    }

    public function test_S_454_04_7_unknown_pages_and_pages_not_on_meta_are_ignored_and_counted(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();
        app(PageSettings::class)->set('Page Dos', 'botcake', 'page_id', '1002');

        $this->inbound(self::delivery([self::message('m_x', 'Hi', [], self::PSID, '9999')], '9999'));
        $this->inbound(self::delivery([self::message('m_y', 'Hi', [], self::PSID, '1002')], '1002'));
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->inbound(self::delivery([self::message('m_z')]));

        $this->assertSame(0, BotcakeChat::count());
        $this->assertSame([1, 2], [$this->metaCounted('unknown_page'), $this->metaCounted('not_meta_page')]);
        Queue::assertNothingPushed();
    }

    public function test_S_454_04_8_the_pages_own_echoes_and_comments_are_not_customer_messages(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();

        $this->inbound(self::delivery([['sender' => ['id' => '1001'], 'recipient' => ['id' => self::PSID], 'timestamp' => 1761037200123,
            'message' => ['mid' => 'm_Own1', 'text' => 'Thanks po', 'is_echo' => true, 'app_id' => (int) self::APP_ID]]]));
        $this->inbound(['object' => 'page', 'entry' => [['id' => '1001', 'time' => 1, 'changes' => [['field' => 'feed', 'value' => [
            'item' => 'comment', 'verb' => 'add', 'comment_id' => '555_888', 'post_id' => '1001_555', 'parent_id' => '1001_555',
            'message' => 'Message us', 'from' => ['id' => '1001', 'name' => 'Page Uno']]]]]]]);

        $this->assertSame(0, BotcakeChat::count());
        Queue::assertNotPushed(RunChatbotFlow::class);
        $echo = DB::table('chatbot_replies')->where('kind', 'echo')->sole();
        $this->assertSame('meta', $echo->sender);
        $this->assertSame('skipped', DB::table('chatbot_comment_events')->where('comment_id', '555_888')->value('status'));
    }

    public function test_S_454_05_1_a_copy_of_the_same_delivery_is_handled_once_even_after_a_cache_flush(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();
        $body = self::delivery([self::message('m_Dup1'), ['sender' => ['id' => self::PSID], 'recipient' => ['id' => '1001'], 'timestamp' => 7, 'postback' => ['title' => 'Buy', 'payload' => 'BUY']]]);

        $this->inbound($body);
        $this->inbound($body);
        $this->assertSame(2, $this->metaCounted('duplicate'));
        Cache::flush();
        $this->inbound($body);

        $this->assertSame(2, BotcakeChat::count());
        Queue::assertPushed(RunChatbotFlow::class, 2);
    }

    public function test_S_454_05_2_two_copies_at_once_store_one_chat(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();
        // The second copy arrives while the first one holds the key (it is not stored yet): it is a duplicate.
        Cache::add('meta-events:seen:' . sha1('1001:m:m_Race'), 1, 60);

        $this->inbound(self::delivery([self::message('m_Race')]));

        $this->assertSame(0, BotcakeChat::count());
        $this->assertSame(1, $this->metaCounted('duplicate'));
    }

    public function test_S_454_04_9_a_meta_page_is_found_by_its_meta_page_id_with_no_botcake_page_id_row(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $s = app(PageSettings::class);
        $s->set('Page Tres', 'meta', 'page_id', '1003', false, null, true, 'meta-connect');
        $s->set('Page Tres', 'meta', 'token', 'EAAPageTres', true, null, true, 'meta-connect');
        $s->set('Page Tres', 'chatbot', 'provider', 'meta', false, null, true);
        $this->greeting('Page Tres');

        $this->inbound(self::delivery([self::message('m_T1', 'Hi', [], self::PSID, '1003')], '1003'));

        $this->assertSame('Page Tres', BotcakeChat::sole()->page_name);
        $this->assertSame('Page Tres', BotcakeChat::pageMap()['1003']);
    }

    public function test_S_454_10_2_with_no_meta_app_a_meta_page_is_a_botcake_page_and_nothing_runs(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();
        $this->metaApp(false);

        $this->inbound(self::delivery([self::message('m_Off1')]));

        $this->assertSame(0, BotcakeChat::count());
        $this->assertSame('botcake', \App\Services\Chatbot\ChatbotProvider::name('Page Uno'));
        Http::assertNothingSent();
    }

    public function test_S_454_10_3_a_gateway_event_for_a_meta_page_does_not_run_and_a_meta_event_never_runs_a_gateway_page(): void
    {
        Queue::fake([RunChatbotFlow::class, MarkChatbotReplied::class]);
        $this->greeting();

        $this->handleEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 1, 'type' => 'message', 'page_id' => '1001', 'psid' => self::PSID, 'mid' => 'm_gw1', 'text' => 'Hi']));
        $this->assertSame(0, BotcakeChat::count());
        $this->assertSame(1, $this->counted('botcake_page'));
    }
}

<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\HandleGatewayEvent;
use App\Jobs\RunChatbotFlow;
use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Spec 366 S-366.C: an echo of another sender (a person, another app) becomes one chatbot_replies row. */
class ReplyLifeOtherEchoTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    private const PAGE_INBOX = '263902037430900';
    private const CBB = '573598697063667';
    private const BOTCAKE = '556376998159104';

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        config(['services.chatbot.replies_enabled' => true]);
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    private static function echo(string $mid, ?string $app, string $text, string $at = '2026-12-09 19:59:58', array $attachments = []): array
    {
        return HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => crc32($mid), 'page_id' => '1001', 'psid' => '7001', 'type' => 'message', 'mid' => $mid,
            'timestamp' => \Carbon\Carbon::parse($at)->getTimestampMs(), 'text' => $text, 'attachments' => $attachments, 'is_echo' => true, 'app_id' => $app]);
    }

    private function rows()
    {
        return DB::table('chatbot_replies')->orderBy('id')->get();
    }

    public function test_S_366_C1_a_page_inbox_echo_becomes_one_person_row_and_no_echo_event(): void
    {
        $this->handleEvent(self::echo('m_c1', self::PAGE_INBOX, 'Opo, available pa po.'));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame(['echo', 'person', 'sent', '2026-12-09 19:59:58', '2026-12-09 19:59:58', 1001, 7001],
            [$r->kind, $r->sender, $r->status, $r->sent_at, $r->echoed_at, (int) $r->page_id, (int) $r->psid]);
        $this->assertSame([['type' => 'text', 'text' => 'Opo, available pa po.']], json_decode($r->content, true));
        $this->assertSame(['m_c1'], json_decode($r->message_ids, true));
        $this->assertSame([null, null, null, null, null], [$r->flow_id, $r->node_id, $r->chat_id, $r->via, $r->user_id]);
        $this->assertSame(0, DB::table('chatbot_events')->where('type', 'echo')->count());
        $this->assertSame([], Queue::pushed(HandleGatewayEvent::class)->all(), 'a person echo never waits');
    }

    public function test_S_366_C2_chatbot_builder_unknown_apps_and_an_unmatched_botcake_send_each_become_a_row(): void
    {
        $this->handleEvent(self::echo('m_c2a', self::CBB, 'CBB hello'));
        $this->handleEvent(self::echo('m_c2b', '999000111', 'Other hello'));
        $this->handleEvent(self::echo('m_c2c', null, 'No app'));
        // A Botcake send with no reply of ours: it waits the ten-minute ladder, then is a row.
        $this->handleEvent(self::echo('m_c2d', self::BOTCAKE, 'Botcake keyword reply'));
        $this->handleEvent(['echo_try' => count(HandleGatewayEvent::ECHO_RETRIES)] + self::echo('m_c2d', self::BOTCAKE, 'Botcake keyword reply'));

        $this->assertSame(['chatbot_builder', 'other', 'other', 'botcake'], $this->rows()->pluck('sender')->all());
        $this->assertSame('{"app_id":"999000111"}', $this->rows()[1]->raw);
        $this->assertNull($this->rows()[2]->raw, 'no app id, nothing to keep');
        $this->assertSame(0, DB::table('chatbot_events')->where('type', 'echo')->count());
    }

    public function test_S_366_C3_the_same_mid_twice_is_one_row_and_two_echoes_with_the_same_text_are_two(): void
    {
        $this->handleEvent(self::echo('m_c3', self::PAGE_INBOX, 'Salamat po'));
        $this->handleEvent(self::echo('m_c3', self::PAGE_INBOX, 'Salamat po'));
        Cache::flush();
        $this->handleEvent(self::echo('m_c3', self::PAGE_INBOX, 'Salamat po'));
        $this->handleEvent(self::echo('m_c3b', self::PAGE_INBOX, 'Salamat po'));

        $this->assertSame([['m_c3'], ['m_c3b']], $this->rows()->map(fn ($r) => json_decode($r->message_ids, true))->all());
    }

    public function test_S_366_C4_long_text_is_stored_in_full_with_filipino_letters_intact(): void
    {
        $text = str_repeat('Señora, ñ at ü — salamat po! ', 150);
        $this->handleEvent(self::echo('m_c4', self::PAGE_INBOX, $text));

        $stored = json_decode($this->rows()[0]->content, true)[0]['text'];
        $this->assertSame(mb_substr(trim($text), 0, 5000), $stored);
        $this->assertGreaterThan(200, mb_strlen($stored));
    }

    public function test_S_366_C5_an_attachment_only_echo_is_stored_even_on_a_botcake_page_or_with_the_bot_off(): void
    {
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'botcake');
        $this->handleEvent(self::echo('m_c5a', self::PAGE_INBOX, '', attachments: [['type' => 'image', 'url' => 'https://cdn.test/a.jpg']]));
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'active', '0', false, null, true);
        $this->handleEvent(self::echo('m_c5b', self::PAGE_INBOX, '', attachments: [['type' => 'video', 'url' => 'https://cdn.test/a.mp4']]));

        $this->assertSame(['[Image]', '[Video]'], $this->rows()->map(fn ($r) => json_decode($r->content, true)[0]['text'])->all());
    }

    public function test_S_366_C6_a_person_echo_does_not_pause_the_bot(): void
    {
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'Hi']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        app(ChatbotPage::class)->link('Page Uno', $flow);
        $this->handleEvent(self::echo('m_c6', self::PAGE_INBOX, 'Ako na po bahala'));

        $this->handleEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 66, 'page_id' => '1001', 'psid' => '7001', 'type' => 'message', 'mid' => 'm_c6_in',
            'timestamp' => now()->getTimestampMs(), 'text' => 'Magkano po?', 'attachments' => [], 'is_echo' => false]));

        $this->assertSame(1, BotcakeChat::where('message_id', 'm_c6_in')->count());
        $this->assertNotSame('1', (string) (new CustomerFields(1001, 7001))->get(CustomerFields::BOT_PAUSED));
        Queue::assertPushed(RunChatbotFlow::class, 1);
    }
}

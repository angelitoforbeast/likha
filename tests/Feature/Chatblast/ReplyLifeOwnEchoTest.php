<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\HandleGatewayEvent;
use App\Jobs\RunChatbotFlow;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Spec 366 S-366.B: an echo of our own send marks the reply (echoed_at) and adds no row. */
class ReplyLifeOwnEchoTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    private const FORBEAST = '1115162827653315';
    private const BOTCAKE = '556376998159104';
    private const IXB = '889900112233445';
    private const LADDER = [5, 15, 40, 60, 120, 180, 180];

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        config(['services.chatbot.replies_enabled' => true, 'services.incepxionbot.app_id' => self::IXB]);
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '1002');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    /** An echo as the controller passes it; $at = the Meta time (app time). */
    private static function echo(string $mid, string $app, string $text, ?string $at = null, string $psid = '7001', string $page = '1001', array $attachments = []): array
    {
        return HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => crc32($mid), 'page_id' => $page, 'psid' => $psid, 'type' => 'message', 'mid' => $mid,
            'timestamp' => ($at === null ? now() : \Carbon\Carbon::parse($at))->getTimestampMs(), 'text' => $text, 'attachments' => $attachments,
            'is_echo' => true, 'app_id' => $app]);
    }

    private function botcakeReply(array $content, array $more = []): int
    {
        return DB::table('chatbot_replies')->insertGetId($more + ['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
            'http' => 200, 'sent_at' => now()->toDateTimeString(), 'via' => 'botcake', 'confirmed_status' => 'sent', 'confirmed_at' => now()->toDateTimeString(),
            'content' => json_encode($content)]);
    }

    /** @return array<int, HandleGatewayEvent> the re-queued jobs, oldest first */
    private function retries(): array
    {
        return Queue::pushed(HandleGatewayEvent::class)->values()->all();
    }

    private function replies(): int
    {
        return DB::table('chatbot_replies')->count();
    }

    private function noEchoEvents(): void
    {
        $this->assertSame(0, DB::table('chatbot_events')->where('type', 'echo')->count(), 'no echo row in chatbot_events');
    }

    public function test_S_366_B1_a_gateway_echo_marks_the_reply_holding_its_mid_and_adds_no_row(): void
    {
        $id = $this->gatewayReply('likha-b1', ['message_ids' => json_encode(['m_b1'])]);

        $this->handleEvent(self::echo('m_b1', self::FORBEAST, 'Hello po', '2026-12-09 20:00:03'));

        $this->assertSame('2026-12-09 20:00:03', $this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
        $this->noEchoEvents();
        $this->assertSame(1, $this->counted('echo_matched'));
    }

    public function test_S_366_B2_a_botcake_echo_marks_the_botcake_reply_with_the_same_hash_in_the_window(): void
    {
        $id = $this->botcakeReply([['type' => 'text', 'text' => 'Salamat po! Order na?']]);

        $this->handleEvent(self::echo('m_b2', self::BOTCAKE, 'salamat po!  order na?', '2026-12-09 20:00:04'));

        $this->assertSame('2026-12-09 20:00:04', $this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
        $this->noEchoEvents();
    }

    public function test_S_366_B2_the_later_messages_of_one_botcake_send_add_no_row(): void
    {
        $id = $this->botcakeReply([['type' => 'text', 'text' => 'Hello po'], ['type' => 'image', 'url' => 'https://x.test/a.jpg'], ['type' => 'text', 'text' => 'Order na?']]);

        $this->handleEvent(self::echo('m_b2a', self::BOTCAKE, 'Hello po', '2026-12-09 20:00:01'));
        $this->handleEvent(self::echo('m_b2b', self::BOTCAKE, '', '2026-12-09 20:00:02', attachments: [['type' => 'image', 'url' => 'https://cdn.test/1.jpg']]));
        $this->handleEvent(self::echo('m_b2c', self::BOTCAKE, 'Order na?', '2026-12-09 20:00:03'));

        $this->assertSame('2026-12-09 20:00:01', $this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
        $this->assertSame([], $this->retries(), 'nothing waits');
        $this->noEchoEvents();
    }

    public function test_S_366_B3_an_echo_before_send_status_waits_on_the_chatbot_queue_and_is_not_lost(): void
    {
        $id = $this->gatewayReply('likha-b3');

        $this->handleEvent(self::echo('m_b3', self::FORBEAST, 'Hello po', '2026-12-09 20:00:03'));

        $this->assertNull($this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
        $retry = $this->retries()[0];
        $this->assertSame(RunChatbotFlow::QUEUE, $retry->queue, 'a waiting echo never delays the reply path');
        $this->assertSame(5, $retry->delay);
        $this->assertSame(1, $retry->event['echo_try']);
        $this->assertSame(1, $this->counted('echo_retry'));
    }

    public function test_S_366_D7_a_waiting_echo_finds_the_row_once_send_status_stored_the_mids(): void
    {
        $id = $this->gatewayReply('likha-d7');
        $this->handleEvent(self::echo('m_d7', self::FORBEAST, 'Hello po', '2026-12-09 20:00:03'));
        $this->handleEvent(self::sendStatus('likha-d7', ['message_ids' => ['m_d7']]));
        $sendRetries = array_filter($this->retries(), fn ($j) => ($j->event['type'] ?? null) === 'send_status');
        $this->assertSame([], $sendRetries);

        $this->handleEvent($this->retries()[0]->event);

        $this->assertSame('2026-12-09 20:00:03', $this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
    }

    public function test_S_366_B3_send_status_retries_stay_on_the_high_queue(): void
    {
        $this->handleEvent(self::sendStatus('likha-not-yet'));

        $this->assertSame(RunChatbotFlow::HIGH_QUEUE, $this->retries()[0]->queue);
    }

    public static function ownApps(): array
    {
        return ['gateway' => [self::FORBEAST, 'forbeast'], 'botcake' => [self::BOTCAKE, 'botcake']];
    }

    /** @dataProvider ownApps */
    public function test_S_366_B4_an_own_echo_with_no_match_after_the_ten_minute_ladder_becomes_one_echo_row(string $app, string $sender): void
    {
        $this->handleEvent(self::echo('m_b4', $app, 'Isang mensahe na walang katapat', '2026-12-09 20:00:03'));
        for ($i = 0; $i < 20 && count($this->retries()) > $i; $i++) {
            $this->assertSame(0, $this->replies(), 'no row while it waits');
            $this->handleEvent($this->retries()[$i]->event);
        }

        $this->assertSame(self::LADDER, array_map(fn ($j) => $j->delay, $this->retries()));
        $this->assertSame([RunChatbotFlow::QUEUE], array_values(array_unique(array_map(fn ($j) => $j->queue, $this->retries()))));
        $rows = DB::table('chatbot_replies')->get();
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame(['echo', 'sent', $sender, '2026-12-09 20:00:03', '2026-12-09 20:00:03'], [$r->kind, $r->status, $r->sender, $r->sent_at, $r->echoed_at]);
        $this->assertSame([['type' => 'text', 'text' => 'Isang mensahe na walang katapat']], json_decode($r->content, true));
        $this->assertSame(['m_b4'], json_decode($r->message_ids, true));
        $this->assertSame([null, null, null, null, null, null], [$r->flow_id, $r->node_id, $r->chat_id, $r->sequence_id, $r->via, $r->user_id]);
        $this->noEchoEvents();
    }

    public function test_S_366_B5_the_same_echo_twice_keeps_the_first_time_and_adds_no_row(): void
    {
        $id = $this->gatewayReply('likha-b5', ['message_ids' => json_encode(['m_b5'])]);

        $this->handleEvent(self::echo('m_b5', self::FORBEAST, 'Hello po', '2026-12-09 20:00:03'));
        \Illuminate\Support\Facades\Cache::flush();
        $this->handleEvent(self::echo('m_b5', self::FORBEAST, 'Hello po', '2026-12-09 20:00:09'));

        $this->assertSame('2026-12-09 20:00:03', $this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
    }

    public function test_S_366_B6_two_echoes_of_two_same_text_botcake_replies_mark_one_reply_each(): void
    {
        $first = $this->botcakeReply([['type' => 'text', 'text' => 'Salamat po']], ['sent_at' => '2026-12-09 19:59:50']);
        $second = $this->botcakeReply([['type' => 'text', 'text' => 'Salamat po']]);

        $this->handleEvent(self::echo('m_b6a', self::BOTCAKE, 'Salamat po', '2026-12-09 19:59:51'));
        $this->handleEvent(self::echo('m_b6b', self::BOTCAKE, 'Salamat po', '2026-12-09 20:00:01'));

        $this->assertSame('2026-12-09 19:59:51', $this->row($first)->echoed_at);
        $this->assertSame('2026-12-09 20:00:01', $this->row($second)->echoed_at);
        $this->assertSame(2, $this->replies());
    }

    public static function noMatch(): array
    {
        return [
            'sent outside the window' => [['sent_at' => '2026-12-09 19:55:00'], '7001', '1001'],
            'another customer' => [[], '7002', '1001'],
            'another page' => [[], '7001', '1002'],
        ];
    }

    /** @dataProvider noMatch */
    public function test_S_366_B7_the_same_hash_outside_the_window_or_for_another_customer_or_page_does_not_match(array $more, string $psid, string $page): void
    {
        $id = $this->botcakeReply([['type' => 'text', 'text' => 'Salamat po']], $more);

        $this->handleEvent(self::echo('m_b7', self::BOTCAKE, 'Salamat po', '2026-12-09 20:00:02', $psid, $page));

        $this->assertNull($this->row($id)->echoed_at);
        $this->assertCount(1, $this->retries(), 'it waits, then becomes its own row');
    }

    public function test_S_366_B8_case_spacing_and_filipino_letters_still_match(): void
    {
        $id = $this->botcakeReply([['type' => 'text', 'text' => 'Maraming salamat, po! Señor Ñiño']]);

        $this->handleEvent(self::echo('m_b8', self::BOTCAKE, "  Maraming SALAMAT,  po!\nSEÑOR ñiño ", '2026-12-09 20:00:02'));

        $this->assertSame('2026-12-09 20:00:02', $this->row($id)->echoed_at);
    }

    public function test_S_366_B9_an_image_only_reply_matches_by_mid_on_the_gateway_and_by_the_image_hash_on_botcake(): void
    {
        $image = [['type' => 'image', 'url' => 'https://x.test/a.jpg']];
        $gw = $this->gatewayReply('likha-b9', ['message_ids' => json_encode(['m_b9g']), 'content' => json_encode($image)]);
        $bc = $this->botcakeReply($image, ['psid' => 7002]);
        $attachment = [['type' => 'image', 'url' => 'https://cdn.test/1.jpg']];

        $this->handleEvent(self::echo('m_b9g', self::FORBEAST, '', '2026-12-09 20:00:02', attachments: $attachment));
        $this->handleEvent(self::echo('m_b9b', self::BOTCAKE, '', '2026-12-09 20:00:03', '7002', attachments: $attachment));

        $this->assertSame('2026-12-09 20:00:02', $this->row($gw)->echoed_at);
        $this->assertSame('2026-12-09 20:00:03', $this->row($bc)->echoed_at);
        $this->assertSame(2, $this->replies());
    }

    public function test_S_366_B10_an_echo_of_any_mid_of_a_send_marks_it_and_the_first_echo_wins(): void
    {
        $id = $this->gatewayReply('likha-b10', ['message_ids' => json_encode(['m_1', 'm_2', 'm_3'])]);

        $this->handleEvent(self::echo('m_2', self::FORBEAST, 'two', '2026-12-09 20:00:02'));
        $this->handleEvent(self::echo('m_3', self::FORBEAST, 'three', '2026-12-09 20:00:03'));
        $this->handleEvent(self::echo('m_1', self::FORBEAST, 'one', '2026-12-09 20:00:04'));

        $this->assertSame('2026-12-09 20:00:02', $this->row($id)->echoed_at);
        $this->assertSame(1, $this->replies());
        $this->assertSame([], $this->retries());
    }

    public function test_S_366_B10_the_mid_lookup_reads_the_newest_rows_first_when_a_customer_has_more_than_the_lookup_limit(): void
    {
        $limit = (new \ReflectionClassConstant(\App\Services\Chatbot\ReplyLife::class, 'LOOKUP_ROWS'))->getValue();
        for ($i = 0; $i < $limit + 5; $i++) {
            $this->gatewayReply('likha-old-' . $i, ['sent_at' => now()->subHours(20)->addSeconds($i)->toDateTimeString(), 'message_ids' => json_encode(['m_old_' . $i])]);
        }
        $id = $this->gatewayReply('likha-new', ['message_ids' => json_encode(['m_newest'])]);

        $this->handleEvent(self::echo('m_newest', self::FORBEAST, 'Hello po', '2026-12-09 20:00:02'));

        $this->assertSame('2026-12-09 20:00:02', $this->row($id)->echoed_at);
        $this->assertSame([], $this->retries());
    }

    public static function badIds(): array
    {
        return [
            'empty mid' => ['', '7001', '1001'],
            'psid is the page' => ['m_b11', '1001', '1001'],
            'bad psid' => ['m_b11', '70x1', '1001'],
        ];
    }

    /** @dataProvider badIds */
    public function test_S_366_B11_an_empty_mid_the_page_as_psid_or_bad_ids_get_echo_no_id(string $mid, string $psid, string $page): void
    {
        $this->handleEvent(self::echo($mid, self::FORBEAST, 'Hello po', null, $psid, $page));

        $this->assertSame(1, $this->counted('echo_no_id'));
        $this->assertSame(0, $this->replies());
        $this->assertSame([], $this->retries());
        $this->noEchoEvents();
    }

    public function test_S_366_H2_an_incepxionbot_echo_marks_its_reply_and_the_sender_stays_bot(): void
    {
        $id = $this->gatewayReply('likha-h2', ['via' => 'incepxionbot', 'message_ids' => json_encode(['m_h2'])]);

        $this->handleEvent(self::echo('m_h2', self::IXB, 'Hello po', '2026-12-09 20:00:02'));

        $r = $this->row($id);
        $this->assertSame('2026-12-09 20:00:02', $r->echoed_at);
        $this->assertSame('bot', $r->sender);
        $this->assertSame(1, $this->replies());
    }

    public static function nonTextItems(): array
    {
        $buttons = [['title' => 'Oo', 'type' => 'postback', 'payload' => 'YES']];

        return [
            'text with buttons (button template)' => [['type' => 'text', 'text' => 'Pili po', 'buttons' => $buttons], 'template'],
            'card' => [['type' => 'card', 'title' => 'Promo', 'buttons' => $buttons], 'template'],
            'gallery' => [['type' => 'gallery', 'cards' => [['title' => 'A']]], 'template'],
            'video' => [['type' => 'video', 'url' => 'https://x.test/a.mp4'], 'video'],
            'file' => [['type' => 'file', 'url' => 'https://x.test/a.pdf'], 'file'],
            'audio' => [['type' => 'audio', 'url' => 'https://x.test/a.mp3'], 'audio'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonTextItems')]
    public function test_S_366_B9b_a_botcake_echo_of_a_template_or_attachment_matches_its_reply_by_the_placeholder(array $item, string $type): void
    {
        $id = $this->botcakeReply([$item]);

        $this->handleEvent(self::echo('m_b9b_' . $type, self::BOTCAKE, '', '2026-12-09 20:00:02', attachments: [['type' => $type, 'url' => null]]));

        $this->assertSame('2026-12-09 20:00:02', $this->row($id)->echoed_at);
        $this->assertSame([1, []], [$this->replies(), $this->retries()]);
    }

    public function test_S_366_B9b_a_text_with_buttons_still_matches_when_the_echo_carries_its_text(): void
    {
        $id = $this->botcakeReply([['type' => 'text', 'text' => 'Pili po', 'buttons' => [['title' => 'Oo', 'type' => 'postback', 'payload' => 'YES']]]]);

        $this->handleEvent(self::echo('m_b9b_text', self::BOTCAKE, 'Pili po', '2026-12-09 20:00:02'));

        $this->assertSame('2026-12-09 20:00:02', $this->row($id)->echoed_at);
    }
}

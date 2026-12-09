<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\HandleGatewayEvent;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Spec 366 S-366.F: a button or quick-reply tap marks the latest reply that offered that payload. */
class ReplyLifeClickTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        config(['services.chatbot.replies_enabled' => true]);
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '1002');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    /** A reply that offered $buttons (postback payloads) and $quick (quick-reply payloads). */
    private function offered(string $at, array $buttons = [], array $quick = [], array $more = []): int
    {
        $item = ['type' => 'text', 'text' => 'Pili po'];
        if ($buttons) $item['buttons'] = array_map(fn ($p) => ['title' => 'B ' . substr(md5($p), 0, 4), 'type' => 'postback', 'payload' => $p], $buttons);
        if ($quick) $item['quick_replies'] = array_map(fn ($p) => ['title' => 'Q ' . substr(md5($p), 0, 4), 'payload' => $p], $quick);

        return DB::table('chatbot_replies')->insertGetId($more + ['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
            'sent_at' => $at, 'via' => 'forbeast', 'content' => json_encode([$item], JSON_UNESCAPED_UNICODE)]);
    }

    private function tap(string $payload, string $at = '2026-12-09 19:59:00', bool $quick = false, string $psid = '7001', string $page = '1001', string $mid = ''): void
    {
        $e = ['kind' => 'event', 'event_id' => crc32($payload . $at . $mid), 'page_id' => $page, 'psid' => $psid, 'mid' => $mid ?: 'm_tap_' . crc32($payload . $at),
            'timestamp' => \Carbon\Carbon::parse($at)->getTimestampMs(), 'is_echo' => false, 'attachments' => []];
        $e += $quick ? ['type' => 'message', 'text' => 'Opo', 'quick_reply_payload' => $payload] : ['type' => 'postback', 'postback' => ['title' => 'Opo', 'payload' => $payload]];
        $this->handleEvent(HandleGatewayEvent::fields($e));
    }

    private function clicked(int $id): ?string
    {
        return DB::table('chatbot_replies')->where('id', $id)->value('clicked_at');
    }

    public function test_S_366_F1_a_postback_marks_the_reply_that_offered_its_payload(): void
    {
        $id = $this->offered('2026-12-09 19:50:00', ['P1']);

        $this->tap('P1');

        $this->assertSame('2026-12-09 19:59:00', $this->clicked($id));
    }

    public function test_S_366_F2_a_quick_reply_tap_works_the_same_way(): void
    {
        $id = $this->offered('2026-12-09 19:50:00', [], ['Q1']);

        $this->tap('Q1', quick: true);

        $this->assertSame('2026-12-09 19:59:00', $this->clicked($id));
    }

    public function test_S_366_F3_a_later_reply_without_the_payload_and_other_customers_or_pages_are_not_touched(): void
    {
        $id = $this->offered('2026-12-09 19:50:00', ['P1']);
        $later = $this->offered('2026-12-09 19:55:00', ['P2']);
        $other = $this->offered('2026-12-09 19:50:00', ['P1'], [], ['psid' => 7002]);
        $otherPage = $this->offered('2026-12-09 19:50:00', ['P1'], [], ['page_id' => 1002]);

        $this->tap('P1');

        $this->assertSame(['2026-12-09 19:59:00', null, null, null], [$this->clicked($id), $this->clicked($later), $this->clicked($other), $this->clicked($otherPage)]);
    }

    public function test_S_366_F4_only_the_newest_reply_sent_before_the_tap_is_marked(): void
    {
        $older = $this->offered('2026-12-09 19:40:00', ['P1']);
        $newer = $this->offered('2026-12-09 19:50:00', ['P1']);

        $this->tap('P1');

        $this->assertSame([null, '2026-12-09 19:59:00'], [$this->clicked($older), $this->clicked($newer)]);
    }

    public function test_S_366_F5_a_second_tap_keeps_the_first_time(): void
    {
        $older = $this->offered('2026-12-09 19:40:00', ['P1']);
        $id = $this->offered('2026-12-09 19:50:00', ['P1']);

        $this->tap('P1', '2026-12-09 19:58:00');
        $this->tap('P1', '2026-12-09 19:59:00', mid: 'm_second');

        $this->assertSame([null, '2026-12-09 19:58:00'], [$this->clicked($older), $this->clicked($id)]);
    }

    public function test_S_366_F6_a_payload_no_reply_offered_sets_nothing_and_the_chat_is_stored_as_today(): void
    {
        $id = $this->offered('2026-12-09 19:50:00', ['P1']);
        // A button that was left out of the send (not offered) does not count either.
        $left = DB::table('chatbot_replies')->insertGetId(['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n3', 'kind' => 'send', 'status' => 'sent', 'sent_at' => '2026-12-09 19:51:00',
            'via' => 'botcake', 'content' => json_encode([['type' => 'text', 'text' => 'x', 'buttons' => [['title' => 'M', 'type' => 'postback', 'payload' => 'MENU']], 'left_out' => true]])]);

        $this->tap('MENU');

        $this->assertSame([null, null], [$this->clicked($id), $this->clicked($left)]);
        $this->assertSame(1, DB::table('botcake_chats')->where('message', 'Opo')->count());
    }

    public function test_S_366_F7_a_tap_before_sent_at_does_not_match_and_unusual_payloads_match_exactly(): void
    {
        $id = $this->offered('2026-12-09 19:50:00', ['P1']);
        $this->tap('P1', '2026-12-09 19:49:59');
        $this->assertNull($this->clicked($id));

        $long = str_repeat('Ñ', 1000);
        $json = '{"step":"pay","sku":"A-1"}';
        $a = $this->offered('2026-12-09 19:51:00', ['Bayad na po ñ'], [], ['psid' => 7003]);
        $b = $this->offered('2026-12-09 19:51:00', [$long], [], ['psid' => 7004]);
        $c = $this->offered('2026-12-09 19:51:00', [$json], [], ['psid' => 7005]);
        $this->tap('Bayad na po ñ', psid: '7003');
        $this->tap('BAYAD NA PO Ñ', psid: '7004');
        $this->tap($long, psid: '7004', mid: 'm_long');
        $this->tap($json, psid: '7005');

        $this->assertSame(['2026-12-09 19:59:00', '2026-12-09 19:59:00', '2026-12-09 19:59:00'], [$this->clicked($a), $this->clicked($b), $this->clicked($c)]);
    }

    public function test_S_366_F7b_a_payload_with_spaces_at_its_ends_matches_exactly_as_offered(): void
    {
        $spaced = $this->offered('2026-12-09 19:50:00', [' P1 ']);
        $plain = $this->offered('2026-12-09 19:50:00', ['P1'], [], ['psid' => 7002]);

        $this->tap(' P1 ');
        $this->tap(' P1 ', psid: '7002', mid: 'm_plain');

        $this->assertSame(['2026-12-09 19:59:00', null], [$this->clicked($spaced), $this->clicked($plain)]);
    }
}

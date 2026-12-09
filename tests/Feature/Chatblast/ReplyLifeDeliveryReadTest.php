<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\HandleGatewayEvent;
use App\Jobs\RunChatbotFlow;
use App\Services\Chatbot\ReplyLife;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Spec 366 S-366.E: delivered and seen are set once, from the gateway's delivery and read events. */
class ReplyLifeDeliveryReadTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    private const SECRET = 'gw-webhook-secret-366-e';

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        config(['services.chatbot.replies_enabled' => true, 'services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gw_test_key_366',
            'services.gateway.webhook_secret' => self::SECRET]);
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '1002');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    private static function ms(string $at): int
    {
        return \Carbon\Carbon::parse($at)->getTimestampMs();
    }

    private static function event(string $type, string $at, ?array $mids = null, string $psid = '7001', string $page = '1001'): array
    {
        return HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => crc32($type . $at . $psid), 'type' => $type, 'page_id' => $page, 'psid' => $psid,
            'watermark' => self::ms($at)] + ($mids !== null ? ['mids' => $mids] : []));
    }

    /** A reply sent at $at (app time). */
    private function reply(string $at, array $more = []): int
    {
        return DB::table('chatbot_replies')->insertGetId($more + ['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
            'sent_at' => $at, 'via' => 'forbeast', 'content' => json_encode([['type' => 'text', 'text' => 'Hi']])]);
    }

    private function col(int $id, string $c): ?string
    {
        return DB::table('chatbot_replies')->where('id', $id)->value($c);
    }

    public function test_S_366_E1_a_delivery_with_mids_sets_delivered_at_on_the_row_holding_them_only(): void
    {
        $a = $this->reply('2026-12-09 19:59:00', ['message_ids' => json_encode(['m_1'])]);
        $b = $this->reply('2026-12-09 19:58:00', ['message_ids' => json_encode(['m_0'])]);

        $this->handleEvent(self::event('delivery', '2026-12-09 19:59:30', ['m_1']));

        $this->assertSame('2026-12-09 19:59:30', $this->col($a, 'delivered_at'));
        $this->assertNull($this->col($b, 'delivered_at'));
        $this->assertSame(1, $this->counted('delivery'));
    }

    public function test_S_366_E2_a_watermark_delivery_marks_every_row_sent_at_or_before_it_without_delivered_at(): void
    {
        $a = $this->reply('2026-12-09 19:50:00');
        $b = $this->reply('2026-12-09 19:55:00', ['delivered_at' => '2026-12-09 19:55:05']);
        $c = $this->reply('2026-12-09 19:59:59');

        $this->handleEvent(self::event('delivery', '2026-12-09 19:56:00'));

        $this->assertSame(['2026-12-09 19:56:00', '2026-12-09 19:55:05', null], [$this->col($a, 'delivered_at'), $this->col($b, 'delivered_at'), $this->col($c, 'delivered_at')]);
    }

    public function test_S_366_E3_a_read_marks_the_replies_sent_before_its_watermark_botcake_ones_too(): void
    {
        $ids = [$this->reply('2026-12-09 19:50:00'), $this->reply('2026-12-09 19:51:00', ['via' => 'botcake']), $this->reply('2026-12-09 19:52:00')];
        $later = $this->reply('2026-12-09 19:58:00');

        $this->handleEvent(self::event('read', '2026-12-09 19:55:00'));

        foreach ($ids as $id) $this->assertSame('2026-12-09 19:55:00', $this->col($id, 'seen_at'));
        $this->assertNull($this->col($later, 'seen_at'));
        $this->assertSame(1, $this->counted('read'));
    }

    public function test_S_366_E4_a_later_read_keeps_earlier_times_and_the_same_event_twice_is_a_repeat(): void
    {
        $a = $this->reply('2026-12-09 19:50:00');
        $this->handleEvent(self::event('read', '2026-12-09 19:51:00'));
        $b = $this->reply('2026-12-09 19:52:00');

        $this->handleEvent(self::event('read', '2026-12-09 19:53:00'));
        $this->handleEvent(self::event('read', '2026-12-09 19:53:00'));

        $this->assertSame(['2026-12-09 19:51:00', '2026-12-09 19:53:00'], [$this->col($a, 'seen_at'), $this->col($b, 'seen_at')]);
        $this->assertSame(1, $this->counted('read_repeat'));
    }

    public function test_S_366_E5_a_read_for_one_customer_never_touches_another_or_another_page(): void
    {
        $mine = $this->reply('2026-12-09 19:50:00');
        $other = $this->reply('2026-12-09 19:50:00', ['psid' => 7002]);
        $otherPage = $this->reply('2026-12-09 19:50:00', ['page_id' => 1002]);

        $this->handleEvent(self::event('read', '2026-12-09 19:55:00'));

        $this->assertSame(['2026-12-09 19:55:00', null, null], [$this->col($mine, 'seen_at'), $this->col($other, 'seen_at'), $this->col($otherPage, 'seen_at')]);
    }

    public function test_S_366_E6_an_unknown_page_a_bad_body_or_a_customer_with_no_replies_changes_nothing(): void
    {
        $id = $this->reply('2026-12-09 19:50:00');

        $this->handleEvent(self::event('read', '2026-12-09 19:55:00', null, '7001', '9999'));
        $this->handleEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 6, 'type' => 'read', 'page_id' => '1001', 'psid' => '7001', 'watermark' => 'soon']));
        $this->handleEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 7, 'type' => 'delivery', 'page_id' => '1001', 'psid' => '7001', 'mids' => 'm_1']));
        $this->handleEvent(self::event('read', '2026-12-09 19:55:00', null, '7099'));

        $this->assertNull($this->col($id, 'seen_at'));
        $this->assertNull($this->col($id, 'delivered_at'));
        $this->assertSame([1, 1, 1, 1], [$this->counted('unknown_page'), $this->counted('read_bad'), $this->counted('delivery_bad'), $this->counted('read_unknown')]);
    }

    public function test_S_366_E6_a_signed_batch_of_delivery_and_read_events_is_accepted_and_a_bad_signature_is_refused(): void
    {
        $id = $this->reply('2026-12-09 19:50:00');
        $raw = json_encode(['kind' => 'batch', 'events' => [
            ['kind' => 'event', 'event_id' => 1, 'type' => 'delivery', 'page_id' => '1001', 'psid' => '7001', 'watermark' => self::ms('2026-12-09 19:51:00')],
            ['kind' => 'event', 'event_id' => 2, 'type' => 'read', 'page_id' => '1001', 'psid' => '7001', 'watermark' => self::ms('2026-12-09 19:52:00')],
        ]]);
        $post = fn (string $sig) => $this->call('POST', '/api/gateway/events', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . $sig, 'HTTP_X_GATEWAY_BATCH' => '1'], $raw);

        $post(hash_hmac('sha256', $raw, 'wrong'))->assertStatus(401);
        $post(hash_hmac('sha256', $raw, self::SECRET))->assertOk()->assertJson(['ok' => true, 'accepted' => 2]);
        foreach (Queue::pushed(HandleGatewayEvent::class) as $job) $this->handleEvent($job->event);

        $this->assertSame(['2026-12-09 19:51:00', '2026-12-09 19:52:00'], [$this->col($id, 'delivered_at'), $this->col($id, 'seen_at')]);
    }

    public function test_S_366_E7_a_millisecond_watermark_is_converted_and_one_equal_to_sent_at_is_included(): void
    {
        $id = $this->reply('2026-12-09 19:50:00');

        $this->handleEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 8, 'type' => 'read', 'page_id' => '1001', 'psid' => '7001',
            'watermark' => (string) (self::ms('2026-12-09 19:50:00') + 999)]));

        $this->assertSame('2026-12-09 19:50:00', $this->col($id, 'seen_at'));
    }

    public function test_S_366_E8_watermarks_never_wait_unmatched_mids_retry_on_the_chatbot_queue_and_a_failed_reply_keeps_its_status(): void
    {
        $failed = $this->reply('2026-12-09 19:50:00', ['status' => 'failed', 'error' => 'x']);
        // A gateway reply accepted before the watermark but sent after it is not seen yet.
        $late = $this->reply('2026-12-09 19:51:00', ['confirmed_at' => '2026-12-09 19:56:00', 'confirmed_status' => 'sent']);
        $this->handleEvent(self::event('read', '2026-12-09 19:55:00'));
        $this->assertSame([], Queue::pushed(HandleGatewayEvent::class)->all(), 'a watermark never waits');
        $this->assertSame(['failed', null, null], [$this->col($failed, 'status'), $this->col($failed, 'seen_at'), $this->col($late, 'seen_at')]);

        $this->handleEvent(self::event('delivery', '2026-12-09 19:55:00', ['m_none']));
        for ($i = 0; $i < 10 && count(Queue::pushed(HandleGatewayEvent::class)) > $i; $i++) $this->handleEvent(Queue::pushed(HandleGatewayEvent::class)->values()[$i]->event);

        $retries = Queue::pushed(HandleGatewayEvent::class)->values();
        $this->assertSame(HandleGatewayEvent::SEND_STATUS_RETRIES, $retries->map(fn ($j) => $j->delay)->all());
        $this->assertSame([RunChatbotFlow::QUEUE], $retries->map(fn ($j) => $j->queue)->unique()->values()->all());
        $this->assertSame(1, $this->counted('delivery_unknown'));
    }

    public function test_S_366_E9_the_watermark_update_reads_the_customer_index_and_touches_only_null_rows(): void
    {
        $sql = ReplyLife::watermarkQuery(1001, 7001, 'seen_at', now());
        $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $sql->toSql(), $sql->getBindings()))->pluck('detail')->implode(' | ');

        $this->assertStringContainsString('chatbot_replies_page_id_psid_sent_at_index', $plan);
        $this->assertStringContainsString('"seen_at" is null', $sql->toSql());
    }

    public function test_S_366_E10_echo_rows_get_delivered_and_seen_from_the_watermark(): void
    {
        $id = $this->reply('2026-12-09 19:50:00', ['kind' => 'echo', 'sender' => 'person', 'via' => null, 'echoed_at' => '2026-12-09 19:50:00']);

        $this->handleEvent(self::event('delivery', '2026-12-09 19:51:00'));
        $this->handleEvent(self::event('read', '2026-12-09 19:52:00'));

        $this->assertSame(['2026-12-09 19:51:00', '2026-12-09 19:52:00'], [$this->col($id, 'delivered_at'), $this->col($id, 'seen_at')]);
    }

    public function test_S_111_5_on_a_botcake_page_a_message_only_counts_and_delivery_and_read_are_applied(): void
    {
        app(PageSettings::class)->set('Page Dos', 'chatbot', 'provider', 'botcake');
        $id = $this->reply('2026-12-09 19:50:00', ['page_id' => 1002, 'via' => 'botcake']);

        $this->handleEvent(HandleGatewayEvent::fields(['kind' => 'event', 'event_id' => 9, 'type' => 'message', 'page_id' => '1002', 'psid' => '7001', 'mid' => 'm_in',
            'text' => 'Hi', 'attachments' => [], 'is_echo' => false]));
        $this->handleEvent(self::event('delivery', '2026-12-09 19:51:00', null, '7001', '1002'));
        $this->handleEvent(self::event('read', '2026-12-09 19:52:00', null, '7001', '1002'));

        $this->assertSame(1, $this->counted('botcake_page'));
        $this->assertSame(0, DB::table('botcake_chats')->count());
        $this->assertSame(['2026-12-09 19:51:00', '2026-12-09 19:52:00'], [$this->col($id, 'delivered_at'), $this->col($id, 'seen_at')]);
    }

    public function test_S_366_E7b_a_watermark_more_than_5_minutes_ahead_is_refused_and_one_within_is_applied(): void
    {
        $id = $this->reply('2026-12-09 19:50:00');

        $this->handleEvent(self::event('read', '2026-12-09 20:05:01'));
        $this->handleEvent(self::event('delivery', '2026-12-09 20:06:00', ['m_1']));
        $this->assertSame([null, null], [$this->col($id, 'seen_at'), $this->col($id, 'delivered_at')]);
        $this->assertSame([1, 1], [$this->counted('read_bad'), $this->counted('delivery_bad')]);

        $this->handleEvent(self::event('read', '2026-12-09 20:04:59'));
        $this->assertSame('2026-12-09 20:04:59', $this->col($id, 'seen_at'));
    }

    public function test_S_366_E9b_a_watermark_updates_by_id_after_reading_the_customer_index(): void
    {
        $a = $this->reply('2026-12-09 19:50:00');
        $b = $this->reply('2026-12-09 19:51:00');
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });

        $this->handleEvent(self::event('read', '2026-12-09 19:55:00'));

        $update = collect($sql)->first(fn ($s) => str_starts_with($s, 'update "chatbot_replies"'));
        $this->assertMatchesRegularExpression('/where "id" in \(\?, \?\) and "seen_at" is null$/', $update, 'no range in the UPDATE: no gap locks on the reply path');
        $this->assertSame(['2026-12-09 19:55:00', '2026-12-09 19:55:00'], [$this->col($a, 'seen_at'), $this->col($b, 'seen_at')]);
    }
}

<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotReply;
use App\Services\Chatbot\BotcakeOutbox;
use Illuminate\Support\Facades\Queue;

/** Spec 366 S-366.D: send_status keeps the message ids and the Meta error code; Botcake failures keep a known code. */
class ReplyLifeSendStatusTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        $this->page('Page Uno', '1001');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    public function test_S_366_D1_a_send_status_stores_every_message_id_and_confirms_as_before(): void
    {
        $id = $this->gatewayReply('likha-d1');

        $this->handleEvent(self::sendStatus('likha-d1', ['message_ids' => ['m_d1_1', 'm_d1_2'], 'sent_at' => '2026-12-09T12:00:05.000Z']));

        $r = $this->row($id);
        $this->assertSame(['m_d1_1', 'm_d1_2'], json_decode($r->message_ids, true));
        $this->assertSame('sent', $r->confirmed_status);
        $this->assertSame('2026-12-09 20:00:05', $r->confirmed_at);
        $this->assertNull($r->error_code);
        $this->assertSame(1, $this->counted('send_status'));
    }

    public function test_S_366_D2_a_failed_or_partial_send_status_stores_the_error_code_and_keeps_error_and_status(): void
    {
        $failed = $this->gatewayReply('likha-d2-f');
        $partial = $this->gatewayReply('likha-d2-p');

        $this->handleEvent(self::sendStatus('likha-d2-f', ['status' => 'failed', 'sent_count' => 0, 'error_code' => 551, 'error' => 'This person isn\'t available right now.']));
        $this->handleEvent(self::sendStatus('likha-d2-p', ['status' => 'partial', 'message_count' => 2, 'sent_count' => 1, 'error_code' => '10', 'error' => 'outside window']));

        $f = $this->row($failed);
        $this->assertSame(551, (int) $f->error_code);
        $this->assertSame('failed', $f->status);
        $this->assertSame('Forbeast could not send: "This person isn\'t available right now." (#551)', $f->error);
        $p = $this->row($partial);
        $this->assertSame(10, (int) $p->error_code);
        $this->assertSame('partial', $p->status);
        $this->assertSame('Forbeast sent 1 of 2: "outside window" (#10)', $p->error);
    }

    public static function noCode(): array
    {
        return [
            'sent, no code' => [['status' => 'sent']],
            'failed, a word' => [['status' => 'failed', 'sent_count' => 0, 'error_code' => 'abc']],
            'failed, too big' => [['status' => 'failed', 'sent_count' => 0, 'error_code' => '99999999999']],
            'failed, zero' => [['status' => 'failed', 'sent_count' => 0, 'error_code' => 0]],
            'failed, negative' => [['status' => 'failed', 'sent_count' => 0, 'error_code' => -5]],
        ];
    }

    /** @dataProvider noCode */
    public function test_S_366_D3_no_code_or_a_bad_code_leaves_error_code_null_and_the_reply_is_still_confirmed(array $send): void
    {
        $id = $this->gatewayReply('likha-d3');

        $this->handleEvent(self::sendStatus('likha-d3', $send));

        $r = $this->row($id);
        $this->assertNull($r->error_code);
        $this->assertSame($send['status'], $r->confirmed_status);
    }

    public function test_S_366_D4_a_repeated_or_batched_send_status_leaves_ids_and_code_unchanged(): void
    {
        $id = $this->gatewayReply('likha-d4');
        $this->handleEvent(self::sendStatus('likha-d4', ['status' => 'failed', 'sent_count' => 0, 'error_code' => 551, 'message_ids' => ['m_first']]));

        $this->handleEvent(self::sendStatus('likha-d4', ['status' => 'failed', 'sent_count' => 0, 'error_code' => 10, 'message_ids' => ['m_second']]));
        $this->handleEvent(self::sendStatus('likha-d4', ['status' => 'sent', 'message_ids' => ['m_third']]));

        $r = $this->row($id);
        $this->assertSame(['m_first'], json_decode($r->message_ids, true));
        $this->assertSame(551, (int) $r->error_code);
        $this->assertSame(2, $this->counted('send_status_repeat'));
    }

    public function test_S_366_D5_message_ids_are_cleaned_and_capped_at_20_strings_of_at_most_191_characters(): void
    {
        $id = $this->gatewayReply('likha-d5');
        $ids = [12345, ['m_nested'], null, '', '  m_trim  ', str_repeat('x', 192), str_repeat('y', 191)];
        for ($i = 1; $i <= 25; $i++) $ids[] = 'm_' . $i;

        $this->handleEvent(self::sendStatus('likha-d5', ['message_ids' => $ids]));

        $expected = array_merge(['m_trim', str_repeat('y', 191)], array_map(fn ($i) => 'm_' . $i, range(1, 18)));
        $this->assertSame($expected, json_decode($this->row($id)->message_ids, true));
    }

    public function test_S_366_D6_a_botcake_failure_with_a_known_meta_code_stores_it_and_an_unknown_one_gives_null(): void
    {
        $content = [['type' => 'text', 'text' => 'Hi']];
        BotcakeOutbox::record(1001, 7001, null, 1, 'n1', 'send', $content, 'failed', 'Botcake could not send: "This person isn\'t available right now." (#551)', 400, null, null, 'botcake');
        BotcakeOutbox::record(1001, 7002, null, 1, 'n1', 'send', $content, 'failed', 'Botcake answered 400', 400, '{"success":false,"error":{"code":10,"message":"outside the window"}}', null, 'botcake');
        BotcakeOutbox::record(1001, 7003, null, 1, 'n1', 'send', $content, 'failed', 'Botcake answered 500 (HTTP 500)', 500, '{"message":"server error"}', null, 'botcake');
        BotcakeOutbox::record(1001, 7004, null, 1, 'n1', 'send', $content, 'sent', null, 200, null, null, 'botcake');

        $codes = ChatbotReply::orderBy('psid')->pluck('error_code', 'psid')->map(fn ($c) => $c === null ? null : (int) $c)->all();
        $this->assertSame([7001 => 551, 7002 => 10, 7003 => null, 7004 => null], $codes);
    }
}

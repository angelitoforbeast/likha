<?php

namespace Tests\Feature\Bookings447;

use App\Models\Appointment;
use App\Models\AppointmentHistory;
use App\Models\ChatbotFlow;
use App\Services\Bookings\Bookings;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Support\Company;

require_once __DIR__ . '/Reply447TestCase.php';

/**
 * Spec 447 stories 7 and 8 and the threat model: a cancel from Messenger keeps the reason "Cancelled by customer in
 * Messenger", stops the reminder (off, no reminder time) and writes history; View conversation opens the booking's chat;
 * a payload's booking ID is acted on only when it is a booking of that chat's page, company and customer; the chatbot
 * runner hands a reminder reply to the handler and does not run the flow for it.
 */
class CancelAndOwnership447Test extends Reply447TestCase
{
    private function reminded(string $psid = '7001', string $staff = 'Sofia Reyes'): Appointment
    {
        $a = $this->messenger('2026-12-17', '2:00 PM', $psid, 'Isabel Mendoza', null, $staff);
        $this->at('2026-12-16 14:05:00');
        $this->remind();

        return $this->a($a->id);
    }

    public function test_447_7_a_cancel_from_messenger_keeps_the_reason_stops_the_reminder_and_writes_history(): void
    {
        $a = $this->messenger('2026-12-18', '2:00 PM');
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '1h'])->assertOk();
        $b = $this->reminded('7002');
        // Tap Cancel on the reminder (b), and type "cancel" for the other (a) is not a reply (no reminder sent yet).
        $this->assertFalse($this->say('cancel', '7001'));
        $this->assertTrue($this->tap('BKR:' . $b->id . ':cancel', '7002', 'Cancel'));
        $row = $this->a($b->id);
        $this->assertSame(['cancelled', 'Cancelled by customer in Messenger', null, 'off', null], [$row->status, $row->cancel_reason, $row->slot_hold, $row->reminder_status, $row->reminder_at]);
        $h = AppointmentHistory::query()->where('appointment_id', $b->id)->where('action', 'cancel')->first();
        $this->assertSame('Messenger', $h->by_label);
        $this->assertSame([null, 'Cancelled by customer in Messenger'], $h->changes['cancel_reason']);
        $this->assertStringContainsString('Na-cancel na po', $this->last()['text']);
        $this->assertNull($this->field($b->id, 'reply_status'));
        $this->assertContains('14:00', $this->open('2026-12-17', $this->reyes->id), 'the time is free');

        // The flow's Booking: change (cancel) of a Messenger chat keeps the same reason and stops the reminder too.
        $row = Company::as('likha', fn () => app(Bookings::class)->cancelFromMessenger($this->a($a->id), ''));
        $this->assertSame(['cancelled', 'Cancelled by customer in Messenger', 'off', null], [$row->status, $row->cancel_reason, $row->reminder_status, $row->reminder_at]);

        // A second tap on the old reminder: nothing to cancel, a plain answer.
        $this->assertTrue($this->tap('BKR:' . $b->id . ':cancel', '7002'));
        $this->assertStringContainsString('hindi na po aktibo', $this->last()['text']);
        $this->assertSame(1, AppointmentHistory::query()->where('appointment_id', $b->id)->where('action', 'cancel')->count());
    }

    public function test_447_8_view_conversation_opens_the_booking_chat_in_the_inbox(): void
    {
        $a = $this->reminded();
        $card = $this->card($a->id, '2026-12-17');
        $this->assertSame('/chatbot/inbox?page_id=5001&psid=7001', $card['conversation_url']);
        $this->assertSame(['7001', '5001'], [$this->sent[0]['psid'], $this->sent[0]['page_id']], 'the reminder went to that same chat');
        $walk = $this->create(['time' => '16:00', 'staff' => $this->lim->id])->assertCreated()->json('booking');
        $this->assertNull($walk['conversation_url'], 'no chat, no link');
    }

    public function test_447_a_payload_id_is_acted_on_only_for_its_own_page_company_and_customer(): void
    {
        $a = $this->reminded('7001');
        $other = $this->messenger('2026-12-18', '9:00 AM', '7002', 'Ben Cruz');
        // Another page of the company (its own Facebook id) and another company's page.
        $this->fbPage('Sun Dental', '5002', 'likha');
        $this->fbPage('Kape Shop', '6001', 'incepxion');

        $this->assertTrue($this->tap('BKR:' . $other->id . ':cancel', '7001'), 'another customer\'s booking: handled, nothing done');
        $this->assertTrue($this->reply($this->chat('Cancel', 'BKR:' . $a->id . ':cancel', '7001', '5002', 'Sun Dental')), 'the same customer id on another page');
        $this->assertTrue($this->reply($this->chat('Cancel', 'BKR:' . $a->id . ':cancel', '7001', '6001', 'Kape Shop'), 'incepxion'), 'another company');
        $this->assertTrue($this->tap('BKR:' . $a->id . ':nuke', '7001'), 'a broken payload');
        $this->assertTrue($this->tap('BKR:x:yes', '7001'));
        foreach ([$a, $other] as $b) $this->assertNotSame('cancelled', $this->a($b->id)->status);
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'));
        $this->assertStringContainsString('hindi na po aktibo', $this->last()['text']);
        $this->assertStringNotContainsString('Ben', implode(' ', array_column($this->sent, 'text')), 'nothing of the other booking is told');

        // A tap of the flow's own buttons is not the handler's.
        $this->assertFalse($this->tap('ORDER_NOW', '7001'));
    }

    public function test_447_the_runner_gives_a_reminder_reply_to_the_handler_and_runs_the_flow_for_anything_else(): void
    {
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ]]);
        $a = $this->reminded();
        $flow = ChatbotFlow::create(['name' => 'Main', 'published_at' => now(), 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'set', 'config' => ['ops' => [['op' => 'set', 'field' => 'flow ran', 'value' => '{{last_input}}']]]]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        app(ChatbotPage::class)->link(self::PAGE, $flow);
        $fields = fn () => new CustomerFields(5001, 7001);

        $tap = $this->chat('Confirm', 'BKR:' . $a->id . ':yes');
        $this->assertSame('done', app(ChatbotRunner::class)->handle($tap->id));
        $this->assertSame('reconfirmed', $this->field($a->id, 'reply_status'));
        $this->assertNull($fields()->get('flow ran'), 'the flow did not run the reply');

        $hello = $this->chat('Hello po');
        $this->assertSame('done', app(ChatbotRunner::class)->handle($hello->id));
        $this->assertSame('Hello po', $fields()->get('flow ran'), 'anything else runs the flow as before');

        // A paused bot: the handler does not act either (a person answers the chat).
        $b = $this->reminded('7002', 'Carlo Lim');
        (new CustomerFields(5001, 7002))->set(CustomerFields::BOT_PAUSED, '1');
        $this->assertSame('done', app(ChatbotRunner::class)->handle($this->chat('Confirm', 'BKR:' . $b->id . ':yes', '7002')->id));
        $this->assertSame('awaiting_reply', $this->field($b->id, 'reply_status'));
    }
}

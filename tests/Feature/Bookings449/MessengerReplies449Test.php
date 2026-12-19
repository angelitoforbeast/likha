<?php

namespace Tests\Feature\Bookings449;

use App\Models\Appointment;
use App\Models\AppointmentHistory;
use App\Models\ChatbotFlow;
use App\Services\Bookings\BookingReplies;
use App\Services\Bookings\Bookings;
use App\Services\Bookings\BookingSettings;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Bookings447\Reply447TestCase;

require_once __DIR__ . '/../Bookings447/Reply447TestCase.php';

/**
 * Spec 449 fixes 1, 2, 6, 8 and 9 (the reminder replies in Messenger): typed text never cancels at once; a typed reply
 * is taken only while the reminder (or our question) is the last message sent to the chat, within 48 hours; a repeated
 * tap on a time after a move changes nothing; the question names the replies on routes without buttons; a Messenger
 * cancel's reason always starts with "Cancelled by customer in Messenger".
 */
class MessengerReplies449Test extends Reply447TestCase
{
    /** Thursday $time with $staff; its reminder was sent on Wednesday five minutes past that time, which is now. */
    private function reminded(string $psid = '7001', string $staff = 'Sofia Reyes', string $name = 'Isabel Mendoza', string $time = '2:00 PM'): Appointment
    {
        $a = $this->messenger('2026-12-17', $time, $psid, $name, null, $staff);
        $this->at('2026-12-16 ' . date('H:i', strtotime($time) + 300) . ':00');
        $this->remind();

        return $this->a($a->id);
    }

    /** A message our bot (the flow, a sequence) or staff in the Inbox sent to the chat now: a chatbot_replies row. */
    private function outbound(string $kind = 'send', string $psid = '7001', array $extra = []): void
    {
        DB::table('chatbot_replies')->insert(['page_id' => 5001, 'psid' => (int) $psid, 'kind' => $kind, 'status' => 'sent',
            'content' => json_encode([['type' => 'text', 'text' => 'May iba pa po ba?']]), 'sent_at' => now()->format('Y-m-d H:i:s')] + $extra);
    }

    private function lifeColumns(): void
    {
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
            'database/migrations/2026_12_09_366000_add_life_to_chatbot_replies.php',
        ]]);
    }

    // ---- fix 1 (blocker): typed text never cancels at once ----

    public function test_449_1_no_typed_word_cancels_hindi_na_po_after_a_fresh_bookings_reminder_goes_to_the_flow(): void
    {
        foreach (['hindi na po', 'Di na po', 'hindi na', 'hindi makakapunta', 'Hindi na makakapunta po', 'di ako makakapunta'] as $t) {
            $this->assertNull(BookingReplies::intent($t), '"' . $t . '" is not a reminder reply');
        }
        // The loop flow's scenario: a booking for tomorrow 9:00 AM gets its reminder at once; "hindi na po" answers the
        // flow's "May iba pa po ba?", never the reminder.
        $a = $this->messenger('2026-12-16', '9:00 AM');
        $this->remind();
        $this->assertSame('sent', $this->a($a->id)->reminder_status);
        $this->assertFalse($this->say('hindi na po'));
        $row = $this->a($a->id);
        $this->assertSame(['pending', 1, 'awaiting_reply'], [$row->status, $row->slot_hold, $this->field($a->id, 'reply_status')]);
    }

    public function test_449_1_a_typed_cancel_only_asks_and_an_exact_cancel_to_that_question_cancels(): void
    {
        $a = $this->reminded();
        $sends = count($this->sent);
        $this->assertTrue($this->say('i-cancel po'));
        $row = $this->a($a->id);
        $this->assertSame(['pending', 1], [$row->status, $row->slot_hold], 'asked, not cancelled');
        $this->assertCount($sends + 1, $this->sent);
        $this->assertSame('I-cancel po ba ang appointment niyo sa Thursday, Dec 17, 2:00 PM? I-tap po ang Cancel o i-reply ang CANCEL', $this->last()['text']);
        $this->assertSame([['title' => 'Cancel', 'payload' => 'BKR:' . $a->id . ':cancel']], $this->lastQuick());

        $this->at('2026-12-16 14:06:00');
        $this->assertTrue($this->say('CANCEL'));
        $row = $this->a($a->id);
        $this->assertSame(['cancelled', null], [$row->status, $row->slot_hold]);
        $this->assertStringStartsWith(Bookings::CANCELLED_IN_MESSENGER, (string) $row->cancel_reason);
        $this->assertStringContainsString('Na-cancel na po', $this->last()['text']);
    }

    public function test_449_1_after_the_question_only_an_exact_cancel_right_after_it_cancels(): void
    {
        $a = $this->reminded();
        $this->assertTrue($this->say('cancel'));
        $this->assertFalse($this->say('oo'), 'a yes to "I-cancel po ba?" is neither a confirm nor a cancel: the flow answers it');
        $this->assertFalse($this->say('CANCEL'), 'not right after the question any more');
        $this->assertSame(['pending', 'awaiting_reply'], [$this->a($a->id)->status, $this->field($a->id, 'reply_status')]);

        $b = $this->reminded('7002', 'Carlo Lim', 'Ben Cruz');
        $this->assertTrue($this->say('pa-cancel po', '7002'));
        $this->assertFalse($this->say('cancel na po', '7002'), 'not an exact CANCEL: nothing is cancelled');
        $this->assertSame('pending', $this->a($b->id)->status);
        // The Cancel tap still cancels at once.
        $this->assertTrue($this->tap('BKR:' . $b->id . ':cancel', '7002', 'Cancel'));
        $this->assertSame('cancelled', $this->a($b->id)->status);
    }

    public function test_449_1_two_waiting_bookings_ask_which_and_the_pick_asks_the_cancel_question(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM', '7001', 'Isabel Mendoza');
        $b = $this->messenger('2026-12-17', '3:00 PM', '7001', 'Lola Mendoza', 'Isabel Mendoza', 'Carlo Lim');
        $this->at('2026-12-16 15:05:00');
        $this->remind();
        $this->assertTrue($this->say('cancel'));
        $this->assertSame(['BKR:' . $a->id . ':ask', 'BKR:' . $b->id . ':ask'], array_column($this->lastQuick(), 'payload'));
        $this->assertTrue($this->tap('BKR:' . $b->id . ':ask'));
        $this->assertStringStartsWith('I-cancel po ba ang appointment niyo sa Thursday, Dec 17, 3:00 PM?', $this->last()['text']);
        foreach ([$a, $b] as $x) $this->assertSame('pending', $this->a($x->id)->status);
    }

    // ---- fix 2: typed replies only while the reminder is the last message sent, within 48 hours ----

    public function test_449_2_a_typed_reply_after_a_flow_message_goes_to_the_flow_and_a_tap_is_still_handled(): void
    {
        $a = $this->reminded();
        $this->at('2026-12-16 14:06:00');
        $this->outbound(); // the flow asked its next question after the reminder
        $this->at('2026-12-16 14:07:00');
        $this->assertFalse($this->say('oo'));
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'));

        $this->assertTrue($this->tap('BKR:' . $a->id . ':yes', '7001', 'Confirm'));
        $this->assertSame('reconfirmed', $this->field($a->id, 'reply_status'));
    }

    public function test_449_2_staff_and_other_apps_count_as_outbound_and_our_own_reminder_echo_does_not(): void
    {
        $this->lifeColumns();
        $a = $this->reminded();
        $this->at('2026-12-16 14:05:10');
        $this->outbound('echo', '7001', ['sender' => 'forbeast', 'echoed_at' => now()->format('Y-m-d H:i:s')]); // the reminder's own echo
        $this->outbound('sheet'); // a sheet row is no message
        $this->at('2026-12-16 14:06:00');
        $this->assertTrue($this->say('oo po'));
        $this->assertSame('reconfirmed', $this->field($a->id, 'reply_status'));

        $b = $this->reminded('7002', 'Carlo Lim', 'Ben Cruz');
        $this->at('2026-12-16 14:06:00');
        $this->outbound('echo', '7002', ['sender' => 'person', 'echoed_at' => now()->format('Y-m-d H:i:s')]); // staff in the Page Inbox
        $this->assertFalse($this->say('yes', '7002'));

        $c = $this->reminded('7003', 'Sofia Reyes', 'Mia Reyes', '3:00 PM');
        $this->at('2026-12-16 15:06:00');
        $this->outbound('manual', '7003'); // staff in our Inbox
        $this->assertFalse($this->say('yes', '7003'));
        foreach ([$b, $c] as $x) $this->assertSame('awaiting_reply', $this->field($x->id, 'reply_status'));
    }

    public function test_449_2_a_typed_reply_more_than_48_hours_after_the_reminder_goes_to_the_flow(): void
    {
        // Monday Dec 21 2:00 PM, both reminded with a custom time on Wednesday Dec 16 2:00 PM.
        $a = $this->messenger('2026-12-21', '2:00 PM', '7001');
        $b = $this->messenger('2026-12-21', '2:00 PM', '7002', 'Ben Cruz', null, 'Carlo Lim');
        foreach ([$a, $b] as $x) $this->change($x->id, ['action' => 'reminder', 'reminder_preset' => 'custom', 'reminder_at' => '2026-12-16 14:00'])->assertOk();
        $this->at('2026-12-16 14:00:30');
        $this->remind();
        foreach ([$a, $b] as $x) $this->assertSame('sent', $this->a($x->id)->reminder_status);

        $this->at('2026-12-18 14:30:30'); // 48.5 hours later
        $this->assertFalse($this->say('oo', '7001'));
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'));
        $this->at('2026-12-18 13:30:30'); // 47.5 hours
        $this->assertTrue($this->say('oo', '7002'), 'within 48 hours');
        $this->assertSame('reconfirmed', $this->field($b->id, 'reply_status'));
    }

    public function test_449_2_the_runner_runs_the_flow_for_oo_to_the_flows_next_question(): void
    {
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
        ]]);
        $this->lifeColumns();
        $a = $this->reminded();
        $flow = ChatbotFlow::create(['name' => 'Main', 'published_at' => now(), 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'set', 'config' => ['ops' => [['op' => 'set', 'field' => 'flow ran', 'value' => '{{last_input}}']]]]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        app(ChatbotPage::class)->link(self::PAGE, $flow);
        $this->at('2026-12-16 14:06:00');
        $this->outbound();
        $this->at('2026-12-16 14:07:00');
        $this->assertSame('done', app(ChatbotRunner::class)->handle($this->chat('oo')->id));
        $this->assertSame('oo', (new CustomerFields(5001, 7001))->get('flow ran'), 'the flow answered it');
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'), 'not "Confirmed na po"');
    }

    // ---- fix 6: a repeated tap on a time after a move ----

    public function test_449_6_a_repeated_time_tap_after_a_move_answers_nailipat_na_po_and_changes_nothing(): void
    {
        $a = $this->reminded();
        $this->tap('BKR:' . $a->id . ':resched');
        $this->assertTrue($this->tap('BKR:' . $a->id . ':move:202612180900'));
        $this->assertSame('2026-12-18 09:00', $this->a($a->id)->starts_at->format('Y-m-d H:i'));

        foreach (['202612180900', '202612181300'] as $again) {
            $this->assertTrue($this->tap('BKR:' . $a->id . ':move:' . $again));
            $this->assertStringStartsWith('Nailipat na po!', $this->last()['text']);
            $this->assertStringContainsString('Friday, Dec 18, 9:00 AM', $this->last()['text']);
            $this->assertSame([], $this->lastQuick(), 'no new times offered');
        }
        $row = $this->a($a->id);
        $this->assertSame('2026-12-18 09:00', $row->starts_at->format('Y-m-d H:i'));
        $this->assertNull($this->field($a->id, 'reply_status'), 'no new reschedule request');
        $this->assertNull($this->field($a->id, 'reschedule_offers'));
        $this->assertSame(1, AppointmentHistory::query()->where('appointment_id', $a->id)->where('action', 'reschedule')->count());

        // Also once the new time's reminder awaits its reply.
        $this->at('2026-12-17 09:00:30');
        $this->remind();
        $this->assertTrue($this->tap('BKR:' . $a->id . ':move:202612180900'));
        $this->assertStringStartsWith('Nailipat na po!', $this->last()['text']);
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'));
    }

    // ---- fix 8: the question on routes without buttons ----

    public function test_449_8_without_buttons_the_reminder_says_reply_yes_reschedule_or_cancel(): void
    {
        $this->reminded(); // Luna Dental answers through Botcake here: no buttons
        $text = $this->sent[0]['text'];
        $this->assertStringContainsString('I-reply po ang YES para i-confirm, RESCHEDULE para palitan ang oras, o CANCEL para i-cancel', $text);
        $this->assertStringNotContainsString('I-tap', $text);
    }

    public function test_449_8_with_buttons_the_reminder_still_says_tap(): void
    {
        Company::as('likha', fn () => app(PageSettings::class)->set(self::PAGE, 'chatbot', 'provider', 'gateway', false, null, true));
        $route = Company::as('likha', fn () => \App\Services\Chatbot\Gateways::sendRoute(self::PAGE));
        $this->assertNotNull($route, 'the page answers through a gateway');
        config(['services.gateway.buttons' => $route]); // that gateway's route sends buttons
        $this->reminded();
        $text = $this->sent[0]['text'];
        $this->assertStringContainsString(BookingSettings::DEFAULTS['reminder_ask_text'], $text);
        $this->assertStringContainsString('I-tap po', $text);
    }

    // ---- fix 9: a Messenger cancel's reason ----

    public function test_449_9_a_messenger_cancel_reason_starts_with_cancelled_by_customer_in_messenger(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $b = $this->messenger('2026-12-17', '3:00 PM', '7002', 'Ben Cruz');
        $one = Company::as('likha', fn () => app(Bookings::class)->cancelFromMessenger($this->a($a->id), 'Sick'));
        $this->assertSame('Cancelled by customer in Messenger – Sick', $one->cancel_reason);
        $two = Company::as('likha', fn () => app(Bookings::class)->cancelFromMessenger($this->a($b->id)));
        $this->assertSame('Cancelled by customer in Messenger', $two->cancel_reason);
        $h = AppointmentHistory::query()->where('appointment_id', $a->id)->where('action', 'cancel')->first();
        $this->assertSame([null, 'Cancelled by customer in Messenger – Sick'], $h->changes['cancel_reason']);
    }
}

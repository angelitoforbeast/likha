<?php

namespace Tests\Feature\Bookings447;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Services\Bookings\Bookings;
use App\Services\Chatbot\MessagingProvider;
use App\Support\Company;

require_once __DIR__ . '/Reply447TestCase.php';

/**
 * Spec 447 stories 3 and 5: the reminder asks the customer to confirm (Taglish, po) with quick replies that carry the
 * booking ID; once sent, reply_status = awaiting_reply; a yes (tap, or typed as the first message after the reminder)
 * sets reconfirmed, keeps the slot and never changes the visit status. reply_status is an appointment_fields row with
 * one of three values (the contract with spec 446).
 */
class ConfirmAttendance447Test extends Reply447TestCase
{
    /** A pending Messenger booking on Thursday 2:00 PM whose reminder was sent on Wednesday 2:00 PM. */
    private function reminded(string $psid = '7001', string $name = 'Isabel Mendoza', string $time = '2:00 PM'): Appointment
    {
        $a = $this->messenger('2026-12-17', $time, $psid, $name);
        $this->at('2026-12-16 ' . date('H:i', strtotime($time)) . ':05');
        $this->remind();

        return $this->a($a->id);
    }

    public function test_447_3_the_reminder_asks_to_confirm_in_taglish_with_quick_replies_and_then_awaits_the_reply(): void
    {
        $a = $this->reminded();
        $this->assertCount(1, $this->sent);
        $text = $this->sent[0]['text'];
        $this->assertStringContainsString('Paalala lang po', $text);
        $this->assertStringContainsString('Makakapunta po ba kayo?', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(ka|mo)\b/u', $text, 'po, never ka or mo');
        $this->assertSame(['Confirm', 'Reschedule', 'Cancel'], array_column($this->quick[0], 'title'));
        $this->assertSame(['BKR:' . $a->id . ':yes', 'BKR:' . $a->id . ':resched', 'BKR:' . $a->id . ':cancel'], $this->payloads(0));
        $this->assertSame(MessagingProvider::UPDATE, $this->types[0]);
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'));
        $r = $this->card($a->id, '2026-12-17')['reminder'];
        $this->assertSame(['sent', 'awaiting_reply', 'Awaiting reply'], [$r['status'], $r['reply_status'], $r['reply_label']]);
    }

    public function test_447_3_a_confirm_tap_reconfirms_keeps_the_slot_and_leaves_the_visit_status(): void
    {
        $a = $this->reminded();
        $this->assertTrue($this->tap('BKR:' . $a->id . ':yes', '7001', 'Confirm'));
        $row = $this->a($a->id);
        $this->assertSame(['reconfirmed', 'pending', 1], [$this->field($a->id, 'reply_status'), $row->status, $row->slot_hold], 'the reply is not the visit status');
        $reply = $this->last();
        $this->assertSame(['7001', '5001'], [$reply['psid'], $reply['page_id']]);
        $this->assertStringContainsString('Salamat po', $reply['text']);
        $this->assertSame(MessagingProvider::RESPONSE, $this->types[array_key_last($this->sent)], 'an answer to the customer\'s message');
        $hist = collect($this->card($a->id, '2026-12-17')['history'])->firstWhere('action', 'reply');
        $this->assertSame(['Messenger reply', 'Messenger'], [$hist['action_label'], $hist['by']]);
        $this->assertSame([['field' => 'reply_status', 'label' => 'Reply', 'from' => 'Awaiting reply', 'to' => 'Reconfirmed']], $hist['changes']);
        $this->assertSame('Reconfirmed', $this->card($a->id, '2026-12-17')['reminder']['reply_label']);
    }

    public function test_447_3_a_typed_yes_is_matched_only_as_the_first_message_after_the_reminder(): void
    {
        $a = $this->reminded();
        $this->assertTrue($this->say('Opo, confirm po!'));
        $this->assertSame('reconfirmed', $this->field($a->id, 'reply_status'));

        $b = $this->reminded('7002', 'Ben Cruz', '3:00 PM');
        $this->assertFalse($this->say('Magkano po ang cleaning?', '7002'), 'not a reply word: the flow answers it');
        $this->assertFalse($this->say('yes', '7002'), 'not the first message after the reminder: the flow answers it');
        $this->assertSame('awaiting_reply', $this->field($b->id, 'reply_status'));

        $c = $this->messenger('2026-12-18', '9:00 AM', '7003', 'Mia Reyes');
        $this->assertFalse($this->say('yes', '7003'), 'no reminder sent: nothing to reply to');
        $this->assertNull($this->field($c->id, 'reply_status'));
    }

    public function test_447_3_a_confirmed_booking_keeps_its_slot_with_no_reply(): void
    {
        $this->settings(['pending_hold_hours' => 24, 'auto_confirm' => true]);
        $a = $this->reminded();
        $this->assertSame('confirmed', $a->status);
        $this->at('2026-12-17 13:55:00');
        $this->remind();
        $row = $this->a($a->id);
        $this->assertSame(['confirmed', 1, 'awaiting_reply'], [$row->status, $row->slot_hold, $this->field($a->id, 'reply_status')]);
    }

    public function test_447_3_a_reconfirmed_pending_booking_keeps_its_slot_past_its_pending_hold(): void
    {
        $this->settings(['pending_hold_hours' => 30]);
        $a = $this->reminded();
        $this->assertNotNull($a->hold_until);
        $this->assertTrue($this->tap('BKR:' . $a->id . ':yes'));
        $this->at('2026-12-16 18:00:00'); // past the 30-hour hold of a booking made Tuesday 10:00
        $this->remind();
        $row = $this->a($a->id);
        $this->assertSame(['pending', 1], [$row->status, $row->slot_hold], 'the slot stays held');
    }

    public function test_447_5_reply_status_is_an_appointment_fields_row_with_three_values(): void
    {
        $this->assertSame(['awaiting_reply', 'reconfirmed', 'reschedule_requested'], array_keys(Appointment::REPLY_STATUSES));
        $this->assertContains('reply_status', Appointment::SYSTEM_FIELDS);
        $this->assertContains('reminder_preset', Appointment::SYSTEM_FIELDS);
        $a = $this->reminded();
        $this->assertSame(1, AppointmentField::query()->where('appointment_id', $a->id)->where('key', 'reply_status')->where('value', 'awaiting_reply')->count());
        $this->tap('BKR:' . $a->id . ':resched');
        $this->assertSame('reschedule_requested', $this->field($a->id, 'reply_status'));
        $this->tap('BKR:' . $a->id . ':yes');
        $this->assertSame('reconfirmed', $this->field($a->id, 'reply_status'));
        $values = AppointmentField::query()->where('key', 'reply_status')->distinct()->pluck('value')->all();
        $this->assertSame([], array_diff($values, array_keys(Appointment::REPLY_STATUSES)), 'no other names');
        // Not a custom field of the card.
        $this->assertNotContains('reply_status', array_column($this->card($a->id, '2026-12-17')['fields'], 'key'));
        // The visit status control still sets the visit status only.
        Company::as('likha', fn () => app(Bookings::class)->setStatus($this->a($a->id), 'confirm'));
        $this->assertSame('reconfirmed', $this->field($a->id, 'reply_status'));
    }
}

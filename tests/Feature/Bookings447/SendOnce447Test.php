<?php

namespace Tests\Feature\Bookings447;

use App\Services\Bookings\Bookings;
use App\Support\Company;

require_once __DIR__ . '/Reply447TestCase.php';

/**
 * Spec 447 story 2: a reminder is sent at most once per booking time (418's reminded_starts), to the booking's own chat;
 * a picked due time that has already passed is skipped with "Time already passed"; a moved booking gets its due time
 * again and never a reminder for the old time.
 */
class SendOnce447Test extends Reply447TestCase
{
    public function test_447_handoff_6_two_hours_before_is_sent_once_to_the_right_contact_and_a_past_time_is_skipped_with_the_reason(): void
    {
        $this->settings(['min_notice_min' => 0]);
        $ana = $this->messenger('2026-12-16', '2:00 PM', '7001', 'Lorna Santos', 'Ana Santos');
        $other = $this->messenger('2026-12-16', '2:00 PM', '7002', 'Ben Cruz', 'Ben Cruz', 'Carlo Lim');
        $soon = $this->messenger('2026-12-15', '11:00 AM', '7003', 'Mia Reyes');
        foreach ([$ana, $other, $soon] as $a) $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '2h'])->assertOk();

        // 11:00 today, 2 hours before = 9:00, already passed: skipped, with the reason on the card.
        $r = $this->card($soon->id, '2026-12-15')['reminder'];
        $this->assertSame(['skipped', 'Skipped', 'Time already passed', '2026-12-15 09:00'], [$r['status'], $r['status_label'], $r['reason'], $r['at']]);

        $this->at('2026-12-16 11:59:00');
        $this->remind();
        $this->assertSame([], $this->sent, 'not due yet');
        $this->at('2026-12-16 12:00:30');
        $this->remind();
        $this->remind();
        $this->at('2026-12-16 13:30:00');
        $this->remind();
        $this->assertSame(['7001', '7002'], array_column($this->sent, 'psid'), 'once each, to its own chat; never the skipped one');
        $this->assertSame(['5001', '5001'], array_column($this->sent, 'page_id'));
        $this->assertStringContainsString('Lorna Santos', $this->sent[0]['text']);
        $this->assertSame('sent', $this->a($ana->id)->reminder_status);
        $this->assertSame(['2026-12-16 14:00'], $this->a($ana->id)->remindedStarts());
        $this->assertSame('skipped', $this->a($soon->id)->reminder_status);
    }

    public function test_447_handoff_4_a_moved_booking_gets_its_reminder_again_and_never_one_for_the_old_time(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '1h'])->assertOk();
        $this->at('2026-12-17 13:00:10');
        $this->remind();
        $this->assertCount(1, $this->sent);

        // Moved to another month: the same booking ID, one reminder for the new time, none again for the old one.
        $moved = Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $this->a($a->id), '2027-01-05', '10:00 AM'));
        $this->assertSame($a->id, $moved->id);
        $this->assertSame(['scheduled', '2027-01-05 09:00'], [$moved->reminder_status, $moved->reminder_at->format('Y-m-d H:i')]);
        $this->at('2026-12-17 13:30:00');
        $this->remind();
        $this->assertCount(1, $this->sent, 'nothing for the old time');
        $this->at('2027-01-05 09:00:30');
        $this->remind();
        $this->remind();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('Jan 5', $this->sent[1]['text']);
    }

    public function test_447_2_a_move_whose_new_due_time_has_passed_is_skipped_not_sent(): void
    {
        $this->settings(['min_notice_min' => 0]);
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '2h'])->assertOk();
        $r = $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'date' => '2026-12-15', 'time' => '11:00'])->assertOk()->json('booking.reminder');
        $this->assertSame(['skipped', 'Time already passed'], [$r['status'], $r['reason']]);
        $this->remind();
        $this->assertSame([], $this->sent);
    }

    public function test_447_2_a_due_reminder_whose_booking_time_has_passed_is_skipped_with_the_reason(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        config(['services.chatbot.replies_enabled' => false]); // the sends are off until after the visit
        $this->at('2026-12-17 15:00:00');
        $this->remind();
        config(['services.chatbot.replies_enabled' => true]);
        $this->remind();
        $this->assertSame([], $this->sent);
        $this->assertSame(['skipped', 'Time already passed'], [$this->a($a->id)->reminder_status, $this->a($a->id)->reminder_error]);
    }
}

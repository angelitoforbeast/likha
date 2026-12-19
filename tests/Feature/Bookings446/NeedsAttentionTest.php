<?php

namespace Tests\Feature\Bookings446;

use App\Models\AppointmentField;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 5: Needs attention: the counts and click-through lists of the bookings that need the desk (from today
 * on, still expected: pending or confirmed): no reply 2 hours after the reminder, reschedule requested (the field rows
 * reply_status of spec 447's contract, inserted here directly), a required custom field missing, a conflict (clash),
 * a failed or skipped reminder, a pending booking past half of its hold.
 */
class NeedsAttentionTest extends Views446TestCase
{
    private int $n = 0;

    private function messenger(string $date = self::DAY, string $service = 'Cleaning', array $fields = []): int
    {
        $this->n++;
        $time = sprintf('%d:00 %s', [9, 10, 11, 1, 2, 3, 4][$this->n % 7], $this->n % 7 < 3 ? 'AM' : 'PM');
        $staff = $this->n > 7 ? 'Carlo Lim' : 'Sofia Reyes';

        return $this->book(['date' => $date, 'time' => $time, 'psid' => (string) (7100 + $this->n), 'customer_name' => 'Patient ' . $this->n, 'service' => $service,
            'staff' => $staff, 'fields' => $fields])->id;
    }

    private function attention(): array
    {
        return collect($this->read('attention')->assertOk()->json('groups'))->keyBy('key')->all();
    }

    public function test_no_reply_two_hours_after_the_reminder(): void
    {
        $late = $this->messenger();
        $this->set($late, ['reminder_status' => 'sent', 'reminder_sent_at' => '2026-12-15 07:59:00']);
        $this->field($late, 'reply_status', 'awaiting_reply');
        $recent = $this->messenger();
        $this->set($recent, ['reminder_status' => 'sent', 'reminder_sent_at' => '2026-12-15 08:30:00']);
        $this->field($recent, 'reply_status', 'awaiting_reply');
        $answered = $this->messenger();
        $this->set($answered, ['reminder_status' => 'sent', 'reminder_sent_at' => '2026-12-15 06:00:00']);
        $this->field($answered, 'reply_status', 'reconfirmed');
        $sentNoRow = $this->messenger();
        $this->set($sentNoRow, ['reminder_status' => 'sent', 'reminder_sent_at' => '2026-12-15 06:00:00']);

        $g = $this->attention();
        $this->assertSame('No reply to the reminder', $g['no_reply']['label']);
        $this->assertSame([1, [$late]], [$g['no_reply']['count'], self::ids($g['no_reply']['cards'])]);

        // Two hours after the reminder the recent one joins; cancelling it takes it out.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-15 10:31:00', 'Asia/Manila'));
        $this->assertSame([$late, $recent], self::ids($this->attention()['no_reply']['cards']));
        $this->change($late, ['action' => 'cancel'])->assertOk();
        $this->assertSame([$recent], self::ids($this->attention()['no_reply']['cards']));
    }

    public function test_reschedule_requested(): void
    {
        $asks = $this->messenger();
        $this->field($asks, 'reply_status', 'reschedule_requested');
        $fine = $this->messenger();
        $this->field($fine, 'reply_status', 'reconfirmed');
        $g = $this->attention();
        $this->assertSame([1, [$asks]], [$g['reschedule']['count'], self::ids($g['reschedule']['cards'])]);
        $this->assertSame('Reschedule requested', $g['reschedule']['label']);
    }

    public function test_a_required_custom_field_missing(): void
    {
        $missing = $this->messenger(service: 'Filling', fields: ['preferred_branch' => 'Makati']);
        AppointmentField::where('appointment_id', $missing)->where('key', 'preferred_branch')->delete();
        $blank = $this->messenger(service: 'Filling', fields: ['preferred_branch' => 'Pasig']);
        AppointmentField::where('appointment_id', $blank)->where('key', 'preferred_branch')->update(['value' => '  ']);
        $this->messenger(service: 'Filling', fields: ['preferred_branch' => 'Makati']);
        $this->messenger(); // Cleaning asks nothing

        $g = $this->attention();
        $this->assertSame([2, [$missing, $blank]], [$g['missing_fields']['count'], self::ids($g['missing_fields']['cards'])]);
        $this->assertSame(['Preferred branch'], $g['missing_fields']['why'][$missing]);
    }

    public function test_a_conflict(): void
    {
        $clash = $this->messenger();
        $this->set($clash, ['clash' => true]);
        $gone = $this->messenger();
        $this->change($gone, ['action' => 'cancel'])->assertOk();
        $this->set($gone, ['clash' => true]);
        $past = $this->messenger('2026-12-15');
        $this->set($past, ['starts_at' => '2026-12-14 10:00:00', 'ends_at' => '2026-12-14 10:45:00', 'clash' => true]);

        $g = $this->attention();
        $this->assertSame([1, [$clash]], [$g['conflict']['count'], self::ids($g['conflict']['cards'])]);
    }

    public function test_a_failed_or_skipped_reminder(): void
    {
        $failed = $this->messenger();
        $this->set($failed, ['reminder_status' => 'failed', 'reminder_error' => 'The send failed.']);
        $skipped = $this->messenger();
        $this->set($skipped, ['reminder_status' => 'skipped']);
        $sent = $this->messenger();
        $this->set($sent, ['reminder_status' => 'sent', 'reminder_sent_at' => '2026-12-15 09:59:00']);

        $g = $this->attention();
        $this->assertSame([2, [$failed, $skipped]], [$g['reminder']['count'], self::ids($g['reminder']['cards'])]);
        $this->assertSame('Reminder failed or skipped', $g['reminder']['label']);
    }

    public function test_pending_past_half_of_its_hold(): void
    {
        $old = $this->messenger();
        $this->set($old, ['created_at' => '2026-12-14 20:00:00', 'hold_until' => '2026-12-15 20:00:00']); // half at 08:00
        $fresh = $this->messenger(); // booked now, holds 24 h: half at 22:00
        $confirmed = $this->messenger();
        $this->set($confirmed, ['status' => 'confirmed', 'created_at' => '2026-12-14 20:00:00', 'hold_until' => '2026-12-15 20:00:00']);
        $noHold = $this->messenger();
        $this->set($noHold, ['created_at' => '2026-12-10 20:00:00', 'hold_until' => null]);

        $g = $this->attention();
        $this->assertSame([1, [$old]], [$g['pending_hold']['count'], self::ids($g['pending_hold']['cards'])]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-15 22:00:00', 'Asia/Manila'));
        $this->assertSame([$old, $fresh], self::ids($this->attention()['pending_hold']['cards']));
    }

    public function test_the_counts_come_in_order_and_the_total_counts_each_booking_once(): void
    {
        $two = $this->messenger();
        $this->set($two, ['clash' => true, 'reminder_status' => 'failed']);
        $one = $this->messenger();
        $this->field($one, 'reply_status', 'reschedule_requested');

        $r = $this->read('attention')->assertOk()->json();
        $this->assertSame(['no_reply', 'reschedule', 'missing_fields', 'conflict', 'reminder', 'pending_hold'], array_column($r['groups'], 'key'));
        $this->assertSame([0, 1, 0, 1, 1, 0], array_column($r['groups'], 'count'));
        $this->assertSame(2, $r['total']);
        $this->assertSame(array_keys($this->card($two)), array_keys($r['groups'][3]['cards'][0]), 'the 444 card, so a click opens it');

        $html = $this->screen();
        $this->assertStringContainsString("'/bookings/data/attention?'", $html);
        $this->assertStringContainsString('id="bkv-att-count"', $html);
        $this->assertStringContainsString('id="bkv-att-tiles"', $html);
    }
}

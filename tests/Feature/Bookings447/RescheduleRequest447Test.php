<?php

namespace Tests\Feature\Bookings447;

use App\Models\Appointment;
use App\Models\AppointmentHistory;
use Carbon\CarbonImmutable;

require_once __DIR__ . '/Reply447TestCase.php';

/**
 * Spec 447 story 4: a "reschedule" reply sets reply_status = reschedule_requested and offers open times of up to two
 * other days within 21 days with the same staff member (OpenTimes); the old slot stays held until a new time is saved;
 * a picked time moves the same booking (Bookings::reschedule), its reminder is set again and the old time never gets
 * one; a time taken meanwhile leaves the booking where it was and offers again (handoff test 4).
 */
class RescheduleRequest447Test extends Reply447TestCase
{
    /** Thursday 2:00 PM with Dr. Sofia Reyes; its reminder was sent Wednesday 2:00 PM; now is Wednesday 2:05 PM. */
    private function reminded(): Appointment
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $this->at('2026-12-16 14:05:00');
        $this->remind();

        return $this->a($a->id);
    }

    public function test_447_4_a_reschedule_reply_offers_two_other_days_with_the_same_staff_and_keeps_the_old_slot(): void
    {
        $a = $this->reminded();
        $this->assertTrue($this->tap('BKR:' . $a->id . ':resched', '7001', 'Reschedule'));
        $this->assertSame('reschedule_requested', $this->field($a->id, 'reply_status'));
        $row = $this->a($a->id);
        $this->assertSame(['2026-12-17 14:00', 1, 'pending'], [$row->starts_at->format('Y-m-d H:i'), $row->slot_hold, $row->status], 'the old slot stays held');

        // Wednesday (today, after the minimum notice) and Friday; never Thursday (the booking's own day); Dr. Reyes's times.
        $offer = $this->last();
        $this->assertStringContainsString('Dr. Sofia Reyes', $offer['text']);
        $this->assertStringContainsString("1. Wednesday, Dec 16 · 4:15 PM\n2. Friday, Dec 18 · 9:00 AM\n3. Friday, Dec 18 · 1:00 PM\n4. Friday, Dec 18 · 3:00 PM", $offer['text']);
        $this->assertStringContainsString('po', $offer['text']);
        $this->assertSame(['Wed Dec 16 4:15 PM', 'Fri Dec 18 9:00 AM', 'Fri Dec 18 1:00 PM', 'Fri Dec 18 3:00 PM'], array_column($this->lastQuick(), 'title'));
        $this->assertSame(['BKR:' . $a->id . ':move:202612161615', 'BKR:' . $a->id . ':move:202612180900', 'BKR:' . $a->id . ':move:202612181300', 'BKR:' . $a->id . ':move:202612181500'],
            array_column($this->lastQuick(), 'payload'));
        $this->assertSame(['2026-12-16 16:15', '2026-12-18 09:00', '2026-12-18 13:00', '2026-12-18 15:00'], json_decode($this->field($a->id, 'reschedule_offers'), true)['times']);
        $this->assertSame('Reschedule requested', $this->card($a->id, '2026-12-17')['reminder']['reply_label']);

        // Dr. Lim's times are never offered: book Dr. Reyes's Friday morning away and Friday 9:00 is gone, not given to Lim.
        $this->messenger('2026-12-18', '9:00 AM', '7009', 'Other Patient');
        $this->assertTrue($this->tap('BKR:' . $a->id . ':resched'));
        $this->assertStringContainsString('2. Friday, Dec 18 · 9:45 AM', $this->last()['text']);
    }

    public function test_447_handoff_4_a_picked_time_moves_the_same_booking_and_its_reminder_never_the_old_time(): void
    {
        $a = $this->reminded();
        $this->tap('BKR:' . $a->id . ':resched');
        $this->assertTrue($this->tap('BKR:' . $a->id . ':move:202612180900', '7001', 'Fri Dec 18 9:00 AM'));
        $row = $this->a($a->id);
        $this->assertSame($a->id, $row->id);
        $this->assertSame(['2026-12-18 09:00', $this->reyes->id, 1], [$row->starts_at->format('Y-m-d H:i'), $row->staff_id, $row->slot_hold]);
        $this->assertSame(['scheduled', '2026-12-17 09:00'], [$row->reminder_status, $row->reminder_at->format('Y-m-d H:i')], 'the reminder is set again for the new time');
        $this->assertNull($this->field($a->id, 'reply_status'), 'the request is done; the new reminder asks again');
        $this->assertNull($this->field($a->id, 'reschedule_offers'));
        $this->assertStringContainsString('Nailipat na po', $this->last()['text']);
        $this->assertStringContainsString('Friday, Dec 18', $this->last()['text']);
        $moved = AppointmentHistory::query()->where('appointment_id', $a->id)->where('action', 'reschedule')->first();
        $this->assertSame('Messenger', $moved->by_label);

        // The old Thursday 2:00 PM time is free, and its reminder time sends nothing.
        $this->assertContains('14:00', $this->open('2026-12-17', $this->reyes->id));
        $sends = count($this->sent);
        $this->at('2026-12-17 09:00:30');
        $this->remind();
        $this->remind();
        $this->assertCount($sends + 1, $this->sent);
        $this->assertStringContainsString('Friday, Dec 18', end($this->sent)['text']);
        $this->at('2026-12-17 14:30:00');
        $this->remind();
        $this->assertCount($sends + 1, $this->sent, 'never a reminder for the old time');
        $this->assertSame('awaiting_reply', $this->field($a->id, 'reply_status'));
    }

    public function test_447_handoff_4_a_time_taken_meanwhile_stays_at_the_old_one_and_offers_again(): void
    {
        $a = $this->reminded();
        $this->tap('BKR:' . $a->id . ':resched');
        $this->messenger('2026-12-18', '9:00 AM', '7009', 'Faster Patient'); // takes Friday 9:00 first
        $this->assertTrue($this->tap('BKR:' . $a->id . ':move:202612180900'));
        $row = $this->a($a->id);
        $this->assertSame(['2026-12-17 14:00', 1], [$row->starts_at->format('Y-m-d H:i'), $row->slot_hold], 'stays at the old time');
        $this->assertSame('reschedule_requested', $this->field($a->id, 'reply_status'));
        $text = $this->last()['text'];
        $this->assertStringContainsString('nakuha na po', $text);
        $this->assertStringContainsString('Friday, Dec 18 · 9:45 AM', $text);
        $this->assertNotContains('BKR:' . $a->id . ':move:202612180900', array_column($this->lastQuick(), 'payload'));
        $this->assertNotContains('2026-12-18 09:00', json_decode($this->field($a->id, 'reschedule_offers'), true)['times']);
    }

    public function test_447_4_a_typed_number_picks_an_offered_time_and_a_time_not_offered_is_refused(): void
    {
        $a = $this->reminded();
        $this->assertTrue($this->say('pa-resched po'));
        $this->assertSame('reschedule_requested', $this->field($a->id, 'reply_status'));

        // A crafted payload with an open time that was not offered moves nothing.
        $this->assertTrue($this->tap('BKR:' . $a->id . ':move:202612181015'));
        $this->assertSame('2026-12-17 14:00', $this->a($a->id)->starts_at->format('Y-m-d H:i'));
        $this->assertStringContainsString('Pakipili po', $this->last()['text']);

        // The number of an offer, as the first message after the offer.
        $this->assertTrue($this->say('3'));
        $this->assertSame('2026-12-18 13:00', $this->a($a->id)->starts_at->format('Y-m-d H:i'));
        $this->assertFalse($this->say('2'), 'no offer waits now: the flow answers it');
    }

    public function test_447_4_no_open_time_within_21_days_says_so_and_keeps_the_request(): void
    {
        $closed = [];
        for ($d = CarbonImmutable::parse('2026-12-15'); $d->lte(CarbonImmutable::parse('2027-01-06')); $d = $d->addDay()) if ($d->toDateString() !== '2026-12-17') $closed[] = $d->toDateString();
        $a = $this->reminded();
        $this->settings(['closed_dates' => implode(',', $closed)]); // open again on Jan 7, 22 days from today
        $this->assertTrue($this->tap('BKR:' . $a->id . ':resched'));
        $this->assertStringContainsString('walang bakanteng oras', $this->last()['text']);
        $this->assertSame([], $this->lastQuick());
        $this->assertSame('reschedule_requested', $this->field($a->id, 'reply_status'), 'the desk sees the request');
        $this->assertSame('2026-12-17 14:00', $this->a($a->id)->starts_at->format('Y-m-d H:i'));
    }
}

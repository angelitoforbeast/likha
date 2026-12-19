<?php

namespace Tests\Feature\Bookings444;

use App\Models\Appointment;

/**
 * Spec 444 story 2: "+ Add booking" for a walk-in or a phone booking: patient name, source, service, staff, date, a time
 * on a 15-minute start, a duration (the service's minutes, or 15 min to 8 h in 15-minute steps when it fits), the
 * service's custom fields; the end time shows; saved through Bookings::book; a retry of the same submit never books twice.
 */
class AddBookingTest extends Desk444TestCase
{
    public function test_a_walk_in_takes_the_services_minutes_and_shows_its_end_time(): void
    {
        $card = $this->create(['staff' => $this->reyes->id, 'time' => '10:00'])->assertCreated()->json('booking');
        $this->assertSame(['walk_in', 'Walk-in', 'confirmed', 45, '10:00 AM', '10:45 AM'],
            [$card['source'], $card['source_label'], $card['status'], $card['duration_min'], $card['time'], $card['ends_time']]);
        $this->assertSame('Walk-in Paolo', $card['customer_name']);
        $this->assertNull($card['psid']);
        $this->assertNull($card['conversation_url'], 'no Messenger link for a walk-in');
        $this->assertSame('off', $card['reminder']['status'], 'no reminder for a walk-in');
        $this->assertSame('booking', $card['kind']);
    }

    public function test_a_phone_booking_with_another_duration_only_when_it_fits(): void
    {
        $card = $this->create(['source' => 'phone', 'staff' => $this->reyes->id, 'time' => '10:30', 'duration_min' => 90])->assertCreated()->json('booking');
        $this->assertSame(['phone', 'Phone', 90, '12:00 PM'], [$card['source'], $card['source_label'], $card['duration_min'], $card['ends_time']]);
        $this->assertSame('2026-12-16 12:00', $card['ends_at']);

        // Past closing (12:15 when her morning ends at 12:00): not open.
        $this->create(['source' => 'phone', 'staff' => $this->lim->id, 'time' => '10:30', 'duration_min' => 105])->assertStatus(409)->assertJsonPath('error', 'outside_hours');
        foreach ([50, 10, 495, 'abc'] as $bad) {
            $this->create(['staff' => $this->lim->id, 'time' => '09:00', 'duration_min' => $bad])->assertStatus(422)
                ->assertJsonPath('message', 'Duration: 15 minutes to 8 hours, in 15-minute steps.');
        }
        $this->create(['staff' => $this->lim->id, 'time' => '09:00', 'duration_min' => 15])->assertCreated()->assertJsonPath('booking.ends_time', '9:15 AM');
        // The open times of the desk follow the duration asked for.
        $this->assertNotContains('11:00', $this->open(self::DAY, $this->lim->id, desk: true, duration: 75));
        $this->assertContains('10:45', $this->open(self::DAY, $this->lim->id, desk: true, duration: 75));
    }

    public function test_the_desk_starts_every_15_minutes_without_the_minimum_notice_but_never_in_the_past(): void
    {
        $this->settings(['slot_step' => 30]);
        $today = '2026-12-15'; // now is 10:00
        $desk = $this->open($today, $this->reyes->id, desk: true);
        $this->assertSame(['10:00', '10:15', '10:30', '10:45', '11:00', '11:15'], array_slice($desk, 0, 6), 'from now, every 15 minutes');
        $chat = $this->open($today, $this->reyes->id);
        $this->assertSame(['13:00', '13:30', '14:00'], array_slice($chat, 0, 3), 'Messenger: the page step and two hours of notice');

        $this->create(['date' => $today, 'staff' => $this->reyes->id, 'time' => '10:15'])->assertCreated();
        $this->create(['date' => $today, 'staff' => $this->lim->id, 'time' => '09:45'])->assertStatus(409)->assertJsonPath('error', 'outside_hours');
    }

    public function test_the_custom_fields_of_the_service(): void
    {
        $this->create(['service' => $this->filling->id, 'staff' => $this->reyes->id, 'time' => '09:00'])->assertStatus(422)->assertJsonPath('message', '"Preferred branch" is missing.');
        $card = $this->create(['service' => $this->filling->id, 'staff' => $this->reyes->id, 'time' => '09:00', 'fields' => ['preferred_branch' => 'Makati', 'other' => 'x']])
            ->assertCreated()->json('booking');
        $this->assertSame([['key' => 'preferred_branch', 'label' => 'Preferred branch', 'value' => 'Makati']], $card['fields']);
        $this->assertSame(30, $card['duration_min']);
    }

    public function test_messenger_is_not_a_desk_source(): void
    {
        $this->create(['source' => 'messenger', 'time' => '09:00'])->assertStatus(422)->assertJsonPath('message', 'Source: Walk-in or Phone.');
        $this->assertSame(0, Appointment::count());
    }

    public function test_a_retry_of_the_same_submit_never_makes_a_second_booking(): void
    {
        $first = $this->create(['staff' => $this->reyes->id, 'time' => '09:00', 'request_key' => 'form-7f3a9c1e2b'])->assertCreated()->json('booking.id');
        $again = $this->create(['staff' => $this->reyes->id, 'time' => '09:00', 'request_key' => 'form-7f3a9c1e2b'])->assertCreated()->json('booking.id');
        $this->assertSame($first, $again);
        $this->assertSame(1, Appointment::count());
        $this->assertSame([], $this->card($first)['fields'], 'the request key is not a custom field');

        // Another submit (another key) for the same time is a second booking attempt: taken, with the open times.
        $r = $this->create(['staff' => $this->reyes->id, 'time' => '09:00', 'request_key' => 'form-other-0001'])->assertStatus(409)
            ->assertJsonPath('error', 'taken')->assertJsonPath('message', 'That time was just taken. Pick another time.');
        $this->assertContains('09:45', array_column($r->json('options'), 'value'));
        $this->assertNotContains('09:00', array_column($r->json('options'), 'value'));
        $this->create(['time' => '09:00', 'request_key' => 'bad key!'])->assertStatus(422);
    }

    public function test_a_desk_booking_is_saved_through_the_same_check_as_messenger(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $r = $this->create(['staff' => $this->reyes->id, 'time' => '10:15'])->assertStatus(409)->assertJsonPath('error', 'taken');
        $this->assertNotContains('10:15', array_column($r->json('options'), 'value'));
        $this->create(['staff' => $this->reyes->id, 'time' => '10:45'])->assertCreated();
    }
}

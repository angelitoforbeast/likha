<?php

namespace Tests\Feature\Bookings444;

use Illuminate\Support\Facades\Artisan;

/**
 * Spec 444 story 3: edit a booking (patient name, date, time, duration, custom fields; a Messenger booking keeps its
 * service, staff and contact). A move keeps the booking ID and saves only at an open time; a taken time leaves it where
 * it was with fresh options; the reminder follows the new time and is never sent for the old one.
 */
class EditTest extends Desk444TestCase
{
    public function test_edit_the_patient_name_duration_and_custom_fields(): void
    {
        $id = $this->create(['service' => $this->filling->id, 'staff' => $this->reyes->id, 'time' => '09:00', 'fields' => ['preferred_branch' => 'Makati']])->json('booking.id');
        $card = $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'customer_name' => 'Paolo Cruz', 'duration_min' => 60,
            'fields' => ['preferred_branch' => 'Pasig', 'payment_method' => 'GCash']])->assertOk()->json('booking');
        $this->assertSame([$id, 'Paolo Cruz', 60, '10:00 AM'], [$card['id'], $card['customer_name'], $card['duration_min'], $card['ends_time']]);
        $this->assertSame(['Pasig', 'GCash'], array_column($card['fields'], 'value'));
        $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'customer_name' => ''])->assertStatus(422)->assertJsonPath('message', 'Customer name is missing.');
        $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'fields' => ['preferred_branch' => '']])->assertStatus(422);
    }

    public function test_a_messenger_booking_keeps_its_service_staff_and_contact(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes', 'contact_name' => 'Isabel Mendoza']);
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'service' => $this->filling->id])->assertStatus(422)
            ->assertJsonPath('message', 'The service of a Messenger booking cannot be changed here.');
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'staff' => $this->lim->id])->assertStatus(422)
            ->assertJsonPath('message', 'The staff member of a Messenger booking cannot be changed here.');
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'service' => $this->cleaning->id, 'staff' => $this->reyes->id, 'customer_name' => 'Lola Mendoza',
            'contact_name' => 'Someone Else'])->assertOk()->assertJsonPath('booking.customer_name', 'Lola Mendoza')->assertJsonPath('booking.contact_name', 'Isabel Mendoza');
    }

    public function test_a_desk_booking_moves_to_another_staff_member_and_service(): void
    {
        $id = $this->create(['staff' => $this->reyes->id, 'time' => '09:00'])->json('booking.id');
        $card = $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'staff' => $this->lim->id, 'service' => $this->filling->id, 'fields' => ['preferred_branch' => 'Makati']])
            ->assertOk()->json('booking');
        $this->assertSame([$id, 'Dr. Carlo Lim', 'Filling', 30], [$card['id'], $card['staff']['label'], $card['service']['name'], $card['duration_min']]);
        $this->assertContains('09:00', $this->open(self::DAY, $this->reyes->id), 'her time is free again');
    }

    public function test_handoff_reschedule_a_taken_time_stays_at_the_old_time_with_fresh_options(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->book(['date' => self::DAY, 'time' => '11:00 AM', 'staff' => 'Sofia Reyes', 'psid' => '7002', 'customer_name' => 'Ana Cruz']);
        $r = $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'date' => self::DAY, 'time' => '11:15'])->assertStatus(409)
            ->assertJsonPath('error', 'taken')->assertJsonPath('message', 'That time was just taken. Pick another time.');
        $options = array_column($r->json('options'), 'value');
        $this->assertContains('10:00', $options, 'its own time is open for it');
        $this->assertNotContains('11:15', $options);
        $this->assertSame('2026-12-16 10:00', $this->a($a->id)->starts_at->format('Y-m-d H:i'), 'still at the old time');
    }

    public function test_handoff_reschedule_moved_keeps_the_id_and_never_reminds_at_the_old_time(): void
    {
        $this->settings(['reminder_lead_min' => 60, 'pending_hold_hours' => 0]); // kept pending past its 24 hours here
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->assertSame('2026-12-16 09:00', $this->a($a->id)->reminder_at->format('Y-m-d H:i'));

        $card = $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'date' => '2026-12-17', 'time' => '14:00'])->assertOk()->json('booking');
        $this->assertSame([$a->id, '2026-12-17', '2:00 PM'], [$card['id'], $card['date'], $card['time']]);
        $this->assertSame('2026-12-17 13:00', $card['reminder']['at']);

        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 09:05:00', 'Asia/Manila'));
        Artisan::call('bookings:remind');
        $this->assertSame([], $this->sent, 'nothing at the old reminder time');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-17 13:01:00', 'Asia/Manila'));
        Artisan::call('bookings:remind');
        Artisan::call('bookings:remind');
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Thursday, Dec 17 at 2:00 PM', $this->sent[0]['text']);
    }

    public function test_a_move_to_a_closed_time_is_refused_and_the_old_time_kept(): void
    {
        $id = $this->create(['staff' => $this->reyes->id, 'time' => '09:00'])->json('booking.id');
        $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'date' => '2026-12-19', 'time' => '09:00'])->assertStatus(409)->assertJsonPath('error', 'outside_hours')
            ->assertJsonPath('options', []);
        $this->change($id, ['action' => 'edit', 'version' => $this->version($id), 'duration_min' => 300])->assertStatus(409);
        $this->assertSame('2026-12-16 09:00', $this->a($id)->starts_at->format('Y-m-d H:i'));
        $this->assertSame(45, $this->a($id)->duration_min);
    }
}

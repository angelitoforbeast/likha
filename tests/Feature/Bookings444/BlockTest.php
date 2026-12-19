<?php

namespace Tests\Feature\Bookings444;

use App\Models\Appointment;
use App\Services\Bookings\BookingError;

/**
 * Spec 444 story 6: block a staff member's time (date, start-end or the whole day, optional reason); edit it, unblock
 * it. A block is an appointments row with no service that takes the time from Messenger and the desk like a booking;
 * no reminder and no Messenger link.
 */
class BlockTest extends Desk444TestCase
{
    public function test_a_block_takes_the_time_from_messenger_and_the_desk(): void
    {
        $card = $this->block(['staff' => $this->reyes->id, 'start' => '14:00', 'end' => '15:00', 'reason' => 'Seminar'])->assertCreated()->json('booking');
        $this->assertSame(['block', 'blocked', 'Blocked', '2:00 PM', '3:00 PM', 'Seminar', 'Dr. Sofia Reyes'],
            [$card['kind'], $card['status'], $card['status_label'], $card['time'], $card['ends_time'], $card['notes'], $card['staff']['label']]);
        $this->assertSame(['id' => 0, 'name' => 'Blocked time', 'color' => 'slate'], $card['service']); // spec 449: an object, not null
        $this->assertNull($card['conversation_url']);
        $this->assertSame('off', $card['reminder']['status']);
        $this->assertSame([], $card['statuses']);
        $row = Appointment::findOrFail($card['id']);
        $this->assertSame([null, 'block', 1], [$row->service_id, $row->source, $row->slot_hold]);

        foreach ([false, true] as $desk) {
            $open = $this->open(self::DAY, $this->reyes->id, desk: $desk);
            foreach (['13:30', '13:45', '14:00', '14:45'] as $t) $this->assertNotContains($t, $open, ($desk ? 'desk ' : 'chat ') . $t);
            foreach (['13:15', '15:00'] as $t) $this->assertContains($t, $open, ($desk ? 'desk ' : 'chat ') . $t);
        }
        try {
            $this->book(['date' => self::DAY, 'time' => '2:00 PM', 'staff' => 'Sofia Reyes']);
            $this->fail('Messenger booked a blocked time');
        } catch (BookingError $e) {
            $this->assertSame('taken', $e->errorCode);
        }
        $this->create(['staff' => $this->reyes->id, 'time' => '14:30'])->assertStatus(409)->assertJsonPath('error', 'taken');
        $this->assertContains('14:00', $this->open(self::DAY, $this->lim->id), 'the others keep their time');
        // The calendar counts bookings, not blocks.
        $this->actingAs($this->ceo)->getJson('/bookings/data/calendar?page=Luna%20Dental&month=2026-12')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_edit_a_block_and_unblock_it(): void
    {
        $id = $this->block(['staff' => $this->reyes->id, 'start' => '14:00', 'end' => '15:00'])->json('booking.id');
        $this->change($id, ['action' => 'block_edit', 'version' => $this->version($id), 'start' => '15:00', 'end' => '16:00', 'reason' => 'Leave'])->assertOk()
            ->assertJsonPath('booking.time', '3:00 PM')->assertJsonPath('booking.notes', 'Leave');
        $this->assertContains('14:00', $this->open(self::DAY, $this->reyes->id));
        $this->assertNotContains('15:00', $this->open(self::DAY, $this->reyes->id));

        $this->change($id, ['action' => 'unblock', 'version' => $this->version($id)])->assertOk()->assertJsonPath('booking.status', 'cancelled');
        $this->assertContains('15:00', $this->open(self::DAY, $this->reyes->id), 'unblocking frees it');
        $this->assertNull(Appointment::find($id)->slot_hold);
        $this->assertSame(['block', 'block_edit', 'unblock'], \App\Models\AppointmentHistory::where('appointment_id', $id)->orderBy('id')->pluck('action')->all());
        // An unblocked time leaves the day panel; a status or edit of a block is refused.
        $this->assertNotContains($id, array_column($this->actingAs($this->ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=' . self::DAY)->json('cards'), 'id'));
        $other = $this->block(['staff' => $this->lim->id, 'start' => '09:00', 'end' => '10:00'])->json('booking.id');
        $this->change($other, ['action' => 'status', 'status' => 'arrived', 'version' => $this->version($other)])->assertStatus(422);
        $this->change($other, ['action' => 'edit', 'version' => $this->version($other), 'customer_name' => 'X'])->assertStatus(422);
    }

    public function test_a_whole_day_block(): void
    {
        $this->block(['staff' => $this->reyes->id, 'whole_day' => true, 'reason' => 'Leave'])->assertCreated()->assertJsonPath('booking.ends_at', '2026-12-17 00:00');
        $this->assertSame([], $this->open(self::DAY, $this->reyes->id));
        $this->assertSame([], $this->open(self::DAY, $this->reyes->id, desk: true));
        $this->assertNotSame([], $this->open(self::DAY, $this->lim->id));
    }

    public function test_a_block_over_a_booking_or_another_block_is_refused(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->block(['staff' => $this->reyes->id, 'start' => '09:30', 'end' => '10:30'])->assertStatus(409)
            ->assertJsonPath('message', 'That time has a booking or a block of this staff member. Move or cancel it first.');
        $this->block(['staff' => $this->reyes->id, 'start' => '10:45', 'end' => '11:00'])->assertCreated();
        $this->block(['staff' => $this->reyes->id, 'start' => '10:50', 'end' => '11:30'])->assertStatus(409);
        $this->block(['staff' => $this->reyes->id, 'start' => '11:00', 'end' => '10:00'])->assertStatus(422)->assertJsonPath('message', 'Block: the end is after the start.');
        $this->block(['start' => '11:00', 'end' => '11:30'])->assertStatus(422)->assertJsonPath('message', 'Staff: pick whose time is blocked.');
    }
}

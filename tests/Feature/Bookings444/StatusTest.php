<?php

namespace Tests\Feature\Bookings444;

use Illuminate\Support\Facades\Artisan;

/**
 * Spec 444 story 1: every booking card has a status control (Pending confirmation, Confirmed, Arrived, Completed,
 * No-show); a wrong click is set back; Cancelled only through Cancel; the visit status is not the reminder state.
 */
class StatusTest extends Desk444TestCase
{
    public function test_the_status_control_offers_the_visit_statuses_and_shows_done_as_completed(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $card = $this->card($a->id);
        $this->assertSame([['value' => 'pending', 'label' => 'Pending confirmation'], ['value' => 'confirmed', 'label' => 'Confirmed'], ['value' => 'arrived', 'label' => 'Arrived'],
            ['value' => 'done', 'label' => 'Completed'], ['value' => 'no_show', 'label' => 'No-show']], $card['statuses']);
        $this->assertSame('Pending confirmation', $card['status_label']);

        $this->change($a->id, ['action' => 'status', 'status' => 'arrived', 'version' => $card['version']])->assertOk()
            ->assertJsonPath('booking.status', 'arrived')->assertJsonPath('booking.status_label', 'Arrived');
        $this->change($a->id, ['action' => 'status', 'status' => 'done', 'version' => $this->version($a->id)])->assertOk()
            ->assertJsonPath('booking.status', 'done')->assertJsonPath('booking.status_label', 'Completed');
        $this->assertSame(1, $this->a($a->id)->slot_hold, 'an arrived or completed visit still holds its time');
        $this->change($a->id, ['action' => 'status', 'status' => 'maybe', 'version' => $this->version($a->id)])->assertStatus(422)->assertJsonPath('error', 'invalid');
    }

    public function test_a_wrong_click_is_set_back_and_the_reminder_comes_back_with_it(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM']);
        $this->assertSame('scheduled', $this->a($a->id)->reminder_status);

        $this->change($a->id, ['action' => 'status', 'status' => 'no_show', 'version' => $this->version($a->id)])->assertOk()->assertJsonPath('booking.status', 'no_show');
        $this->assertSame('off', $this->a($a->id)->reminder_status, 'a no-show is not reminded');
        $this->change($a->id, ['action' => 'status', 'status' => 'confirmed', 'version' => $this->version($a->id)])->assertOk()->assertJsonPath('booking.status', 'confirmed');
        $this->assertSame('scheduled', $this->a($a->id)->reminder_status, 'set back: reminded again');
        $this->change($a->id, ['action' => 'status', 'status' => 'pending', 'version' => $this->version($a->id)])->assertOk()->assertJsonPath('booking.status', 'pending');
        $this->assertNull($this->a($a->id)->hold_until, 'set back to pending by staff: no expiry');
    }

    public function test_cancelled_is_only_through_cancel(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $this->change($a->id, ['action' => 'status', 'status' => 'cancelled', 'version' => $this->version($a->id)])->assertStatus(422)
            ->assertJsonPath('message', 'Cancel a booking with Cancel.');
        $this->change($a->id, ['action' => 'cancel', 'version' => $this->version($a->id)])->assertOk()->assertJsonPath('booking.status', 'cancelled')
            ->assertJsonPath('booking.statuses', []);
        $this->change($a->id, ['action' => 'status', 'status' => 'confirmed', 'version' => $this->version($a->id)])->assertStatus(422)->assertJsonPath('message', 'This booking is cancelled.');
    }

    public function test_the_visit_status_is_not_the_reminder_state(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']); // inside the lead: reminded at the next run
        Artisan::call('bookings:remind');
        $this->assertCount(1, $this->sent);
        $this->change($a->id, ['action' => 'status', 'status' => 'arrived', 'version' => $this->version($a->id)])->assertOk();
        $card = $this->card($a->id);
        $this->assertSame('arrived', $card['status']);
        $this->assertSame('sent', $card['reminder']['status'], 'the reminder keeps its own state');
    }
}

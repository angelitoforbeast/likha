<?php

namespace Tests\Feature\Bookings444;

use App\Models\PageSetting;
use App\Services\Bookings\BookingError;

/**
 * Spec 444 story 7: the clinic rules of a page in Booking setup (daily breaks, closed dates, a buffer after each service,
 * a chair limit) and the times open times never offer (past, a break, a closed date, a block, a visit ending past
 * closing or into the next booking's buffer, all chairs taken). One checker for listing and booking, Manila time.
 */
class ClinicRulesTest extends Desk444TestCase
{
    public function test_handoff_1_a_45_minute_cleaning_around_dr_sofias_3_pm_booking(): void
    {
        $this->book(['date' => self::DAY, 'time' => '3:00 PM', 'staff' => 'Sofia Reyes']);
        foreach (['chat' => false, 'desk' => true] as $who => $desk) {
            $open = $this->open(self::DAY, $this->reyes->id, desk: $desk);
            foreach (['14:30', '14:45', '15:00', '15:15', '15:30'] as $t) $this->assertNotContains($t, $open, "$who: $t overlaps her 3:00-3:45 PM");
            foreach (['14:15', '15:45'] as $t) $this->assertContains($t, $open, "$who: $t is open");
        }
    }

    public function test_breaks_are_never_offered_nor_booked(): void
    {
        $this->settings(['breaks' => [['start' => '10:00', 'end' => '10:30']]]);
        $open = $this->open(self::DAY, $this->reyes->id);
        $this->assertContains('09:15', $open, 'ends at 10:00');
        foreach (['09:30', '09:45', '10:00', '10:15'] as $t) $this->assertNotContains($t, $open, $t);
        $this->assertContains('10:30', $open);
        $this->create(['staff' => $this->lim->id, 'time' => '10:00'])->assertStatus(409)->assertJsonPath('error', 'outside_hours');
    }

    public function test_a_closed_date_has_no_times(): void
    {
        $this->settings(['closed_dates' => ['2026-12-16', '2026-12-25']]);
        $this->assertSame([], $this->open());
        $this->assertSame([], $this->open(desk: true));
        $this->assertNotSame([], $this->open('2026-12-17'));
        try {
            $this->book(['date' => self::DAY, 'time' => '9:00 AM']);
            $this->fail('booked on a closed date');
        } catch (BookingError $e) {
            $this->assertSame('outside_hours', $e->errorCode);
        }
    }

    public function test_a_buffer_after_each_service(): void
    {
        $this->buffer($this->cleaning->id, 15);
        $this->book(['date' => self::DAY, 'time' => '3:00 PM', 'staff' => 'Sofia Reyes']);
        $open = $this->open(self::DAY, $this->reyes->id);
        $this->assertNotContains('15:45', $open, 'inside her 3:45-4:00 buffer');
        $this->assertContains('16:00', $open);
        $this->assertNotContains('14:15', $open, 'its own buffer would run into her 3:00 booking');
        $this->assertContains('14:00', $open);
        // A Filling has no buffer of its own; it still keeps out of the Cleaning's buffer.
        $filling = $this->open(self::DAY, $this->reyes->id, 'Filling');
        $this->assertContains('14:30', $filling);
        $this->assertNotContains('15:45', $filling);
    }

    public function test_a_visit_never_ends_past_closing(): void
    {
        $open = $this->open(self::DAY, $this->reyes->id);
        $this->assertContains('16:15', $open);
        $this->assertNotContains('16:30', $open);
        $this->assertNotContains('11:30', $open, 'the morning ends at 12:00');
        $long = $this->open(self::DAY, $this->reyes->id, desk: true, duration: 90);
        $this->assertContains('15:30', $long);
        $this->assertNotContains('15:45', $long);
    }

    public function test_the_chair_limit_counts_patients_at_the_same_time_on_the_page(): void
    {
        $this->settings(['chairs' => 1]);
        $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->assertNotContains('10:00', $this->open(self::DAY, $this->lim->id), 'the only chair is taken');
        $this->assertNotContains('09:30', $this->open(self::DAY, $this->lim->id), 'ends inside her visit');
        $this->assertContains('10:45', $this->open(self::DAY, $this->lim->id));
        $this->create(['staff' => $this->lim->id, 'time' => '10:15'])->assertStatus(409)->assertJsonPath('error', 'taken');

        $this->settings(['chairs' => '']);
        $this->assertContains('10:00', $this->open(self::DAY, $this->lim->id), 'blank = no limit');
    }

    public function test_handoff_3_a_lunch_block_leaves_the_others_bookable_and_cancel_or_unblock_gives_the_time_back(): void
    {
        $this->settings(['chairs' => 1]);
        $lunch = $this->block(['staff' => $this->reyes->id, 'start' => '10:00', 'end' => '11:00', 'reason' => 'Lunch'])->assertCreated()->json('booking.id');
        $this->assertContains('10:00', $this->open(self::DAY), 'a block takes no chair: Dr. Lim is bookable');
        $b = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $this->assertSame($this->lim->id, $b->staff_id);
        $this->assertNotContains('10:00', $this->open(self::DAY), 'the chair is taken now');

        $this->change($b->id, ['action' => 'cancel', 'reason' => 'Changed plans', 'version' => $this->version($b->id)])->assertOk();
        $this->assertContains('10:00', $this->open(self::DAY, $this->lim->id));
        $this->assertNotContains('10:00', $this->open(self::DAY, $this->reyes->id));
        $this->change($lunch, ['action' => 'unblock', 'version' => $this->version($lunch)])->assertOk();
        $this->assertContains('10:00', $this->open(self::DAY, $this->reyes->id));

        $card = $this->card($b->id);
        $this->assertSame('cancelled', $card['status']);
        $cancel = collect($card['history'])->firstWhere('action', 'cancel');
        $this->assertSame('Changed plans', collect($cancel['changes'])->firstWhere('field', 'cancel_reason')['to']);
    }

    public function test_never_a_past_time_at_listing_or_at_booking(): void
    {
        $this->settings(['min_notice_min' => 0]);
        $this->assertSame('10:00', $this->open('2026-12-15', $this->reyes->id)[0]);
        $this->assertSame([], $this->open('2026-12-14'));
        $this->create(['date' => '2026-12-15', 'staff' => $this->reyes->id, 'time' => '09:30'])->assertStatus(409)->assertJsonPath('error', 'outside_hours');
    }

    public function test_the_rules_are_saved_in_booking_setup_as_page_rules(): void
    {
        $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'breaks' => [['start' => '12:00', 'end' => '13:00'], ['start' => '15:00', 'end' => '15:15']],
            'closed_dates' => ['2026-12-25', '2027-01-01', '2026-12-25'], 'chairs' => '3', 'pending_hold_hours' => ''])->assertOk()
            ->assertJsonPath('settings.breaks', [['start' => '12:00', 'end' => '13:00'], ['start' => '15:00', 'end' => '15:15']])
            ->assertJsonPath('settings.closed_dates', ['2026-12-25', '2027-01-01'])->assertJsonPath('settings.chairs', 3)->assertJsonPath('settings.pending_hold_hours', 0);
        $rows = PageSetting::where('page_name', self::PAGE)->where('provider', 'booking')->where('active', true)->pluck('value', 'key')->all();
        $this->assertSame(['12:00-13:00,15:00-15:15', '2026-12-25,2027-01-01', '3', '0'], [$rows['breaks'], $rows['closed_dates'], $rows['chairs'], $rows['pending_hold_hours']]);

        $put = fn (array $in) => $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => self::PAGE] + $in);
        $put(['breaks' => [['start' => '13:00', 'end' => '12:00']]])->assertStatus(422)->assertJsonPath('message', 'Breaks: each has a start before its end (HH:MM).');
        $put(['breaks' => [['start' => '12:00', 'end' => '13:00'], ['start' => '12:30', 'end' => '13:30']]])->assertStatus(422)->assertJsonPath('message', 'Breaks: the breaks overlap.');
        $put(['closed_dates' => ['2026-02-30']])->assertStatus(422)->assertJsonPath('message', 'Closed dates: dates like 2026-12-25.');
        $put(['chairs' => 'two'])->assertStatus(422);
        $put(['pending_hold_hours' => 1000])->assertStatus(422);
        $put(['breaks' => [], 'closed_dates' => [], 'chairs' => null])->assertOk()->assertJsonPath('settings.breaks', [])->assertJsonPath('settings.chairs', null);

        // The buffer is per service, saved with the services.
        $svc = $this->actingAs($this->ceo)->getJson('/bookings/data/setup?page=Luna%20Dental')->json('services');
        $svc[0]['buffer_min'] = 10;
        $this->actingAs($this->ceo)->putJson('/bookings/setup/services', ['page' => self::PAGE, 'services' => $svc])->assertOk()->assertJsonPath('services.0.buffer_min', 10);
        $svc[0]['buffer_min'] = 500;
        $this->actingAs($this->ceo)->putJson('/bookings/setup/services', ['page' => self::PAGE, 'services' => $svc])->assertStatus(422)
            ->assertJsonPath('message', 'Service 1: buffer from 0 to 240 minutes.');
    }
}

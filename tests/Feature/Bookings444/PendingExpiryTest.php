<?php

namespace Tests\Feature\Bookings444;

use App\Models\Appointment;
use App\Models\AppointmentHistory;
use App\Services\Bookings\Bookings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 444 story 8: a pending Messenger booking holds its time for "Pending holds for (hours)" (default 24; blank or 0 =
 * no expiry); then it is cancelled "Not confirmed in time", its time freed, no message sent. New bookings only; a
 * confirmed one keeps its time. Run by the existing scheduler (bookings:remind), bounded and idempotent.
 */
class PendingExpiryTest extends Desk444TestCase
{
    private function at(string $when): void
    {
        $this->travelTo(\Carbon\Carbon::parse($when, 'Asia/Manila'));
    }

    public function test_an_unconfirmed_messenger_booking_is_cancelled_after_24_hours_with_no_message(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->assertSame('2026-12-16 10:00', $this->a($a->id)->hold_until->format('Y-m-d H:i'));

        $this->at('2026-12-16 09:59:00');
        Artisan::call('bookings:remind');
        $this->assertSame('pending', $this->a($a->id)->status);

        $this->at('2026-12-16 10:00:30'); // its reminder is due now too: never sent for a booking that just expired
        Artisan::call('bookings:remind');
        $row = $this->a($a->id);
        $this->assertSame(['cancelled', 'Not confirmed in time', null], [$row->status, $row->cancel_reason, $row->slot_hold]);
        $this->assertSame([], $this->sent, 'no message on expiry');
        $this->assertContains('10:00', $this->open('2026-12-17', $this->reyes->id), 'its time is free');
        $h = AppointmentHistory::where('appointment_id', $a->id)->where('action', 'expire')->sole();
        $this->assertSame(['System', null], [$h->by_label, $h->by_user_id]);
    }

    public function test_a_confirmed_booking_keeps_its_time(): void
    {
        $a = $this->book(['date' => '2026-12-18', 'time' => '10:00 AM']);
        $this->change($a->id, ['action' => 'confirm', 'version' => $this->version($a->id)])->assertOk();
        $this->assertNull($this->a($a->id)->hold_until);
        $this->at('2026-12-17 12:00:00');
        Artisan::call('bookings:remind');
        $this->assertSame('confirmed', $this->a($a->id)->status);

        $this->settings(['auto_confirm' => true]);
        $b = $this->book(['date' => '2026-12-18', 'time' => '2:00 PM', 'psid' => '7002']);
        $this->assertSame(['confirmed', null], [$b->status, $b->hold_until]);
    }

    public function test_the_page_setting_sets_the_hours_and_blank_means_no_expiry(): void
    {
        $this->settings(['pending_hold_hours' => 2]);
        $a = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM']);
        $this->assertSame('2026-12-15 12:00', $this->a($a->id)->hold_until->format('Y-m-d H:i'));

        $this->settings(['pending_hold_hours' => '']);
        $b = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'psid' => '7002']);
        $this->assertNull($b->hold_until);
        $desk = $this->create(['staff' => $this->lim->id, 'time' => '09:00'])->json('booking.id');
        $this->assertNull($this->a($desk)->hold_until, 'a desk booking is confirmed: no expiry');
        $this->at('2026-12-30 10:00:00');
        Artisan::call('bookings:remind');
        $this->assertSame(['cancelled', 'pending', 'confirmed'], [$this->a($a->id)->status, $this->a($b->id)->status, $this->a($desk)->status]);
    }

    public function test_bookings_made_before_this_release_are_untouched(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM']);
        DB::table('appointments')->where('id', $a->id)->update(['hold_until' => null]); // as the migration leaves an older one
        $this->at('2026-12-20 10:00:00');
        Artisan::call('bookings:remind');
        $this->assertSame('pending', $this->a($a->id)->status);
        $this->assertSame(1, $this->a($a->id)->slot_hold);
    }

    public function test_bounded_and_idempotent(): void
    {
        $ids = [];
        foreach (['9:00 AM', '10:00 AM', '11:00 AM'] as $i => $t) $ids[] = $this->book(['date' => '2026-12-17', 'time' => $t, 'staff' => 'Sofia Reyes', 'psid' => (string) (7100 + $i)])->id;
        $this->at('2026-12-16 11:00:00');
        $run = fn (int $limit) => Company::as('likha', fn () => app(Bookings::class)->expirePending('likha', $limit));
        $this->assertSame(2, $run(2));
        $this->assertSame(1, $run(2));
        $this->assertSame(0, $run(2));
        Artisan::call('bookings:remind');
        $this->assertSame(3, AppointmentHistory::where('action', 'expire')->count(), 'one expiry each, ever');
        $this->assertSame(0, Company::as('incepxion', fn () => app(Bookings::class)->expirePending('incepxion')), 'another company has none of these');
    }
}

<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Services\Bookings\Bookings;
use App\Services\Bookings\BookingSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 412 "Reminder": bookings:remind sends a due reminder once per start time (a fake Messenger: no network; amendment
 * 412-3: a moved booking gets one for its new time), moves it on a reschedule, never sends it after a cancel, records a failure, and (amendment 424-2) follows the booking, not the company's type.
 */
class ReminderTest extends BookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        // Spec 444: these pending bookings wait days for their reminder, past the default 24-hour pending hold (tested in Bookings444).
        Company::as('likha', fn () => app(BookingSettings::class)->save(self::PAGE, ['reminder_text' => 'Hi {name}! See you for {service} with {staff} on {date} at {time}.', 'pending_hold_hours' => 0], null));
    }

    private function remind(): void
    {
        $this->assertSame(0, Artisan::call('bookings:remind'), Artisan::output());
    }

    public function test_a_due_reminder_is_sent_once_ever_with_the_placeholders_filled(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'staff' => 'Sofia Reyes']);
        $this->assertSame('2026-12-16 14:00:00', $a->reminder_at->format('Y-m-d H:i:s'));

        $this->remind();
        $this->assertSame([], $this->sent, 'not due yet');

        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 14:02:00', 'Asia/Manila'));
        $this->remind();
        $this->assertCount(1, $this->sent);
        $this->assertSame(['page' => 'Luna Dental', 'page_id' => '5001', 'psid' => '7001',
            'text' => 'Hi Isabel Mendoza! See you for Cleaning with Dr. Sofia Reyes on Thursday, Dec 17 at 2:00 PM.' . "\n\n" . BookingSettings::ASK_NO_BUTTONS], $this->sent[0]); // spec 447: the question to confirm follows (spec 449: Botcake has no buttons)
        $a->refresh();
        $this->assertSame('sent', $a->reminder_status);
        $this->assertNotNull($a->reminder_sent_at);

        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 14:30:00', 'Asia/Manila'));
        $this->remind();
        $this->assertCount(1, $this->sent, 'never twice');

        // Amendment 412-3 (b): a reschedule after it was sent gets one reminder for its new time (never twice for one time).
        Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $a, '2026-12-18', '3:00 PM'));
        $this->assertSame('scheduled', $a->fresh()->reminder_status);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-17 15:05:00', 'Asia/Manila'));
        $this->remind();
        $this->remind();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('Friday, Dec 18 at 3:00 PM', $this->sent[1]['text']);
        $this->assertSame('sent', $a->fresh()->reminder_status);
    }

    public function test_a_reschedule_moves_the_reminder_and_a_cancel_turns_it_off(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM']);
        $a = Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $a, '2026-12-18', '9:00 AM'));
        $this->assertSame('2026-12-17 09:00:00', $a->reminder_at->format('Y-m-d H:i:s'));
        $this->assertSame('scheduled', $a->reminder_status);

        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 14:05:00', 'Asia/Manila'));
        $this->remind();
        $this->assertSame([], $this->sent, 'the old reminder time does nothing');

        $b = $this->book(['date' => '2026-12-18', 'time' => '2:00 PM', 'psid' => '7002']);
        Company::as('likha', fn () => app(Bookings::class)->setStatus($b, 'cancel', 'Changed plans'));
        $this->assertSame('off', $b->fresh()->reminder_status);

        $this->travelTo(\Carbon\Carbon::parse('2026-12-17 14:05:00', 'Asia/Manila'));
        $this->remind();
        $this->assertSame(['7001'], array_column($this->sent, 'psid'), 'the moved one at its new time; never the cancelled one');
    }

    public function test_a_failed_send_is_recorded_and_not_tried_again(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM']);
        $this->failWith = 'Outside the 24-hour window';
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 14:02:00', 'Asia/Manila'));
        $this->remind();
        $a->refresh();
        $this->assertSame('failed', $a->reminder_status);
        $this->assertSame('Outside the 24-hour window', $a->reminder_error);

        $this->failWith = null;
        $this->remind();
        $this->assertCount(1, $this->sent, 'one try per booking');
    }

    public function test_a_claim_left_sending_becomes_failed_and_nothing_is_sent_while_sends_are_off(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM']);
        $b = $this->book(['date' => '2026-12-17', 'time' => '3:00 PM', 'psid' => '7002']);
        Appointment::whereKey($a->id)->update(['reminder_status' => 'sending', 'updated_at' => now()]);

        config(['services.chatbot.replies_enabled' => false]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 15:10:00', 'Asia/Manila'));
        $this->remind();
        $this->assertSame([], $this->sent);
        $this->assertSame('failed', $a->fresh()->reminder_status, 'a dead claim is failed, never resent');
        $this->assertSame('scheduled', $b->fresh()->reminder_status, 'waits for the sends to be on');

        config(['services.chatbot.replies_enabled' => true]);
        $this->remind();
        $this->assertSame(['7002'], array_column($this->sent, 'psid'));
    }

    /** Amendment 424-2: reminders follow the booking, not the company: one made as an appointment is still reminded. */
    public function test_a_booking_still_gets_its_reminder_after_its_company_turns_orders(): void
    {
        $this->book(['date' => '2026-12-17', 'time' => '2:00 PM']);
        \App\Support\BusinessType::set('likha', 'orders');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 14:02:00', 'Asia/Manila'));
        $this->remind();
        $this->assertSame(['7001'], array_column($this->sent, 'psid'));
    }
}

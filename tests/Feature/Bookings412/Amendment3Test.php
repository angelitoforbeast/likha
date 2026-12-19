<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Services\Bookings\Bookings;
use App\Services\Bookings\BookingSettings;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;

/**
 * Amendment 412-3 (a) staff add and change bookings by default, removable per role; the setup stays the CEO's and the
 * Owner's. (b) a booking made or moved inside the reminder lead gets its reminder at once; never twice for one start; a
 * moved booking gets one for its new time. Now is Tuesday 2026-12-15 10:00 Manila.
 */
class Amendment3Test extends BookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->allowIp('likha', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        // The owner's example: a one-hour reminder; same-day bookings allowed (minimum notice 0).
        Company::as('likha', fn () => app(BookingSettings::class)->save(self::PAGE, ['reminder_lead_min' => 60, 'min_notice_min' => 0], null));
    }

    private function remind(): void
    {
        $this->assertSame(0, Artisan::call('bookings:remind'), Artisan::output());
    }

    public function test_a_staff_role_adds_and_changes_bookings_out_of_the_box_and_the_ceo_can_remove_it(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Marketing Staff 1', 'Data Encoder - OIC', 'Data Encoder'] as $role) {
            $this->assertTrue(\App\Support\NavAccess::allows($role, '/bookings'), $role . ': on by default');
        }
        $staff = $this->person('likha', 'Data Encoder');
        $id = $this->actingAs($staff)->postJson('/bookings/appointments', ['page' => self::PAGE, 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '9:00 AM',
            'customer_name' => 'Walk-in Ana'])->assertStatus(201)->json('booking.id');
        $this->assertSame('Walk-in Ana', Appointment::findOrFail($id)->customer_name);
        $this->actingAs($staff)->patchJson('/bookings/appointments/' . $id, ['action' => 'reschedule', 'date' => '2026-12-16', 'time' => '2:00 PM'])->assertOk();
        $this->assertSame('14:00', Appointment::findOrFail($id)->starts_at->format('H:i'));
        $this->actingAs($staff)->patchJson('/bookings/appointments/' . $id, ['action' => 'cancel', 'reason' => 'Moved away'])->assertOk();

        // The setup stays the CEO's and the Owner's.
        $this->actingAs($staff)->get('/bookings/setup')->assertNotFound();
        $this->actingAs($staff)->putJson('/bookings/setup/services', ['page' => self::PAGE, 'services' => []])->assertForbidden();
        $this->actingAs($staff)->putJson('/bookings/setup/staff', ['page' => self::PAGE, 'staff' => []])->assertForbidden();
        $this->actingAs($staff)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'slot_step' => 30])->assertForbidden();
        $this->actingAs($staff)->postJson('/bookings/setup/business-type', ['business_type' => 'orders'])->assertForbidden();
        $this->actingAs($staff)->postJson('/bookings/setup/flow', ['page' => self::PAGE])->assertForbidden();

        // Removed for the role in the permission map: no calendar, no add, no change.
        $this->navDenies('Data Encoder');
        $this->actingAs($staff)->get('/bookings')->assertForbidden();
        $this->actingAs($staff)->postJson('/bookings/appointments', ['page' => self::PAGE, 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '9:00 AM',
            'customer_name' => 'Walk-in Ben'])->assertForbidden();
        $this->assertSame(1, Appointment::count());
        // Another role keeps it.
        $this->actingAs($this->person('likha', 'Marketing Staff 1'))->get('/bookings')->assertOk();
    }

    public function test_the_nav_default_and_the_migration_turn_it_on_for_every_role(): void
    {
        $link = \Illuminate\Support\Facades\DB::table('nav_links')->where('key', 'bookings')->first();
        $rows = \Illuminate\Support\Facades\DB::table('nav_link_role_visibility')->where('nav_link_id', $link->id)->pluck('is_visible', 'role')->map(fn ($v) => (bool) $v)->all();
        // The 412 migration writes the role's pre-419 spelling "Marketing" (migration 419200, not run here, renames it).
        foreach (['CEO', 'Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder - OIC', 'Data Encoder'] as $role) $this->assertTrue($rows[$role] ?? false, $role);
        $default = collect(\App\Models\NavLink::defaultData())->firstWhere('key', 'bookings');
        $this->assertSame(['CEO', 'Admin', 'Marketing - OIC', 'Marketing Staff 1', 'Data Encoder - OIC', 'Data Encoder'], $default['visible']);
    }

    public function test_a_booking_inside_the_reminder_lead_is_reminded_at_once_and_only_once(): void
    {
        // 10:30 today is half an hour away, inside the one-hour lead.
        $a = $this->book(['date' => '2026-12-15', 'time' => '10:30 AM']);
        $this->assertSame(['scheduled', null, '2026-12-15 10:00'], [$a->reminder_status, $a->reminder_error, $a->reminder_at->format('Y-m-d H:i')]);
        $this->remind();
        $this->assertCount(1, $this->sent, 'at once: the next run');
        $this->assertStringContainsString('Tuesday, Dec 15 at 10:30 AM', $this->sent[0]['text']);
        $this->assertSame(['2026-12-15 10:30'], $a->fresh()->remindedStarts());
        $this->travelTo(Carbon::parse('2026-12-15 10:05:00', 'Asia/Manila'));
        $this->remind();
        $this->assertCount(1, $this->sent, 'never twice');

        // A booking well ahead: at the lead, as before.
        $b = $this->book(['date' => '2026-12-16', 'time' => '2:00 PM', 'psid' => '7002']);
        $this->assertSame('2026-12-16 13:00', $b->reminder_at->format('Y-m-d H:i'));
        $this->remind();
        $this->assertCount(1, $this->sent);
    }

    public function test_a_moved_booking_gets_one_reminder_for_its_new_time_never_twice_for_one_time(): void
    {
        // Spec 444: kept pending past the default 24-hour pending hold (tested in Bookings444).
        Company::as('likha', fn () => app(\App\Services\Bookings\BookingSettings::class)->save(self::PAGE, ['pending_hold_hours' => 0], null));
        $a = $this->book(['date' => '2026-12-15', 'time' => '10:30 AM']);
        $this->remind();
        $this->assertCount(1, $this->sent);

        // Moved to 11:00 today (inside the lead): one reminder for the new time, at once.
        $a = Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $a->fresh(), '2026-12-15', '11:00 AM'));
        $this->assertSame('scheduled', $a->reminder_status);
        $this->remind();
        $this->remind();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('at 11:00 AM', $this->sent[1]['text']);

        // Moved back to 10:30: that time was already reminded, so nothing more.
        $a = Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $a->fresh(), '2026-12-15', '10:30 AM'));
        $this->assertSame('sent', $a->reminder_status);
        $this->remind();
        $this->assertCount(2, $this->sent);

        // Moved to tomorrow (outside the lead): at the lead before the new time.
        $a = Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $a->fresh(), '2026-12-16', '3:00 PM'));
        $this->assertSame(['scheduled', '2026-12-16 14:00'], [$a->reminder_status, $a->reminder_at->format('Y-m-d H:i')]);
        $this->travelTo(Carbon::parse('2026-12-16 14:00:30', 'Asia/Manila'));
        $this->remind();
        $this->assertCount(3, $this->sent);
        $this->assertSame(['2026-12-15 10:30', '2026-12-15 11:00', '2026-12-16 15:00'], $a->fresh()->remindedStarts());
    }

    public function test_a_booking_moved_while_its_reminder_is_being_sent_keeps_the_reminder_of_its_new_time(): void
    {
        $a = $this->book(['date' => '2026-12-15', 'time' => '10:30 AM']);
        // The runner claimed it; then staff moved it before the send finished.
        Appointment::whereKey($a->id)->update(['reminder_status' => 'sending']);
        $moved = Company::as('likha', fn () => app(Bookings::class)->reschedule('likha', $a->fresh(), '2026-12-16', '3:00 PM'));
        $this->assertSame('scheduled', $moved->reminder_status);
        $sender = new \ReflectionMethod(\App\Services\Bookings\Reminders::class, 'sent');
        $sender->invoke(app(\App\Services\Bookings\Reminders::class), $a); // the send of the old 10:30 time finishes
        $this->assertSame(['scheduled', ['2026-12-15 10:30']], [$a->fresh()->reminder_status, $a->fresh()->remindedStarts()]);
    }

    public function test_the_reminder_runs_every_minute(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'bookings:remind'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }
}

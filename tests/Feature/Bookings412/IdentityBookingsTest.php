<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Spec 412 "Identity API for the bot": the booking routes under /api/gateway/site/identity/bookings, signed as every
 * identity route; rights per role (the permission map of /bookings to view and use, CEO/Owner always; setup writes
 * CEO/Owner only), the actor's own company only, the team pages filter on the page picker, the hours clash flow.
 */
class IdentityBookingsTest extends BookingTestCase
{
    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->ceo = $this->person('likha', 'CEO');
    }

    private function id(string $method, string $path, User $actor, ?array $body = null): TestResponse
    {
        // The bot sends the canonical query (sorted, RFC 3986), which is what is signed.
        if (str_contains($path, '?')) {
            [$p, $q] = explode('?', $path, 2);
            $path = $p . '?' . \App\Services\SiteRead\SiteReadSigning::canonical($q)[0];
        }

        return $this->api($method, 'bookings' . $path, $body, $actor);
    }

    public function test_the_ceo_reads_the_calendar_the_day_and_the_open_times_in_the_documented_shapes(): void
    {
        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes', 'phone' => '0917 111 2222']);
        $this->book(['date' => '2026-12-16', 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Makati']]);
        $this->book(['date' => '2026-12-16', 'time' => '3:00 PM', 'psid' => '7003', 'customer_name' => 'Ana Cruz']);

        $cal = $this->id('GET', '/calendar?page=' . rawurlencode('luna dental') . '&month=2026-12', $this->ceo);
        $this->assertSame(200, $cal->status(), $cal->getContent());
        $cal = $cal->json();
        $this->assertSame('Luna Dental', $cal['page']);
        $this->assertSame('December 2026', $cal['label']);
        $this->assertSame('3 bookings across 1 day this month', $cal['subtitle']);
        $this->assertSame([['date' => '2026-12-16', 'count' => 3, 'chips' => [
            ['service_id' => $this->cleaning->id, 'name' => 'Cleaning', 'color' => 'green'], ['service_id' => $this->filling->id, 'name' => 'Filling', 'color' => 'blue'],
        ], 'more' => 1, 'clashes' => 0]], $cal['days']);
        $this->assertSame('All times in Manila (GMT+8)', $cal['timezone']);
        $this->assertSame([['key' => 'luna dental', 'name' => 'Luna Dental']], $cal['pages']);
        $this->assertSame(['Cleaning', 'Filling'], array_column($cal['services'], 'name'));

        $only = $this->id('GET', '/calendar?page=Luna%20Dental&month=2026-12&service=' . $this->filling->id, $this->ceo)->assertOk()->json();
        $this->assertSame(1, $only['total']);

        $day = $this->id('GET', '/day?page=Luna%20Dental&date=2026-12-16', $this->ceo)->assertOk()->json();
        $this->assertSame('Wednesday, Dec 16', $day['heading']);
        $this->assertSame('3 bookings · 3 from Messenger', $day['summary']);
        $card = $day['cards'][0];
        $this->assertSame(['id', 'date', 'time', 'starts_at', 'ends_at', 'duration_min', 'status', 'status_label', 'source', 'source_label', 'customer_name', 'phone', 'psid', 'notes',
            'cancel_reason', 'service', 'staff', 'fields', 'reminder', 'clash', 'conversation_url', 'actions',
            // Spec 444: the desk's keys, after the ones the bot reads.
            'kind', 'ends_time', 'start_value', 'end_value', 'contact_name', 'version', 'statuses', 'can_edit', 'can_cancel', 'history'], array_keys($card));
        $this->assertSame($a->id, $card['id']);
        $this->assertSame('10:00 AM', $card['time']);
        $this->assertSame('Dr. Sofia Reyes', $card['staff']['label']);
        $this->assertSame('/chatbot/inbox?page_id=5001&psid=7001', $card['conversation_url']);
        // Amendment 412-3 (b): booked inside the reminder lead, so the reminder is due at once (the next bookings:remind run).
        $this->assertSame('scheduled', $card['reminder']['status']);
        $this->assertSame('2026-12-15 10:00', $card['reminder']['at']);
        $this->assertSame([['key' => 'preferred_branch', 'label' => 'Preferred branch', 'value' => 'Makati']], $day['cards'][1]['fields']);

        $open = $this->id('GET', '/open-times?page=Luna%20Dental&date=2026-12-16&service=' . $this->cleaning->id . '&staff=' . $this->reyes->id, $this->ceo)->assertOk()->json();
        $this->assertSame(['date', 'day', 'service', 'count', 'times'], array_keys($open));
        $this->assertSame(['time' => '9:00 AM', 'value' => '09:00', 'staff_id' => $this->reyes->id, 'staff' => 'Dr. Sofia Reyes'], $open['times'][0]);
        $this->assertNotContains('10:00 AM', array_column($open['times'], 'time'));
    }

    public function test_add_booking_and_the_card_actions_through_the_api(): void
    {
        $r = $this->id('POST', '', $this->ceo, ['page' => 'Luna Dental', 'service' => $this->cleaning->id, 'staff' => $this->lim->id, 'date' => '2026-12-18', 'time' => '09:00',
            'customer_name' => 'Walk-in <b>Paolo</b>', 'phone' => '0918 000 1111', 'notes' => "Sensitive teeth\nPrefers mornings"])->assertOk();
        $card = $r->json('booking');
        $this->assertSame('confirmed', $card['status'], 'staff bookings are confirmed');
        $this->assertSame('manual', $card['source']);
        $this->assertSame('Walk-in <b>Paolo</b>', $card['customer_name'], 'kept as text; the screens render it as text');
        $this->assertNull($card['conversation_url']);
        $id = $card['id'];

        $this->id('PATCH', '/' . $id, $this->ceo, ['action' => 'reschedule', 'date' => '2026-12-18', 'time' => '10:30'])->assertOk()->assertJsonPath('booking.time', '10:30 AM');
        $this->id('PATCH', '/' . $id, $this->ceo, ['action' => 'reschedule', 'date' => '2026-12-19', 'time' => '10:30'])->assertStatus(409)->assertJsonPath('error', 'outside_hours');
        $this->id('PATCH', '/' . $id, $this->ceo, ['action' => 'done'])->assertOk()->assertJsonPath('booking.status', 'done');
        $this->id('PATCH', '/' . $id, $this->ceo, ['action' => 'nonsense'])->assertStatus(422)->assertJsonPath('error', 'invalid');

        $m = $this->book(['date' => '2026-12-18', 'time' => '2:00 PM']);
        $this->id('PATCH', '/' . $m->id, $this->ceo, ['action' => 'confirm'])->assertOk()->assertJsonPath('booking.status', 'confirmed');
        $this->id('PATCH', '/' . $m->id, $this->ceo, ['action' => 'reminder', 'reminder_at' => '2026-12-17 18:00'])->assertOk()
            ->assertJsonPath('booking.reminder.status', 'scheduled')->assertJsonPath('booking.reminder.at', '2026-12-17 18:00');
        $this->id('PATCH', '/' . $m->id, $this->ceo, ['action' => 'reminder', 'reminder_at' => '2026-12-19 18:00'])->assertStatus(422);
        $this->id('PATCH', '/' . $m->id, $this->ceo, ['action' => 'reminder', 'reminder_off' => true])->assertOk()->assertJsonPath('booking.reminder.status', 'off');
        $this->id('PATCH', '/' . $m->id, $this->ceo, ['action' => 'no_show'])->assertOk()->assertJsonPath('booking.actions', []);
    }

    public function test_rights_per_role(): void
    {
        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM']);
        $owner = $this->person('likha', 'Owner');
        $staff = $this->person('likha', 'Marketing');
        $admin = $this->person('likha', 'Admin');

        // Amendment 412-3 (a): on for staff out of the box; once the CEO removes the role's row it sees nothing.
        $this->id('GET', '/calendar?page=Luna%20Dental', $staff)->assertOk();
        $this->navDenies('Marketing');
        $this->assertError($this->id('GET', '/calendar?page=Luna%20Dental', $staff), 403, 'forbidden');
        $this->assertError($this->id('PATCH', '/' . $a->id, $staff, ['action' => 'confirm']), 403, 'forbidden');

        // The CEO turns Bookings back on for Marketing: view and use, no setup writes.
        $this->navAllows('Marketing');
        $this->id('GET', '/calendar?page=Luna%20Dental', $staff)->assertOk();
        $this->id('PATCH', '/' . $a->id, $staff, ['action' => 'confirm'])->assertOk();
        $this->id('POST', '', $staff, ['page' => 'Luna Dental', 'service' => 'Cleaning', 'date' => '2026-12-17', 'time' => '9:00 AM', 'customer_name' => 'Walk-in'])->assertOk();
        $this->assertFalse($this->id('GET', '/setup?page=Luna%20Dental', $staff)->assertOk()->json('can_edit'));
        $this->assertError($this->id('PUT', '/setup/services', $staff, ['page' => 'Luna Dental', 'services' => []]), 403, 'forbidden');
        $this->assertError($this->id('PUT', '/setup/settings', $staff, ['page' => 'Luna Dental', 'slot_step' => 30]), 403, 'forbidden');
        $this->assertError($this->id('PUT', '/setup/staff/' . $this->reyes->id . '/hours', $staff, ['page' => 'Luna Dental', 'weekly' => []]), 403, 'forbidden');
        // Admin: on by default too (amendment 412-3 (a)), until the CEO removes it.
        $this->id('GET', '/calendar?page=Luna%20Dental', $admin)->assertOk();
        $this->navDenies('Admin');
        $this->assertError($this->id('GET', '/calendar?page=Luna%20Dental', $admin), 403, 'forbidden');

        // The Owner, like the CEO, changes the setup.
        $setup = $this->id('PUT', '/setup/settings', $owner, ['page' => 'Luna Dental', 'slot_step' => 30, 'reminder_text' => 'See you {date} at {time}.'])->assertOk()->json();
        $this->assertSame(30, $setup['settings']['slot_step']);
        // Spec 436 (was: the company's business_type): the page's type; the company's type is not in the setup data.
        $this->assertSame('appointments', $setup['page_type']);
        $this->assertArrayNotHasKey('business_type', $setup);
        $this->id('PUT', '/setup/settings', $this->ceo, ['page' => 'Luna Dental', 'slot_step' => 7])->assertStatus(422)->assertJsonPath('error', 'invalid');
    }

    public function test_company_scope_and_the_business_type(): void
    {
        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM']);
        $theirCeo = $this->person('incepxion', 'CEO');

        // Incepxion is an Orders company: no bookings at all.
        $this->assertError($this->id('GET', '/calendar?page=Luna%20Dental', $theirCeo), 404, 'not_found');

        // As an Appointments company it still never reaches Likha's page or booking.
        \App\Support\BusinessType::set('incepxion', 'appointments');
        $this->fbPage('Sol Spa', '6001', 'incepxion');
        $this->assertError($this->id('GET', '/calendar?page=Luna%20Dental', $theirCeo), 404, 'not_found');
        $this->assertError($this->id('PATCH', '/' . $a->id, $theirCeo, ['action' => 'cancel']), 404, 'not_found');
        $this->assertSame(['Sol Spa'], array_column($this->id('GET', '/calendar?page=Sol%20Spa', $theirCeo)->assertOk()->json('pages'), 'name'));
        $this->assertSame('pending', $a->fresh()->status);

        // Likha switched back to Orders: amendment 424-1, its bookings stay to see and change; a new one is not_found.
        \App\Support\BusinessType::set('likha', 'orders');
        $this->id('GET', '/day?page=Luna%20Dental&date=2026-12-16', $this->ceo)->assertOk();
        $this->assertError($this->id('POST', '', $this->ceo, ['page' => 'Luna Dental', 'service' => 'Cleaning', 'date' => '2026-12-17', 'time' => '9:00 AM', 'customer_name' => 'Walk-in']), 404, 'not_found');
    }

    public function test_an_hours_change_that_clashes_shows_the_bookings_first_then_marks_them(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '3:00 PM', 'staff' => 'Sofia Reyes']);
        $week = [];
        foreach ([1, 2, 3, 4, 5] as $d) $week[$d] = [['start' => '09:00', 'end' => '12:00']];

        $j = $this->assertError($this->id('PUT', '/setup/staff/' . $this->reyes->id . '/hours', $this->ceo, ['page' => 'Luna Dental', 'weekly' => $week]), 409, 'clashes');
        $this->assertCount(1, $j['clashes']);
        $this->assertSame($a->id, $j['clashes'][0]['id']);
        $this->assertSame('17:00', $this->id('GET', '/setup?page=Luna%20Dental', $this->ceo)->json('staff.0.hours.weekly.4.1.end'), 'nothing saved before the confirm');
        $this->assertFalse((bool) $a->fresh()->clash);

        $r = $this->id('PUT', '/setup/staff/' . $this->reyes->id . '/hours', $this->ceo, ['page' => 'Luna Dental', 'weekly' => $week, 'confirm' => true])->assertOk()->json();
        $this->assertSame(1, $r['clashes']);
        $this->assertTrue((bool) $a->fresh()->clash);
        $cal = $this->id('GET', '/calendar?page=Luna%20Dental&month=2026-12', $this->ceo)->json();
        $this->assertSame(1, $cal['clashes'], 'the count in the header');
        $this->assertSame(1, $cal['days'][0]['clashes']);
        $this->assertTrue($this->id('GET', '/day?page=Luna%20Dental&date=2026-12-17', $this->ceo)->json('cards.0.clash'), 'the badge');

        // Rescheduling into the hours clears it.
        $this->id('PATCH', '/' . $a->id, $this->ceo, ['action' => 'reschedule', 'date' => '2026-12-17', 'time' => '9:00 AM'])->assertOk()->assertJsonPath('booking.clash', false)
            ->assertJsonPath('clashes', 0);
    }

    public function test_the_page_picker_follows_the_team_pages(): void
    {
        $this->fbPage('Sol Spa', '5002');
        $this->navAllows('Marketing');
        $lead = $this->person('likha', 'Marketing - OIC');
        $staff = $this->person('likha', 'Marketing', name: 'Sam Staff');
        $this->w($this->ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']])->assertOk();
        $top = $this->box($this->ceo, 'CEO');
        $this->fill($this->ceo, $top, $this->ceo);
        $t = $this->box($this->ceo, 'Team Leader', $top);
        $this->level($this->ceo, $t, 'team-leader')->assertOk();
        $this->fill($this->ceo, $t, $lead);
        $s = $this->box($this->ceo, 'Staff', $t);
        $this->level($this->ceo, $s, 'staff')->assertOk();
        $this->fill($this->ceo, $s, $staff);
        $this->team($this->ceo, $t, ['name' => 'Spa', 'pages' => ['Sol Spa']])->assertOk();

        $this->assertSame(['Luna Dental', 'Sol Spa'], array_column($this->id('GET', '/calendar?page=Sol%20Spa', $this->ceo)->assertOk()->json('pages'), 'name'));
        $this->assertSame(['Sol Spa'], array_column($this->id('GET', '/calendar?page=Sol%20Spa', $staff)->assertOk()->json('pages'), 'name'));
        $this->assertError($this->id('GET', '/calendar?page=Luna%20Dental', $staff), 404, 'not_found');
        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM']);
        $this->assertError($this->id('PATCH', '/' . $a->id, $staff, ['action' => 'cancel']), 404, 'not_found');
        $this->assertSame('pending', Appointment::find($a->id)->status);
    }
}

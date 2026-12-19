<?php

namespace Tests\Feature\Bookings412;

use App\Support\BusinessType;
use App\Support\Company;
use App\Support\NavMenu;
use App\Support\PageType;

require_once __DIR__ . '/BookingTestCase.php';

/**
 * Spec 424: the type of each page (Orders or Appointments) and the bookings that follow it. Likha is an Appointments
 * company here (Luna Dental, the BookingTestCase page); Incepxion is an Orders company with two pages: Kape Shop (Orders)
 * and Glow Spa, made an Appointments page.
 */
class PageType424Test extends BookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->fbPage('Kape Shop', '6001', 'incepxion');
        $this->fbPage('Glow Spa', '6002', 'incepxion');
        $this->allowIp('likha', '203.0.113.9');
        $this->allowIp('incepxion', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    }

    private function spa(): void
    {
        Company::as('incepxion', fn () => $this->assertNull(PageType::set('Glow Spa', 'appointments', null)));
    }

    public function test_424_a_page_without_a_type_takes_its_company_type_and_a_set_type_wins(): void
    {
        $this->assertSame('appointments', Company::as('likha', fn () => PageType::of(self::PAGE)), 'an Appointments company: its pages take appointments');
        $this->assertSame('orders', Company::as('incepxion', fn () => PageType::of('Kape Shop')), 'an Orders company: Orders');
        $this->spa();
        $this->assertSame('appointments', Company::as('incepxion', fn () => PageType::of('Glow Spa')));
        $this->assertSame('orders', Company::as('incepxion', fn () => PageType::of('Kape Shop')));
        // A wrong type is refused; the company's type never changes with a page's.
        $this->assertNotNull(Company::as('incepxion', fn () => PageType::set('Kape Shop', 'shop', null)));
        $this->assertSame('orders', BusinessType::of('incepxion'));
        $this->assertSame(['Glow Spa' => 'appointments', 'Kape Shop' => 'orders'], Company::as('incepxion', fn () => PageType::ofPages(['Glow Spa', 'Kape Shop'])));
    }

    public function test_424_bookings_open_for_an_orders_company_with_one_appointments_page_and_only_for_that_page(): void
    {
        $ceo = $this->person('incepxion', 'CEO');
        $keys = fn () => Company::as('incepxion', fn () => NavMenu::links('CEO', (int) $ceo->id)->pluck('key')->all());
        BusinessType::set('likha', 'orders');
        $this->assertNotContains('bookings', $keys(), 'no Appointments page: no Bookings');
        $this->actingAs($ceo)->getJson('/bookings/data/calendar')->assertNotFound();

        $this->spa();
        $this->assertTrue((bool) \Illuminate\Support\Facades\DB::table('nav_links')->where('key', 'bookings')->value('is_active'), 'the server link is on');
        $this->assertContains('bookings', $keys());
        $this->actingAs($ceo)->get('/bookings')->assertOk()->assertSee('data-page="Glow Spa"', false)->assertDontSee('Kape Shop');
        // No page asked: the first Appointments page the person sees (the bot no longer guesses).
        $this->actingAs($ceo)->getJson('/bookings/data/calendar?month=2026-12')->assertOk()->assertJsonPath('page', 'Glow Spa')
            ->assertJsonPath('pages', [['key' => Company::pageKey('Glow Spa'), 'name' => 'Glow Spa']]);
        $this->actingAs($ceo)->getJson('/bookings/data/setup')->assertOk()->assertJsonPath('page', 'Glow Spa');
        // An Orders page: not found, on every booking API.
        $this->actingAs($ceo)->getJson('/bookings/data/calendar?page=Kape%20Shop')->assertNotFound();
        $this->actingAs($ceo)->getJson('/bookings/data/setup?page=Kape%20Shop')->assertNotFound();
        $this->actingAs($ceo)->getJson('/bookings/data/open-times?page=Kape%20Shop&date=2026-12-16&service=x')->assertNotFound();
        $this->actingAs($ceo)->postJson('/bookings/appointments', ['page' => 'Kape Shop', 'service' => 'x', 'date' => '2026-12-16', 'time' => '10:00 AM', 'customer_name' => 'A'])->assertNotFound();
        $this->actingAs($ceo)->postJson('/bookings/setup/flow', ['page' => 'Kape Shop'])->assertNotFound();
        $this->actingAs($ceo)->get('/bookings/setup')->assertOk()->assertSee('Glow Spa')->assertDontSee('Kape Shop');
    }

    public function test_424_an_appointments_company_page_set_to_orders_leaves_the_pickers(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->fbPage('Luna Shop', '5002', 'likha');
        Company::as('likha', fn () => $this->assertNull(PageType::set('Luna Shop', 'orders', null)));
        $pages = $this->actingAs($ceo)->getJson('/bookings/data/calendar?month=2026-12')->assertOk()->json('pages');
        $this->assertSame([self::PAGE], array_column($pages, 'name'));
        $this->actingAs($ceo)->getJson('/bookings/data/day?page=Luna%20Shop&date=2026-12-16')->assertNotFound();
    }

    public function test_424_1_a_page_switched_back_to_orders_keeps_its_bookings_but_takes_no_new_ones(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $id = $this->actingAs($ceo)->postJson('/bookings/appointments', ['page' => self::PAGE, 'service' => 'Cleaning', 'date' => '2026-12-16', 'time' => '9:00 AM',
            'customer_name' => 'Walk-in Ana'])->assertStatus(201)->json('booking.id');
        // The page and the company both go back to Orders: the booking is still there to see, change and cancel.
        Company::as('likha', fn () => $this->assertNull(PageType::set(self::PAGE, 'orders', null)));
        BusinessType::set('likha', 'orders');
        $this->assertTrue(PageType::companyHasAppointments('likha'), 'a company with bookings keeps its Bookings');
        $this->assertContains('bookings', Company::as('likha', fn () => NavMenu::links('CEO', (int) $ceo->id)->pluck('key')->all()));
        $cal = $this->actingAs($ceo)->getJson('/bookings/data/calendar?month=2026-12')->assertOk();
        $this->assertSame(self::PAGE, $cal->json('page'), 'no page asked: the page with bookings');
        $this->assertSame([self::PAGE], array_column($cal->json('pages'), 'name'));
        $this->actingAs($ceo)->getJson('/bookings/data/day?page=' . rawurlencode(self::PAGE) . '&date=2026-12-16')->assertOk()->assertSee('Walk-in Ana');
        $this->actingAs($ceo)->patchJson('/bookings/appointments/' . $id, ['action' => 'reschedule', 'date' => '2026-12-16', 'time' => '2:00 PM'])->assertOk();
        $this->actingAs($ceo)->getJson('/bookings/data/open-times?page=' . rawurlencode(self::PAGE) . '&date=2026-12-17&service=Cleaning&booking=' . $id)->assertOk();
        $this->actingAs($ceo)->patchJson('/bookings/appointments/' . $id, ['action' => 'cancel', 'reason' => 'Moved away'])->assertOk();
        $this->assertSame('cancelled', \App\Models\Appointment::findOrFail($id)->status);
        // No new booking, no open times for one, no setup.
        $this->actingAs($ceo)->getJson('/bookings/data/open-times?page=' . rawurlencode(self::PAGE) . '&date=2026-12-17&service=Cleaning')->assertNotFound();
        $this->actingAs($ceo)->postJson('/bookings/appointments', ['page' => self::PAGE, 'service' => 'Cleaning', 'date' => '2026-12-17', 'time' => '9:00 AM',
            'customer_name' => 'B'])->assertNotFound();
        $this->actingAs($ceo)->getJson('/bookings/data/setup?page=' . rawurlencode(self::PAGE))->assertNotFound();
        $this->assertNull(Company::as('likha', fn () => \App\Services\Bookings\BookingPages::ofCompanyPage('likha', self::PAGE)), 'the flow API takes no Orders page');
    }

    public function test_424_2_reminders_follow_the_page_an_appointments_page_of_an_orders_company_gets_them(): void
    {
        $this->spa();
        Company::as('incepxion', function () {
            $setup = app(\App\Services\Bookings\BookingSetup::class);
            $setup->saveServices('incepxion', 'Glow Spa', [['name' => 'Facial', 'duration_min' => 60, 'price' => 1200, 'color' => 'green']], null);
            $setup->saveStaff('incepxion', 'Glow Spa', [['name' => 'Mia Cruz', 'title' => '']], null);
            $week = [];
            foreach ([1, 2, 3, 4, 5] as $d) $week[$d] = [['start' => '09:00', 'end' => '18:00']];
            $setup->saveHours('incepxion', $setup->staff('incepxion', 'Glow Spa')[0], ['weekly' => $week], false);
            // Spec 444: no pending hold here (these pending bookings wait more than a day for their reminder).
            app(\App\Services\Bookings\BookingSettings::class)->save('Glow Spa', ['reminder_text' => 'Hi {name}! {service} at {time}.', 'pending_hold_hours' => 0], null);
        });
        $this->assertSame('orders', BusinessType::of('incepxion'));
        $in = ['customer_name' => 'Ana', 'psid' => '8001', 'service' => 'Facial'];
        // A late booking (sooner than the reminder lead): its reminder goes at the next run (412-3).
        $late = $this->book(['date' => '2026-12-15', 'time' => '3:00 PM'] + $in, 'messenger', 'incepxion', 'Glow Spa');
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('bookings:remind'));
        $this->assertSame([['page' => 'Glow Spa', 'page_id' => '6002', 'psid' => '8001', 'text' => 'Hi Ana! Facial at 3:00 PM.' . "\n\n" . \App\Services\Bookings\BookingSettings::ASK_NO_BUTTONS]], $this->sent); // spec 447: the question to confirm follows (spec 449: Botcake has no buttons)
        $this->assertSame('sent', $late->fresh()->reminder_status);

        // A booking of a page switched back to Orders still gets its reminder while it is booked; a cancelled one none.
        $kept = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'psid' => '8002'] + $in, 'messenger', 'incepxion', 'Glow Spa');
        $gone = $this->book(['date' => '2026-12-17', 'time' => '4:00 PM', 'psid' => '8003'] + $in, 'messenger', 'incepxion', 'Glow Spa');
        Company::as('incepxion', fn () => app(\App\Services\Bookings\Bookings::class)->setStatus($gone, 'cancel', 'Moved away', null));
        Company::as('incepxion', fn () => $this->assertNull(PageType::set('Glow Spa', 'orders', null)));
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 16:30:00', 'Asia/Manila'));
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('bookings:remind'));
        $this->assertSame(['8001', '8002'], array_column($this->sent, 'psid'));
        $this->assertSame('sent', $kept->fresh()->reminder_status);
        $this->assertNotSame('sent', $gone->fresh()->reminder_status);
    }

    public function test_424_2_the_reminder_run_reads_only_the_companys_rows_with_a_reminder_to_send(): void
    {
        // Kape Shop is an Orders page with no bookings: the run sends nothing and reads only the reminder index range.
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$queries) { if (str_contains($q->sql, 'appointments')) $queries[] = $q->sql; });
        $this->assertSame(['sent' => 0, 'failed' => 0, 'skipped' => false], app(\App\Services\Bookings\Reminders::class)->run('incepxion'));
        $this->assertCount(1, $queries, 'one check when nothing is due');
        $this->assertMatchesRegularExpression('/"reminder_status" in \(\?, \?\)/', $queries[0]);
        $this->assertStringContainsString('host_scope', $queries[0], 'company-scoped');
        $this->assertSame([], $this->sent);
    }

    public function test_424_the_editor_of_an_appointments_page_brings_its_booking_services_for_generate(): void
    {
        $ceo = $this->person('likha', 'CEO');
        // A page of the page settings list has a Botcake token too.
        \Illuminate\Support\Facades\DB::table('page_settings')->insert(['page_name' => self::PAGE, 'provider' => 'botcake', 'key' => 'token', 'value' => 'tok', 'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $page = $this->actingAs($ceo)->getJson('/chatbot/pages-api/page?page=' . rawurlencode(self::PAGE))->assertOk()->json('page');
        $this->assertSame('appointments', $page['page_type']);
        $this->assertSame([['name' => 'Cleaning', 'minutes' => 45, 'price' => '1500'], ['name' => 'Filling', 'minutes' => 30, 'price' => '']], $page['booking_services']);
    }
}
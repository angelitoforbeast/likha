<?php

namespace Tests\Feature\Bookings412;

use App\Support\BusinessType;
use App\Support\Company;
use App\Support\NavMenu;

/**
 * Spec 412 screens: /bookings and /bookings/setup (who opens them, by business type and role), the Bookings menu link
 * (amendment 412-1: Appointments companies only, through the permission map), the Business type box on
 * /owner/integrations (spec 436: shown only), and customer text kept as text.
 */
class BookingScreensTest extends BookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        // Staff need an allowed address (127.0.0.1 is refused as a proxy address); the CEO and the Owner pass anywhere.
        $this->allowIp('likha', '203.0.113.9');
        $this->allowIp('incepxion', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    }

    public function test_the_calendar_page_and_its_data_for_the_ceo(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'customer_name' => '<script>alert(1)</script> Isabel']);

        $html = $this->actingAs($ceo)->get('/bookings')->assertOk()->assertSee('Booking calendar', false)->assertSee('All times in Manila (GMT+8)')->getContent();
        $this->assertStringContainsString('data-page="Luna Dental"', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html, 'customer names are never in the page HTML');
        $this->assertStringContainsString('textContent', $html);

        $day = $this->actingAs($ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=2026-12-16')->assertOk()->json();
        $this->assertSame('<script>alert(1)</script> Isabel', $day['cards'][0]['customer_name'], 'kept as the text it is');
        $this->actingAs($ceo)->getJson('/bookings/data/calendar?page=Luna%20Dental&month=2026-12')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($ceo)->getJson('/bookings/data/open-times?page=Luna%20Dental&date=2026-12-16&service=Cleaning')->assertOk()->assertJsonPath('service', 'Cleaning');
        $this->actingAs($ceo)->get('/bookings/setup?page=Luna%20Dental')->assertOk()->assertSee('Booking setup', false)->assertSee('id="bks-create-flow"', false);
        $this->actingAs($ceo)->getJson('/bookings/data/setup?page=Luna%20Dental')->assertOk()->assertJsonPath('services.0.name', 'Cleaning');
    }

    public function test_who_opens_the_screens(): void
    {
        $staff = $this->person('likha', 'Marketing');
        // Amendment 412-3 (a): on for staff out of the box; the CEO can remove it per role.
        $this->actingAs($staff)->get('/bookings')->assertOk();
        $this->navDenies('Marketing');
        $this->actingAs($staff)->get('/bookings')->assertForbidden();
        $this->navAllows('Marketing');
        $this->actingAs($staff)->get('/bookings')->assertOk();
        $this->actingAs($staff)->get('/bookings/setup')->assertNotFound();
        $this->actingAs($staff)->putJson('/bookings/setup/settings', ['page' => 'Luna Dental', 'slot_step' => 30])->assertForbidden();
        $this->actingAs($staff)->postJson('/bookings/setup/business-type', ['business_type' => 'orders'])->assertForbidden();

        // An Orders company: no calendar. Spec 436 (was: the CEO switched the business type here): the setup reads the
        // plain line with no company Business type box ("No pages yet" here: Incepxion has no page in this test), and only
        // the platform admins change the business type.
        $theirs = $this->person('incepxion', 'CEO');
        $this->actingAs($theirs)->get('/bookings')->assertNotFound();
        $this->actingAs($theirs)->getJson('/bookings/data/calendar')->assertNotFound();
        $this->actingAs($theirs)->get('/bookings/setup')->assertOk()->assertSee('No pages yet')->assertDontSee('Business type')->assertDontSee('id="bks-create-flow"', false);
        $this->actingAs($theirs)->postJson('/bookings/setup/business-type', ['business_type' => 'shop'])->assertForbidden();
        $this->actingAs($theirs)->postJson('/bookings/setup/business-type', ['business_type' => 'appointments'])->assertForbidden()->assertJsonPath('message', BusinessType::ONLY_PLATFORM);
        $this->assertFalse(BusinessType::appointments('incepxion'));
    }

    public function test_the_bookings_link_is_for_appointments_companies_through_the_permission_map(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $staff = $this->person('likha', 'Marketing');
        $keys = fn ($u, $role) => Company::as(Company::ofUser($u), fn () => NavMenu::links($role, (int) $u->id)->pluck('key')->all());

        $this->assertContains('bookings', $keys($ceo, 'CEO'));
        $this->assertContains('bookings', $keys($staff, 'Marketing'), 'amendment 412-3 (a): on for staff out of the box');
        $this->navDenies('Marketing');
        $this->assertNotContains('bookings', $keys($staff, 'Marketing'), 'the CEO removed it for the role');
        $this->navAllows('Marketing');
        $this->assertContains('bookings', $keys($staff, 'Marketing'));

        BusinessType::set('likha', 'orders');
        $this->assertNotContains('bookings', $keys($ceo, 'CEO'), 'an Orders company has no Bookings link');
        $theirs = $this->person('incepxion', 'CEO');
        $this->assertNotContains('bookings', $keys($theirs, 'CEO'));
    }

    public function test_the_bookings_link_is_on_only_while_a_company_takes_appointments(): void
    {
        $active = fn () => (bool) \Illuminate\Support\Facades\DB::table('nav_links')->where('key', 'bookings')->value('is_active');
        $this->assertTrue($active(), 'Likha takes appointments');

        BusinessType::set('likha', 'orders');
        $this->assertFalse($active(), 'no Appointments company: the link is off');
        $ceo = $this->person('incepxion', 'CEO');
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $keys = Company::as('incepxion', fn () => NavMenu::links('CEO', (int) $ceo->id)->pluck('key')->all());
        $reads = array_filter(\Illuminate\Support\Facades\DB::getQueryLog(), fn ($q) => str_contains(json_encode($q['bindings']), 'business_type'));
        \Illuminate\Support\Facades\DB::disableQueryLog();
        $this->assertNotContains('bookings', $keys);
        $this->assertSame([], array_values($reads), 'the menu of an Orders-only server reads no business type');

        BusinessType::set('incepxion', 'appointments');
        $this->assertTrue($active());
    }

    public function test_the_business_type_box_on_integrations(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->actingAs($ceo)->get('/owner/integrations')->assertOk()->assertSee('Business type')->assertSee('Appointments')->assertSee('data-business-type-card', false);
        $this->actingAs($this->person('likha', 'Marketing'))->get('/owner/integrations')->assertNotFound();
    }
}

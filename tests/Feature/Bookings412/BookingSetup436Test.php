<?php

namespace Tests\Feature\Bookings412;

use App\Models\User;
use App\Services\Bookings\BookingDesk;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\CompanyProfile;
use App\Support\NavMenu;
use App\Support\PageType;
use App\Support\PlatformAdmins;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/BookingTestCase.php';

/**
 * Spec 436: the Booking setup follows the page's type, and only the platform admins change a company's business type.
 * Likha is an Orders company here, as on the live site: Luna Dental (the BookingTestCase page, with its services, staff
 * and hours) is set to Appointments, Luna Shop is an Orders page. Incepxion is an Orders company with one Orders page,
 * Kape Shop.
 */
class BookingSetup436Test extends BookingTestCase
{
    private const LINE = 'This page takes orders. Set its Type to Appointments in Page settings to take bookings.';
    private const ONLY = "Only the platform admins can change a company's business type.";

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        // Likha back to Orders (its live type); Luna Dental its own Appointments page.
        DB::table('app_settings')->where('key', 'like', '%business_type')->delete();
        Company::as('likha', fn () => $this->assertNull(PageType::set(self::PAGE, 'appointments', null)));
        $this->fbPage('Luna Shop', '5002', 'likha');
        $this->fbPage('Kape Shop', '6001', 'incepxion');
        $this->assertSame('orders', BusinessType::of('likha'));
        $this->ceo = $this->person('likha', 'CEO');
        $this->allowIp('likha', '203.0.113.9');
        $this->allowIp('incepxion', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    }

    private function id(string $method, string $path, User $actor, ?array $body = null): TestResponse
    {
        if (str_contains($path, '?')) {
            [$p, $q] = explode('?', $path, 2);
            $path = $p . '?' . \App\Services\SiteRead\SiteReadSigning::canonical($q)[0];
        }

        return $this->api($method, $path, $body, $actor);
    }

    /** A refusal of the site's own JSON (no identity headers). */
    private function refused(TestResponse $r, int $status, string $code): array
    {
        $r->assertStatus($status);
        $this->assertSame($code, $r->json('error'), $r->getContent());

        return $r->json();
    }

    private function platformAdmin(string $co = 'incepxion'): User
    {
        $u = $this->person($co, 'Owner', 'platform.436@example.test');
        DB::table('app_settings')->updateOrInsert(['key' => PlatformAdmins::KEY], ['value' => json_encode([(int) $u->id])]);
        $this->assertTrue(PlatformAdmins::is($u));

        return $u;
    }

    public function test_436_1_the_setup_of_an_appointments_page_of_an_orders_company_has_its_sections_on_the_site(): void
    {
        $html = $this->actingAs($this->ceo)->get('/bookings/setup?page=Luna%20Dental')->assertOk()->getContent();
        foreach (['bks-services', 'bks-staff', 'bks-hours', 'bks-settings', 'bks-create-flow'] as $id) $this->assertStringContainsString('id="' . $id . '"', $html, $id);
        $this->assertStringContainsString('data-page="Luna Dental"', $html);
        $this->assertStringContainsString('data-appointments="1"', $html);

        $data = $this->actingAs($this->ceo)->getJson('/bookings/data/setup?page=Luna%20Dental')->assertOk()->json();
        $this->assertSame('appointments', $data['page_type']);
        $this->assertSame('Luna Dental', $data['page']);
        $this->assertSame(['Cleaning', 'Filling'], array_column($data['services'], 'name'));
        $this->assertCount(2, $data['staff']);
        $this->assertArrayHasKey('settings', $data);
        $this->assertTrue($data['can_edit']);

        // Saved for that page.
        $this->actingAs($this->ceo)->putJson('/bookings/setup/services', ['page' => self::PAGE, 'services' => [['id' => $this->cleaning->id, 'name' => 'Deep cleaning', 'duration_min' => 60, 'color' => 'green']]])->assertOk();
        $this->actingAs($this->ceo)->putJson('/bookings/setup/staff', ['page' => self::PAGE, 'staff' => [['id' => $this->reyes->id, 'name' => 'Sofia Reyes', 'title' => 'Dr.']]])->assertOk();
        $this->actingAs($this->ceo)->putJson('/bookings/setup/staff/' . $this->reyes->id . '/hours', ['page' => self::PAGE, 'weekly' => [1 => [['start' => '08:00', 'end' => '12:00']]]])->assertOk();
        $saved = $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'slot_step' => 30])->assertOk()->json();
        $this->assertSame(30, $saved['settings']['slot_step']);
        $this->assertSame('appointments', $saved['page_type']);
        $after = $this->actingAs($this->ceo)->getJson('/bookings/data/setup?page=Luna%20Dental')->assertOk()->json();
        $this->assertSame('Deep cleaning', $after['services'][0]['name']);
        $this->assertSame('08:00', $after['staff'][0]['hours']['weekly'][1][0]['start']);
        $this->assertSame('orders', BusinessType::of('likha'), 'the company stays Orders');
    }

    public function test_436_1_the_same_through_the_identity_api(): void
    {
        $setup = $this->id('GET', 'bookings/setup?page=Luna%20Dental', $this->ceo)->assertOk()->json();
        $this->assertSame('appointments', $setup['page_type']);
        $this->assertSame(['Cleaning', 'Filling'], array_column($setup['services'], 'name'));
        $this->id('PUT', 'bookings/setup/services', $this->ceo, ['page' => self::PAGE, 'services' => [['id' => $this->cleaning->id, 'name' => 'Cleaning', 'duration_min' => 50, 'color' => 'green']]])->assertOk();
        $saved = $this->id('PUT', 'bookings/setup/settings', $this->ceo, ['page' => self::PAGE, 'slot_step' => 15])->assertOk()->json();
        $this->assertSame(15, $saved['settings']['slot_step']);
        $this->assertSame('appointments', $saved['page_type']);
        $this->assertSame(50, $this->id('GET', 'bookings/setup?page=Luna%20Dental', $this->ceo)->json('services.0.duration_min'));
    }

    public function test_436_2_an_orders_page_reads_the_plain_line_and_the_picker_lists_appointments_pages(): void
    {
        $html = $this->actingAs($this->ceo)->get('/bookings/setup?page=Luna%20Shop')->assertOk()->assertSee(self::LINE)->getContent();
        foreach (['bks-services', 'bks-staff', 'bks-hours', 'bks-settings', 'bks-create-flow'] as $id) $this->assertStringNotContainsString('id="' . $id . '"', $html, $id);
        $this->assertStringContainsString('data-appointments="0"', $html);
        $this->assertStringContainsString('<option value="Luna Dental"', $html, 'the picker: Appointments pages');
        $this->assertStringNotContainsString('<option value="Luna Shop"', $html);

        $j = $this->refused($this->actingAs($this->ceo)->getJson('/bookings/data/setup?page=Luna%20Shop'), 404, 'not_found');
        $this->assertSame([self::LINE, 'Luna Shop', 'orders'], [$j['message'], $j['page'], $j['page_type']]);
        $this->assertSame(['Luna Dental'], array_column($j['pages'], 'name'));
        $this->assertArrayNotHasKey('services', $j);
        $j = $this->assertError($this->id('GET', 'bookings/setup?page=Luna%20Shop', $this->ceo), 404, 'not_found');
        $this->assertSame([self::LINE, 'Luna Shop', 'orders'], [$j['message'], $j['page'], $j['page_type']]);

        // No page asked: the first Appointments page the person sees (424).
        $this->actingAs($this->ceo)->get('/bookings/setup')->assertOk()->assertSee('data-page="Luna Dental"', false)->assertDontSee(self::LINE);
        $this->assertSame('Luna Dental', $this->id('GET', 'bookings/setup', $this->ceo)->assertOk()->json('page'));
    }

    public function test_436_2_with_no_appointments_page_the_plain_line(): void
    {
        $theirs = $this->person('incepxion', 'CEO');
        $html = $this->actingAs($theirs)->get('/bookings/setup')->assertOk()->assertSee(self::LINE)->getContent();
        $this->assertStringNotContainsString('id="bks-services"', $html);
        $this->assertStringNotContainsString('Business type', $html);
        $j = $this->refused($this->actingAs($theirs)->getJson('/bookings/data/setup'), 404, 'not_found');
        $this->assertSame([self::LINE, null, 'orders', []], [$j['message'], $j['page'], $j['page_type'], $j['pages']]);
        $j = $this->assertError($this->id('GET', 'bookings/setup?page=Kape%20Shop', $theirs), 404, 'not_found');
        $this->assertSame([self::LINE, 'orders'], [$j['message'], $j['page_type']]);
        // The calendar stays closed for a company without an Appointments page (424).
        $this->actingAs($theirs)->get('/bookings')->assertNotFound();
    }

    public function test_436_3_no_business_type_box_on_the_setup_and_none_in_its_data(): void
    {
        foreach (['/bookings/setup?page=Luna%20Dental', '/bookings/setup?page=Luna%20Shop'] as $url) {
            $html = $this->actingAs($this->ceo)->get($url)->assertOk()->getContent();
            foreach (['Business type', 'bks-type', 'Save business type', '/bookings/setup/business-type'] as $gone) $this->assertStringNotContainsString($gone, $html, $url . ': ' . $gone);
        }
        foreach ([$this->actingAs($this->ceo)->getJson('/bookings/data/setup?page=Luna%20Dental')->json(), $this->id('GET', 'bookings/setup?page=Luna%20Dental', $this->ceo)->json()] as $data) {
            $this->assertArrayNotHasKey('business_type', $data);
            $this->assertArrayNotHasKey('business_types', $data);
            $this->assertSame('appointments', $data['page_type']);
        }
    }

    public function test_436_4_only_platform_admins_change_the_business_type_on_every_path(): void
    {
        $owner = $this->person('likha', 'Owner');
        foreach ([$this->ceo, $owner] as $who) {
            $this->actingAs($who)->postJson('/bookings/setup/business-type', ['business_type' => 'appointments'])->assertForbidden()->assertJsonPath('message', self::ONLY);
            $this->actingAs($who)->putJson('/bookings/setup/settings', ['page' => self::PAGE, 'slot_step' => 30, 'business_type' => 'appointments'])->assertForbidden()->assertJsonPath('message', self::ONLY);
            $this->assertSame(self::ONLY, $this->assertError($this->id('PUT', 'bookings/setup/settings', $who, ['page' => self::PAGE, 'business_type' => 'appointments']), 403, 'forbidden')['message']);
            // Company profile: a different type is refused; a save without one keeps it (the Industry no longer changes it).
            $this->actingAs($who)->post('/company/profile', ['industry' => 'dental_clinic', 'business_type' => 'appointments'])->assertForbidden()->assertSee(self::ONLY);
            $this->actingAs($who)->post('/company/profile', ['industry' => 'dental_clinic', 'profile' => 'Clinic.'])->assertRedirect('/company/settings');
            $this->actingAs($who)->post('/company/profile', ['industry' => 'dental_clinic', 'business_type' => 'orders'])->assertRedirect('/company/settings');
        }
        $this->assertSame('orders', BusinessType::of('likha'));
        $this->assertSame('orders', CompanyProfile::businessType('likha'));
        $this->assertSame('dental_clinic', CompanyProfile::industry('likha'));
        $this->assertNotSame(30, app(\App\Services\Bookings\BookingSettings::class)->of(self::PAGE)['slot_step'], 'nothing of the refused save is kept');

        // The screens show it, with no control.
        $profile = $this->actingAs($this->ceo)->get('/company/settings')->assertOk()->assertSee('Business type')->assertSee('Orders')->getContent();
        $this->assertStringNotContainsString('name="business_type"', $profile);
        $integrations = $this->actingAs($this->ceo)->get('/owner/integrations')->assertOk()->assertSee('Business type')->assertSee(self::ONLY)->getContent();
        $this->assertStringNotContainsString('id="business-type"', $integrations);
        $this->assertStringNotContainsString('/bookings/setup/business-type', $integrations);
        // The platform paths stay closed to them.
        $this->actingAs($this->ceo)->post('https://incepxion.pro/platform/companies/likha/business-type', ['business_type' => 'appointments'])->assertNotFound();
        $this->assertError($this->id('POST', 'platform/companies/likha/business-type', $this->ceo, ['business_type' => 'appointments']), 404, 'not_found');
        $this->assertSame('orders', BusinessType::of('likha'));
    }

    public function test_436_4_sign_up_still_sets_the_business_type(): void
    {
        $admin = $this->platformAdmin();
        $made = \App\Services\CompanySignup\CompanySignup::createDirect(['name' => 'Smile 436 Clinic', 'business_type' => 'appointments', 'email' => 'smile.owner@example.test'],
            (int) $admin->id, 'pass-436-owner', 'pass-436-owner');
        $this->assertSame('appointments', BusinessType::of($made['slug']));
    }

    public function test_436_5_a_platform_admin_changes_it_on_the_platform_screen_and_through_the_identity_api(): void
    {
        $admin = $this->platformAdmin();
        $page = $this->actingAs($admin)->get('https://incepxion.pro/platform/companies')->assertOk()->getContent(); // amendment 441-2: the platform host only
        $this->assertStringContainsString('/platform/companies/likha/business-type"', $page);
        $this->assertStringContainsString('aria-label="Business type of', $page);

        $this->actingAs($admin)->post('https://incepxion.pro/platform/companies/likha/business-type', ['business_type' => 'appointments'])->assertRedirect('/platform/companies');
        $this->assertSame('appointments', BusinessType::of('likha'));
        $this->assertSame('orders', BusinessType::of('incepxion'), 'only that company');
        $this->actingAs($admin)->post('https://incepxion.pro/platform/companies/likha/business-type', ['business_type' => 'shop'])->assertSessionHasErrors('business_type');
        $this->actingAs($admin)->post('https://incepxion.pro/platform/companies/nowhere/business-type', ['business_type' => 'orders'])->assertNotFound();
        $this->assertSame('appointments', BusinessType::of('likha'));

        $j = $this->id('POST', 'platform/companies/likha/business-type', $admin, ['business_type' => 'orders'])->assertOk()->json();
        $this->assertSame(['slug' => 'likha', 'business_type' => 'orders'], ['slug' => $j['company']['slug'], 'business_type' => $j['company']['business_type']]);
        $this->assertSame('orders', BusinessType::of('likha'));
        $this->assertError($this->id('POST', 'platform/companies/likha/business-type', $admin, ['business_type' => 'shop']), 422, 'invalid');
        $this->assertError($this->id('POST', 'platform/companies/nowhere/business-type', $admin, ['business_type' => 'orders']), 404, 'not_found');
        // The old setup path answers a platform admin too.
        $this->actingAs($admin)->postJson('/bookings/setup/business-type', ['business_type' => 'orders'])->assertOk()->assertJsonPath('business_type', 'orders');
    }

    public function test_436_6_bookings_keep_following_the_page_type(): void
    {
        $keys = fn (User $u) => Company::as(Company::ofUser($u), fn () => NavMenu::links('CEO', (int) $u->id)->pluck('key')->all());
        $this->assertContains('bookings', $keys($this->ceo), 'an Orders company with an Appointments page');
        $this->assertNotContains('bookings', $keys($this->person('incepxion', 'CEO')));
        $this->assertSame(['Luna Dental'], array_column($this->actingAs($this->ceo)->getJson('/bookings/data/calendar?month=2026-12')->assertOk()->json('pages'), 'name'));
        $this->actingAs($this->ceo)->getJson('/bookings/data/calendar?page=Luna%20Shop')->assertNotFound();
        $this->actingAs($this->ceo)->getJson('/bookings/data/open-times?page=Luna%20Shop&date=2026-12-16&service=Cleaning')->assertNotFound();
        $this->actingAs($this->ceo)->putJson('/bookings/setup/settings', ['page' => 'Luna Shop', 'slot_step' => 30])->assertNotFound();
        $this->actingAs($this->ceo)->postJson('/bookings/setup/flow', ['page' => 'Luna Shop'])->assertNotFound();
        $this->assertSame('orders', Company::as('likha', fn () => PageType::of('Luna Shop')));
    }

    public function test_436_7_each_company_sees_only_its_own_pages(): void
    {
        $theirs = $this->person('incepxion', 'CEO');
        foreach (['Luna%20Dental', 'Luna%20Shop'] as $p) {
            $web = $this->actingAs($theirs)->get('/bookings/setup?page=' . $p)->assertOk()->getContent();
            $this->assertStringNotContainsString('Luna', $web);
            $data = $this->actingAs($theirs)->getJson('/bookings/data/setup?page=' . $p)->assertNotFound()->getContent();
            $this->assertStringNotContainsString('Luna', $data);
            $this->assertStringNotContainsString('Luna', $this->id('GET', 'bookings/setup?page=' . $p, $theirs)->assertNotFound()->getContent());
        }
        // With an Appointments page of its own, another company's page is still not one of its pages.
        Company::as('incepxion', fn () => $this->assertNull(PageType::set('Kape Shop', 'appointments', null)));
        $j = $this->assertError($this->id('GET', 'bookings/setup?page=Luna%20Shop', $theirs), 404, 'not_found');
        $this->assertSame('Pick one of your pages.', $j['message']);
        $this->assertStringNotContainsString('Luna', json_encode($j));
        $this->assertSame('Kape Shop', $this->id('GET', 'bookings/setup', $theirs)->assertOk()->json('page'));
        $this->assertSame(['Kape Shop'], array_column($this->id('GET', 'bookings/setup', $theirs)->json('pages'), 'name'));
        $this->assertSame(BookingDesk::ORDERS_PAGE, self::LINE);
    }
}

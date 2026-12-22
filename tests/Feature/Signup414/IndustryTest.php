<?php

namespace Tests\Feature\Signup414;

use App\Support\CompanyProfile;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Signup414TestCase.php';

/** Amendment 414-1: the company's Industry, its Business type suggestion, and the Owner/CEO's company profile screen. */
class IndustryTest extends Signup414TestCase
{
    public function test_the_industry_list_and_the_business_type_it_suggests(): void
    {
        $this->assertSame(['online_store' => 'Online store', 'dental_clinic' => 'Dental clinic', 'medical_clinic' => 'Medical clinic',
            'salon_spa' => 'Salon / Spa', 'restaurant' => 'Restaurant', 'services' => 'Services', 'other' => 'Other'], CompanyProfile::INDUSTRIES);
        foreach (['dental_clinic', 'medical_clinic', 'salon_spa'] as $i) $this->assertSame('appointments', CompanyProfile::suggestType($i));
        foreach (['online_store', 'restaurant', 'services', 'other', null, 'nonsense'] as $i) $this->assertSame('orders', CompanyProfile::suggestType($i));
    }

    public function test_the_form_carries_the_suggestion_and_the_server_uses_it_when_no_type_is_sent(): void
    {
        $this->arrive();
        $form = $this->get(self::INCEPXION . '/signup/company');
        $form->assertOk();
        $this->assertStringContainsString('data-suggest="appointments"', $form->getContent());
        $this->assertStringContainsString('data-suggest="orders"', $form->getContent());

        // No business type sent: the industry's suggestion.
        $this->post(self::INCEPXION . '/signup/company', ['name' => 'Tooth Co', 'industry' => 'dental_clinic'])->assertRedirect('/signup/status');
        $this->assertSame(['dental_clinic', 'appointments'], [$this->stored()['industry'], $this->stored()['business_type']]);
    }

    public function test_the_person_can_still_change_the_business_type(): void
    {
        $this->request(['industry' => 'salon_spa', 'business_type' => 'orders']);
        $this->assertSame(['salon_spa', 'orders'], [$this->stored()['industry'], $this->stored()['business_type']]);
    }

    public function test_other_keeps_its_short_text(): void
    {
        $this->request(['industry' => 'other', 'industry_other' => '  Pet grooming ', 'business_type' => 'appointments']);
        $this->assertSame(['other', 'Pet grooming'], [$this->stored()['industry'], $this->stored()['industry_other']]);
        $this->get(self::INCEPXION . '/signup/status')->assertSee('Other: Pet grooming');
    }

    public function test_existing_companies_have_no_industry_and_stay_orders(): void
    {
        foreach (['incepxion', 'likha'] as $co) {
            $this->assertNull(CompanyProfile::industry($co));
            $this->assertSame('orders', CompanyProfile::businessType($co));
        }
    }

    public function test_the_owner_or_ceo_edits_the_company_profile(): void
    {
        $owner = $this->person('likha', 'Owner', 'owner.likha@example.test');
        $this->actingAs($owner);
        $page = $this->get(self::INCEPXION . '/company/settings');
        $page->assertOk()->assertSee('Company profile')->assertSee('Industry')->assertSee('Business type')->assertSee('Likha');

        // Spec 436 (was: the Owner also changed the Business type here): another business type is refused and nothing
        // is saved; without one the Industry and the profile are saved and the type stays (no suggestion applied).
        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'medical_clinic', 'business_type' => 'appointments', 'profile' => 'Clinic.'])
            ->assertForbidden();
        $this->assertNull(CompanyProfile::industry('likha'));
        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'medical_clinic', 'profile' => 'Clinic.'])
            ->assertRedirect('/company/settings');
        $this->assertSame('medical_clinic', CompanyProfile::industry('likha'));
        $this->assertSame('orders', CompanyProfile::businessType('likha'));
        $this->assertSame('Clinic.', CompanyProfile::profile('likha'));
        // Kept per company: Incepxion's are untouched.
        $this->assertNull(CompanyProfile::industry('incepxion'));
        $this->assertSame('orders', CompanyProfile::businessType('incepxion'));

        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'other', 'industry_other' => 'Vet'])
            ->assertRedirect('/company/settings');
        $this->assertSame(['other', 'Vet'], [CompanyProfile::industry('likha'), CompanyProfile::industryOther('likha')]);
        $this->post(self::INCEPXION . '/company/profile', ['industry' => '', 'business_type' => 'orders'])->assertRedirect('/company/settings');
        $this->assertNull(CompanyProfile::industry('likha'));
        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'casino', 'business_type' => 'orders'])->assertSessionHasErrors('industry');

        $this->signOut();
        $ceo = $this->person('incepxion', 'CEO', 'ceo.i@example.test');
        $this->actingAs($ceo);
        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'online_store', 'business_type' => 'orders'])->assertRedirect('/company/settings');
        $this->assertSame('online_store', CompanyProfile::industry('incepxion'));
        $this->assertSame('', (string) CompanyProfile::industry('likha'));
    }

    public function test_only_the_owner_and_ceo_open_the_company_profile(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Marketing'] as $role) {
            $this->actingAs($this->person('likha', $role, null, 'Active', $role . uniqid()));
            $this->get(self::INCEPXION . '/company/profile')->assertForbidden();
            $this->post(self::INCEPXION . '/company/profile', ['industry' => 'online_store', 'business_type' => 'orders'])->assertForbidden();
            $this->signOut();
        }
        $this->assertNull(CompanyProfile::industry('likha'));
        $this->get(self::INCEPXION . '/company/profile')->assertRedirect('/login');
    }

    public function test_the_approval_list_shows_the_industry(): void
    {
        $admin = $this->platformAdmin();
        $this->request(['industry' => 'other', 'industry_other' => 'Pet grooming']);
        $this->signOut();
        $this->actingAs($admin);
        $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee('Industry')->assertSee('Other: Pet grooming');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', '%industry%')->count());
    }
}

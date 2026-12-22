<?php

namespace Tests\Feature\Settings462;

use App\Support\CompanyProfile;

require_once __DIR__ . '/CompanySettingsTestCase.php';

/** Spec 462 S6: the signed identity API of the settings page for the bot (the page minus anything with keys). */
class CompanySettingsApiTest extends CompanySettingsTestCase
{
    private function payload(\App\Models\User $actor): array
    {
        $r = $this->api('GET', 'company-settings', null, $actor);
        $r->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        return json_decode($r->getContent(), true);
    }

    public function test_S6_the_payload_has_exactly_the_contract_keys(): void
    {
        CompanyProfile::save('likha', ['industry' => 'dental_clinic', 'industry_other' => null, 'profile' => 'Smiles.']);
        $owner = $this->person('likha', 'Owner', null, 'Active', 'Owner Likha');
        $this->person('likha', 'Marketing');
        $j = $this->payload($owner);

        $this->assertSame(['company', 'profile', 'options', 'can_change_type', 'people', 'platform'], array_keys($j));
        $this->assertSame(['name', 'slug', 'logo_url'], array_keys($j['company']));
        $this->assertSame(['industry', 'industry_other', 'profile', 'business_type'], array_keys($j['profile']));
        $this->assertSame(['industries', 'types', 'appointment_industries'], array_keys($j['options']));
        $this->assertSame(['count'], array_keys($j['people']));
        $this->assertSame(['is_admin', 'pending_signups'], array_keys($j['platform']));

        $this->assertSame(['name' => 'Likha', 'slug' => 'likha', 'logo_url' => null], $j['company']);
        $this->assertSame(['industry' => 'dental_clinic', 'industry_other' => null, 'profile' => 'Smiles.', 'business_type' => 'orders'], $j['profile']);
        $this->assertSame(CompanyProfile::INDUSTRIES, $j['options']['industries']);
        $this->assertSame(CompanyProfile::TYPES, $j['options']['types']);
        $this->assertSame(CompanyProfile::APPOINTMENT_INDUSTRIES, $j['options']['appointment_industries']);
        $this->assertFalse($j['can_change_type']);
        $this->assertSame(2, $j['people']['count']);
        $this->assertSame(['is_admin' => false, 'pending_signups' => null], $j['platform']);
    }

    public function test_S6_a_platform_admin_gets_the_pending_count_and_may_change_the_type(): void
    {
        $this->request();
        $this->signOut();
        $admin = $this->platformAdmin();
        $j = $this->payload($admin);
        $this->assertTrue($j['can_change_type']);
        $this->assertSame(['is_admin' => true, 'pending_signups' => 1], $j['platform']);
        $this->assertSame('incepxion', $j['company']['slug']);

        $r = $this->api('POST', 'company-settings/profile', ['industry' => 'salon_spa', 'industry_other' => null, 'profile' => '', 'business_type' => 'appointments'], $admin);
        $r->assertOk();
        $this->assertSame('appointments', json_decode($r->getContent(), true)['profile']['business_type']);
        $this->assertSame('appointments', CompanyProfile::businessType('incepxion'));
    }

    public function test_S6_the_logo_url_is_a_working_signed_link(): void
    {
        $png = $this->png();
        $path = \App\Services\CompanySignup\SignupLogo::fromBytes((string) file_get_contents($png->getRealPath()));
        CompanyProfile::saveLogo('likha', $path);
        $url = $this->payload($this->person('likha', 'CEO'))['company']['logo_url'];
        $this->assertIsString($url);
        $this->assertStringNotContainsString($path, $url);
        $this->assertStringContainsString('signature=', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_S6_post_saves_with_the_pages_rules_and_answers_the_fresh_payload(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $r = $this->api('POST', 'company-settings/profile', ['industry' => 'other', 'industry_other' => 'Pet grooming', 'profile' => 'We groom.'], $ceo);
        $r->assertOk();
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['company', 'profile', 'options', 'can_change_type', 'people', 'platform'], array_keys($j));
        $this->assertSame(['industry' => 'other', 'industry_other' => 'Pet grooming', 'profile' => 'We groom.', 'business_type' => 'orders'], $j['profile']);
        $this->assertSame(['other', 'Pet grooming', 'We groom.'], [CompanyProfile::industry('likha'), CompanyProfile::industryOther('likha'), CompanyProfile::profile('likha')]);
        // Kept per company.
        $this->assertNull(CompanyProfile::industry('incepxion'));
    }

    public function test_S6_invalid_fields_answer_422_with_errors_by_field(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $r = $this->api('POST', 'company-settings/profile', ['industry' => 'casino', 'profile' => str_repeat('x', 501)], $ceo);
        $r->assertStatus(422);
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['industry', 'profile'], array_keys($j['errors']));
        $this->assertSame(['Pick an industry from the list.'], $j['errors']['industry']);
        $this->assertIsString($j['errors']['profile'][0]);
        $this->assertNull(CompanyProfile::industry('likha'));

        $r = $this->api('POST', 'company-settings/profile', ['industry' => 'other', 'industry_other' => ''], $ceo);
        $r->assertStatus(422);
        $this->assertArrayHasKey('industry_other', json_decode($r->getContent(), true)['errors']);
    }

    public function test_S6_only_a_platform_admin_changes_the_business_type(): void
    {
        $owner = $this->person('likha', 'Owner');
        $r = $this->api('POST', 'company-settings/profile', ['industry' => 'dental_clinic', 'business_type' => 'appointments'], $owner);
        $this->assertError($r, 403, 'forbidden');
        $this->assertSame('orders', CompanyProfile::businessType('likha'));
        $this->assertNull(CompanyProfile::industry('likha'));
        // The same type, or none: saved, the type kept.
        $this->api('POST', 'company-settings/profile', ['industry' => 'dental_clinic', 'business_type' => 'orders'], $owner)->assertOk();
        $this->assertSame(['dental_clinic', 'orders'], [CompanyProfile::industry('likha'), CompanyProfile::businessType('likha')]);
    }

    public function test_S6_any_other_role_gets_403(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder'] as $role) {
            $who = $this->person('likha', $role, null, 'Active', $role . uniqid());
            $this->assertError($this->api('GET', 'company-settings', null, $who), 403, 'forbidden');
            $this->assertError($this->api('POST', 'company-settings/profile', ['industry' => 'restaurant'], $who), 403, 'forbidden');
        }
        $this->assertNull(CompanyProfile::industry('likha'));
    }

    public function test_S6_behind_the_identity_guard(): void
    {
        $owner = $this->person('likha', 'Owner');
        // Unsigned or badly signed: 401.
        $this->assertError($this->api('GET', 'company-settings', null, $owner, ['signature' => 'v1=' . str_repeat('0', 64)]), 401, 'unauthorized');
        // Another company's secret for this person: 401.
        $this->assertError($this->api('GET', 'company-settings', null, $owner, ['co' => 'incepxion']), 401, 'unauthorized');
        // Switch off: 404.
        $this->identityOn(false);
        $this->assertError($this->api('GET', 'company-settings', null, $owner), 404, 'not_found');
    }

    public function test_S6_the_payload_holds_no_key_or_status_of_keys(): void
    {
        $this->seedAiKeys('likha');
        $this->seedBotcake('likha');
        $this->seedMetaApp();
        $this->seedMetaPage('likha', 'Likha Page One');
        $this->seedFees('likha');
        $raw = $this->api('GET', 'company-settings', null, $this->person('likha', 'Owner'))->assertOk()->getContent();
        foreach ([self::AI_KEY, self::AI_LAST4, self::BOTCAKE_TOKEN, self::BOTCAKE_LAST4, self::META_SECRET, self::META_LAST4, self::META_VERIFY, 'EAAtest462',
            'ai_key', 'botcake', 'jnt', 'meta', 'image_host', 'astra'] as $no) {
            $this->assertStringNotContainsStringIgnoringCase($no, $raw, 'The payload holds ' . $no);
        }
    }
}

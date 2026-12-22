<?php

namespace Tests\Feature\Settings462;

use App\Services\CompanySignup\SignupRequests;
use App\Support\CompanyProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/CompanySettingsTestCase.php';

/** Spec 462 S1-S3: /company/settings, its cards and their status lines, nothing secret in it, and /company/profile. */
class CompanySettingsPageTest extends CompanySettingsTestCase
{
    // ---- S1: who opens it ----

    public function test_S1_the_owner_and_a_ceo_open_company_settings(): void
    {
        foreach (['Owner', 'CEO'] as $role) {
            $html = $this->settingsPage($this->person('likha', $role, null, 'Active', $role . ' Likha'));
            $this->assertStringContainsString('<title>Company settings</title>', $html);
            $this->assertMatchesRegularExpression('/<h1 class="lk-title">\s*Company settings\s*<\/h1>/', $html);
            $this->assertStringContainsString('Likha', $html);
            $this->signOut();
        }
    }

    public function test_S1_any_other_role_gets_403_and_a_guest_goes_to_sign_in(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder'] as $role) {
            $this->actingAs($this->person('likha', $role, null, 'Active', $role . uniqid()));
            $this->get(self::INCEPXION . '/company/settings')->assertForbidden();
            $this->signOut();
        }
        $this->get(self::INCEPXION . '/company/settings')->assertRedirect('/login');
    }

    // ---- S1a: the company card ----

    public function test_S1a_the_company_card_holds_the_profile_form_with_a_read_only_business_type(): void
    {
        CompanyProfile::save('likha', ['industry' => 'other', 'industry_other' => 'Pet grooming', 'profile' => 'We groom pets.']);
        $html = $this->settingsPage($this->person('likha', 'Owner'));

        $this->assertMatchesRegularExpression('/<form [^>]*method="POST"[^>]*action="[^"]*\/company\/profile"/', $html);
        foreach (['Industry', 'Your industry', 'Business type', 'Short profile', 'Save'] as $label) $this->assertStringContainsString($label, $html);
        $this->assertMatchesRegularExpression('/<option value="other"[^>]*selected/', $html);
        $this->assertStringContainsString('value="Pet grooming"', $html);
        $this->assertStringContainsString('We groom pets.', $html);
        // Spec 436: shown, not changeable, for anyone but a platform admin.
        $this->assertStringNotContainsString('name="business_type"', $html);
        $this->assertMatchesRegularExpression('/data-business-type[^>]*>\s*Orders\s*</', $html);
    }

    public function test_S1a_a_platform_admin_gets_the_business_type_select(): void
    {
        $html = $this->settingsPage($this->platformAdmin());
        $this->assertMatchesRegularExpression('/<select [^>]*name="business_type"/', $html);
    }

    public function test_S1a_the_logo_is_the_stored_one_else_the_initials(): void
    {
        $owner = $this->person('likha', 'Owner');
        $html = $this->settingsPage($owner);
        $this->assertMatchesRegularExpression('/data-company-initials[^>]*>\s*LI\s*</', $html);
        $this->assertStringNotContainsString('data-company-logo', $html);

        $png = $this->png();
        $path = \App\Services\CompanySignup\SignupLogo::fromBytes((string) file_get_contents($png->getRealPath()));
        CompanyProfile::saveLogo('likha', $path);
        $html = $this->settingsPage($owner);
        $this->assertMatchesRegularExpression('/<img [^>]*data-company-logo[^>]*src="([^"]+)"/', $html);
        preg_match('/<img [^>]*data-company-logo[^>]*src="([^"]+)"/', $html, $m);
        $this->assertStringNotContainsString($path, $html);
        $this->signOut();
        // The picture itself: a signed link (the bot shows it too); a changed link is refused.
        $img = $this->get(html_entity_decode($m[1]));
        $img->assertOk();
        $this->assertSame('image/png', $img->headers->get('Content-Type'));
        $this->get(html_entity_decode($m[1]) . 'x')->assertForbidden();
    }

    public function test_S1a_saving_the_profile_comes_back_to_the_page_with_the_message(): void
    {
        $this->actingAs($this->person('likha', 'CEO'));
        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'restaurant', 'profile' => 'Good food.'])
            ->assertRedirect('/company/settings')->assertSessionHas('success', 'Company profile saved.');
        $this->get(self::INCEPXION . '/company/settings')->assertOk()->assertSee('Company profile saved.');
        $this->assertSame(['restaurant', 'Good food.'], [CompanyProfile::industry('likha'), CompanyProfile::profile('likha')]);

        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'other', 'industry_other' => ''])->assertSessionHasErrors('industry_other');
        $this->assertSame('restaurant', CompanyProfile::industry('likha'));
    }

    // ---- S1b-f: the sections and their cards ----

    public function test_S1_the_sections_in_order_for_an_owner(): void
    {
        $html = $this->settingsPage($this->person('likha', 'Owner'));
        $this->assertSame(['People', 'Connections and keys', 'J&T and money', 'Access'], $this->sections($html));
    }

    public function test_S1b_people_cards_and_their_counts(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->person('likha', 'CEO');
        $this->person('likha', 'Marketing');
        $this->person('likha', 'Marketing', null, 'Inactive');
        $this->person('incepxion', 'CEO'); // another company's: not counted

        $cards = $this->cards($this->settingsPage($owner));
        $this->assertSame('/owner/users', parse_url($cards['users']['href'], PHP_URL_PATH));
        $this->assertSame('3 people', $cards['users']['status']);
        $this->assertSame('/accounts/create', parse_url($cards['new_account']['href'], PHP_URL_PATH));
        $this->assertMatchesRegularExpression('/^\d+ roles you can give$/', $cards['new_account']['status']);
        $this->assertSame('/assign-roles', parse_url($cards['roles']['href'], PHP_URL_PATH));
        $this->assertSame('3 roles in use', $cards['roles']['status']);
        $this->assertSame('/org-chart', parse_url($cards['org_chart']['href'], PHP_URL_PATH));
    }

    public function test_S1b_the_org_chart_card_is_hidden_while_the_identity_switch_is_off(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->identityOn(false);
        $this->assertArrayNotHasKey('org_chart', $this->cards($this->settingsPage($owner)));
        $this->get(self::INCEPXION . '/org-chart')->assertNotFound();
    }

    public function test_S1c_connections_and_keys_when_nothing_is_set(): void
    {
        $cards = $this->cards($this->settingsPage($this->person('likha', 'Owner')));
        $this->assertSame('/chatbot/ai-keys', parse_url($cards['ai_keys']['href'], PHP_URL_PATH));
        $this->assertSame('No key yet', $cards['ai_keys']['status']);
        $this->assertSame('/meta/pages', parse_url($cards['meta_pages']['href'], PHP_URL_PATH));
        $this->assertSame('Meta app not set up on this server', $cards['meta_pages']['status']);
        $this->assertSame('/chatbot/botcake-accounts', parse_url($cards['botcake']['href'], PHP_URL_PATH));
        $this->assertSame('No account yet', $cards['botcake']['status']);
    }

    public function test_S1c_connections_and_keys_count_the_companys_own(): void
    {
        $this->seedAiKeys('likha');
        $this->seedBotcake('likha');
        $this->seedMetaApp();
        $this->seedMetaPage('likha', 'Likha Page One');
        $this->seedMetaPage('likha', 'Likha Page Two');
        $this->seedAiKeys('incepxion');
        $this->seedMetaPage('incepxion', 'Incepxion Page');

        $cards = $this->cards($this->settingsPage($this->person('likha', 'Owner')));
        $this->assertSame('2 keys, 1 on', $cards['ai_keys']['status']);
        $this->assertSame('2 pages connected', $cards['meta_pages']['status']);
        $this->assertSame('1 account', $cards['botcake']['status']);
    }

    public function test_S1d_jnt_and_money(): void
    {
        $owner = $this->person('likha', 'Owner');
        $html = $this->settingsPage($owner);
        $cards = $this->cards($html);
        $this->assertSame('/jnt/accounts', parse_url($cards['jnt_accounts']['href'], PHP_URL_PATH));
        $this->assertSame('No account yet', $cards['jnt_accounts']['status']);
        $this->assertSame('/jnt/fee-settings', parse_url($cards['jnt_fees']['href'], PHP_URL_PATH));
        $this->assertSame("Not set for today: Overall Summary can't compute", $cards['jnt_fees']['status']);
        $this->assertMatchesRegularExpression('/data-card-status="warn"/', $html);
        $this->assertSame('/jnt/config', parse_url($cards['jnt_setup']['href'], PHP_URL_PATH));

        foreach (['A', 'B'] as $l) DB::table('jnt_accounts')->insert(['label' => 'Likha ' . $l, 'customerid' => 'c' . $l, 'eccompanyid' => 'a' . $l,
            'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('jnt_accounts')->insert(['label' => 'Incepxion', 'customerid' => 'c', 'eccompanyid' => 'a', 'host_scope' => null,
            'created_at' => now(), 'updated_at' => now()]);
        $this->seedFees('likha');
        $this->seedFees('likha', '2027-01-01'); // a later date does not count for today
        $cards = $this->cards($this->settingsPage($owner));
        $this->assertSame('2 accounts', $cards['jnt_accounts']['status']);
        $this->assertSame('Set for today', $cards['jnt_fees']['status']);
    }

    public function test_S1e_access_cards(): void
    {
        $this->allowIp('likha', '203.0.113.10');
        $this->allowIp('likha', '203.0.113.11');
        $this->allowIp('incepxion', '203.0.113.12');
        $cards = $this->cards($this->settingsPage($this->person('likha', 'Owner')));
        $this->assertSame('/allowed-ips', parse_url($cards['allowed_ips']['href'], PHP_URL_PATH));
        $this->assertSame('2 addresses', $cards['allowed_ips']['status']);
        $this->assertSame('/owner/column-settings', parse_url($cards['column_settings']['href'], PHP_URL_PATH));
        $this->assertSame('/owner/integrations', parse_url($cards['integrations']['href'], PHP_URL_PATH));
        // Menu access is the server company's (404 for another company's Owner): no card.
        $this->assertArrayNotHasKey('menu_access', $cards);

        $this->signOut();
        $cards = $this->cards($this->settingsPage($this->person('incepxion', 'CEO')));
        $this->assertSame('/owner/nav-settings', parse_url($cards['menu_access']['href'], PHP_URL_PATH));
    }

    public function test_S1f_the_platform_section_is_for_platform_admins_on_the_platform_host_only(): void
    {
        $this->request(); // one sign-up waiting
        $this->signOut();
        $this->assertSame('pending', SignupRequests::all()[0]['status']);
        $admin = $this->platformAdmin();

        $html = $this->settingsPage($admin);
        $this->assertContains('Platform', $this->sections($html));
        $cards = $this->cards($html);
        $this->assertSame('/platform/companies', parse_url($cards['platform_companies']['href'], PHP_URL_PATH));
        $this->assertSame('1 waiting for approval', $cards['platform_companies']['status']);
        $this->assertSame('/platform/page-defaults', parse_url($cards['platform_default_flow']['href'], PHP_URL_PATH));
        $this->assertSame('/platform/meta-app', parse_url($cards['platform_meta_app']['href'], PHP_URL_PATH));
        $this->assertSame('Not set', $cards['platform_meta_app']['status']);
        $this->seedMetaApp();
        $this->assertSame('Set', $this->cards($this->settingsPage($admin))['platform_meta_app']['status']);

        // Another host of the app: the platform screens are 404 there, so no section.
        $html = $this->settingsPage($admin, self::LIKHA);
        $this->assertNotContains('Platform', $this->sections($html));
        $this->signOut();
        // Not a platform admin: no section.
        $this->assertNotContains('Platform', $this->sections($this->settingsPage($this->person('incepxion', 'CEO'))));
    }

    public function test_S1_no_card_links_to_a_screen_that_answers_403_or_404(): void
    {
        $people = ['owner' => $this->person('likha', 'Owner'), 'ceo' => $this->person('incepxion', 'CEO'), 'admin' => $this->platformAdmin()];
        foreach ($people as $who => $user) {
            $cards = $this->cards($this->settingsPage($user));
            $this->assertNotEmpty($cards);
            foreach ($cards as $key => $card) {
                $status = $this->actingAs($user)->get(self::INCEPXION . parse_url($card['href'], PHP_URL_PATH))->status();
                $this->assertNotContains($status, [403, 404], "{$who}: {$key} {$card['href']} answered {$status}");
            }
            $this->signOut();
        }
    }

    public function test_S1_every_card_has_an_icon_a_title_a_description_and_is_one_link(): void
    {
        $html = $this->settingsPage($this->person('likha', 'Owner'));
        preg_match_all('/<a [^>]*data-settings-card="[^"]+"[^>]*>(.*?)<\/a>/s', $html, $m);
        $this->assertGreaterThanOrEqual(10, count($m[1]));
        foreach ($m[1] as $inner) {
            $this->assertMatchesRegularExpression('/<i class="fa-[^"]+"/', $inner);
            $this->assertMatchesRegularExpression('/data-card-title[^>]*>[^<]+</', $inner);
            $this->assertMatchesRegularExpression('/data-card-desc[^>]*>[^<]+</', $inner);
            $this->assertStringNotContainsString('<a ', $inner);
        }
    }

    // ---- S2: nothing secret ----

    public function test_S2_no_key_secret_token_or_last_4_on_the_page(): void
    {
        $this->seedAiKeys('likha');
        $this->seedBotcake('likha');
        $this->seedMetaApp();
        $this->seedMetaPage('likha', 'Likha Page One');
        foreach ([$this->person('likha', 'Owner'), $this->platformAdmin()] as $user) {
            $this->seedAiKeys(\App\Support\Company::ofUser($user));
            $html = $this->settingsPage($user);
            foreach ([self::AI_KEY, self::AI_LAST4, self::BOTCAKE_TOKEN, self::BOTCAKE_LAST4, self::META_SECRET, self::META_LAST4, self::META_VERIFY, 'EAAtest462'] as $secret) {
                $this->assertStringNotContainsString($secret, $html, 'The page shows ' . $secret);
            }
            $this->assertStringNotContainsStringIgnoringCase('password', $html);
            $this->signOut();
        }
    }

    // ---- S3: the old address ----

    public function test_S3_get_company_profile_redirects_to_company_settings(): void
    {
        $this->actingAs($this->person('likha', 'Owner'));
        $this->get(self::INCEPXION . '/company/profile')->assertStatus(302)->assertRedirect('/company/settings');
    }

    public function test_S3_other_roles_still_get_403_on_company_profile(): void
    {
        $this->actingAs($this->person('likha', 'Marketing'));
        $this->get(self::INCEPXION . '/company/profile')->assertForbidden();
        $this->post(self::INCEPXION . '/company/profile', ['industry' => 'restaurant'])->assertForbidden();
        $this->assertNull(CompanyProfile::industry('likha'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }
}

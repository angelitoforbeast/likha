<?php

namespace Tests\Feature\Signup414;

use App\Support\Company;
use App\Support\CompanyOwners;
use App\Support\PlatformAdmins;
use App\Support\UserCompanies;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Signup414TestCase.php';

/** Spec 414 item 3: /platform/companies, approve, reject, the platform admin list. */
class PlatformCompaniesTest extends Signup414TestCase
{
    public function test_non_admins_get_404_on_every_platform_screen(): void
    {
        $this->request();
        $id = $this->stored()['id'];
        $this->signOut();
        foreach ([['incepxion', 'CEO'], ['incepxion', 'Owner'], ['likha', 'CEO'], ['likha', 'Admin']] as [$co, $role]) {
            $this->actingAs($this->person($co, $role, null, 'Active', $role . ' ' . $co . ' ' . uniqid()));
            $this->get(self::INCEPXION . '/platform/companies')->assertNotFound();
            $this->post(self::INCEPXION . "/platform/companies/{$id}/approve")->assertNotFound();
            $this->post(self::INCEPXION . "/platform/companies/{$id}/reject", ['reason' => 'no'])->assertNotFound();
            $this->get(self::INCEPXION . "/platform/companies/{$id}/logo")->assertNotFound();
            $this->post(self::INCEPXION . '/platform/companies/admins', ['email' => 'x@example.test'])->assertNotFound();
            $this->signOut();
        }
        $this->assertSame('pending', $this->stored()['status']);
        $this->get(self::INCEPXION . '/platform/companies')->assertRedirect('/login');
    }

    public function test_the_admin_sees_the_pending_requests_and_the_companies(): void
    {
        $admin = $this->platformAdmin();
        $this->request(['logo' => $this->png()]);
        $this->signOut();
        $this->actingAs($admin);
        $page = $this->get(self::INCEPXION . '/platform/companies');
        $page->assertOk()->assertSee('Pending requests')->assertSee('Bright Smile Dental')->assertSee(self::GMAIL)
            ->assertSee('Appointments')->assertSee('Dental clinic')->assertSee('Approve')->assertSee('Reject')
            ->assertSee('Companies')->assertSee('Incepxion')->assertSee('Likha')->assertSee('Platform admins')->assertSee('platform@example.test');
        $id = $this->stored()['id'];
        $logo = $this->get(self::INCEPXION . "/platform/companies/{$id}/logo");
        $logo->assertOk();
        $this->assertSame('image/png', $logo->headers->get('Content-Type'));
    }

    public function test_approve_creates_the_company_and_its_owner_who_signs_in_with_google(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $this->approve($admin)->assertRedirect('/platform/companies');

        $req = $this->stored();
        $this->assertSame('approved', $req['status']);
        $slug = $req['company'];
        $this->assertSame('bright-smile-den', $slug);
        $this->assertSame('Bright Smile Dental', Company::name($slug));
        $this->assertSame(['incepxion', 'likha', $slug], Company::active());
        $this->assertSame('https://incepxion.pro', Company::url($slug));
        $this->assertSame($slug, Company::host($slug));
        $this->assertSame('1', DB::table('app_settings')->where('key', "company.{$slug}.settings.own_only")->value('value'));
        $this->assertSame('appointments', DB::table('app_settings')->where('key', "company.{$slug}.business_type")->value('value'));
        $this->assertSame('dental_clinic', DB::table('app_settings')->where('key', "company.{$slug}.industry")->value('value'));

        $owner = DB::table('users')->where('id', $req['user_id'])->first();
        $this->assertSame([self::GMAIL, self::SUB, self::GMAIL], [$owner->email, $owner->google_subject, $owner->google_email]);
        $this->assertSame('Owner', DB::table('employee_profiles')->where('user_id', $owner->id)->value('role'));
        $this->assertSame($slug, Company::ofUser($owner->id));
        $this->assertSame([(int) $owner->id], CompanyOwners::activeIds($slug));
        $this->assertFalse(\Illuminate\Support\Facades\Auth::validate(['email' => self::GMAIL, 'password' => '']));

        // The next Google sign-in lets them in, with the approval message once.
        $r = $this->arrive();
        $r->assertRedirect('/');
        $this->assertAuthenticatedAs(\App\Models\User::find($owner->id));
        $r->assertSessionHas('success', 'Your company Bright Smile Dental is approved. Welcome!');
        $this->signOut();
        $this->arrive()->assertSessionMissing('success');
    }

    public function test_the_new_company_is_isolated_from_likha_and_incepxion(): void
    {
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ], '--force' => true]);
        $admin = $this->platformAdmin();
        $l = $this->person('likha', 'CEO', 'ceo.likha@example.test');
        $i = $this->person('incepxion', 'CEO', 'ceo.incepxion@example.test');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
        DB::table('allowed_ips')->insert(['ip_address' => '198.51.100.9', 'label' => 'likha office', 'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app_settings')->insert(['key' => 'meta_ads.accounts', 'value' => '["act_incepxion"]']);
        $this->request();
        $this->approve($admin);
        $slug = $this->stored()['company'];
        $owner = \App\Models\User::find($this->stored()['user_id']);

        // Reads: people, pages, host-scoped rows, settings and credentials of the others are not the new company's.
        $this->assertSame([(int) $owner->id], UserCompanies::scope(DB::table('users'), 'users.id', $slug)->pluck('id')->map(fn ($x) => (int) $x)->all());
        $this->assertSame([], Company::scope(DB::table('page_settings'), 'page_name', $slug)->pluck('page_name')->all());
        $this->assertSame([], Company::scopeHost(DB::table('allowed_ips'), 'host_scope', $slug)->pluck('ip_address')->all());
        $this->assertSame("company.{$slug}.meta_ads.accounts", \App\Support\CompanySetting::readKey('meta_ads.accounts', $slug));
        $this->assertNull(\App\Support\CompanyConfig::resolve('services.incepxionbot.site_secret', $slug));
        $this->assertNull(Company::ofPage('Shop L') === $slug ? 'leak' : null);

        // Screens as its Owner: only its own people; another company's person is not found.
        $this->actingAs($owner);
        $users = $this->get(self::INCEPXION . '/owner/users');
        $users->assertOk()->assertDontSee('ceo.likha@example.test')->assertDontSee('ceo.incepxion@example.test')->assertDontSee('platform@example.test');
        $this->patch(self::INCEPXION . "/owner/users/{$l->id}", ['name' => 'Taken'])->assertNotFound();
        $this->patch(self::INCEPXION . "/owner/users/{$i->id}", ['name' => 'Taken'])->assertNotFound();
        $this->get(self::INCEPXION . '/platform/companies')->assertNotFound();

        // The identity API as its Owner: its own people only.
        $this->signOut();
        // Spec 425: signed with the server company's secret (as the bot signs), an approved sign-up company's Owner is let
        // in, and gets only their own company's people.
        $api = $this->api('GET', 'users', null, $owner, ['co' => 'incepxion']);
        $api->assertOk();
        $this->assertSame([(int) $owner->id], array_column($api->json('users'), 'id'));
        // Signed with another company's secret (Likha's): the signer binding refuses it.
        $this->assertError($this->api('GET', 'users', null, $owner, ['co' => 'likha']), 401, 'unauthorized');
    }

    public function test_reject_keeps_the_request_with_the_reason(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $id = $this->stored()['id'];
        $this->signOut();
        $this->actingAs($admin);
        $this->post(self::INCEPXION . "/platform/companies/{$id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('pending', $this->stored()['status']);
        $this->post(self::INCEPXION . "/platform/companies/{$id}/reject", ['reason' => 'Please use your <b>business</b> name.'])->assertRedirect('/platform/companies');
        $req = $this->stored();
        $this->assertSame(['rejected', 'Please use your <b>business</b> name.', (int) $admin->id], [$req['status'], $req['reason'], $req['decided_by']]);
        $this->assertSame(['incepxion', 'likha'], Company::active());
        // Approving a rejected request does nothing.
        $this->post(self::INCEPXION . "/platform/companies/{$id}/approve")->assertSessionHasErrors('request');
        $this->assertSame('rejected', $this->stored()['status']);

        $this->signOut();
        $this->arrive()->assertRedirect('/signup/status');
        $page = $this->get(self::INCEPXION . '/signup/status');
        $page->assertOk()->assertSee('Your request was not approved')->assertSee('Please use your <b>business</b> name.')
            ->assertSee('Send a new request');
        $this->assertStringNotContainsString('<b>business</b>', $page->getContent());
        // A new request after a rejection is allowed (one pending at a time).
        $this->get(self::INCEPXION . '/signup/company')->assertOk();
        $this->post(self::INCEPXION . '/signup/company', ['name' => 'Bright Smile Dental Clinic', 'business_type' => 'appointments'])->assertRedirect('/signup/status');
        $this->assertSame('pending', $this->stored()['status']);
    }

    public function test_one_gmail_one_company(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $this->approve($admin);
        $slug = $this->stored()['company'];
        // Signed in as its Owner, the same Gmail never reaches the form again.
        $this->arrive()->assertRedirect('/');
        $this->get(self::INCEPXION . '/signup/company')->assertRedirect('/');
        $this->signOut();
        // Approving twice makes no second company.
        $this->actingAs($admin);
        $this->post(self::INCEPXION . '/platform/companies/' . $this->stored()['id'] . '/approve')->assertSessionHasErrors('request');
        $this->assertSame(['incepxion', 'likha', $slug], Company::active());
        $this->assertSame(1, DB::table('users')->where('email', self::GMAIL)->count());
    }

    public function test_a_gmail_that_got_an_account_meanwhile_is_not_approved(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $this->signOut();
        $this->person('likha', 'Marketing', self::GMAIL);
        $this->actingAs($admin);
        $this->post(self::INCEPXION . '/platform/companies/' . $this->stored()['id'] . '/approve')
            ->assertSessionHasErrors(['request' => 'This Gmail is already used by an account.']);
        $this->assertSame('pending', $this->stored()['status']);
        $this->assertSame(['incepxion', 'likha'], Company::active());
    }

    public function test_approval_needs_a_server_that_already_serves_several_companies(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $this->signOut();
        $this->actingAs($admin);
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        $this->post(self::INCEPXION . '/platform/companies/' . $this->stored()['id'] . '/approve')->assertSessionHasErrors('request');
        $this->assertSame('pending', $this->stored()['status']);
        $this->assertSame(['incepxion'], Company::active());

        config(['company.rows' => false]);
        $this->post(self::INCEPXION . '/platform/companies/' . $this->stored()['id'] . '/approve')->assertSessionHasErrors('request');
        $this->assertSame('pending', $this->stored()['status']);
    }

    public function test_slugs_are_unique_short_and_safe(): void
    {
        $admin = $this->platformAdmin();
        $names = ['Likha' => 'likha-2', 'ÑAN & Co. <b>' => 'nan-co-b', '!!!' => 'company'];
        $n = 0;
        foreach ($names as $name => $slug) {
            $n++;
            $gmail = "owner{$n}@gmail.com";
            $this->request(['name' => $name], $gmail, "sub-{$n}");
            $this->approve($admin, $gmail)->assertSessionHasNoErrors();
            $this->assertSame($slug, $this->stored($gmail)['company']);
            $this->assertLessThanOrEqual(20, strlen($slug));
        }
        $this->assertSame('Likha', Company::name('likha'));
        $this->assertSame('Likha', Company::name('likha-2'));
    }

    public function test_the_platform_admin_list_add_and_remove_never_the_last(): void
    {
        $admin = $this->platformAdmin();
        $other = $this->person('likha', 'CEO', 'second.admin@example.test');
        $this->actingAs($admin);
        $this->post(self::INCEPXION . '/platform/companies/admins', ['email' => 'nobody@example.test'])->assertSessionHasErrors('email');
        $this->post(self::INCEPXION . '/platform/companies/admins', ['email' => 'Second.Admin@example.test'])->assertRedirect('/platform/companies');
        $this->assertSame([(int) $admin->id, (int) $other->id], PlatformAdmins::ids());
        $this->assertTrue(PlatformAdmins::is($other));

        $this->post(self::INCEPXION . "/platform/companies/admins/{$other->id}/remove")->assertRedirect('/platform/companies');
        $this->assertSame([(int) $admin->id], PlatformAdmins::ids());
        $this->post(self::INCEPXION . "/platform/companies/admins/{$admin->id}/remove")
            ->assertSessionHasErrors(['admin' => PlatformAdmins::LAST]);
        $this->assertSame([(int) $admin->id], PlatformAdmins::ids());
        $this->assertSame(PlatformAdmins::LAST, PlatformAdmins::remove((int) $admin->id, (int) $admin->id));
    }

    public function test_a_deactivated_admin_is_no_admin(): void
    {
        $admin = $this->platformAdmin();
        DB::table('employee_profiles')->where('user_id', $admin->id)->update(['status' => 'Inactive']);
        $this->assertFalse(PlatformAdmins::is($admin->fresh()));
    }
}

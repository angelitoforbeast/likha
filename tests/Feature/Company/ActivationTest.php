<?php

namespace Tests\Feature\Company;

use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Models\User;
use App\Support\Company;
use App\Support\CompanyInactive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 368c D6: company:activate / company:deactivate (logged), sign-in refused for a user of an inactive company, and
 * the tag guard (a page or user is tagged only with an active company).
 */
class ActivationTest extends CompanyTestCase
{
    public function test_D6_activate_and_deactivate_write_the_row_and_are_logged(): void
    {
        Log::spy();
        $this->artisan('company:activate', ['company' => 'Incepxion'])->expectsOutputToContain('incepxion is active on this server. Active: likha, incepxion.')->assertExitCode(0);
        $this->assertSame('1', DB::table('app_settings')->where('key', 'company.incepxion.active')->value('value'));
        $this->assertTrue(Company::isActive('incepxion'));

        $this->artisan('company:deactivate', ['company' => 'incepxion'])->expectsOutputToContain('incepxion is inactive on this server. Active: likha.')->assertExitCode(0);
        $this->assertSame('0', DB::table('app_settings')->where('key', 'company.incepxion.active')->value('value'));
        $this->assertSame(['likha'], Company::active());

        Log::shouldHaveReceived('notice')->with('COMPANY_ACTIVE_SET', \Mockery::on(fn ($c) => $c['company'] === 'incepxion' && $c['before'] === false && $c['after'] === true))->once();
        Log::shouldHaveReceived('notice')->with('COMPANY_ACTIVE_SET', \Mockery::on(fn ($c) => $c['company'] === 'incepxion' && $c['before'] === true && $c['after'] === false))->once();
    }

    public function test_D6_the_server_company_cannot_be_deactivated_and_an_unknown_one_is_refused(): void
    {
        $this->artisan('company:deactivate', ['company' => 'likha'])->expectsOutputToContain("likha is this server's own company (APP_COMPANY); it is always active.")->assertExitCode(1);
        $this->assertNull(DB::table('app_settings')->where('key', 'company.likha.active')->value('value'));
        $this->artisan('company:activate', ['company' => 'acme'])->expectsOutputToContain('Unknown company: acme')->assertExitCode(1);
        $this->artisan('company:activate', ['company' => 'likha'])->assertExitCode(0);
        $this->assertSame(['likha'], Company::active());
    }

    public function test_D6_the_check_lists_the_active_companies(): void
    {
        $this->artisan('company:check')->expectsOutputToContain('Active on this server: likha.')->assertExitCode(0);
    }

    private function user(string $email): User
    {
        $id = DB::table('users')->insertGetId(['name' => 'U', 'email' => $email, 'password' => bcrypt('secret-password')]);

        return User::findOrFail($id);
    }

    public function test_D6_a_user_of_an_inactive_company_does_not_sign_in(): void
    {
        $u = $this->user('i@example.test');
        DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . $u->id, 'value' => 'incepxion']); // moved in, not active
        Company::flush();

        $this->from('/login')->post('/login', ['email' => 'i@example.test', 'password' => 'secret-password'])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => 'Your company is not active on this site yet.']);
        $this->assertGuest();
    }

    public function test_D6_a_signed_in_user_of_a_company_made_inactive_is_signed_out(): void
    {
        $this->artisan('company:tag-own'); // spec 368d/368e: the activation waits for the server's own rows to be tagged
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
        $u = $this->user('i2@example.test');
        $this->userOf($u->id, 'incepxion');
        $this->artisan('company:deactivate', ['company' => 'incepxion']);

        $this->actingAs($u)->get('/login')->assertRedirect('/login')->assertSessionHasErrors(['email' => Company::INACTIVE_SIGN_IN]);
        $this->assertGuest();
        $this->actingAs($u)->getJson('/login')->assertStatus(403)->assertJson(['error' => Company::INACTIVE_SIGN_IN]);
    }

    public function test_D6_with_the_rows_switch_off_no_sign_in_check_reads_anything(): void
    {
        config(['company.rows' => false]);
        $u = $this->user('l@example.test');
        $n = 0;
        DB::listen(function ($q) use (&$n) { if (str_contains($q->sql, 'app_settings') || str_contains($q->sql, 'page_settings')) $n++; });
        $this->actingAs($u)->get('/login');
        $this->assertSame(0, $n);
    }

    public function test_a_page_or_user_is_tagged_only_with_an_active_company(): void
    {
        try {
            PageSetting::create(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true]);
            $this->fail('an inactive company is refused');
        } catch (CompanyInactive $e) {
            $this->assertSame('incepxion', $e->company);
        }
        try {
            AppSetting::set(Company::USER_PREFIX . '7', 'acme');
            $this->fail('an unknown company is refused');
        } catch (CompanyInactive) {
        }
        $this->assertTrue(Company::single(), 'nothing flipped');

        PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
        PageSetting::create(['page_name' => 'Old', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => false]);
        $this->artisan('company:tag-own'); // spec 368e item 1: 'Old' (only an inactive row) is the server's, so tag it first
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
        PageSetting::create(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true]);
        AppSetting::set(Company::USER_PREFIX . '7', 'incepxion');
        $this->assertSame('incepxion', Company::ofPage('Shop I'));
        $this->assertSame('incepxion', Company::ofUser(7));
    }
}

<?php

namespace Tests\Feature\Signup414;

use App\Models\User;
use App\Support\Company;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/Signup414TestCase.php';

/**
 * Amendment 414-2: "New company" on /platform/companies (the Owner's first password typed by the platform admin), and
 * the optional first password on Approve. The Owner signs in at /login with that email and password.
 */
class NewCompanyFormTest extends Signup414TestCase
{
    private const FIRST_PASSWORD = 'Clinic-first-pass-4142';
    private const OWNER = 'owner@democlinic.test';

    /** @var list<string> every log line of the test: message + context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = $e->level . ' ' . $e->message . ' ' . json_encode($e->context);
        });
    }

    private function make(array $over = [], ?User $admin = null): TestResponse
    {
        $this->actingAs($admin ?? $this->platformAdmin());

        return $this->from(self::INCEPXION . '/platform/companies')->post(self::INCEPXION . '/platform/companies/new', $over + [
            'name' => 'Demo Clinic', 'business_type' => 'appointments', 'email' => self::OWNER,
            'password' => self::FIRST_PASSWORD, 'password_confirmation' => self::FIRST_PASSWORD]);
    }

    private function companyCount(): int
    {
        return DB::table('app_settings')->where('key', 'like', 'company.%.name')->count();
    }

    public function test_non_admins_get_404_on_new_company(): void
    {
        foreach ([['incepxion', 'CEO'], ['incepxion', 'Owner'], ['likha', 'Owner'], ['likha', 'Admin']] as [$co, $role]) {
            $this->actingAs($this->person($co, $role, null, 'Active', $role . ' ' . $co . ' ' . uniqid()));
            $this->post(self::INCEPXION . '/platform/companies/new', ['name' => 'Sneaky Co', 'business_type' => 'orders',
                'email' => 'sneaky@example.test', 'password' => self::FIRST_PASSWORD, 'password_confirmation' => self::FIRST_PASSWORD])->assertNotFound();
            $this->signOut();
        }
        $this->post(self::INCEPXION . '/platform/companies/new', ['name' => 'Sneaky Co'])->assertRedirect('/login');
        $this->assertSame(0, DB::table('users')->where('email', 'sneaky@example.test')->count());
        $this->assertSame(0, DB::table('app_settings')->where('value', 'Sneaky Co')->count());
    }

    public function test_the_admin_sees_the_new_company_form(): void
    {
        $this->actingAs($this->platformAdmin());
        $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee('New company')->assertSee('Company name')
            ->assertSee('Business type')->assertSee('Owner email')->assertSee('Owner password')->assertSee('Confirm password')
            ->assertSee('Make company');
    }

    public function test_new_company_makes_the_company_and_its_owner_who_signs_in_with_the_password(): void
    {
        $admin = $this->platformAdmin();
        $before = $this->companyCount();
        $this->make([], $admin)->assertRedirect('/platform/companies')->assertSessionHas('success');
        Company::flush();

        $slug = 'demo-clinic';
        $this->assertSame($before + 1, $this->companyCount());
        $this->assertSame('Demo Clinic', Company::name($slug));
        $this->assertSame(['incepxion', 'likha', $slug], Company::active());
        $this->assertSame('appointments', DB::table('app_settings')->where('key', "company.{$slug}.business_type")->value('value'));
        $this->assertSame('1', DB::table('app_settings')->where('key', "company.{$slug}.settings.own_only")->value('value'));
        $this->assertNull(DB::table('app_settings')->where('key', "company.{$slug}.signup_request")->value('value'));
        $this->assertTrue((bool) DB::table('nav_links')->where('key', 'bookings')->value('is_active'), 'Bookings link synced');

        $owner = User::where('email', self::OWNER)->firstOrFail();
        $this->assertSame('Owner', DB::table('employee_profiles')->where('user_id', $owner->id)->value('role'));
        $this->assertSame('Active', DB::table('employee_profiles')->where('user_id', $owner->id)->value('status'));
        $this->assertSame($slug, DB::table('app_settings')->where('key', Company::USER_PREFIX . $owner->id)->value('value'));
        $this->assertSame($slug, Company::ofUser($owner));
        $this->assertNotSame(self::FIRST_PASSWORD, $owner->password);
        $this->assertTrue(Hash::check(self::FIRST_PASSWORD, $owner->password));

        // The Owner signs in at /login and lands in their own company only.
        $this->signOut();
        $this->post(self::INCEPXION . '/login', ['email' => self::OWNER, 'password' => 'wrong-password-123'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(self::INCEPXION . '/login', ['email' => self::OWNER, 'password' => self::FIRST_PASSWORD])->assertRedirect();
        $this->assertSame((int) $owner->id, (int) Auth::id());
        $this->assertSame($slug, Company::current());
        $home = $this->get(self::INCEPXION . '/');
        $this->assertLessThan(500, $home->status());
        $this->get(self::INCEPXION . '/platform/companies')->assertNotFound();
    }

    public function test_refusals_are_shown_in_english_and_make_nothing(): void
    {
        $admin = $this->platformAdmin();
        $existing = $this->person('likha', 'Admin', 'taken@example.test');
        $companies = $this->companyCount();
        $users = DB::table('users')->count();
        $cases = [
            'name' => [['name' => 'Likha'], 'A company named "Likha" already exists. Pick another name.'],
            'email' => [['email' => 'Taken@Example.test'], 'This email is already used by an account.'],
            'password' => [['password' => 'short-pass', 'password_confirmation' => 'short-pass'], 'The password needs at least 12 characters.'],
            'password ' => [['password_confirmation' => self::FIRST_PASSWORD . 'x'], 'The two passwords are not the same.'],
            'password  ' => [['password' => '', 'password_confirmation' => ''], 'Type the Owner\'s first password.'],
            'business_type' => [['business_type' => 'shop'], 'Business type: Orders or Appointments.'],
            'email ' => [['email' => 'not-an-email'], 'Type the Owner\'s email address.'],
        ];
        foreach ($cases as $field => [$over, $message]) {
            $r = $this->make($over, $admin);
            $r->assertRedirect(self::INCEPXION . '/platform/companies');
            $r->assertSessionHasErrors([trim($field) => $message], null, 'new');
            $this->assertFalse(session()->hasOldInput('password'));
            $this->assertFalse(session()->hasOldInput('password_confirmation'));
            $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee(e($message), false);
        }
        $this->assertSame($companies, $this->companyCount());
        $this->assertSame($users, DB::table('users')->count());
        $this->assertSame('likha', Company::ofUser($existing));
    }

    public function test_the_server_rules_of_approve_apply_too(): void
    {
        $admin = $this->platformAdmin();
        DB::table('app_settings')->where('key', Company::activeKey('likha'))->update(['value' => '0']);
        Company::flush();
        $this->make([], $admin)->assertSessionHasErrors(['new' => \App\Services\CompanySignup\NewCompany::ONE_ACTIVE], null, 'new');
        $this->assertSame(0, DB::table('users')->where('email', self::OWNER)->count());
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.demo-clinic.%')->count());
    }

    public function test_the_password_never_appears_in_a_response_the_session_or_a_log_line(): void
    {
        $admin = $this->platformAdmin();
        $bodies = [];
        // Refused tries (mismatch, name taken) and the accepted one, each followed to the page that shows its message.
        foreach ([['password_confirmation' => self::FIRST_PASSWORD . '-other'], ['name' => 'Likha'], []] as $over) {
            $r = $this->make($over, $admin);
            $bodies[] = $r->getContent() . json_encode($r->headers->all());
            $bodies[] = json_encode(session()->all());
            $bodies[] = $this->get(self::INCEPXION . '/platform/companies')->getContent();
        }
        $owner = User::where('email', self::OWNER)->firstOrFail();
        $this->signOut();
        $login = $this->post(self::INCEPXION . '/login', ['email' => self::OWNER, 'password' => self::FIRST_PASSWORD]);
        $bodies[] = $login->getContent() . json_encode($login->headers->all()) . json_encode(session()->all());
        $this->assertSame((int) $owner->id, (int) Auth::id());

        foreach ($bodies as $i => $b) $this->assertStringNotContainsString(self::FIRST_PASSWORD, $b, "response/session {$i}");
        $this->assertNotEmpty($this->logged);
        $this->assertTrue((bool) array_filter($this->logged, fn ($l) => str_contains($l, 'COMPANY_CREATED_BY_ADMIN')));
        foreach ($this->logged as $line) $this->assertStringNotContainsString(self::FIRST_PASSWORD, $line);
        // Stored hashed only: no row of any table carries it.
        $this->assertSame(0, DB::table('app_settings')->where('value', 'like', '%' . self::FIRST_PASSWORD . '%')->count());
        $this->assertSame(0, DB::table('users')->where('password', self::FIRST_PASSWORD)->count());
    }

    public function test_new_company_is_limited_to_30_per_minute(): void
    {
        $admin = $this->platformAdmin();
        for ($i = 0; $i < 30; $i++) $this->assertNotSame(429, $this->make(['business_type' => 'shop'], $admin)->status());
        $this->make([], $admin)->assertStatus(429);
        $this->assertSame(0, DB::table('users')->where('email', self::OWNER)->count());
    }

    public function test_approve_with_a_first_password_lets_the_owner_sign_in_at_login(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $id = $this->stored()['id'];
        $this->signOut();
        $this->actingAs($admin);
        $this->from(self::INCEPXION . '/platform/companies')->post(self::INCEPXION . "/platform/companies/{$id}/approve",
            ['password' => self::FIRST_PASSWORD, 'password_confirmation' => 'not the same password'])->assertSessionHasErrors('request');
        $this->assertSame('pending', $this->stored()['status']);
        $this->post(self::INCEPXION . "/platform/companies/{$id}/approve", ['password' => self::FIRST_PASSWORD, 'password_confirmation' => self::FIRST_PASSWORD])
            ->assertRedirect('/platform/companies');
        $this->signOut();
        Company::flush();
        $req = $this->stored();
        $this->assertSame('approved', $req['status']);
        $owner = User::findOrFail($req['user_id']);
        $this->assertSame(self::SUB, $owner->google_subject, 'Google stays linked');
        foreach ($this->logged as $line) $this->assertStringNotContainsString(self::FIRST_PASSWORD, $line);

        $this->post(self::INCEPXION . '/login', ['email' => self::GMAIL, 'password' => self::FIRST_PASSWORD])->assertRedirect();
        $this->assertSame((int) $owner->id, (int) Auth::id());
        $this->assertSame($req['company'], Company::current());
    }

    public function test_approve_without_a_password_keeps_google_only(): void
    {
        $admin = $this->platformAdmin();
        $this->request();
        $this->approve($admin)->assertRedirect('/platform/companies');
        $owner = User::findOrFail($this->stored()['user_id']);
        $this->assertFalse(Hash::check('', $owner->password));
        $this->post(self::INCEPXION . '/login', ['email' => self::GMAIL, 'password' => self::FIRST_PASSWORD])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}

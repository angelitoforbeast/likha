<?php

namespace Tests\Feature\Company\S368d\A;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\User;
use App\Support\Company;
use App\Support\PasswordCopy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice A items 1 and 2 (the review's proven leaks): /owner/users and its password reset, and the company of a
 * new account. Two active companies: likha (the server's own, its CEO is the owner, D12) and incepxion.
 */
class UsersAccessTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    /** A user of $co with $role and a password copy, not signed in. */
    private function staff(string $co, string $role, string $password): User
    {
        $u = User::create(['name' => "Staff {$co} {$role}", 'email' => uniqid($co . '-') . '@example.test', 'password' => Hash::make($password)]);
        $u->employeeProfile()->update(['role' => $role]);
        DB::table('users')->where('id', $u->id)->update(['password_plain' => PasswordCopy::seal($password)]);
        \App\Models\AppSetting::set(Company::USER_PREFIX . $u->id, $co);
        Company::flush();

        return $u;
    }

    /** @return array<int, int> the user ids /owner/users lists */
    private function listed(): array
    {
        return collect($this->get('/owner/users')->assertOk()->viewData('users'))->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    // ---- Item 1: /owner/users ----

    public function test_item1_another_company_s_ceo_sees_only_their_company_s_users_and_no_password(): void
    {
        $l = $this->staff('likha', 'Marketing', 'likha-secret-1');
        $i = $this->staff('incepxion', 'Marketing', 'incepxion-secret-1');
        $ceoI = $this->signIn('incepxion');

        $res = $this->get('/owner/users')->assertOk();
        $ids = collect($res->viewData('users'))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains($i->id, $ids);
        $this->assertContains($ceoI->id, $ids);
        $this->assertNotContains($l->id, $ids, 'a likha user is not listed for incepxion');
        $res->assertDontSee('likha-secret-1')->assertDontSee('incepxion-secret-1'); // no one sees a password, the CEO included
        $this->assertSame([], array_values(array_filter($ids, fn ($id) => Company::ofUser($id) !== 'incepxion')));
    }

    /**
     * Spec 368l (iii), "sariling company lang": the owner's list shows only his own company's users (the server's company:
     * every user without another company's row), as ViewerRows scopes; no company column. His password reset of any user
     * is not changed (test_item1_a_reset_of_another_company_s_user_is_404_and_changes_nothing).
     */
    public function test_item1_the_owner_sees_only_his_own_company_s_users(): void
    {
        $l = $this->staff('likha', 'Marketing', 'likha-secret-2');
        $i = $this->staff('incepxion', 'Marketing', 'incepxion-secret-2');
        $untagged = User::create(['name' => 'Old', 'email' => 'old@example.test', 'password' => Hash::make('x')]);
        $this->signIn('likha');

        $res = $this->get('/owner/users')->assertOk();
        $ids = collect($res->viewData('users'))->pluck('id')->map(fn ($v) => (int) $v)->all();
        foreach ([$l->id, $untagged->id] as $id) $this->assertContains($id, $ids);
        $this->assertNotContains($i->id, $ids, 'an incepxion user is not listed for the owner');
        $res->assertDontSee('likha-secret-2')->assertDontSee('incepxion-secret-2'); // no one sees a password, the CEO included
        $res->assertDontSee('data-user-company', false);
    }

    public function test_item1_a_reset_of_another_company_s_user_is_404_and_changes_nothing(): void
    {
        $l = $this->staff('likha', 'Marketing', 'likha-secret-3');
        $i = $this->staff('incepxion', 'Marketing', 'incepxion-secret-3');
        $before = DB::table('users')->where('id', $l->id)->first(['password', 'password_plain', 'remember_token']);

        $this->signIn('incepxion');
        $this->postJson('/owner/users/' . $l->id . '/password', ['password' => 'taken-over'])->assertNotFound();
        $this->assertEquals($before, DB::table('users')->where('id', $l->id)->first(['password', 'password_plain', 'remember_token']));
        $this->postJson('/owner/users/' . $i->id . '/password', ['password' => 'own-reset'])->assertOk();
        $this->assertTrue(Hash::check('own-reset', (string) DB::table('users')->where('id', $i->id)->value('password')));

        // The platform owner resets any company's user (D12; spec 379: only the account the platform owner row names).
        $owner = $this->signIn('likha');
        $this->postJson('/owner/users/' . $i->id . '/password', ['password' => 'not-yet'])->assertNotFound();
        DB::table('app_settings')->insert(['key' => \App\Support\CompanyNoOwner::PLATFORM_OWNER_KEY, 'value' => (string) $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/owner/users/' . $i->id . '/password', ['password' => 'owner-reset'])->assertOk();
        $this->postJson('/owner/users/' . $l->id . '/password', ['password' => 'owner-reset-l'])->assertOk();
        $this->assertTrue(Hash::check('owner-reset', (string) DB::table('users')->where('id', $i->id)->value('password')));
    }

    public function test_item1_a_non_ceo_still_gets_404(): void
    {
        $this->signIn('likha', 'Marketing');
        $this->get('/owner/users')->assertNotFound();
    }

    // ---- Item 2: new accounts ----

    private function create(string $email, array $extra = [])
    {
        return $this->post('/accounts', ['name' => 'New ' . $email, 'email' => $email, 'role' => 'Marketing',
            'password' => 'secret1', 'password_confirmation' => 'secret1'] + $extra);
    }

    private function companyOf(string $email): ?string
    {
        $id = User::where('email', $email)->value('id');

        return $id === null ? null : DB::table('app_settings')->where('key', Company::USER_PREFIX . $id)->value('value');
    }

    public function test_item2_an_account_made_by_another_company_s_staff_is_their_company_s(): void
    {
        $this->signIn('incepxion');
        $this->create('new-i@example.test')->assertRedirect();
        $this->assertSame('incepxion', $this->companyOf('new-i@example.test'));
        $this->assertSame('incepxion', Company::ofUser(User::where('email', 'new-i@example.test')->value('id')));

        // Spec 379: a company field from anyone but the platform owner naming another company is refused, and nothing is made.
        $this->signIn('incepxion', 'Marketing - OIC');
        $this->create('new-i2@example.test', ['company' => 'likha'])->assertSessionHasErrors('company');
        $this->assertNull(User::where('email', 'new-i2@example.test')->value('id'));
        $this->create('new-i3@example.test', ['company' => 'incepxion'])->assertRedirect();
        $this->assertSame('incepxion', $this->companyOf('new-i3@example.test'));
    }

    public function test_item2_the_owner_s_account_gets_the_owner_s_company_unless_one_is_chosen(): void
    {
        // Spec 379: the company picker is the platform owner's (the account the platform owner row names).
        $owner = $this->signIn('likha');
        $this->get('/accounts/create')->assertOk()->assertDontSee('name="company"', false);
        DB::table('app_settings')->insert(['key' => \App\Support\CompanyNoOwner::PLATFORM_OWNER_KEY, 'value' => (string) $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $page = $this->get('/accounts/create')->assertOk();
        $page->assertSee('name="company"', false)->assertSee('Company');

        $this->create('new-l@example.test')->assertRedirect();
        $this->assertSame('likha', $this->companyOf('new-l@example.test'));
        $this->create('new-l2@example.test', ['company' => 'incepxion'])->assertRedirect();
        $this->assertSame('incepxion', $this->companyOf('new-l2@example.test'));

        // An unknown or inactive company is refused and nothing is made.
        $this->create('new-l3@example.test', ['company' => 'acme'])->assertSessionHasErrors('company');
        $this->assertNull(User::where('email', 'new-l3@example.test')->value('id'));
    }

    public function test_item2_a_likha_staff_account_is_likha_s(): void
    {
        $this->signIn('likha', 'Marketing - OIC');
        $this->get('/accounts/create')->assertOk()->assertDontSee('name="company"', false);
        $this->create('new-l4@example.test')->assertRedirect();
        $this->assertSame('likha', $this->companyOf('new-l4@example.test'));
    }

    public function test_item2_one_active_company_no_picker_and_no_row(): void
    {
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        DB::table('page_settings')->where('provider', Company::PROVIDER)->where('value', '!=', 'likha')->delete();
        DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->where('value', '!=', 'likha')->delete();
        Company::flush();
        $this->signIn('likha');
        $this->get('/accounts/create')->assertOk()->assertDontSee('name="company"', false);
        $this->create('new-one@example.test')->assertRedirect();
        $this->assertNull($this->companyOf('new-one@example.test'), 'one company: no company row, as today');
    }
}

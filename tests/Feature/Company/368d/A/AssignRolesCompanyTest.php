<?php

namespace Tests\Feature\Company\S368d\A;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d slice A, found while building item 1 (same rule, D12): /assign-roles lists every user and sets any user's
 * role (CEO included). The owner keeps that; another company's CEO lists and changes only their own company's users.
 */
class AssignRolesCompanyTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        foreach (['CEO', 'Marketing', 'Data Encoder'] as $name) {
            DB::table('roles')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function staff(string $co): User
    {
        $u = User::create(['name' => "Staff {$co}", 'email' => uniqid($co . '-') . '@example.test', 'password' => Hash::make('x')]);
        $u->employeeProfile()->update(['role' => 'Data Encoder']);
        \App\Models\AppSetting::set(Company::USER_PREFIX . $u->id, $co);
        Company::flush();

        return $u;
    }

    private function roleOf(User $u): ?string
    {
        return DB::table('employee_profiles')->where('user_id', $u->id)->value('role');
    }

    public function test_another_company_s_ceo_lists_and_changes_only_their_own_users(): void
    {
        $l = $this->staff('likha');
        $i = $this->staff('incepxion');
        $this->signIn('incepxion');

        $ids = collect($this->get('/assign-roles')->assertOk()->viewData('users'))->pluck('id')->all();
        $this->assertContains($i->id, $ids);
        $this->assertNotContains($l->id, $ids);

        $this->postJson('/assign-roles/' . $l->id, ['user_id' => $l->id, 'role_name' => 'Marketing'])->assertNotFound();
        $this->assertSame('Data Encoder', $this->roleOf($l));
        $this->postJson('/assign-roles/' . $i->id, ['user_id' => $i->id, 'role_name' => 'Marketing'])->assertOk()->assertJson(['success' => true]);
        $this->assertSame('Marketing', $this->roleOf($i));
    }

    /** Spec 381 L23: /assign-roles is not an owner screen; the default company's CEO lists and changes only its users. */
    public function test_the_default_company_ceo_lists_and_changes_only_its_users(): void
    {
        $l = $this->staff('likha');
        $i = $this->staff('incepxion');
        // Spec 379: the platform owner (the account the platform owner row names), not every CEO of the server's company.
        $owner = $this->signIn('likha');
        $this->postJson('/assign-roles/' . $i->id, ['user_id' => $i->id, 'role_name' => 'Marketing'])->assertNotFound();
        DB::table('app_settings')->insert(['key' => \App\Support\CompanyNoOwner::PLATFORM_OWNER_KEY, 'value' => (string) $owner->id, 'created_at' => now(), 'updated_at' => now()]);

        $ids = collect($this->get('/assign-roles')->assertOk()->viewData('users'))->pluck('id')->all();
        $this->assertNotContains($i->id, $ids);
        $this->assertContains($l->id, $ids);
        $before = $this->roleOf($i);
        $this->postJson('/assign-roles/' . $i->id, ['user_id' => $i->id, 'role_name' => 'Marketing'])->assertNotFound();
        $this->assertSame($before, $this->roleOf($i));
    }

    public function test_one_company_the_sql_is_today_s(): void
    {
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        DB::table('page_settings')->where('provider', Company::PROVIDER)->where('value', '!=', 'likha')->delete();
        Company::flush();
        $u = $this->staff('likha');
        $this->signIn('likha');
        $this->get('/assign-roles')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/assign-roles')->assertOk();
        $this->postJson('/assign-roles/' . $u->id, ['user_id' => $u->id, 'role_name' => 'Marketing'])->assertOk();
        // Spec 379: the one read of the identity switch (is Admin offered?) is not a company read.
        // Spec 419 amendment 3: a role change writes one history row: the org chart is read for the person's box (the
        // company's chart row, not a filter) and the actor's name is looked up by id. Neither scopes a list by company.
        $history = fn ($q) => str_contains(implode(',', array_map('strval', $q['bindings'] ?? [])), '.org_chart')
            || $q['query'] === 'select "id", "name", "email", "updated_at", "google_subject" from "users" where "id" in (?)';
        $sql = array_column(array_filter(DB::getQueryLog(), fn ($q) => ($q['bindings'] ?? []) !== ['site_identity.enabled'] && !$history($q)), 'query');
        DB::disableQueryLog();
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'app_settings') || str_contains($q, '"id" in'))),
            'no company read or filter with one company');
    }
}

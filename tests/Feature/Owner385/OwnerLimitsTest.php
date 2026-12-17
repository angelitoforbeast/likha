<?php

namespace Tests\Feature\Owner385;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 385 S-385.B: what only an Owner may do, on the identity API (the bot's writes) and on the site's own pages
 * (/assign-roles, /owner/users, /accounts/create). Production's shape (SiteIdentityTestCase): one app, Incepxion the
 * server's company, Likha the second, both active.
 */
class OwnerLimitsTest extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
    }

    private function role(User $u): ?string
    {
        return DB::table('employee_profiles')->where('user_id', $u->id)->value('role');
    }

    private function profile(User $u): array
    {
        return (array) DB::table('employee_profiles')->where('user_id', $u->id)->first(['role', 'status', 'name']);
    }

    // ---- B.1 Only an Owner gives or takes away the Owner role ----

    public function test_S_385_B_1_a_ceo_cannot_give_the_owner_role_on_the_api_and_the_row_is_unchanged(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        $before = $this->profile($m);
        $this->assertError($this->api('PATCH', 'users/' . $m->id, ['role' => 'Owner'], $ceo), 403, 'owner_protected');
        $this->assertSame($before, $this->profile($m));

        $users = DB::table('users')->count();
        $this->assertError($this->api('POST', 'users', ['name' => 'New', 'email' => 'new@example.test', 'role' => 'Owner',
            'password' => 'secret-385', 'idempotency_key' => 'owner-key-0001'], $ceo), 403, 'owner_protected');
        $this->assertSame($users, DB::table('users')->count());
    }

    public function test_S_385_B_1_a_ceo_cannot_take_the_owner_role_away_on_the_api(): void
    {
        $owner = $this->person('likha', 'Owner');
        $ceo = $this->person('likha', 'CEO');
        $before = $this->profile($owner);
        $this->assertError($this->api('PATCH', 'users/' . $owner->id, ['role' => 'CEO'], $ceo), 403, 'owner_protected');
        $this->assertSame($before, $this->profile($owner));
    }

    public function test_S_385_B_1_an_owner_takes_the_role_away_and_may_give_it_only_where_no_other_owner_is_active(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->person('likha', 'CEO');
        $ceo = $this->person('likha', 'CEO');
        // The Owner may give the role (no owner_protected), but the company has its Owner already: B.3 refuses.
        $this->assertError($this->api('PATCH', 'users/' . $ceo->id, ['role' => 'Owner'], $owner), 422, 'owner_taken');
        $this->assertSame('CEO', $this->role($ceo));
        // An Owner of a company with an old, deactivated Owner: a role change of that account is the Owner's to make.
        $old = $this->person('likha', 'Owner', status: 'Inactive');
        $this->api('PATCH', 'users/' . $old->id, ['role' => 'Marketing Staff 1'], $owner)->assertOk()->assertJsonPath('user.role', 'Marketing Staff 1');
        // The Owner takes the role away from itself (it stays a CEO).
        $this->api('PATCH', 'users/' . $owner->id, ['role' => 'CEO'], $owner)->assertOk()->assertJsonPath('user.role', 'CEO');
        $this->assertSame('CEO', $this->role($owner));
    }

    public function test_S_385_B_1_on_assign_roles_only_an_owner_gives_or_changes_the_owner_role(): void
    {
        $owner = $this->person('likha', 'Owner');
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        DB::table('roles')->insertOrIgnore(['name' => 'Marketing Staff 1', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('roles')->insertOrIgnore(['name' => 'CEO', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);

        // A CEO: no Owner in the offered list, and a post giving or changing it is refused with the row unchanged.
        $html = $this->actingAs($ceo)->get('/assign-roles')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="Owner"/', $html);
        $this->actingAs($ceo)->postJson('/assign-roles/' . $m->id, ['user_id' => $m->id, 'role_name' => 'Owner'])->assertStatus(403);
        $this->assertSame('Marketing Staff 1', $this->role($m));
        $this->actingAs($ceo)->postJson('/assign-roles/' . $owner->id, ['user_id' => $owner->id, 'role_name' => 'CEO'])->assertStatus(403);
        $this->assertSame('Owner', $this->role($owner));

        // The Owner: Owner is offered; giving it while the Owner is active is the one-Owner refusal (B.3).
        $html = $this->actingAs($owner)->get('/assign-roles')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option[^>]*value="Owner"/', $html);
        $this->actingAs($owner)->postJson('/assign-roles/' . $m->id, ['user_id' => $m->id, 'role_name' => 'Owner'])->assertStatus(422)
            ->assertJsonPath('error', \App\Support\CompanyOwners::TAKEN_MESSAGE);
        $this->assertSame('Marketing Staff 1', $this->role($m));
        $this->actingAs($owner)->postJson('/assign-roles/' . $m->id, ['user_id' => $m->id, 'role_name' => 'CEO'])->assertOk();
        $this->assertSame('CEO', $this->role($m));
    }

    // ---- B.2 A CEO cannot edit, deactivate or reset an Owner ----

    public function test_S_385_B_2_a_ceo_cannot_edit_deactivate_or_reset_an_owner_on_the_api(): void
    {
        $owner = $this->person('likha', 'Owner');
        $ceo = $this->person('likha', 'CEO');
        $hash = DB::table('users')->where('id', $owner->id)->value('password');
        $before = $this->profile($owner);
        $this->assertError($this->api('PATCH', 'users/' . $owner->id, ['name' => 'Renamed'], $ceo), 403, 'owner_protected');
        $this->assertError($this->api('POST', 'users/' . $owner->id . '/deactivate', [], $ceo), 403, 'owner_protected');
        $this->assertError($this->api('POST', 'users/' . $owner->id . '/password', ['password' => 'other-pass-385'], $ceo), 403, 'owner_protected');
        $this->assertSame($before, $this->profile($owner));
        $this->assertSame($hash, DB::table('users')->where('id', $owner->id)->value('password'));
        // An Admin and a Marketing - OIC neither.
        $this->identityOn(true);
        foreach (['Admin', 'Marketing - OIC'] as $role) {
            $actor = $this->person('likha', $role);
            $this->assertError($this->api('POST', 'users/' . $owner->id . '/password', ['password' => 'other-pass-385'], $actor), 403, 'owner_protected');
        }
        // The Owner itself may.
        $this->api('POST', 'users/' . $owner->id . '/password', ['password' => 'own-new-pass-385'], $owner)->assertOk();
        $this->assertTrue(Hash::check('own-new-pass-385', DB::table('users')->where('id', $owner->id)->value('password')));
    }

    public function test_S_385_B_2_on_owner_users_a_ceo_cannot_reset_the_owners_password(): void
    {
        $owner = $this->person('likha', 'Owner');
        $ceo = $this->person('likha', 'CEO');
        $hash = DB::table('users')->where('id', $owner->id)->value('password');

        $html = $this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent();
        $this->assertStringContainsString('Owner', $html);
        $this->actingAs($ceo)->postJson('/owner/users/' . $owner->id . '/password', ['password' => 'other-pass-385'])
            ->assertStatus(403)->assertJsonPath('error', 'owner_protected');
        $this->assertSame($hash, DB::table('users')->where('id', $owner->id)->value('password'));

        // The Owner resets a CEO's and its own.
        $this->actingAs($owner)->postJson('/owner/users/' . $ceo->id . '/password', ['password' => 'ceo-new-385'])->assertOk();
        $this->actingAs($owner)->postJson('/owner/users/' . $owner->id . '/password', ['password' => 'own-new-385'])->assertOk();
    }

    // ---- B.3 One active Owner per company ----

    public function test_S_385_B_3_a_second_active_owner_is_refused_everywhere_and_a_deactivated_one_cannot_come_back(): void
    {
        $owner = $this->person('likha', 'Owner');
        $users = DB::table('users')->count();
        $j = $this->assertError($this->api('POST', 'users', ['name' => 'Second', 'email' => 'second@example.test', 'role' => 'Owner',
            'password' => 'secret-385', 'idempotency_key' => 'owner-key-0002'], $owner), 422, 'owner_taken');
        $this->assertSame('This company already has an active Owner. A company has one Owner.', $j['message']);
        $this->assertSame($users, DB::table('users')->count());

        // /accounts/create: the Owner is offered Owner, and a second one is refused with the same text.
        $html = $this->actingAs($owner)->get('/accounts/create')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option[^>]*value="Owner"/', $html);
        $this->actingAs($owner)->post('/accounts', ['name' => 'Second', 'email' => 'second@example.test', 'role' => 'Owner',
            'password' => 'secret-385', 'password_confirmation' => 'secret-385'])->assertSessionHasErrors('role');
        $this->assertSame($users, DB::table('users')->count());

        // An old Owner, deactivated, is not brought back while another Owner is active.
        $old = $this->person('likha', 'Owner', status: 'Inactive');
        $this->assertError($this->api('POST', 'users/' . $old->id . '/reactivate', [], $owner), 422, 'owner_taken');
        $this->assertSame('Inactive', $this->profile($old)['status']);

        // The other company has its own Owner: one each is fine.
        $theirs = $this->person('incepxion', 'CEO');
        DB::table('employee_profiles')->where('user_id', $theirs->id)->update(['role' => 'Owner']);
        $this->assertSame([$owner->id], \App\Support\CompanyOwners::activeIds('likha'));
        $this->assertSame([$theirs->id], \App\Support\CompanyOwners::activeIds('incepxion'));
    }

    public function test_S_385_B_3_a_ceo_never_sees_owner_offered_on_accounts_create(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $html = $this->actingAs($ceo)->get('/accounts/create')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="Owner"/', $html);
        $this->actingAs($ceo)->post('/accounts', ['name' => 'X', 'email' => 'x385@example.test', 'role' => 'Owner',
            'password' => 'secret-385', 'password_confirmation' => 'secret-385'])->assertSessionHasErrors('role');
        $this->assertFalse(DB::table('users')->where('email', 'x385@example.test')->exists());
    }

    // ---- B.4 An Owner of one company reaches nothing of the other ----

    public function test_S_385_B_4_an_owner_of_one_company_gets_404_on_the_other_companys_people(): void
    {
        foreach ([['likha', 'incepxion'], ['incepxion', 'likha']] as [$mine, $theirs]) {
            $owner = $this->person($mine, 'Owner');
            $other = $this->person($theirs, 'Marketing Staff 1');
            $otherOwner = $this->person($theirs, 'CEO');
            $before = [$this->profile($other), DB::table('users')->where('id', $other->id)->value('password')];

            $this->assertError($this->api('GET', 'users/' . $other->id, null, $owner), 404, 'not_found');
            $this->assertError($this->api('PATCH', 'users/' . $other->id, ['role' => 'Marketing - OIC'], $owner), 404, 'not_found');
            $this->assertError($this->api('POST', 'users/' . $other->id . '/password', ['password' => 'other-pass-385'], $owner), 404, 'not_found');
            $this->assertError($this->api('POST', 'users/' . $other->id . '/deactivate', [], $owner), 404, 'not_found');
            $this->assertError($this->api('PATCH', 'users/' . $otherOwner->id, ['role' => 'Owner'], $owner), 404, 'not_found');
            $list = json_decode($this->api('GET', 'users', null, $owner)->assertOk()->getContent(), true)['users'];
            $this->assertNotContains($other->id, array_column($list, 'id'));

            $this->actingAs($owner)->postJson('/owner/users/' . $other->id . '/password', ['password' => 'other-pass-385'])->assertNotFound();
            $this->actingAs($owner)->postJson('/owner/users/' . $other->id . '/password', ['password' => 'other-pass-385'])->assertNotFound();
            $this->assertStringNotContainsString($other->email, $this->actingAs($owner)->get('/owner/users')->assertOk()->getContent());
            $this->assertSame($before, [$this->profile($other), DB::table('users')->where('id', $other->id)->value('password')]);
            DB::table('employee_profiles')->where('user_id', $owner->id)->update(['status' => 'Inactive']); // one Owner per company
        }
    }

    public function test_S_385_B_4_the_platform_owner_never_acts_on_another_companys_owner(): void
    {
        // The platform owner (spec 379: named by a row, the owner of every company) resets another company's people, as
        // a CEO platform owner does today, but the Owner role is the company's own: never another company's Owner.
        $platform = $this->person('incepxion', 'Owner');
        DB::table('app_settings')->insert(['key' => \App\Support\CompanyNoOwner::PLATFORM_OWNER_KEY, 'value' => (string) $platform->id, 'created_at' => now(), 'updated_at' => now()]);
        $theirOwner = $this->person('likha', 'Owner');
        $theirStaff = $this->person('likha', 'Marketing Staff 1');
        $hash = DB::table('users')->where('id', $theirOwner->id)->value('password');

        $this->actingAs($platform)->postJson('/owner/users/' . $theirStaff->id . '/password', ['password' => 'staff-new-385'])->assertOk();
        $this->actingAs($platform)->postJson('/owner/users/' . $theirOwner->id . '/password', ['password' => 'other-pass-385'])
            ->assertStatus(403)->assertJsonPath('error', 'owner_protected');
        $this->assertSame($hash, DB::table('users')->where('id', $theirOwner->id)->value('password'));

        // Nor makes an Owner in another company on /accounts/create.
        $this->actingAs($platform)->post('/accounts', ['name' => 'Y', 'email' => 'y385@example.test', 'role' => 'Owner', 'company' => 'likha',
            'password' => 'secret-385', 'password_confirmation' => 'secret-385'])->assertSessionHasErrors('role');
        $this->assertFalse(DB::table('users')->where('email', 'y385@example.test')->exists());
    }
}

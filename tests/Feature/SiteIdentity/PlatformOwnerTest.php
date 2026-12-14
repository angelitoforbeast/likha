<?php

namespace Tests\Feature\SiteIdentity;

use App\Support\Company;
use App\Support\CompanyNoOwner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Spec 379 review, item 1: reaching another company's people is for the single platform owner only (the account named
 * by the app_settings row platform.owner_user_id, a CEO of the server's company). Every other CEO, Admin and
 * Marketing - OIC is bound to their own company on /owner/users and /accounts, as on the API. /assign-roles is bound to
 * the viewer's company for everyone, the platform owner included (spec 381).
 */
class PlatformOwnerTest extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        if (!\Illuminate\Support\Facades\Schema::hasTable('roles') || !DB::table('roles')->where('name', 'Marketing')->exists()) {
            DB::table('roles')->insert(['name' => 'Marketing', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function platformOwner(int $id): void
    {
        DB::table('app_settings')->insert(['key' => CompanyNoOwner::PLATFORM_OWNER_KEY, 'value' => (string) $id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function form(string $email, ?string $co): array
    {
        return ['name' => 'New Person', 'email' => $email, 'role' => 'Marketing', 'password' => 'secret-379', 'password_confirmation' => 'secret-379']
            + ($co === null ? [] : ['company' => $co]);
    }

    public function test_item1_a_likha_ceo_is_refused_on_an_incepxion_user_for_reset_and_create(): void
    {
        $ceoL = $this->person('likha', 'CEO');
        $staffI = $this->person('incepxion', 'Marketing');
        $before = DB::table('users')->where('id', $staffI->id)->value('password');

        $this->actingAs($ceoL)->postJson("/owner/users/{$staffI->id}/password", ['password' => 'taken-over'])->assertNotFound();
        $this->assertSame($before, DB::table('users')->where('id', $staffI->id)->value('password'));

        $this->actingAs($ceoL)->post('/accounts', $this->form('cross-l@example.test', 'incepxion'))->assertSessionHasErrors('company');
        $this->assertNull(DB::table('users')->where('email', 'cross-l@example.test')->value('id'));
    }

    public function test_item1_a_ceo_of_the_servers_company_who_is_not_the_platform_owner_is_bound_to_that_company(): void
    {
        $owner = $this->person('incepxion', 'CEO');
        $this->platformOwner($owner->id);
        $otherCeo = $this->person('incepxion', 'CEO');
        $staffL = $this->person('likha', 'Marketing');
        $before = DB::table('users')->where('id', $staffL->id)->value('password');
        $this->assertFalse(CompanyNoOwner::isPlatformOwner($otherCeo));

        $this->actingAs($otherCeo)->postJson("/owner/users/{$staffL->id}/password", ['password' => 'taken-over'])->assertNotFound();
        $this->assertSame($before, DB::table('users')->where('id', $staffL->id)->value('password'));

        $this->actingAs($otherCeo)->post('/accounts', $this->form('cross-i@example.test', 'likha'))->assertSessionHasErrors(['company' => 'You can make accounts only in your own company.']); // no company list is shown to them
        $this->assertNull(DB::table('users')->where('email', 'cross-i@example.test')->value('id'));
        $this->actingAs($otherCeo)->get('/accounts/create')->assertOk()->assertDontSee('name="company"', false);

        $this->actingAs($otherCeo)->postJson('/assign-roles/' . $staffL->id, ['user_id' => $staffL->id, 'role_name' => 'Marketing'])->assertNotFound();
    }

    public function test_item1_the_platform_owner_resets_and_creates_in_either_company(): void
    {
        $owner = $this->person('incepxion', 'CEO');
        $this->platformOwner($owner->id);
        $staffL = $this->person('likha', 'Marketing');
        $this->assertTrue(CompanyNoOwner::isPlatformOwner($owner));

        $this->actingAs($owner)->postJson("/owner/users/{$staffL->id}/password", ['password' => 'owner-reset'])->assertOk();
        $this->assertTrue(Hash::check('owner-reset', (string) DB::table('users')->where('id', $staffL->id)->value('password')));

        $this->actingAs($owner)->post('/accounts', $this->form('made-by-owner@example.test', 'likha'))->assertSessionHasNoErrors();
        $id = (int) DB::table('users')->where('email', 'made-by-owner@example.test')->value('id');
        Company::flush();
        $this->assertSame('likha', Company::ofUser($id));

        // /assign-roles is not an owner screen (spec 381): the platform owner too changes roles in its own company only.
        $this->actingAs($owner)->postJson('/assign-roles/' . $staffL->id, ['user_id' => $staffL->id, 'role_name' => 'Marketing'])->assertNotFound();
        $staffI = $this->person('incepxion', 'Marketing');
        $this->actingAs($owner)->postJson('/assign-roles/' . $staffI->id, ['user_id' => $staffI->id, 'role_name' => 'Marketing'])->assertOk();
    }

    public function test_item1_with_no_platform_owner_row_no_one_reaches_another_company(): void
    {
        $ceo = $this->person('incepxion', 'CEO');
        $staffL = $this->person('likha', 'Marketing');
        $this->assertTrue(CompanyNoOwner::isOwner($ceo), 'still the owner of the no-company screens');
        $this->assertFalse(CompanyNoOwner::isPlatformOwner($ceo));
        $this->actingAs($ceo)->postJson("/owner/users/{$staffL->id}/password", ['password' => 'taken-over'])->assertNotFound();
    }

    public function test_item1_an_inactive_or_demoted_platform_owner_account_has_no_cross_company_power(): void
    {
        $owner = $this->person('incepxion', 'Marketing');
        $this->platformOwner($owner->id);
        $this->assertFalse(CompanyNoOwner::isPlatformOwner($owner), 'the row names a person who is no longer a CEO');
        $likhaCeo = $this->person('likha', 'CEO');
        DB::table('app_settings')->where('key', CompanyNoOwner::PLATFORM_OWNER_KEY)->update(['value' => (string) $likhaCeo->id]);
        $this->assertFalse(CompanyNoOwner::isPlatformOwner($likhaCeo), 'a CEO of the second company is never the platform owner');
        $ceo = $this->person('incepxion', 'CEO', status: 'Inactive');
        DB::table('app_settings')->where('key', CompanyNoOwner::PLATFORM_OWNER_KEY)->update(['value' => (string) $ceo->id]);
        $this->assertFalse(CompanyNoOwner::isPlatformOwner($ceo->fresh()), 'a deactivated platform owner account');
    }
}

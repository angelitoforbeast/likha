<?php

namespace Tests\Feature\SiteIdentity;

use App\Models\NavLink;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 379 review, item 2: with `site_identity.enabled` off the site is as at e53f4590, except the owner's two rules
 * that apply now: no password is shown anywhere, and an Admin never acts on a CEO. Off: /org-chart is 404 and its nav
 * link hidden, Admin is offered on no create or role change, and an Admin account left from an earlier "on" gets no
 * access. `php artisan site-identity:switch on|off` turns the API, the page and its link on and off together.
 */
class SwitchOffTest extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->identityOn(false);
    }

    private function chartLinkVisibleTo(string $role): bool
    {
        return NavLink::visibleFor($role)->contains(fn ($l) => $l->key === 'org_chart');
    }

    public function test_item2_off_org_chart_is_404_and_its_link_is_hidden(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->actingAs($ceo)->get('/org-chart')->assertNotFound();
        $this->actingAs($ceo)->postJson('/org-chart/boxes', ['title' => 'X', 'parent_id' => null, 'add_key' => str_repeat('1', 32), 'version' => 0])->assertNotFound();
        $this->assertFalse($this->chartLinkVisibleTo('CEO'));
        $this->assertNull(DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'));
    }

    public function test_item2_the_switch_command_turns_the_api_the_page_and_the_link_on_and_off_together(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->assertSame(0, Artisan::call('site-identity:switch', ['state' => 'on']));
        $this->assertSame('1', DB::table('app_settings')->where('key', 'site_identity.enabled')->value('value'));
        $this->assertTrue($this->chartLinkVisibleTo('CEO'));
        $this->assertTrue($this->chartLinkVisibleTo('Admin'));
        $this->assertFalse($this->chartLinkVisibleTo('Marketing'));
        $this->actingAs($ceo)->get('/org-chart')->assertOk();
        $this->api('GET', 'roles', null, $ceo)->assertOk();

        $this->assertSame(0, Artisan::call('site-identity:switch', ['state' => 'off']));
        $this->assertNull(DB::table('app_settings')->where('key', 'site_identity.enabled')->value('value'));
        $this->assertFalse($this->chartLinkVisibleTo('CEO'));
        $this->actingAs($ceo)->get('/org-chart')->assertNotFound();
        $this->api('GET', 'roles', null, $ceo)->assertNotFound();

        $this->assertNotSame(0, Artisan::call('site-identity:switch', ['state' => 'maybe']));
    }

    public function test_item2_off_admin_is_offered_on_no_create_or_role_change(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $page = $this->actingAs($ceo)->get('/accounts/create')->assertOk();
        $this->assertNotContains('Admin', $page->viewData('roles'));
        $this->actingAs($ceo)->post('/accounts', ['name' => 'A', 'email' => 'adm@example.test', 'role' => 'Admin', 'password' => 'secret-379',
            'password_confirmation' => 'secret-379'])->assertSessionHasErrors('role');
        $this->assertNull(DB::table('users')->where('email', 'adm@example.test')->value('id'));

        $staff = $this->person('likha', 'Marketing');
        $roles = collect($this->actingAs($ceo)->get('/assign-roles')->assertOk()->viewData('roles'))->all();
        $this->assertNotContains('Admin', $roles);
        $this->actingAs($ceo)->postJson('/assign-roles/' . $staff->id, ['user_id' => $staff->id, 'role_name' => 'Admin'])->assertStatus(422);
        $this->assertSame('Marketing', DB::table('employee_profiles')->where('user_id', $staff->id)->value('role'));

        // On: offered again.
        $this->identityOn(true);
        $this->assertContains('Admin', $this->actingAs($ceo)->get('/accounts/create')->viewData('roles'));
        $this->assertContains('Admin', collect($this->actingAs($ceo)->get('/assign-roles')->viewData('roles'))->all());
    }

    public function test_item2_off_an_admin_left_from_an_earlier_on_gets_no_access_and_never_acts_on_a_ceo(): void
    {
        $admin = $this->person('likha', 'Admin');
        $ceo = $this->person('likha', 'CEO');
        $this->actingAs($admin)->get('/owner/users')->assertNotFound();
        $this->actingAs($admin)->postJson("/owner/users/{$ceo->id}/password", ['password' => 'taken-over'])->assertNotFound();
        $this->actingAs($admin)->get('/accounts/create')->assertForbidden();
        $this->actingAs($admin)->get('/org-chart')->assertNotFound();
    }

    public function test_item2_off_no_password_is_shown_on_owner_users(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $staff = $this->person('likha', 'Marketing', 'staff-off@example.test');
        DB::table('users')->where('id', $staff->id)->update(['password_plain' => \Illuminate\Support\Facades\Crypt::encryptString('shown-never-379')]);
        $this->actingAs($ceo)->postJson("/owner/users/{$staff->id}/password", ['password' => 'reset-off-379'])->assertOk()->assertExactJson(['ok' => true, 'id' => $staff->id]);
        $html = $this->actingAs($ceo)->get('/owner/users')->assertOk()->getContent();
        $this->assertStringNotContainsString('shown-never-379', $html);
        $this->assertStringNotContainsString('reset-off-379', $html);
    }

    // ---- the role lists: Admin is listed only while the switch is on (/roles, /owner/nav-settings) ----

    public function test_off_the_roles_page_does_not_list_admin_and_on_it_does(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('roles', 'access_level')) {
            \Illuminate\Support\Facades\Schema::table('roles', fn ($t) => $t->integer('access_level')->nullable()); // the page reads it; the test schema lacks it
        }
        $owner = $this->person('incepxion', 'CEO');
        $html = $this->actingAs($owner)->get('/roles/index')->assertOk()->getContent();
        $this->assertStringContainsString('Data Encoder - OIC', $html);
        $this->assertDoesNotMatchRegularExpression('/value="Admin"|>\s*Admin\s*</', $html);

        $this->identityOn(true);
        $html = $this->actingAs($owner)->get('/roles/index')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/value="Admin"|>\s*Admin\s*</', $html);
    }

    public function test_off_nav_settings_has_no_admin_column_its_save_leaves_the_admin_rows_and_view_as_admin_is_ignored(): void
    {
        $owner = $this->person('incepxion', 'CEO');
        $html = $this->actingAs($owner)->get('/owner/nav-settings')->assertOk()->getContent();
        $this->assertStringContainsString('[Data Encoder - OIC]', $html);
        $this->assertStringNotContainsString('[Admin]', $html);
        $this->assertSame(\App\Http\Controllers\NavSettingsController::ROLES_BEFORE_379, \App\Http\Controllers\NavSettingsController::roles());

        $before = DB::table('nav_link_role_visibility')->where('role', 'Admin')->orderBy('id')->get(['id', 'is_visible', 'updated_at'])->all();
        $this->assertNotSame([], $before);
        $this->actingAs($owner)->post('/owner/nav-settings', ['visibility' => []])->assertRedirect();
        $this->assertEquals($before, DB::table('nav_link_role_visibility')->where('role', 'Admin')->orderBy('id')->get(['id', 'is_visible', 'updated_at'])->all());

        $this->actingAs($owner)->post('/nav/view-as', ['role' => 'Admin']);
        $this->assertNull(session('nav_view_as_role'));

        $this->identityOn(true);
        $html = $this->actingAs($owner)->get('/owner/nav-settings')->assertOk()->getContent();
        $this->assertStringContainsString('[Admin]', $html);
        $this->assertContains('Admin', \App\Http\Controllers\NavSettingsController::roles());
    }
}

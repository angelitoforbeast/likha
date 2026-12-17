<?php

namespace Tests\Feature\SiteIdentity;

use App\Http\Controllers\NavSettingsController;
use App\Support\AccountRoles;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 379 S-379.F (the Admin role) and /owner/users: no one sees a password, and only a CEO resets a CEO.
 */
class AdminRoleTest extends SiteIdentityTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_15_379100_site_identity_google_subject_and_admin_role.php';

    private function visibility(string $role): array
    {
        return DB::table('nav_link_role_visibility')->where('role', $role)->orderBy('nav_link_id')->pluck('is_visible', 'nav_link_id')
            ->map(fn ($v) => (bool) $v)->all();
    }

    private function linkId(string $url): int
    {
        return (int) DB::table('nav_links')->where('route_url', $url)->value('id');
    }

    public function test_F_1_admin_is_a_sixth_role_in_the_list_the_picker_the_nav_matrix_and_spatie(): void
    {
        // Spec 385: the Owner above the CEO.
        $this->assertSame(['Owner', 'CEO', 'Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC', 'Senior QA', 'QA'], AccountRoles::ALL);
        $this->assertSame('Admin', AccountRoles::canonical('  admin '));
        $this->assertContains('Admin', NavSettingsController::ROLES);
        $this->assertTrue(DB::table('roles')->where('name', 'Admin')->where('guard_name', 'web')->exists());

        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $html = $this->actingAs($this->person('likha', 'CEO'))->get('/accounts/create')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option[^>]*value="Admin"/', $html);
    }

    public function test_F_1_admin_nav_rows_are_marketing_oics_plus_its_three_pages_and_org_chart_is_ceo_and_admin_only(): void
    {
        $admin = $this->visibility('Admin');
        $oic = $this->visibility('Marketing - OIC');
        $own = array_map(fn ($u) => $this->linkId($u), ['/accounts/create', '/owner/users', '/org-chart']);
        foreach ($oic as $link => $visible) {
            if (in_array($link, $own, true)) continue;
            $this->assertSame($visible, $admin[$link] ?? null, "link {$link}");
        }
        foreach ($own as $link) {
            $this->assertGreaterThan(0, $link);
            $this->assertTrue($admin[$link]);
        }
        $chart = $this->linkId('/org-chart');
        $seen = DB::table('nav_link_role_visibility')->where('nav_link_id', $chart)->where('is_visible', true)->pluck('role')->sort()->values()->all();
        $this->assertSame(['Admin', 'CEO'], $seen);
        $this->assertSame('Settings', DB::table('nav_links')->where('id', $chart)->value('section'));
    }

    public function test_F_1_the_migration_reruns_safely_and_rolls_back(): void
    {
        $before = DB::table('nav_link_role_visibility')->count();
        (require base_path(self::MIGRATION))->up();
        $this->assertSame($before, DB::table('nav_link_role_visibility')->count());
        $this->assertSame(1, DB::table('roles')->where('name', 'Admin')->count());

        (require base_path(self::MIGRATION))->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('users', 'google_subject'));
        $this->assertSame(0, DB::table('nav_link_role_visibility')->where('role', 'Admin')->count());
        $this->assertFalse(DB::table('nav_links')->where('key', 'org_chart')->exists());
        $this->assertFalse(DB::table('roles')->where('name', 'Admin')->exists());
        (require base_path(self::MIGRATION))->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('users', 'google_subject'));
    }

    public function test_F_2_an_admin_opens_the_three_pages_for_their_own_company_only(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $admin = $this->person('likha', 'Admin', 'admin@example.test');
        $this->person('likha', 'Marketing Staff 1', 'mine@example.test');
        $other = $this->person('incepxion', 'Marketing Staff 1', 'theirs@example.test');

        $this->actingAs($admin)->get('/accounts/create')->assertOk()->assertDontSee('value="CEO"', false);
        $this->actingAs($admin)->post('/accounts', ['name' => 'New', 'email' => 'new@example.test', 'role' => 'Marketing Staff 1',
            'password' => 'new-pass-1', 'password_confirmation' => 'new-pass-1'])->assertSessionHasNoErrors();
        $this->assertSame('likha', \App\Support\Company::ofUser((int) DB::table('users')->where('email', 'new@example.test')->value('id')));

        $this->actingAs($admin)->get('/owner/users')->assertOk()->assertSee('mine@example.test')->assertDontSee('theirs@example.test');
        $this->actingAs($admin)->postJson("/owner/users/{$other->id}/password", ['password' => 'stolen-1'])->assertNotFound();
        $this->actingAs($admin)->get('/org-chart')->assertOk();
    }

    public function test_F_3_an_admin_is_not_exempt_from_allowed_ips(): void
    {
        $admin = $this->person('likha', 'Admin', 'admin@example.test');
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $this->allowIp('likha', '203.0.113.7');
        $from = fn (string $ip) => ['REMOTE_ADDR' => $ip];

        $this->actingAs($admin)->withServerVariables($from('198.51.100.9'))->get('/org-chart')->assertForbidden();
        $this->actingAs($admin)->withServerVariables($from('203.0.113.7'))->get('/org-chart')->assertOk();
        $this->actingAs($ceo)->withServerVariables($from('198.51.100.9'))->get('/org-chart')->assertOk();
        $this->assertError($this->signIn('admin@example.test', ip: '198.51.100.9'), 403, 'ip_not_allowed');
        $this->signIn('boss@example.test', ip: '198.51.100.9')->assertOk();
    }

    public function test_no_page_renders_a_password_for_the_ceo_or_the_admin(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $ceo = $this->person('likha', 'CEO');
        $admin = $this->person('likha', 'Admin');
        $m = $this->person('likha', 'Marketing Staff 1');
        DB::table('users')->where('id', $m->id)->update(['password_plain' => \Illuminate\Support\Facades\Crypt::encryptString('visible-plain-379')]);
        DB::table('users')->where('id', $ceo->id)->update(['password_plain' => 'old-plain-pass-379']);

        foreach ([$ceo, $admin] as $viewer) {
            $html = $this->actingAs($viewer)->get('/owner/users')->assertOk()->getContent();
            $this->assertStringNotContainsString('visible-plain-379', $html);
            $this->assertStringNotContainsString('old-plain-pass-379', $html);
            $this->assertStringNotContainsString('data-pw', $html);
        }
        // The reset answers without the password.
        $r = $this->actingAs($ceo)->postJson("/owner/users/{$m->id}/password", ['password' => 'typed-by-ceo'])->assertOk();
        $this->assertSame(['ok' => true, 'id' => $m->id], $r->json());
        // No reversible copy is kept: the reset clears the old one.
        $this->assertNull(DB::table('users')->where('id', $m->id)->value('password_plain'));
        // No page code decrypts the copy any more.
        foreach (glob(base_path('app/Http/Controllers/*.php')) as $file) {
            $this->assertStringNotContainsString('PasswordCopy::open', file_get_contents($file), $file);
        }
        foreach (['resources/views/owner/users.blade.php', 'resources/views/org-chart/index.blade.php'] as $view) {
            $this->assertStringNotContainsString('password_plain', file_get_contents(base_path($view)), $view);
        }
    }

    public function test_an_admin_cannot_reset_a_ceo_on_owner_users_and_resets_anyone_else(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $admin = $this->person('likha', 'Admin');
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        $hash = DB::table('users')->where('id', $ceo->id)->value('password');

        $r = $this->actingAs($admin)->postJson("/owner/users/{$ceo->id}/password", ['password' => 'taken-over'])->assertForbidden();
        $this->assertSame('ceo_protected', $r->json('error'));
        $this->assertSame($hash, DB::table('users')->where('id', $ceo->id)->value('password'));
        $this->actingAs($admin)->postJson("/owner/users/{$m->id}/password", ['password' => 'reset-by-admin'])->assertOk();

        $html = $this->actingAs($admin)->get('/owner/users')->getContent();
        $this->assertStringContainsString('data-reset="' . $m->id . '"', $html);
        $this->assertStringNotContainsString('data-reset="' . $ceo->id . '"', $html);
        $this->assertStringContainsString('only a CEO resets this account', $html);
    }

    public function test_marketing_oic_and_marketing_do_not_open_owner_users_or_org_chart(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        foreach (['Marketing - OIC', 'Marketing Staff 1'] as $role) {
            $u = $this->person('likha', $role);
            $this->actingAs($u)->get('/owner/users')->assertNotFound();
            $this->actingAs($u)->get('/org-chart')->assertNotFound();
        }
    }
}

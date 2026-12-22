<?php

namespace Tests\Feature\Settings462;

use App\Models\NavLink;
use App\Support\NavSections;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__ . '/CompanySettingsTestCase.php';

/** Spec 462 S4-S5: Users and Settings in the header, "Company settings" in the avatar menu and first in the sidebar's Settings. */
class HeaderAndNavTest extends CompanySettingsTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_22_462000_add_company_settings_nav_link.php';

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth'])->get('/settings462-probe', fn () => Blade::render('<x-layout><x-slot name="heading">Probe</x-slot><p>probe body</p></x-layout>'));
    }

    private function page(\App\Models\User $user): string
    {
        return $this->actingAs($user)->get(self::INCEPXION . '/settings462-probe')->assertOk()->getContent();
    }

    private function topbar(string $html): string
    {
        preg_match('/<header class="lk-topbar">(.*?)<\/header>/s', $html, $m);
        $this->assertNotEmpty($m, 'no top bar');

        return $m[1];
    }

    // ---- S4 ----

    public function test_S4_owner_and_ceo_get_users_and_settings_before_the_avatar(): void
    {
        foreach (['Owner', 'CEO'] as $role) {
            $bar = $this->topbar($this->page($this->person('likha', $role)));
            $this->assertMatchesRegularExpression('/<a [^>]*href="[^"]*\/owner\/users"[^>]*data-topbar-users[^>]*aria-label="Users"[^>]*>\s*<i class="fa-solid fa-users"/', $bar);
            $this->assertMatchesRegularExpression('/<a [^>]*href="[^"]*\/company\/settings"[^>]*data-topbar-settings[^>]*aria-label="Settings"[^>]*>\s*<i class="fa-solid fa-gear"/', $bar);
            // Labels: shown from 640 px, icon only below (the aria-label names them).
            $this->assertMatchesRegularExpression('/<span class="hidden sm:inline">Users<\/span>/', $bar);
            $this->assertMatchesRegularExpression('/<span class="hidden sm:inline">Settings<\/span>/', $bar);
            // Before the avatar menu.
            $this->assertLessThan(strpos($bar, 'Account menu for'), strpos($bar, 'data-topbar-settings'));
            $this->assertLessThan(strpos($bar, 'data-topbar-settings'), strpos($bar, 'data-topbar-users'));
            // The avatar menu: Company settings above Profile.
            $this->assertMatchesRegularExpression('/href="[^"]*\/company\/settings" class="lk-menu-item"[^>]*>.*?Company settings<\/a>\s*<a href="[^"]*\/profile" class="lk-menu-item"/s', $bar);
            $this->signOut();
        }
    }

    public function test_S4_other_roles_do_not_get_them(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder'] as $role) {
            $bar = $this->topbar($this->page($this->person('likha', $role, null, 'Active', $role . uniqid())));
            $this->assertStringNotContainsString('data-topbar-users', $bar);
            $this->assertStringNotContainsString('data-topbar-settings', $bar);
            $this->assertStringNotContainsString('Company settings', $bar);
            $this->signOut();
        }
    }

    public function test_S4_the_buttons_follow_the_actual_role_not_view_nav_as(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->actingAs($owner)->withSession(['nav_view_as_role' => 'Data Encoder']);
        $bar = $this->topbar($this->get(self::INCEPXION . '/settings462-probe')->assertOk()->getContent());
        $this->assertStringContainsString('data-topbar-users', $bar);
        $this->assertStringContainsString('data-topbar-settings', $bar);
    }

    // ---- S5 ----

    public function test_S5_the_migration_adds_the_link_for_the_ceo_only(): void
    {
        $links = DB::table('nav_links')->where('key', 'company_settings')->get();
        $this->assertCount(1, $links);
        $this->assertSame(['Company settings', '/company/settings', 'fa-solid fa-gear', 'Settings'],
            [$links[0]->label, $links[0]->route_url, $links[0]->icon, $links[0]->section]);
        $this->assertTrue((bool) $links[0]->is_active);
        $visible = DB::table('nav_link_role_visibility')->where('nav_link_id', $links[0]->id)->where('is_visible', true)->pluck('role')->all();
        $this->assertSame(['CEO'], $visible);
    }

    public function test_S5_the_migration_is_idempotent_and_down_removes_the_link(): void
    {
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(1, DB::table('nav_links')->where('key', 'company_settings')->count());
        $id = DB::table('nav_links')->where('key', 'company_settings')->value('id');
        $this->assertSame(1, DB::table('nav_link_role_visibility')->where('nav_link_id', $id)->where('role', 'CEO')->count());

        (require base_path(self::MIGRATION))->down();
        $this->assertSame(0, DB::table('nav_links')->where('key', 'company_settings')->count());
        $this->assertSame(0, DB::table('nav_link_role_visibility')->where('nav_link_id', $id)->count());
        (require base_path(self::MIGRATION))->up();
        $this->assertSame(1, DB::table('nav_links')->where('key', 'company_settings')->count());
    }

    public function test_S5_first_in_settings_for_the_owner_and_found_by_ctrl_k(): void
    {
        foreach (['Owner', 'CEO'] as $role) {
            $html = $this->page($this->person('likha', $role));
            preg_match('/<script type="application\/json" id="nav-palette-data">(.*?)<\/script>/s', $html, $m);
            $entries = json_decode(html_entity_decode($m[1]), true);
            $settings = array_values(array_filter($entries, fn ($e) => $e['section'] === 'Settings'));
            $this->assertNotEmpty($settings);
            $this->assertSame(['Company settings', '/company/settings', 'fa-solid fa-gear'], [$settings[0]['label'], $settings[0]['url'], $settings[0]['icon']]);
            $this->signOut();
        }
    }

    public function test_S5_other_roles_do_not_see_the_link(): void
    {
        $html = $this->page($this->person('likha', 'Marketing - OIC'));
        $this->assertStringNotContainsString('/company/settings', $html);
    }

    public function test_S5_the_defaults_and_the_inventory_know_it(): void
    {
        $this->assertSame('Settings', NavSections::forUrl('/company/settings'));
        $defaults = NavLink::defaultData();
        $row = collect($defaults)->firstWhere('key', 'company_settings');
        $this->assertNotNull($row);
        $this->assertSame(['Company settings', '/company/settings', 'fa-solid fa-gear', ['CEO'], 'Settings'],
            [$row['label'], $row['route_url'], $row['icon'], $row['visible'], $row['section']]);
        // First of the Settings links on Reset.
        $settings = array_values(array_filter($defaults, fn ($d) => $d['section'] === 'Settings'));
        $this->assertSame('company_settings', $settings[0]['key']);
    }
}

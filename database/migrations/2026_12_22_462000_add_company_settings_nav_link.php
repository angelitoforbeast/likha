<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 462: nav link "Company settings" -> /company/settings, visible to the CEO (the Owner reads the CEO's rows), first
 * in the sidebar's Settings section: its sort_order is one below the lowest of the Settings links. Every other role
 * found in nav_link_role_visibility, plus the standard ones, gets a hidden row so the nav settings matrix shows it
 * unchecked (the page itself is Owner and CEO only, whatever this map says). Rows only: no table, no column.
 * Idempotent; down() removes the link and its rows.
 */
return new class extends Migration
{
    private const KEY = 'company_settings';

    private const ROLES = ['CEO', 'Marketing - OIC', 'Marketing', 'Data Encoder - OIC', 'Data Encoder'];

    /** The Settings urls of NavSections::BY_URL when this was written (a link with no section column lands by its url). */
    private const SETTINGS_URLS = ['/assign-roles', '/owner/users', '/owner/nav-settings', '/owner/column-settings', '/allowed-ips', '/jnt/config',
        '/jnt/fee-settings', '/jnt/supply/excluded-pages', '/queue-manager', '/system-monitor/storage', '/owner/access-report', '/accounts/create'];

    public function up(): void
    {
        if (!Schema::hasTable('nav_links') || !Schema::hasTable('nav_link_role_visibility')) return;

        $now = now();
        $id = DB::table('nav_links')->where('key', self::KEY)->value('id');
        if ($id === null) {
            $hasSection = Schema::hasColumn('nav_links', 'section');
            $first = DB::table('nav_links')
                ->where(fn ($q) => $hasSection
                    ? $q->where('section', 'Settings')->orWhere(fn ($w) => $w->whereNull('section')->whereIn('route_url', self::SETTINGS_URLS))
                    : $q->whereIn('route_url', self::SETTINGS_URLS))
                ->min('sort_order');
            $row = [
                'key' => self::KEY,
                'label' => 'Company settings',
                'route_url' => '/company/settings',
                'icon' => 'fa-solid fa-gear',
                'active_pattern' => 'company/settings*',
                'sort_order' => $first === null ? (int) DB::table('nav_links')->max('sort_order') + 1 : (int) $first - 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($hasSection) $row['section'] = 'Settings';
            $id = DB::table('nav_links')->insertGetId($row);
        }

        $have = DB::table('nav_link_role_visibility')->where('nav_link_id', $id)->pluck('role')->map(fn ($r) => trim((string) $r))->all();
        $roles = DB::table('nav_link_role_visibility')->distinct()->pluck('role')->map(fn ($r) => trim((string) $r))->filter()
            ->merge(self::ROLES)->unique()->reject(fn ($r) => in_array($r, $have, true))->values();
        if ($roles->isEmpty()) return;
        DB::table('nav_link_role_visibility')->insert($roles->map(fn ($role) => [
            'nav_link_id' => $id, 'role' => $role, 'is_visible' => $role === 'CEO', 'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }

    public function down(): void
    {
        if (!Schema::hasTable('nav_links')) return;
        $link = DB::table('nav_links')->where('key', self::KEY)->first();
        if (!$link) return;
        DB::table('nav_link_role_visibility')->where('nav_link_id', $link->id)->delete();
        DB::table('nav_links')->where('id', $link->id)->delete();
    }
};

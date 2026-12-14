<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 379:
 * - `users.google_subject`: nullable, unique (the Gmail linked to a site account). A nullable column at the end and a
 *   secondary index: on MySQL 8.4 both are online (INSTANT / INPLACE), so `users` takes no long lock.
 * - The `Admin` Spatie role (guard web), as the other five roles have.
 * - Nav visibility rows for Admin: the same as Marketing - OIC on every link, plus visible on /accounts/create and
 *   /owner/users (it manages its company's people there).
 * - The "Org Chart" nav link (/org-chart, section Settings), visible to CEO and Admin only.
 * Rerun-safe: each part is skipped when it is already there. down() removes what this added.
 */
return new class extends Migration
{
    private const ADMIN = 'Admin';
    private const LIKE = 'Marketing - OIC';
    private const CHART_KEY = 'org_chart';
    private const ADMIN_PAGES = ['/accounts/create', '/owner/users', '/org-chart'];
    private const CHART_VISIBLE = ['CEO', 'Admin'];
    private const ROLES = ['CEO', 'Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder - OIC', 'Data Encoder'];

    public function up(): void
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'google_subject')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('google_subject', 255)->nullable();
            });
            Schema::table('users', function (Blueprint $t) {
                $t->unique('google_subject', 'users_google_subject_unique');
            });
        }

        $this->seedRole();
        $this->seedNav();
    }

    public function down(): void
    {
        if (Schema::hasTable('nav_links') && Schema::hasTable('nav_link_role_visibility')) {
            $chart = DB::table('nav_links')->where('key', self::CHART_KEY)->value('id');
            if ($chart) {
                DB::table('nav_link_role_visibility')->where('nav_link_id', $chart)->delete();
                DB::table('nav_links')->where('id', $chart)->delete();
            }
            DB::table('nav_link_role_visibility')->where('role', self::ADMIN)->delete();
        }
        if (Schema::hasTable('roles')) {
            $id = DB::table('roles')->where('name', self::ADMIN)->where('guard_name', 'web')->value('id');
            $used = $id && Schema::hasTable('model_has_roles') && DB::table('model_has_roles')->where('role_id', $id)->exists();
            if ($id && !$used) DB::table('roles')->where('id', $id)->delete();
        }
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'google_subject')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropUnique('users_google_subject_unique');
            });
            Schema::table('users', function (Blueprint $t) {
                $t->dropColumn('google_subject');
            });
        }
    }

    private function seedRole(): void
    {
        if (!Schema::hasTable('roles') || DB::table('roles')->where('name', self::ADMIN)->where('guard_name', 'web')->exists()) return;
        DB::table('roles')->insert(['name' => self::ADMIN, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        try {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Throwable) {
        }
    }

    private function seedNav(): void
    {
        if (!Schema::hasTable('nav_links') || !Schema::hasTable('nav_link_role_visibility')) return;
        $now = now();

        // The Org Chart link first, so the Admin rows below cover it too.
        if (!DB::table('nav_links')->where('key', self::CHART_KEY)->exists()) {
            $row = [
                'key' => self::CHART_KEY, 'label' => 'Org Chart', 'route_url' => '/org-chart', 'icon' => 'fa-solid fa-sitemap',
                'active_pattern' => 'org-chart*', 'sort_order' => (int) DB::table('nav_links')->max('sort_order') + 1,
                // Hidden until site-identity:switch on: with the switch off the site is as before 379.
                'is_active' => false,
                'created_at' => $now, 'updated_at' => $now,
            ];
            if (Schema::hasColumn('nav_links', 'section')) $row['section'] = 'Settings';
            $id = DB::table('nav_links')->insertGetId($row);
            $roles = DB::table('nav_link_role_visibility')->distinct()->pluck('role')->map(fn ($r) => trim((string) $r))
                ->filter()->merge(self::ROLES)->unique()->values();
            DB::table('nav_link_role_visibility')->insert($roles->map(fn ($role) => [
                'nav_link_id' => $id, 'role' => $role, 'is_visible' => in_array($role, self::CHART_VISIBLE, true),
                'created_at' => $now, 'updated_at' => $now,
            ])->all());
        }

        // Admin: the Marketing - OIC row of every link that has no Admin row yet; visible on its three pages.
        $hasAdmin = DB::table('nav_link_role_visibility')->where('role', self::ADMIN)->pluck('nav_link_id')->all();
        $like = DB::table('nav_link_role_visibility')->where('role', self::LIKE)->whereNotIn('nav_link_id', $hasAdmin)
            ->orderBy('nav_link_id')->get(['nav_link_id', 'is_visible']);
        foreach ($like->chunk(200) as $chunk) {
            DB::table('nav_link_role_visibility')->insert($chunk->map(fn ($r) => [
                'nav_link_id' => $r->nav_link_id, 'role' => self::ADMIN, 'is_visible' => (bool) $r->is_visible, 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
        foreach (DB::table('nav_links')->whereIn('route_url', self::ADMIN_PAGES)->pluck('id') as $linkId) {
            DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $linkId, 'role' => self::ADMIN],
                ['is_visible' => true, 'updated_at' => $now, 'created_at' => $now]);
        }
    }
};

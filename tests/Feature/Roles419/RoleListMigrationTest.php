<?php

namespace Tests\Feature\Roles419;

use App\Models\NavLink;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\RoleList;
use App\Support\OrgChart\RolePageAccess;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SiteIdentity\SiteIdentityTestCase;

require_once __DIR__ . '/../SiteIdentity/SiteIdentityTestCase.php';

/**
 * Spec 419 amendment 2: migration 419200 renames the role "Marketing" to "Marketing Staff 1" wherever a role name is
 * stored, adds the owner's role list and seeds each company's "Sees all pages" row. Base: the spec 379 world (Incepxion
 * the server's company, Likha the second, both active), the nav tables seeded by their own migrations (with "Marketing"
 * rows, as live).
 */
class RoleListMigrationTest extends SiteIdentityTestCase
{
    private const FILE = 'database/migrations/2026_12_17_419200_rename_marketing_role_and_add_role_list.php';

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2025_07_06_023308_create_user_roles_table.php'], '--force' => true]);
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    private function role(string $name): int
    {
        return (int) DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function setting(string $key, mixed $value): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => is_string($value) ? $value : json_encode($value), 'updated_at' => now()]);
    }

    private function settingJson(string $key): mixed
    {
        return json_decode((string) DB::table('app_settings')->where('key', $key)->value('value'), true);
    }

    /** @return list<int> the nav link ids visible to $role, read from the rows */
    private function visibleLinks(string $role): array
    {
        return DB::table('nav_link_role_visibility')->where('role', $role)->where('is_visible', true)->orderBy('nav_link_id')
            ->pluck('nav_link_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Everything the migration may touch, without timestamps: to compare two runs. */
    private function snapshot(): array
    {
        return [
            'roles' => DB::table('roles')->orderBy('id')->get(['id', 'name', 'guard_name'])->map(fn ($r) => (array) $r)->all(),
            'model_has_roles' => DB::table('model_has_roles')->orderBy('role_id')->orderBy('model_id')->get()->map(fn ($r) => (array) $r)->all(),
            'role_has_permissions' => DB::table('role_has_permissions')->orderBy('role_id')->get()->map(fn ($r) => (array) $r)->all(),
            'profiles' => DB::table('employee_profiles')->orderBy('id')->pluck('role', 'id')->all(),
            'nav' => DB::table('nav_link_role_visibility')->orderBy('id')->get(['id', 'nav_link_id', 'role', 'is_visible'])->map(fn ($r) => (array) $r)->all(),
            'settings' => DB::table('app_settings')->orderBy('key')->pluck('value', 'key')->all(),
        ];
    }

    private function chart(array $roles): array
    {
        return ['v' => OrgChart::VERSION, 'adds' => (object) [], 'boxes' => [], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS,
            'team_level' => OrgChart::DEFAULT_TEAM_LEVEL, 'roles' => $roles, 'boxes' => (object) [], 'held' => []]];
    }

    public function test_marketing_becomes_marketing_staff_1_everywhere_and_keeps_what_it_had(): void
    {
        $marketing = $this->role('Marketing');
        $oicRole = $this->role('Marketing - OIC');
        $perm = (int) DB::table('permissions')->insertGetId(['name' => 'p419', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_has_permissions')->insert(['permission_id' => $perm, 'role_id' => $marketing]);
        $m1 = $this->person('likha', 'Marketing');
        $m2 = $this->person('incepxion', '  marketing ');
        $m3 = $this->person('likha', 'Marketing  Staff 1');
        $oic = $this->person('likha', 'Marketing - OIC');
        $assistant = $this->person('likha', 'Marketing Assistant');
        DB::table('model_has_roles')->insert(['role_id' => $marketing, 'model_type' => 'App\\Models\\User', 'model_id' => $m1->id]);
        DB::table('user_roles')->insert(['user_id' => $m1->id, 'role_name' => 'Marketing', 'created_at' => now(), 'updated_at' => now()]);

        $before = $this->visibleLinks('Marketing');
        $this->assertNotEmpty($before);
        $hiddenBefore = DB::table('nav_link_role_visibility')->where('role', 'Marketing')->count();
        $this->setting('chatbot.reply_roles', ['Marketing', 'Marketing - OIC']);
        $this->setting('owner_private_cols', '{"order":["a","b"],"hidden":[],"visible_by_role":{"Marketing - OIC":["a"],"Marketing":["a","b"]}}');
        $this->setting('company.likha.daily_summary_cols', '{"order":[],"hidden":[],"visible_by_role":{"Marketing - OIC":[],"Marketing":[]}}');
        $this->setting('company.likha.org_chart', $this->chart(['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']));
        $this->setting('company.likha.org_chart_version', '3');
        $this->setting('company.likha.org_chart.roles_see_all', ['Marketing' => true, 'Data Encoder' => false]);

        $this->migration()->up();

        // roles: the same row, renamed; its account and permission stay.
        $this->assertSame('Marketing Staff 1', DB::table('roles')->where('id', $marketing)->value('name'));
        $this->assertSame(0, DB::table('roles')->where('name', 'Marketing')->count());
        $this->assertSame('Marketing - OIC', DB::table('roles')->where('id', $oicRole)->value('name'));
        $this->assertTrue(DB::table('model_has_roles')->where(['role_id' => $marketing, 'model_id' => $m1->id])->exists());
        $this->assertTrue(DB::table('role_has_permissions')->where(['role_id' => $marketing, 'permission_id' => $perm])->exists());

        // Profiles keep their role under the new name; the others are untouched.
        $roleOf = fn ($u) => DB::table('employee_profiles')->where('user_id', $u->id)->value('role');
        $this->assertSame('Marketing Staff 1', $roleOf($m1));
        $this->assertSame('Marketing Staff 1', $roleOf($m2));
        $this->assertSame('Marketing  Staff 1', $roleOf($m3));
        $this->assertSame('Marketing - OIC', $roleOf($oic));
        $this->assertSame('Marketing Assistant', $roleOf($assistant));
        $this->assertSame('Marketing Staff 1', DB::table('user_roles')->where('user_id', $m1->id)->value('role_name'));

        // Nav: the renamed role sees exactly the links it saw; no row is left under the old name, none lost.
        $this->assertSame($before, $this->visibleLinks('Marketing Staff 1'));
        $this->assertSame(0, DB::table('nav_link_role_visibility')->where('role', 'Marketing')->count());
        $this->assertSame($hiddenBefore, DB::table('nav_link_role_visibility')->where('role', 'Marketing Staff 1')->count());
        $active = DB::table('nav_links')->whereIn('id', $before)->where('is_active', true)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotEmpty($active);
        $this->assertSame($active, NavLink::visibleFor('Marketing Staff 1')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all());
        $url = (string) DB::table('nav_links')->where('id', $active[0])->value('route_url');
        $this->assertTrue(NavAccess::allows('Marketing Staff 1', $url));

        // Settings that name roles.
        $this->assertSame(['Marketing Staff 1', 'Marketing - OIC'], $this->settingJson('chatbot.reply_roles'));
        $this->assertSame(['Marketing - OIC' => ['a'], 'Marketing Staff 1' => ['a', 'b']], $this->settingJson('owner_private_cols')['visible_by_role']);
        $this->assertSame(['Marketing - OIC' => [], 'Marketing Staff 1' => []], $this->settingJson('company.likha.daily_summary_cols')['visible_by_role']);
        $chart = $this->settingJson('company.likha.org_chart');
        $this->assertSame(['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing Staff 1' => 'staff'], $chart['org']['roles']);
        $this->assertSame('4', DB::table('app_settings')->where('key', 'company.likha.org_chart_version')->value('value'));
        $read = OrgChart::fromStored((string) DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'));
        $this->assertNotNull($read, 'the renamed chart still reads');
        $this->assertSame('staff', $read->roleLevel('Marketing Staff 1'));
        $this->assertSame('staff', $read->roleLevel('Marketing'), 'the old spelling reads as Marketing Staff 1');
        // The company's earlier "Sees all pages" choices are kept under the new name.
        $seen = $this->settingJson('company.likha.org_chart.roles_see_all');
        $this->assertTrue($seen['Marketing Staff 1']);
        $this->assertFalse($seen['Data Encoder']);
        $this->assertArrayNotHasKey('Marketing', $seen);
        $this->assertTrue(RolePageAccess::seesAll('likha', 'Marketing Staff 1'));
    }

    public function test_an_existing_marketing_staff_1_role_is_merged_without_losing_a_row(): void
    {
        $old = $this->role('Marketing');
        $new = $this->role('Marketing Staff 1');
        $a = $this->person('likha', 'Marketing');
        $b = $this->person('likha', 'Marketing Staff 1');
        foreach ([[$old, $a], [$old, $b], [$new, $b]] as [$role, $user]) {
            DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => 'App\\Models\\User', 'model_id' => $user->id]);
        }
        $p1 = (int) DB::table('permissions')->insertGetId(['name' => 'p1', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        $p2 = (int) DB::table('permissions')->insertGetId(['name' => 'p2', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_has_permissions')->insert([['permission_id' => $p1, 'role_id' => $old], ['permission_id' => $p2, 'role_id' => $old], ['permission_id' => $p2, 'role_id' => $new]]);
        // A link with rows under both names keeps the new name's row.
        $link = (int) DB::table('nav_link_role_visibility')->where('role', 'Marketing')->where('is_visible', true)->value('nav_link_id');
        DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $link, 'role' => 'Marketing Staff 1', 'is_visible' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->migration()->up();

        $this->assertSame([$new], DB::table('roles')->whereIn('name', ['Marketing', 'Marketing Staff 1'])->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([(int) $a->id, (int) $b->id], DB::table('model_has_roles')->where('role_id', $new)->orderBy('model_id')->pluck('model_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, DB::table('model_has_roles')->where('role_id', $old)->count());
        $this->assertSame([$p1, $p2], DB::table('role_has_permissions')->where('role_id', $new)->orderBy('permission_id')->pluck('permission_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, DB::table('role_has_permissions')->where('role_id', $old)->count());
        $rows = DB::table('nav_link_role_visibility')->where('nav_link_id', $link)->whereIn('role', ['Marketing', 'Marketing Staff 1'])->get();
        $this->assertCount(1, $rows);
        $this->assertFalse((bool) $rows[0]->is_visible);
        $this->assertSame('Marketing Staff 1', DB::table('employee_profiles')->where('user_id', $a->id)->value('role'));
    }

    public function test_a_second_run_changes_nothing_and_each_role_is_there_once(): void
    {
        $this->role('Marketing');
        $this->role(' qa '); // already there, other spelling: not added again
        $this->person('likha', 'Marketing');
        $this->setting('chatbot.reply_roles', ['Marketing']);
        $this->setting('company.likha.org_chart', $this->chart(['Marketing' => 'staff']));
        $this->setting('company.likha.org_chart_version', '1');

        $this->migration()->up();
        $first = $this->snapshot();
        $this->migration()->up();
        $this->assertSame($first, $this->snapshot());

        $names = DB::table('roles')->where('guard_name', 'web')->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->all();
        foreach ([...RoleList::ADDED, 'Marketing Staff 1'] as $role) {
            $this->assertSame(1, count(array_keys($names, mb_strtolower($role), true)), $role);
        }
        $this->assertSame(' qa ', DB::table('roles')->whereRaw('LOWER(TRIM(name)) = ?', ['qa'])->value('name'));
    }

    public function test_new_roles_get_no_permission_and_no_nav_row(): void
    {
        $this->role('Marketing');
        $navRows = DB::table('nav_link_role_visibility')->count();
        $marketingRows = DB::table('nav_link_role_visibility')->where('role', 'Marketing')->count();

        $this->migration()->up();

        $ids = DB::table('roles')->whereIn('name', RoleList::ADDED)->pluck('id')->all();
        $this->assertCount(count(RoleList::ADDED), $ids);
        $this->assertSame(0, DB::table('role_has_permissions')->whereIn('role_id', $ids)->count());
        $this->assertSame(0, DB::table('model_has_roles')->whereIn('role_id', $ids)->count());
        $this->assertSame(0, DB::table('nav_link_role_visibility')->whereIn('role', RoleList::ADDED)->count());
        $this->assertSame($navRows, DB::table('nav_link_role_visibility')->count(), 'rows renamed, none added');
        $this->assertSame($marketingRows, DB::table('nav_link_role_visibility')->where('role', 'Marketing Staff 1')->count());
        foreach (['QA', 'Marketing Staff 2', 'Marketing Assistant 1', 'Senior Data Encoder'] as $role) {
            $this->assertSame([], NavLink::visibleFor($role)->all(), $role);
            foreach (DB::table('nav_links')->pluck('route_url') as $url) $this->assertFalse(NavAccess::allows($role, (string) $url), "{$role} {$url}");
        }
    }

    public function test_sees_all_pages_is_seeded_per_company_and_an_earlier_choice_is_kept(): void
    {
        $this->assertSame(['incepxion', 'likha'], collect(Company::active())->sort()->values()->all());
        // Incepxion already chose: Data Encoder off, QA off (a role the company named before it existed).
        $this->setting('company.incepxion.org_chart.roles_see_all', ['Data Encoder' => false, 'QA' => false]);

        $this->migration()->up();
        $this->migration()->up();

        $likha = $this->settingJson('company.likha.org_chart.roles_see_all');
        foreach (RoleList::SEES_ALL as $role => $on) {
            $this->assertSame($on, $likha[$role] ?? null, "likha {$role}");
            $this->assertSame($on, RolePageAccess::seesAll('likha', $role), "likha seesAll {$role}");
        }
        $incepxion = $this->settingJson('company.incepxion.org_chart.roles_see_all');
        $this->assertFalse($incepxion['Data Encoder']);
        $this->assertFalse($incepxion['QA']);
        $this->assertFalse(RolePageAccess::seesAll('incepxion', 'QA'));
        $this->assertTrue($incepxion['Senior QA']);
        $this->assertFalse($incepxion['Marketing Manager']);
        $this->assertTrue($incepxion['Marketing Assistant - OIC']);
        $this->assertTrue(RolePageAccess::seesAll('incepxion', 'CEO'));
    }

    public function test_down_renames_back_and_drops_only_the_unused_added_roles(): void
    {
        $this->role('Marketing');
        $m = $this->person('likha', 'Marketing');
        $before = $this->visibleLinks('Marketing');
        $this->setting('chatbot.reply_roles', ['Marketing']);

        $this->migration()->up();
        $qa = $this->person('likha', 'QA');
        $this->migration()->down();

        $this->assertSame('Marketing', DB::table('employee_profiles')->where('user_id', $m->id)->value('role'));
        $this->assertSame($before, $this->visibleLinks('Marketing'));
        $this->assertSame(0, DB::table('nav_link_role_visibility')->where('role', 'Marketing Staff 1')->count());
        $this->assertSame(['Marketing'], $this->settingJson('chatbot.reply_roles'));
        $this->assertSame(1, DB::table('roles')->where('name', 'Marketing')->count());
        $this->assertSame(['QA'], DB::table('roles')->whereIn('name', RoleList::ADDED)->pluck('name')->all(), 'QA is held by a profile');
        $this->assertSame('QA', DB::table('employee_profiles')->where('user_id', $qa->id)->value('role'));
    }

    public function test_account_roles_take_the_new_list_and_read_the_old_spelling(): void
    {
        $this->assertSame('Marketing Staff 1', AccountRoles::MARKETING);
        $this->assertSame('Marketing Staff 1', AccountRoles::canonical('Marketing'));
        $this->assertSame('Marketing Staff 1', AccountRoles::canonical('  marketing '));
        $this->assertSame('QA - OIC', AccountRoles::canonical('qa  -  oic'));
        $this->assertNull(AccountRoles::canonical('Marketing Assistant'));
        $this->assertSame(AccountRoles::ALL, AccountRoles::CONTRACT_ORDER);
        $this->assertSame(['Owner', 'CEO', 'Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1',
            'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2',
            'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC',
            'Senior QA', 'QA'], AccountRoles::ALL);

        // A Marketing - OIC acts on the staff below it, the assistants and the encoders, as on Marketing before.
        foreach (['Marketing', 'Marketing Staff 1', 'Marketing Staff 3', 'Senior Marketing', 'Marketing Assistant - OIC', 'Marketing Assistant 2',
            'Data Encoder - OIC', 'Data Encoder 2', 'Senior Data Encoder', 'Data Encoder'] as $target) {
            $this->assertNull(AccountRoles::mayActOn('Marketing - OIC', $target), $target);
        }
        foreach (['Marketing - OIC', 'Marketing Manager', 'QA', 'Senior QA', 'QA - OIC', 'Admin'] as $target) {
            $this->assertSame(AccountRoles::FORBIDDEN, AccountRoles::mayActOn('Marketing - OIC', $target), $target);
        }
        $made = AccountRoles::creatableBy('Marketing - OIC');
        $this->assertContains('Marketing - OIC', $made);
        $this->assertContains('Marketing Staff 2', $made);
        $this->assertNotContains('Marketing Manager', $made);
        $this->assertNotContains('QA', $made);
        $this->assertNotContains('Admin', $made);
        $this->assertSame(array_values(array_diff(AccountRoles::ALL, ['Owner', 'CEO'])), AccountRoles::creatableBy('Admin'));
        $this->assertNull(AccountRoles::giveRefusal('CEO', 'Marketing'), 'the old spelling is given as Marketing Staff 1');

        // The bot reads the list from the identity API.
        $ceo = $this->person('likha', 'CEO');
        $j = $this->api('GET', 'roles', null, $ceo)->assertOk()->json();
        $this->assertSame(AccountRoles::CONTRACT_ORDER, $j['roles']);
        $this->assertContains('QA', $j['creatable_by_actor']);
    }

    public function test_an_account_made_with_the_old_spelling_is_stored_as_marketing_staff_1(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $r = $this->api('POST', 'users', ['name' => 'New Staff', 'email' => 'new419@example.test', 'role' => 'Marketing', 'password' => 'pass-419',
            'idempotency_key' => 'roles419-0001'], $ceo);
        $r->assertOk();
        $this->assertSame('Marketing Staff 1', $r->json('user.role'));
        $id = (int) DB::table('users')->where('email', 'new419@example.test')->value('id');
        $this->assertSame('Marketing Staff 1', DB::table('employee_profiles')->where('user_id', $id)->value('role'));
    }
}

<?php

namespace Tests\Feature\AssignRoles419;

use App\Support\OrgChart\RoleAssigner;
use App\Support\OrgChart\RolePageAccess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Org389\Org389TestCase;

require_once __DIR__ . '/../Org389/Org389TestCase.php';

/**
 * Spec 419 amendment 3, Assign roles: branch editors (anyone with boxes under them) change the roles of the people in
 * their branch, only to roles of their own department ranked below their own; the CEO as before; one Save, all or
 * nothing; every role change writes one history row; the History; the identity API for the bot; department and rank on
 * the roles table (migration 419400). Base: the spec 379 world (Likha and Incepxion, made-up people), charts through the
 * identity API.
 */
final class AssignRolesTest extends Org389TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_17_419400_add_department_and_rank_to_roles.php';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2025_07_06_023308_create_user_roles_table.php'], '--force' => true]);
        foreach (['CEO', 'Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder', 'Data Encoder - OIC'] as $name) {
            DB::table('roles')->updateOrInsert(['name' => $name, 'guard_name' => 'web'], ['created_at' => now(), 'updated_at' => now()]);
        }
        (require base_path('database/migrations/2026_12_13_372200_restore_access_level_on_roles.php'))->up();
        (require base_path('database/migrations/2026_12_17_419200_rename_marketing_role_and_add_role_list.php'))->up();
        (require base_path(self::MIGRATION))->up();
        // Web requests of people other than the CEO come from 127.0.0.1 in tests.
        $this->allowIp('likha', '127.0.0.1');
    }

    /** CEO > Manager (Marketing Manager) > Team Leader (Marketing - OIC) > four staff; an outsider under the CEO. */
    private function world(): array
    {
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $top = $this->box($ceo, 'CEO');
        $this->fill($ceo, $top, $ceo);
        $w = ['ceo' => $ceo, 'top' => $top];
        $place = function (string $key, string $title, ?string $role, string $name, string $parent) use ($ceo, &$w): string {
            $box = $this->box($ceo, $title, $parent);
            $w[$key] = $this->person('likha', $role, name: $name);
            $this->fill($ceo, $box, $w[$key]);
            $w[$key . 'Box'] = $box;

            return $box;
        };
        $mgr = $place('mgr', 'Manager', 'Marketing Manager', 'Max Manager', $top);
        $lead = $place('oic', 'Team Leader', 'Marketing - OIC', 'Olive OIC', $mgr);
        $place('staff', 'Staff 1', 'Marketing Staff 1', 'Sam Staff', $lead);
        $place('encoder', 'Staff 2', 'Data Encoder', 'Dana Encoder', $lead);
        $place('blank', 'Staff 3', null, 'Nina New', $lead);
        $place('senior', 'Staff 4', 'Senior Marketing', 'Sean Senior', $lead);
        $place('outsider', 'Other', 'Marketing Staff 2', 'Omar Outside', $top);
        DB::table('org_change_logs')->delete();

        return $w;
    }

    private function roleOf($user): ?string
    {
        return DB::table('employee_profiles')->where('user_id', $user->id)->value('role');
    }

    private function single($actor, $target, string $role)
    {
        return $this->actingAs($actor)->postJson('/assign-roles/' . $target->id, ['user_id' => $target->id, 'role_name' => $role]);
    }

    private function batch($actor, array $changes)
    {
        return $this->actingAs($actor)->postJson('/assign-roles/save', ['changes' => array_map(fn ($c) => ['user_id' => $c[0]->id, 'role_name' => $c[1]], $changes)]);
    }

    private function logs(): array
    {
        return DB::table('org_change_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_a_branch_editor_sees_only_the_people_below_their_box_and_their_department_roles_below_them(): void
    {
        $w = $this->world();
        $page = $this->actingAs($w['oic'])->get('/assign-roles')->assertOk()->assertSee('Save')->assertSee('History');
        $ids = collect($page->viewData('users'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertEqualsCanonicalizing([$w['staff']->id, $w['encoder']->id, $w['blank']->id, $w['senior']->id], $ids);
        $this->assertEqualsCanonicalizing(['Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Senior Marketing'], $page->viewData('roles')->all());
        // The Data Encoder is listed but not changeable (another department).
        $this->assertEqualsCanonicalizing([$w['staff']->id, $w['blank']->id, $w['senior']->id], $page->viewData('editable'));

        // The manager sees the OIC too, and may give Marketing - OIC.
        $page = $this->actingAs($w['mgr'])->get('/assign-roles')->assertOk();
        $this->assertContains($w['oic']->id, collect($page->viewData('users'))->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotContains($w['outsider']->id, collect($page->viewData('users'))->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertContains('Marketing - OIC', $page->viewData('roles')->all());
        $this->assertNotContains('Marketing Manager', $page->viewData('roles')->all());

        // Someone with no boxes under them: 403 everywhere, nothing changes.
        $this->actingAs($w['staff'])->get('/assign-roles')->assertForbidden();
        $this->single($w['staff'], $w['blank'], 'Marketing Staff 1')->assertForbidden();
        $this->batch($w['staff'], [[$w['blank'], 'Marketing Staff 1']])->assertForbidden();
        $this->assertNull($this->roleOf($w['blank']));
    }

    public function test_a_marketing_oic_gives_staff_1_to_3_and_senior_but_never_its_own_rank_or_above_or_another_department(): void
    {
        $w = $this->world();
        foreach (['Marketing - OIC', 'Marketing Manager', 'CEO', 'Admin', 'Owner', 'Data Encoder', 'QA', 'Marketing Assistant 1'] as $role) {
            $this->single($w['oic'], $w['staff'], $role)->assertForbidden()->assertJson(['success' => false]);
            $this->assertSame('Marketing Staff 1', $this->roleOf($w['staff']), $role);
        }
        foreach (['Marketing Staff 2', 'Marketing Staff 3', 'Senior Marketing', 'Marketing Staff 1'] as $role) {
            $this->single($w['oic'], $w['staff'], $role)->assertOk()->assertJson(['success' => true, 'role' => $role]);
        }
        // A person with no role may be given one.
        $this->single($w['oic'], $w['blank'], 'Marketing Staff 2')->assertOk();
        $this->assertSame('Marketing Staff 2', $this->roleOf($w['blank']));
    }

    public function test_a_branch_editor_cannot_change_someone_outside_their_branch_or_of_another_department(): void
    {
        $w = $this->world();
        $r = $this->single($w['oic'], $w['outsider'], 'Marketing Staff 1')->assertForbidden();
        $this->assertSame(RoleAssigner::NOT_IN_BRANCH, $r->json('error'));
        $this->single($w['oic'], $w['oic'], 'Marketing Staff 1')->assertForbidden(); // their own box is not below them
        $this->single($w['oic'], $w['mgr'], 'Marketing Staff 1')->assertForbidden();
        $r = $this->single($w['oic'], $w['encoder'], 'Marketing Staff 1')->assertForbidden();
        $this->assertSame(sprintf(RoleAssigner::TARGET_ABOVE, 'Marketing'), $r->json('error'));
        $this->assertSame(['Marketing Staff 2', 'Marketing - OIC', 'Marketing Manager', 'Data Encoder'],
            [$this->roleOf($w['outsider']), $this->roleOf($w['oic']), $this->roleOf($w['mgr']), $this->roleOf($w['encoder'])]);
        // A Senior Marketing (rank 4) is changeable by the OIC (rank 5); a peer OIC is not.
        $this->single($w['oic'], $w['senior'], 'Marketing Staff 3')->assertOk();
        $peer = $this->person('likha', 'Marketing - OIC', name: 'Pia Peer');
        $this->fill($w['ceo'], $this->box($w['ceo'], 'Staff 5', $w['oicBox']), $peer);
        $this->single($w['oic'], $peer, 'Marketing Staff 1')->assertForbidden();
    }

    public function test_a_marketing_manager_gives_marketing_oic_but_not_manager(): void
    {
        $w = $this->world();
        $this->single($w['mgr'], $w['staff'], 'Marketing - OIC')->assertOk();
        $this->assertSame('Marketing - OIC', $this->roleOf($w['staff']));
        $this->single($w['mgr'], $w['senior'], 'Marketing Manager')->assertForbidden();
        $this->single($w['mgr'], $w['oic'], 'Senior Marketing')->assertOk();
        $this->single($w['mgr'], $w['encoder'], 'Marketing Staff 1')->assertForbidden();
    }

    public function test_the_ceo_is_unchanged(): void
    {
        $w = $this->world();
        $page = $this->actingAs($w['ceo'])->get('/assign-roles')->assertOk();
        $ids = collect($page->viewData('users'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach (['ceo', 'mgr', 'oic', 'staff', 'encoder', 'blank', 'senior', 'outsider'] as $k) $this->assertContains($w[$k]->id, $ids, $k);
        $this->assertNull($page->viewData('editable'));
        $this->assertContains('CEO', $page->viewData('roles')->all());
        $this->assertContains('Data Encoder', $page->viewData('roles')->all());
        // Any role, anyone of the company, including CEO.
        $this->single($w['ceo'], $w['outsider'], 'Data Encoder')->assertOk();
        $this->batch($w['ceo'], [[$w['encoder'], 'CEO'], [$w['oic'], 'QA']])->assertOk()->assertJson(['success' => true]);
        $this->assertSame(['Data Encoder', 'CEO', 'QA'], [$this->roleOf($w['outsider']), $this->roleOf($w['encoder']), $this->roleOf($w['oic'])]);
        // The Owner role stays the Owner's (spec 385); an unknown role is refused.
        $this->single($w['ceo'], $w['staff'], 'Owner')->assertForbidden();
        $this->single($w['ceo'], $w['staff'], 'Super Admin')->assertStatus(422);
    }

    public function test_one_save_is_all_or_nothing_and_lists_each_refused_row(): void
    {
        $w = $this->world();
        $r = $this->batch($w['oic'], [[$w['staff'], 'Senior Marketing'], [$w['outsider'], 'Marketing Staff 1'], [$w['blank'], 'Marketing - OIC']])->assertStatus(422);
        $this->assertFalse($r->json('success'));
        $this->assertSame([$w['outsider']->id, $w['blank']->id], array_column($r->json('refusals'), 'user_id'));
        $this->assertSame(['Omar Outside', 'Nina New'], array_column($r->json('refusals'), 'name'));
        $this->assertSame(RoleAssigner::NOT_IN_BRANCH, $r->json('refusals.0.error'));
        $this->assertSame('Marketing Staff 1', $this->roleOf($w['staff']), 'nothing saved');
        $this->assertSame([], $this->logs(), 'no history for a refused save');

        $this->batch($w['oic'], [[$w['staff'], 'Senior Marketing'], [$w['blank'], 'Marketing Staff 3']])->assertOk()
            ->assertJson(['success' => true, 'saved' => [['user_id' => $w['staff']->id, 'role' => 'Senior Marketing'], ['user_id' => $w['blank']->id, 'role' => 'Marketing Staff 3']]]);
        $this->assertSame(['Senior Marketing', 'Marketing Staff 3'], [$this->roleOf($w['staff']), $this->roleOf($w['blank'])]);

        // Malformed: nothing to save, the same person twice, a missing role.
        $this->actingAs($w['oic'])->postJson('/assign-roles/save', ['changes' => []])->assertStatus(422);
        $this->batch($w['oic'], [[$w['staff'], 'Marketing Staff 1'], [$w['staff'], 'Marketing Staff 2']])->assertStatus(422);
        $this->actingAs($w['oic'])->postJson('/assign-roles/save', ['changes' => [['user_id' => $w['staff']->id]]])->assertStatus(422);
        $this->assertSame('Senior Marketing', $this->roleOf($w['staff']));
    }

    public function test_every_role_change_writes_one_history_row(): void
    {
        $w = $this->world();
        $this->single($w['oic'], $w['staff'], 'Marketing Staff 2')->assertOk();
        $logs = $this->logs();
        $this->assertCount(1, $logs);
        $row = $logs[0];
        $this->assertSame(['likha', 'role', 'role_changed', 'Sam Staff', 'Marketing Staff 1', 'Marketing Staff 2', $w['staffBox'], $w['staff']->id, $w['oic']->id],
            [$row['company'], $row['kind'], $row['action'], $row['subject'], $row['before'], $row['after'], $row['box_id'], (int) $row['user_id'], (int) $row['actor_id']]);
        $this->assertSame(',' . implode(',', [$w['oicBox'], $w['mgrBox'], $w['top']]) . ',', $row['path'], 'the boxes above their box');

        // The same role again: no row. The batch: one row each. No role before: before is empty.
        $this->single($w['oic'], $w['staff'], 'Marketing Staff 2')->assertOk();
        $this->assertCount(1, $this->logs());
        $this->batch($w['oic'], [[$w['staff'], 'Marketing Staff 3'], [$w['blank'], 'Marketing Staff 1']])->assertOk();
        $logs = $this->logs();
        $this->assertCount(3, $logs);
        $this->assertSame([null, 'Marketing Staff 1', 'Nina New'], [$logs[2]['before'], $logs[2]['after'], $logs[2]['subject']]);

        // The identity API: PATCH users/{id} and POST users/roles, one row each change; the actor is the API's actor.
        $this->api('PATCH', "users/{$w['staff']->id}", ['role' => 'Senior Marketing'], $w['oic'])->assertOk();
        $this->assertCount(4, $this->logs());
        $this->api('POST', 'users/roles', ['changes' => [['user_id' => $w['staff']->id, 'role' => 'Marketing Staff 1'], ['user_id' => $w['blank']->id, 'role' => 'Marketing Staff 2']]], $w['oic'])->assertOk();
        $logs = $this->logs();
        $this->assertCount(6, $logs);
        $this->assertSame([$w['oic']->id, 'Senior Marketing', 'Marketing Staff 1'], [(int) $logs[4]['actor_id'], $logs[4]['before'], $logs[4]['after']]);
        // The CEO on a person in no box: a row with no box and no path.
        $loose = $this->person('likha', 'QA', name: 'Lou Loose');
        $this->api('PATCH', "users/{$loose->id}", ['role' => 'Senior QA'], $w['ceo'])->assertOk();
        $last = $this->logs()[6];
        $this->assertSame([null, null, (int) $w['ceo']->id], [$last['box_id'], $last['path'], (int) $last['actor_id']]);
    }

    public function test_history_the_ceo_sees_all_a_branch_editor_their_branch_others_403(): void
    {
        $w = $this->world();
        $this->single($w['ceo'], $w['outsider'], 'Marketing Staff 3')->assertOk();
        $this->single($w['oic'], $w['staff'], 'Marketing Staff 2')->assertOk();
        $this->single($w['ceo'], $w['oic'], 'Senior Marketing')->assertOk();

        $all = $this->actingAs($w['ceo'])->get('/assign-roles')->assertOk()->assertSee('Omar Outside')->viewData('history');
        $this->assertSame(['Olive OIC', 'Sam Staff', 'Omar Outside'], array_column($all, 'subject'));
        $this->assertSame('Role changed', $all[0]['label']);
        $this->assertSame('Cora CEO', $all[0]['actor']);

        $this->single($w['ceo'], $w['oic'], 'Marketing - OIC')->assertOk();
        $mine = $this->actingAs($w['oic'])->get('/assign-roles')->assertOk()->viewData('history');
        $this->assertSame(['Sam Staff'], array_column($mine, 'subject'), 'only people below their box');
        $mgr = $this->actingAs($w['mgr'])->get('/assign-roles')->assertOk()->viewData('history');
        $this->assertSame(['Olive OIC', 'Olive OIC', 'Sam Staff'], array_column($mgr, 'subject'));
        // The org chart history API gives the same rows (kind role).
        $this->assertSame(['Sam Staff'], array_column($this->api('GET', 'chart/history?kind=role', null, $w['oic'])->assertOk()->json('history'), 'subject'));
        $this->actingAs($w['staff'])->get('/assign-roles')->assertForbidden();
        $this->refusal($this->api('GET', 'chart/history?kind=role', null, $w['staff']), 403, 'forbidden');
    }

    public function test_the_identity_api_gives_the_bot_the_same_rules(): void
    {
        $w = $this->world();
        // GET roles/assignable
        $ceo = $this->api('GET', 'roles/assignable', null, $w['ceo'])->assertOk()->json();
        $this->assertNull($ceo['people']);
        $this->assertContains('CEO', $ceo['roles']);
        $this->assertContains(['role' => 'Marketing - OIC', 'department' => 'Marketing', 'rank' => 5], $ceo['departments']);
        $this->assertContains(['role' => 'CEO', 'department' => null, 'rank' => null], $ceo['departments']);
        $oic = $this->api('GET', 'roles/assignable', null, $w['oic'])->assertOk()->json();
        $this->assertSame(['Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Senior Marketing'], $oic['roles']);
        $this->assertEqualsCanonicalizing([$w['staff']->id, $w['blank']->id, $w['senior']->id], $oic['people']);
        $this->refusal($this->api('GET', 'roles/assignable', null, $w['staff']), 403, 'forbidden');

        // PATCH users/{id} with a role: the branch rule.
        $this->refusal($this->api('PATCH', "users/{$w['encoder']->id}", ['role' => 'Marketing Staff 2'], $w['oic']), 403, 'forbidden');
        $this->refusal($this->api('PATCH', "users/{$w['outsider']->id}", ['role' => 'Marketing Staff 1'], $w['oic']), 403, 'forbidden');
        $this->refusal($this->api('PATCH', "users/{$w['staff']->id}", ['role' => 'Marketing - OIC'], $w['oic']), 403, 'forbidden');
        $this->refusal($this->api('PATCH', "users/{$w['staff']->id}", ['role' => 'CEO'], $w['oic']), 403, 'forbidden');
        $this->api('PATCH', "users/{$w['staff']->id}", ['role' => 'Senior Marketing'], $w['oic'])->assertOk()->assertJsonPath('user.role', 'Senior Marketing');
        // Someone with no boxes under them changes no role.
        $this->refusal($this->api('PATCH', "users/{$w['blank']->id}", ['role' => 'Marketing Staff 1'], $w['staff']), 403, 'forbidden');

        // POST users/roles: all or nothing, each refused row listed.
        $r = $this->api('POST', 'users/roles', ['changes' => [['user_id' => $w['staff']->id, 'role' => 'Marketing Staff 1'], ['user_id' => $w['outsider']->id, 'role' => 'Marketing Staff 1']]], $w['oic']);
        $j = $this->assertError($r, 422, 'roles_refused');
        $this->assertSame([['index' => 1, 'user_id' => $w['outsider']->id, 'error' => 'forbidden', 'message' => RoleAssigner::NOT_IN_BRANCH]], $j['refusals']);
        $this->assertSame('Senior Marketing', $this->roleOf($w['staff']), 'nothing saved');
        $users = $this->api('POST', 'users/roles', ['changes' => [['user_id' => $w['staff']->id, 'role' => 'Marketing Staff 1'], ['user_id' => $w['blank']->id, 'role' => 'Marketing Staff 3']]], $w['oic'])->assertOk()->json('users');
        $this->assertSame(['Marketing Staff 1', 'Marketing Staff 3'], array_column($users, 'role'));
        foreach ($users as $u) $this->assertUserShape($u);
        $this->assertError($this->api('POST', 'users/roles', ['changes' => []], $w['oic']), 422, 'invalid');
        $this->assertError($this->api('POST', 'users/roles', ['changes' => [['user_id' => $w['staff']->id, 'role' => 'QA'], ['user_id' => $w['staff']->id, 'role' => 'QA']]], $w['ceo']), 422, 'invalid');
        // The CEO's batch keeps the CEO's rules (the last CEO stays).
        $this->assertError($this->api('POST', 'users/roles', ['changes' => [['user_id' => $w['ceo']->id, 'role' => 'QA']]], $w['ceo']), 422, 'roles_refused');
        $this->assertSame('CEO', $this->roleOf($w['ceo']));
        // Another company's person is not found.
        $other = $this->person('incepxion', 'QA');
        $j = $this->assertError($this->api('POST', 'users/roles', ['changes' => [['user_id' => $other->id, 'role' => 'Senior QA']]], $w['ceo']), 422, 'roles_refused');
        $this->assertSame('not_found', $j['refusals'][0]['error']);
    }

    public function test_the_migration_fills_department_and_rank_once_and_is_idempotent(): void
    {
        $ladder = DB::table('roles')->get(['name', 'department', 'rank'])->keyBy('name');
        $expect = ['Marketing Staff 1' => ['Marketing', 1], 'Marketing Staff 2' => ['Marketing', 2], 'Marketing Staff 3' => ['Marketing', 3],
            'Senior Marketing' => ['Marketing', 4], 'Marketing - OIC' => ['Marketing', 5], 'Marketing Manager' => ['Marketing', 6],
            'Marketing Assistant 1' => ['Marketing Assistant', 1], 'Marketing Assistant 2' => ['Marketing Assistant', 2],
            'Marketing Assistant 3' => ['Marketing Assistant', 3], 'Marketing Assistant - OIC' => ['Marketing Assistant', 5],
            'Data Encoder' => ['Data Encoder', 1], 'Data Encoder 2' => ['Data Encoder', 2], 'Senior Data Encoder' => ['Data Encoder', 4],
            'Data Encoder - OIC' => ['Data Encoder', 5], 'QA' => ['QA', 1], 'Senior QA' => ['QA', 4], 'QA - OIC' => ['QA', 5],
            'CEO' => [null, null], 'Admin' => [null, null]];
        foreach ($expect as $name => [$department, $rank]) {
            $this->assertSame([$department, $rank], [$ladder[$name]->department, $ladder[$name]->rank === null ? null : (int) $ladder[$name]->rank], $name);
        }
        // A value the CEO changed is kept; a second run changes nothing.
        DB::table('roles')->where('name', 'QA')->update(['department' => 'Quality', 'rank' => 2]);
        $before = DB::table('roles')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        (require base_path(self::MIGRATION))->up();
        (require base_path(self::MIGRATION))->up();
        $this->assertSame($before, DB::table('roles')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_the_roles_screen_shows_and_saves_department_rank_and_sees_all_pages(): void
    {
        // /roles/index: with two companies the server's (Incepxion) CEO; "Sees all pages" is the viewer's company's.
        $ceo = $this->person('incepxion', 'CEO', name: 'Ian CEO');
        $this->actingAs($ceo)->get('/roles/index')->assertOk()
            ->assertSee('Department')->assertSee('Rank')->assertSee('Sees all pages')
            ->assertSee("Without it they see only their team's pages. It never opens screens.", false)
            ->assertSee('Marketing Assistant');
        $qa = (int) DB::table('roles')->where('name', 'QA')->value('id');
        $this->assertTrue(RolePageAccess::seesAll('incepxion', 'QA'));
        $this->actingAs($ceo)->post("/roles/update/{$qa}", ['name' => 'QA', 'access_level' => 1, 'department' => 'Quality', 'rank' => 2, 'sees_all_sent' => 1])->assertRedirect();
        $row = DB::table('roles')->where('id', $qa)->first();
        $this->assertSame(['Quality', 2], [$row->department, (int) $row->rank]);
        $this->assertFalse(RolePageAccess::seesAll('incepxion', 'QA'), 'the box unticked');
        $this->assertTrue(RolePageAccess::seesAll('likha', 'QA'), 'another company keeps its own');
        $this->actingAs($ceo)->post("/roles/update/{$qa}", ['name' => 'QA', 'department' => '', 'rank' => '', 'sees_all_sent' => 1, 'sees_all' => 1])->assertRedirect();
        $row = DB::table('roles')->where('id', $qa)->first();
        $this->assertSame([null, null], [$row->department, $row->rank]);
        $this->assertTrue(RolePageAccess::seesAll('incepxion', 'QA'));
        $this->actingAs($ceo)->post("/roles/update/{$qa}", ['name' => 'QA', 'rank' => 0])->assertSessionHasErrors('rank');
        // Someone else: 403 as before.
        $this->actingAs($this->person('incepxion', 'QA'))->get('/roles/index')->assertForbidden();
    }
}

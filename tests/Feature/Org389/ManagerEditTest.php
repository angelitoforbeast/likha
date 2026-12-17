<?php

namespace Tests\Feature\Org389;

use App\Models\User;

/**
 * Spec 389 S-389.C: who edits. A Manager only below their own box; Team Leaders and staff nothing; another company's
 * CEO 404 as in 379; a stale save 409.
 */
class ManagerEditTest extends Org389TestCase
{
    private User $ceo;
    private User $m1;
    private User $m2;
    private string $top;
    private string $box1;
    private string $box2;
    private string $teamOf2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        foreach (['P1' => '1001', 'P2' => '1002', 'P3' => '1003'] as $name => $id) $this->fbPage($name, $id);
        $this->ceo = $this->person('likha', 'CEO');
        $this->m1 = $this->person('likha', 'Data Encoder - OIC', name: 'Manager One');
        $this->m2 = $this->person('likha', 'Data Encoder - OIC', name: 'Manager Two');
        $this->w($this->ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Data Encoder - OIC' => 'manager', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']])->assertOk();
        $this->top = $this->box($this->ceo, 'CEO');
        $this->box1 = $this->box($this->ceo, 'Manager One', $this->top);
        $this->box2 = $this->box($this->ceo, 'Manager Two', $this->top);
        $this->fill($this->ceo, $this->box1, $this->m1);
        $this->fill($this->ceo, $this->box2, $this->m2);
        $this->level($this->ceo, $this->box1, 'manager')->assertOk();
        $this->level($this->ceo, $this->box2, 'manager')->assertOk();
        $this->teamOf2 = $this->box($this->ceo, 'Team of Two', $this->box2);
        $this->team($this->ceo, $this->teamOf2, ['name' => 'Two', 'pages' => ['P3']])->assertOk();
    }

    public function test_S_389_C_1_a_manager_builds_a_team_under_themselves_and_nowhere_else(): void
    {
        // Allowed: a team under their own box, its level, its pages, a staff box and a person in it.
        $mine = $this->box($this->m1, 'Team of One', $this->box1);
        $this->level($this->m1, $mine, 'team-leader')->assertOk();
        $this->team($this->m1, $mine, ['name' => 'One', 'pages' => ['P1', 'P2']])->assertOk();
        $lead = $this->person('likha', 'Marketing - OIC');
        $this->fill($this->m1, $mine, $lead);
        $staffBox = $this->box($this->m1, 'Staff', $mine);
        $this->w($this->m1, 'PATCH', "chart/boxes/{$staffBox}", ['title' => 'Staff One'])->assertOk();
        $this->assertSame(['P1', 'P2'], $this->sees($lead));
        $this->assertSame(['P1', 'P2'], $this->sees($this->m1));

        // Refused, 403, and nothing saved: everything at or outside their own box.
        $v = $this->ver();
        $before = $this->stored();
        $refused = [
            ['PATCH', "chart/boxes/{$this->teamOf2}", ['title' => 'Mine now']],
            ['PATCH', "chart/boxes/{$this->teamOf2}", ['level' => 'staff']],
            ['PATCH', "chart/boxes/{$this->teamOf2}", ['team' => ['name' => 'Two', 'pages' => ['P1']]]],
            ['PATCH', "chart/boxes/{$this->teamOf2}", ['team' => null]],
            ['PATCH', "chart/boxes/{$this->teamOf2}", ['parent_id' => $this->box1]],
            ['PATCH', "chart/boxes/{$this->box1}", ['title' => 'Own box']],
            ['PATCH', "chart/boxes/{$staffBox}", ['parent_id' => $this->box2]],
            ['DELETE', "chart/boxes/{$this->teamOf2}", []],
            ['POST', 'chart/boxes', ['title' => 'Under Two', 'parent_id' => $this->box2, 'add_key' => str_repeat('a', 32)]],
            ['POST', 'chart/boxes', ['title' => 'At the top', 'parent_id' => null, 'add_key' => str_repeat('b', 32)]],
            ['POST', 'chart/moves', ['user_id' => $this->m2->id, 'box_id' => $staffBox]],
            // A page held by M2's team, asked or confirmed; "all pages"; a level at or above their own.
            ['PATCH', "chart/boxes/{$mine}", ['team' => ['name' => 'One', 'pages' => ['P1', 'P3']]]],
            ['PATCH', "chart/boxes/{$mine}", ['team' => ['name' => 'One', 'pages' => ['P1', 'P3']], 'confirm_move' => true]],
            ['PATCH', "chart/boxes/{$mine}", ['team' => ['name' => 'One', 'pages' => 'all']]],
            ['PATCH', "chart/boxes/{$staffBox}", ['level' => 'manager']],
            ['PATCH', "chart/boxes/{$staffBox}", ['level' => 'ceo']],
            ['PUT', 'chart', ['mode' => 'levels', 'levels' => [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'team-leader', 'name' => 'TL']]]],
        ];
        foreach ($refused as [$method, $path, $body]) {
            $this->refusal($this->w($this->m1, $method, $path, $body), 403, 'forbidden');
        }
        $this->assertSame($v, $this->ver());
        $this->assertSame($before, $this->stored());

        // The page: a Manager opens /org-chart and gets the same refusals there.
        $this->actingAs($this->m1)->get('/org-chart')->assertOk()->assertSee('Team of One');
        $this->actingAs($this->m1)->patchJson("/org-chart/boxes/{$this->teamOf2}", ['title' => 'Mine now', 'version' => $v])->assertStatus(403);
        $this->assertSame($v, $this->ver());
    }

    public function test_S_389_C_1_an_admin_keeps_the_379_box_changes_but_not_levels_or_teams(): void
    {
        $admin = $this->person('likha', 'Admin');
        $b = $this->box($admin, 'By the Admin', $this->box2);
        $this->w($admin, 'PATCH', "chart/boxes/{$b}", ['title' => 'Renamed by the Admin'])->assertOk();
        $this->refusal($this->level($admin, $b, 'staff'), 403, 'forbidden');
        $this->refusal($this->team($admin, $b, ['name' => 'X', 'pages' => []]), 403, 'forbidden');
        // Spec 419: removing a box with a team removes the team too: a team change, which an Admin may not make.
        $this->refusal($this->w($admin, 'DELETE', "chart/boxes/{$this->teamOf2}", []), 403, 'forbidden');
        $this->assertSame(\App\Support\OrgChart\OrgChart::TEAM_FIRST, $this->refusal($this->level($this->ceo, $this->teamOf2, 'staff'), 422, 'chart_refused')['message']);
    }

    public function test_S_389_C_2_team_leaders_and_staff_edit_nothing_and_another_companys_ceo_gets_404(): void
    {
        $lead = $this->person('likha', 'Marketing - OIC');
        $staff = $this->person('likha', 'Marketing');
        $this->fill($this->ceo, $this->teamOf2, $lead);
        $s = $this->box($this->ceo, 'Staff', $this->teamOf2);
        $this->fill($this->ceo, $s, $staff);
        $v = $this->ver();
        // Spec 419 amendment 3: a Team Leader with boxes under them edits only their branch; never their own team's pages,
        // never boxes outside it, never the role map.
        $this->refusal($this->w($lead, 'PATCH', "chart/boxes/{$this->teamOf2}", ['team' => ['name' => 'Two', 'pages' => ['P1']]]), 403, 'forbidden');
        $this->refusal($this->w($lead, 'PATCH', "chart/boxes/{$this->box2}", ['title' => 'X']), 403, 'forbidden');
        $this->refusal($this->w($lead, 'POST', 'chart/boxes', ['title' => 'X', 'parent_id' => $this->box2, 'add_key' => str_repeat('d', 32)]), 403, 'forbidden');
        $this->refusal($this->w($lead, 'PUT', 'chart', ['mode' => 'roles', 'roles' => []]), 403, 'forbidden');
        $this->assertSame($v, $this->ver());
        $this->w($lead, 'PATCH', "chart/boxes/{$s}", ['title' => 'Renamed by the lead'])->assertOk();
        $this->actingAs($lead)->get('/org-chart')->assertOk();
        $v = $this->ver();
        foreach ([$staff] as $who) {
            foreach ([
                ['POST', 'chart/boxes', ['title' => 'X', 'parent_id' => $this->teamOf2, 'add_key' => str_repeat('c', 32)]],
                ['PATCH', "chart/boxes/{$s}", ['title' => 'X']],
                ['PATCH', "chart/boxes/{$s}", ['level' => 'staff']],
                ['PATCH', "chart/boxes/{$this->teamOf2}", ['team' => ['name' => 'Two', 'pages' => ['P1']]]],
                ['DELETE', "chart/boxes/{$s}", []],
                ['PUT', 'chart', ['mode' => 'roles', 'roles' => []]],
            ] as [$method, $path, $body]) {
                $this->refusal($this->w($who, $method, $path, $body), 403, 'forbidden');
            }
            $this->actingAs($who)->get('/org-chart')->assertNotFound();
            $this->actingAs($who)->patchJson("/org-chart/boxes/{$s}", ['title' => 'X', 'version' => $v])->assertNotFound();
        }
        $this->assertSame($v, $this->ver());

        // The other company's CEO: their own (empty) chart; Likha's boxes are 404 as in 379.
        $theirs = $this->person('incepxion', 'CEO');
        $this->refusal($this->api('PATCH', "chart/boxes/{$this->teamOf2}", ['team' => null, 'version' => 0], $theirs), 404, 'box_missing');
        $this->refusal($this->api('PATCH', "chart/boxes/{$this->teamOf2}", ['level' => null, 'version' => 0], $theirs), 404, 'box_missing');
        $this->assertSame([], $this->api('GET', 'chart?org=1', null, $theirs)->assertOk()->json('chart.boxes'));
        $this->actingAs($theirs)->patchJson("/org-chart/boxes/{$this->teamOf2}", ['team' => null, 'version' => 0])->assertNotFound();
        $this->assertSame($v, $this->ver());
        // A page of the other company can't be put in a Likha team.
        $this->fbPage('Theirs', '2001', 'incepxion');
        $this->assertSame(\App\Support\OrgChart\OrgChart::UNKNOWN_PAGE, $this->refusal($this->team($this->ceo, $this->teamOf2, ['name' => 'Two', 'pages' => ['Theirs']]), 422, 'chart_refused')['message']);
    }

    public function test_S_389_C_3_two_editors_saving_at_once_one_gets_409_stale(): void
    {
        $mine = $this->box($this->m1, 'Team of One', $this->box1);
        $seen = $this->ver();
        $this->api('PATCH', "chart/boxes/{$mine}", ['team' => ['name' => 'By the CEO', 'pages' => ['P1']], 'version' => $seen], $this->ceo)->assertOk();
        $j = $this->refusal($this->api('PATCH', "chart/boxes/{$mine}", ['team' => ['name' => 'By the Manager', 'pages' => ['P2']], 'version' => $seen], $this->m1), 409, 'stale_chart');
        $this->assertSame('Someone else changed the chart. Reload.', $j['message']);
        $this->assertSame(['v', 'version', 'boxes'], array_keys($j['chart']), 'the 379 stale body');
        $this->assertSame('By the CEO', $this->stored()['org']['boxes'][$mine]['team']['name']);
        // The page shows the same 409.
        $this->actingAs($this->m1)->patchJson("/org-chart/boxes/{$mine}", ['team' => ['name' => 'Late', 'pages' => []], 'version' => $seen])->assertStatus(409);
    }
}

<?php

namespace Tests\Feature\Chart419;

use App\Support\OrgChart\ChartLog;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\RolePageAccess;
use App\Support\OrgChart\TeamPages;
use App\Support\OrgChart\TeamRoster;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Org389\Org389TestCase;

require_once __DIR__ . '/../Org389/Org389TestCase.php';

/**
 * Spec 419: one Save in the box panel, Make team with the leader and pages, lines, a box removed with boxes under it, page
 * access by role ("Sees all pages"), an unconnected box sees none, and the history (amendment 3).
 */
final class ChartEasyTest extends Org389TestCase
{
    private function setup419(): array
    {
        foreach ([['Alpha FB', '1001'], ['Beta FB', '1002'], ['Gamma FB', '1003']] as [$n, $id]) $this->fbPage($n, $id);
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $top = $this->box($ceo, 'CEO');
        $this->fill($ceo, $top, $ceo);
        $mgr = $this->box($ceo, 'Manager', $top);
        $lead = $this->box($ceo, 'Team Leader', $mgr);

        return [$ceo, $top, $mgr, $lead];
    }

    private function boxOf(string $id): ?array
    {
        return collect($this->stored()['boxes'])->firstWhere('id', $id);
    }

    public function test_S_419_1_one_save_changes_title_under_level_and_person_in_one_write(): void
    {
        [$ceo, $top, $mgr, $lead] = $this->setup419();
        $ana = $this->person('likha', 'Marketing - OIC', name: 'Ana Lead');
        $v = $this->ver();
        $this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['save' => true, 'title' => 'OIC Glow', 'parent_id' => $top, 'level' => 'team-leader', 'user_id' => $ana->id])->assertOk();
        $this->assertSame($v + 1, $this->ver(), 'one write');
        $box = $this->boxOf($lead);
        $this->assertSame(['OIC Glow', $top, $ana->id], [$box['title'], $box['parent_id'], $box['user_id']]);
        $this->assertSame('team-leader', $this->stored()['org']['boxes'][$lead]['level']);

        // All or nothing: a bad title refuses the whole save.
        $before = $this->stored();
        $r = $this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['save' => true, 'title' => '', 'user_id' => null]);
        $this->assertSame(OrgChart::TITLE, $this->refusal($r, 422, 'chart_refused')['message']);
        $this->assertSame($before, $this->stored());

        // A person in another box moves here; their old box stays, vacant. Someone already here is taken out first.
        $other = $this->box($ceo, 'Other', $top);
        $bea = $this->person('likha', 'Marketing - OIC', name: 'Bea Lead');
        $this->fill($ceo, $other, $bea);
        $this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['save' => true, 'user_id' => $bea->id])->assertOk();
        $this->assertSame($bea->id, $this->boxOf($lead)['user_id']);
        $this->assertNull($this->boxOf($other)['user_id']);

        // Unchanged values are no change; an empty save is refused.
        $v = $this->ver();
        $this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['save' => true, 'title' => 'OIC Glow', 'user_id' => $bea->id])->assertOk();
        $this->assertSame($v, $this->ver());
        $this->refusal($this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['save' => true]), 422, 'invalid');
        // The site page takes the same save.
        $this->actingAs($ceo)->patchJson("/org-chart/boxes/{$lead}", ['save' => true, 'title' => 'OIC Glow 2', 'version' => $this->ver()])->assertOk();
        $this->assertSame('OIC Glow 2', $this->boxOf($lead)['title']);
    }

    public function test_S_419_2_make_team_with_leader_and_pages_members_are_the_boxes_under_it(): void
    {
        [$ceo, , , $lead] = $this->setup419();
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        $staff = [];
        for ($i = 1; $i <= 6; $i++) $staff[] = $this->box($ceo, 'Staff ' . $i, $i === 6 ? $staff[0] : $lead);
        // A 7th box under the team (any depth) is refused, by adding or by moving one in.
        $r = $this->w($ceo, 'POST', 'chart/boxes', ['title' => 'Staff 7', 'parent_id' => $staff[1], 'add_key' => str_repeat('a', 32)]);
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($r, 422, 'chart_refused')['message']);
        $loose = $this->box($ceo, 'Loose');
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($this->w($ceo, 'PATCH', "chart/boxes/{$loose}", ['parent_id' => $lead]), 422, 'chart_refused')['message']);
        // A team on a box with more than 6 boxes under it is refused.
        $this->team($ceo, $lead, null)->assertOk();
        $this->w($ceo, 'PATCH', "chart/boxes/{$loose}", ['parent_id' => $lead])->assertOk();
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($this->team($ceo, $lead, ['name' => 'Glow', 'pages' => []]), 422, 'chart_refused')['message']);
        // A third Team Leader box can't join a team.
        $this->w($ceo, 'PATCH', "chart/boxes/{$loose}", ['parent_id' => null])->assertOk();
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        $mgr = $this->boxOf($lead)['parent_id'];
        $l2 = $this->box($ceo, 'TL 2', $mgr);
        $l3 = $this->box($ceo, 'TL 3', $mgr);
        $this->team($ceo, $l2, ['join' => $lead])->assertOk();
        $this->assertSame(OrgChart::leadersFull('Glow'), $this->refusal($this->team($ceo, $l3, ['join' => $lead]), 422, 'chart_refused')['message']);
        // "Remove team" keeps the boxes.
        $this->team($ceo, $l2, null)->assertOk();
        $this->team($ceo, $lead, null)->assertOk();
        $this->assertNotNull($this->boxOf($staff[0]));
    }

    public function test_S_419_3_lines_and_a_box_removed_with_boxes_under_it(): void
    {
        [$ceo, $top, $mgr, $lead] = $this->setup419();
        $s1 = $this->box($ceo, 'S1', $lead);
        $s2 = $this->box($ceo, 'S2', $lead);
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        // Draw: connect S2 under the manager (its old line up is replaced); delete: S2 becomes not connected.
        $this->w($ceo, 'PATCH', "chart/boxes/{$s2}", ['parent_id' => $mgr])->assertOk();
        $this->assertSame($mgr, $this->boxOf($s2)['parent_id']);
        $r = $this->w($ceo, 'PATCH', "chart/boxes/{$s2}", ['parent_id' => null])->assertOk();
        $this->assertNull($this->boxOf($s2)['parent_id']);
        $org = $this->api('GET', 'chart?org=1', null, $ceo)->json('org');
        $this->assertSame([$s2], $org['unconnected'], 'the CEO box is the real top; S2 is not connected');

        // Remove the Team Leader box (vacant, a team, a box under it): S1 moves up to the manager; the team is removed and its
        // page is in no team.
        $this->w($ceo, 'DELETE', "chart/boxes/{$lead}", [])->assertOk();
        $this->assertNull($this->boxOf($lead));
        $this->assertSame($mgr, $this->boxOf($s1)['parent_id']);
        $this->assertSame([], $this->api('GET', 'chart?org=1', null, $ceo)->json('org.teams'));
        // Remove the top box's child chain root: the manager's boxes go up to the CEO box; a box with no boss: not connected.
        $this->w($ceo, 'DELETE', "chart/boxes/{$mgr}", [])->assertOk();
        $this->assertSame($top, $this->boxOf($s1)['parent_id']);
        // Spec 419b: a filled box can be removed too (its person goes back to not on the chart; S1 becomes not connected).
        $this->w($ceo, 'DELETE', "chart/boxes/{$top}", [])->assertOk();
        $this->assertNull($this->boxOf($top));
        $this->assertNull($this->boxOf($s1)['parent_id']);
    }

    public function test_S_419_4_page_access_by_role_and_an_unconnected_box_sees_none(): void
    {
        [$ceo, $top, $mgr, $lead] = $this->setup419();
        $mkt = $this->person('likha', 'Marketing - OIC', name: 'Mila Marketing');
        $enc = $this->person('likha', 'Data Encoder', name: 'Edu Encoder');
        $loose = $this->person('likha', 'Marketing Staff 1', name: 'Lou Loose');
        $nobody = $this->person('likha', 'Marketing Staff 1', name: 'Noel Nobody');
        $this->fill($ceo, $lead, $mkt);
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        $staff = $this->box($ceo, 'Staff', $lead);
        $this->fill($ceo, $staff, $loose);

        // Switch OFF: as before (team members their team, the rest every page).
        TeamPages::setByChart('likha', false);
        $this->assertSame(['Alpha FB'], $this->sees($mkt));
        $this->assertNull($this->sees($enc));
        $this->assertNull($this->sees($nobody));
        $this->assertNull($this->sees($ceo));

        TeamPages::setByChart('likha', true);
        $this->assertNull($this->sees($ceo), 'CEO all');
        $this->assertNull($this->sees($enc), 'a role with "Sees all pages" (Data Encoder, default on) sees every page, not placed');
        $this->assertSame(['Alpha FB'], $this->sees($mkt), 'marketing in a team: team pages');
        $this->assertSame(['Alpha FB'], $this->sees($loose));
        $this->assertSame([], $this->sees($nobody), 'not placed: none');

        // Delete the line above the team leader: that box is not connected and sees none (never every page).
        $this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['parent_id' => null])->assertOk();
        $this->assertSame([], $this->sees($mkt));
        // Even on the team level, or with no level at all: not connected is not placed.
        $this->level($ceo, $lead, 'team-leader')->assertOk();
        $this->assertSame([], $this->sees($mkt));
        // Only the top level opens every page by position.
        $this->team($ceo, $lead, null)->assertOk();
        $this->level($ceo, $lead, 'ceo')->assertOk();
        $this->assertNull($this->sees($mkt));

        // Turning "Sees all pages" off for Data Encoder: not placed now sees none; the CEO can't be turned off.
        $this->w($ceo, 'PUT', 'chart/roles', ['see_all' => ['Data Encoder' => false, 'CEO' => false]])->assertOk();
        $this->assertSame([], $this->sees($enc));
        $this->assertNull($this->sees($ceo));
        $this->assertFalse(RolePageAccess::seesAll('likha', 'Data Encoder'));
        $this->assertTrue(RolePageAccess::seesAll('incepxion', 'Data Encoder'), 'per company');
        // Marketing turned on sees every page.
        $this->actingAs($ceo)->putJson('/org-chart/roles', ['see_all' => ['Marketing Staff 1' => true], 'version' => $this->ver()])->assertOk();
        $this->assertNull($this->sees($nobody));
        // Only the Owner and the CEO change it; an unknown role is refused.
        $this->refusal($this->w($mkt, 'PUT', 'chart/roles', ['see_all' => ['Data Encoder' => true]]), 403, 'forbidden');
        $this->assertSame(RolePageAccess::UNKNOWN_ROLE, $this->refusal($this->w($ceo, 'PUT', 'chart/roles', ['see_all' => ['Nope' => true]]), 422, 'chart_refused')['message']);
        // The answers carry each role's setting for the bot.
        $rows = collect($this->api('GET', 'chart?org=1', null, $ceo)->json('org.roles_see_all'))->keyBy('role');
        $this->assertSame(['role' => 'CEO', 'sees_all' => true, 'fixed' => true], $rows['CEO']);
        $this->assertFalse($rows['Data Encoder']['sees_all']);
        $this->assertTrue($rows['Marketing Staff 1']['sees_all']);
        $this->assertFalse($rows['Marketing - OIC']['sees_all']);
    }

    public function test_S_419_5_branch_editors_edit_only_their_branch(): void
    {
        [$ceo, $top, $mgr, $lead] = $this->setup419();
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Olive OIC');
        $this->fill($ceo, $lead, $oic);
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        $s1 = $this->box($ceo, 'S1', $lead);
        $staff = $this->person('likha', 'Marketing Staff 1', name: 'Sam Staff');
        // Inside the branch: place a person, add and remove a box, move a box within it, delete a line.
        $this->w($oic, 'PATCH', "chart/boxes/{$s1}", ['save' => true, 'user_id' => $staff->id, 'title' => 'Staff A'])->assertOk();
        $s2 = $this->box($oic, 'S2', $lead);
        $this->w($oic, 'PATCH', "chart/boxes/{$s2}", ['parent_id' => $s1])->assertOk();
        $this->w($oic, 'DELETE', "chart/boxes/{$s2}", [])->assertOk();
        // Outside: the manager's box, a box at the top, their own box, their own team's pages.
        $this->refusal($this->w($oic, 'PATCH', "chart/boxes/{$mgr}", ['save' => true, 'title' => 'X']), 403, 'forbidden');
        $this->refusal($this->w($oic, 'POST', 'chart/boxes', ['title' => 'X', 'parent_id' => null, 'add_key' => str_repeat('b', 32)]), 403, 'forbidden');
        $this->refusal($this->w($oic, 'PATCH', "chart/boxes/{$lead}", ['save' => true, 'title' => 'Mine']), 403, 'forbidden');
        $this->refusal($this->team($oic, $lead, ['name' => 'Glow', 'pages' => ['alpha fb', 'beta fb']]), 403, 'forbidden');
        $this->refusal($this->w($oic, 'PATCH', "chart/boxes/{$s1}", ['parent_id' => $mgr]), 403, 'forbidden');
        // A manager over the team changes the team's pages.
        $boss = $this->person('likha', 'Marketing Manager', name: 'Max Manager');
        $this->fill($ceo, $mgr, $boss);
        $this->team($boss, $lead, ['name' => 'Glow', 'pages' => ['alpha fb', 'beta fb']])->assertOk();
    }

    public function test_S_419_6_every_change_writes_one_history_row_and_history_follows_the_branch(): void
    {
        [$ceo, $top, $mgr, $lead] = $this->setup419();
        DB::table('org_change_logs')->delete();
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Olive OIC');
        $count = fn () => DB::table('org_change_logs')->count();
        $last = fn () => DB::table('org_change_logs')->orderByDesc('id')->first();

        $s1 = $this->box($ceo, 'S1', $lead);
        $this->assertSame(['box_added', 1], [$last()->action, $count()]);
        $this->assertSame((int) $ceo->id, (int) $last()->actor_id);
        $this->assertSame('likha', $last()->company);
        $this->fill($ceo, $lead, $oic);
        $this->assertSame(['person_placed', null, 'Olive OIC', 2], [$last()->action, $last()->before, $last()->after, $count()]);
        $this->w($ceo, 'PATCH', "chart/boxes/{$s1}", ['title' => 'Staff A']);
        $this->assertSame(['box_renamed', 'S1', 'Staff A'], [$last()->action, $last()->before, $last()->after]);
        $this->w($ceo, 'PATCH', "chart/boxes/{$s1}", ['parent_id' => $mgr]);
        $this->assertSame(['box_moved', 'under "Team Leader"', 'under "Manager"'], [$last()->action, $last()->before, $last()->after]);
        $this->w($ceo, 'PATCH', "chart/boxes/{$s1}", ['parent_id' => null]);
        $this->assertSame('line_deleted', $last()->action);
        $this->w($ceo, 'PATCH', "chart/boxes/{$s1}", ['parent_id' => $lead]);
        $this->assertSame('line_drawn', $last()->action);
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb']]);
        $this->assertSame(['team_made', 'Glow: Alpha FB'], [$last()->action, $last()->after]);
        $this->team($ceo, $lead, ['name' => 'Glow', 'pages' => ['alpha fb', 'beta fb']]);
        $this->assertSame(['team_pages_changed', 'Alpha FB', 'Alpha FB, Beta FB'], [$last()->action, $last()->before, $last()->after]);
        $this->level($ceo, $s1, 'staff');
        $this->assertSame('level_changed', $last()->action);
        $n = $count();
        $this->w($ceo, 'PATCH', "chart/boxes/{$lead}", ['user_id' => null]);
        $this->assertSame(['person_removed', $n + 1], [$last()->action, $count()]);
        TeamPages::setByChart('likha', true);
        $this->assertSame(['page_access_on', 'switch'], [$last()->action, $last()->kind]);
        $this->w($ceo, 'PUT', 'chart/roles', ['see_all' => ['QA' => false]])->assertOk();
        $this->assertSame(['sees_all_changed', 'QA', 'On', 'Off'], [$last()->action, $last()->subject, $last()->before, $last()->after]);
        $this->team($ceo, $lead, null);
        $this->assertSame('team_removed', $last()->action);
        $this->w($ceo, 'DELETE', "chart/boxes/{$s1}", []);
        $this->assertSame('box_removed', $last()->action);

        // History: the CEO sees everything; the OIC (boxes under them) only their branch; a staff member nothing (403).
        $this->fill($ceo, $lead, $oic);
        $s2 = $this->box($ceo, 'S2', $lead);
        $all = $this->api('GET', 'chart/history', null, $ceo)->assertOk()->json('history');
        $this->assertSame('box_added', $all[0]['action']);
        $this->assertSame('Box added', $all[0]['label']);
        $this->assertSame('Cora CEO', $all[0]['actor']);
        $mine = $this->api('GET', 'chart/history', null, $oic)->assertOk()->json('history');
        $this->assertNotEmpty($mine);
        foreach ($mine as $row) $this->assertNotSame('page_access_on', $row['action']);
        $this->assertContains($s2, array_column($mine, 'box_id'));
        $this->assertNotContains($lead, array_column($mine, 'box_id'), 'their own box is not below them');
        $this->assertSame(['switch'], array_values(array_unique(array_column($this->actingAs($ceo)->getJson('/org-chart/history?kind=switch')->json('history'), 'kind'))));
        $staff = $this->person('likha', 'Marketing Staff 1', name: 'Sam Staff');
        $this->refusal($this->api('GET', 'chart/history', null, $staff), 403, 'forbidden');
        $this->assertSame(ChartLog::LABELS['line_drawn'], 'Line drawn');
    }

    public function test_S_419_7_existing_chart_shapes_read_the_same(): void
    {
        // The live shapes: Likha 10 boxes with a team on the Team Leader box, Incepxion 1 box. No data move: stored as is,
        // read as is, no new key in a box.
        $likha = ['v' => 1, 'boxes' => [], 'adds' => []];
        $ids = [];
        for ($i = 0; $i < 10; $i++) $ids[] = sprintf('%012x', $i + 1);
        foreach ($ids as $i => $id) $likha['boxes'][] = ['id' => $id, 'title' => 'Box ' . $i, 'parent_id' => $i === 0 ? null : ($i < 3 ? $ids[0] : $ids[2]), 'user_id' => null];
        $likha['org'] = OrgChart::defaultOrg();
        $likha['org']['boxes'][$ids[2]] = ['level' => 'team-leader', 'team' => ['name' => 'Glow', 'pages' => ['Alpha FB']]];
        $chart = OrgChart::fromStored(json_encode($likha));
        $this->assertNotNull($chart);
        $this->assertSame($likha, $chart->toArray());
        $inc = ['v' => 1, 'boxes' => [['id' => 'aaaaaaaaaaaa', 'title' => 'CEO', 'parent_id' => null, 'user_id' => null]], 'adds' => []];
        $this->assertSame($inc, OrgChart::fromStored(json_encode($inc))->toArray());
        // A stored role map with the old spelling still reads.
        $old = $likha;
        $old['org']['roles'] = ['CEO' => 'ceo', 'Marketing' => 'staff'];
        $this->assertSame('staff', OrgChart::fromStored(json_encode($old))->org()['roles']['Marketing Staff 1']);
    }
}

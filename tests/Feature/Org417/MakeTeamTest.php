<?php

namespace Tests\Feature\Org417;

use App\Models\User;
use App\Support\OrgChart\ChartRefused;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Org411\Org411TestCase;

require_once __DIR__ . '/../Org411/Org411TestCase.php';

/**
 * Spec 417: "Make team" on a Team Leader's box. A team is made on one box with a name and its pages (one save); every box
 * under it is a member; a second Team Leader box can join the same team; "Remove team" on a Team Leader box. Stored in
 * the chart's own org part (no new table): the first box holds the team as before 417, a joined box holds
 * `{"with": "<that box>"}`. The commission rule is stored with the team, dated, and is off. Every name is made up.
 */
class MakeTeamTest extends Org411TestCase
{
    /** [ceo, leadA, leadB, staffA, staffB, a, b, sa, sb, top]: two Team Leader boxes (no level set) with a staff box each. */
    private function chart(): array
    {
        $this->fbPage('Alpha FB', '1001');
        $this->fbPage('Beta FB', '1003');
        $this->fbPage('Gamma FB', '1005');
        $ceo = $this->person('likha', 'CEO');
        $leadA = $this->person('likha', 'Marketing - OIC', name: 'Lea Lead');
        $leadB = $this->person('likha', 'Marketing - OIC', name: 'Leo Lead');
        $staffA = $this->person('likha', 'Marketing', name: 'Ana Staff');
        $staffB = $this->person('likha', 'Marketing', name: 'Ben Staff');
        $top = $this->box($ceo, 'CEO');
        $this->fill($ceo, $top, $ceo);
        $a = $this->box($ceo, 'Team Leader A', $top);
        $b = $this->box($ceo, 'Team Leader B', $top);
        $sa = $this->box($ceo, 'Staff A', $a);
        $sb = $this->box($ceo, 'Staff B', $b);
        $this->fill($ceo, $a, $leadA);
        $this->fill($ceo, $b, $leadB);
        $this->fill($ceo, $sa, $staffA);
        $this->fill($ceo, $sb, $staffB);

        return [$ceo, $leadA, $leadB, $staffA, $staffB, $a, $b, $sa, $sb, $top];
    }

    private function org(User $actor): array
    {
        return $this->api('GET', 'chart?org=1', null, $actor)->assertOk()->json('org');
    }

    public function test_S_417_1_make_team_on_a_team_leader_box_makes_every_box_under_it_a_member(): void
    {
        [$ceo, $leadA, , $staffA, $staffB, $a, $b, $sa, , $top] = $this->chart();

        // A Team Leader box is one on the team level, or with no level whose person's role is on the team level.
        $org = $this->org($ceo);
        $this->assertSame([$a, $b], $org['leader_boxes']);
        $this->assertSame([], $org['teams']);

        $r = $this->team($ceo, $a, ['name' => 'Glow', 'pages' => ['alpha fb', 'beta fb']])->assertOk();
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'Glow', 'pages' => ['Alpha FB', 'Beta FB']]], $r->json("org.boxes.{$a}"));
        $today = now()->toDateString();
        $rule = ['from' => $today, 'base' => 'prof_profit', 'team' => 5, 'leaders' => 2.5, 'members' => 2.5, 'member_divisor' => 6];
        $this->assertEquals([['box_id' => $a, 'name' => 'Glow', 'leaders' => [$a], 'commission' => ['active' => false, 'rules' => [$rule]]]], $r->json('org.teams'));
        $this->assertEquals([$rule], $this->stored()['org']['boxes'][$a]['team']['commission'], 'the rule is stored with the team, dated today');

        // Every box under it is a member: the staff sees the team's pages; the lead too.
        $this->assertSame(['Alpha FB', 'Beta FB'], $this->sees($staffA));
        $this->assertSame(['Alpha FB', 'Beta FB'], $this->sees($leadA));
        $this->assertNull($this->sees($staffB), 'not in a team: every page, as before');

        // Moving a box out of the team takes it out; moving it under the Team Leader box puts it back.
        $this->w($ceo, 'PATCH', "chart/boxes/{$sa}", ['parent_id' => $top])->assertOk();
        $this->assertNull($this->sees($staffA));
        $this->w($ceo, 'PATCH', "chart/boxes/{$sa}", ['parent_id' => $a])->assertOk();
        $this->assertSame(['Alpha FB', 'Beta FB'], $this->sees($staffA));

        // A box below a team can't make one (teams don't nest), as before.
        $this->assertSame(OrgChart::TEAM_NESTED, $this->refusal($this->team($ceo, $sa, ['name' => 'Inner', 'pages' => []]), 422, 'chart_refused')['message']);
        // Saving again keeps the dated rule (no second rule).
        $this->team($ceo, $a, ['name' => 'Glow PH', 'pages' => ['alpha fb']])->assertOk();
        $this->assertEquals([$rule], $this->stored()['org']['boxes'][$a]['team']['commission']);
    }

    public function test_S_417_2_a_second_team_leader_box_joins_the_same_team(): void
    {
        [$ceo, $leadA, $leadB, $staffA, $staffB, $a, $b, $sa, $sb] = $this->chart();
        $this->team($ceo, $a, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();

        $r = $this->team($ceo, $b, ['join' => $a])->assertOk();
        $this->assertSame(['with' => $a], $this->stored()['org']['boxes'][$b]['team'], 'the joined box points at the team\'s first box');
        $this->assertSame('team-leader', $this->stored()['org']['boxes'][$b]['level']);
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'Glow', 'pages' => ['Alpha FB'], 'with' => $a]], $r->json("org.boxes.{$b}"));
        $this->assertSame([$a, $b], $r->json('org.teams.0.leaders'));
        $this->assertSame($a, array_column($r->json('org.pages'), 'team_box_id', 'name')['Alpha FB'], 'the pages stay with the team\'s first box');

        // Both Team Leader boxes and every box under either see the team's pages.
        foreach ([$leadA, $leadB, $staffA, $staffB] as $person) $this->assertSame(['Alpha FB'], $this->sees($person));

        // Changing the team on either box changes the one team.
        $this->team($ceo, $b, ['name' => 'Glow Two', 'pages' => ['alpha fb', 'gamma fb']])->assertOk();
        $this->assertSame(['with' => $a], $this->stored()['org']['boxes'][$b]['team']);
        $this->assertSame(['Alpha FB', 'Gamma FB'], $this->stored()['org']['boxes'][$a]['team']['pages']);
        $this->assertSame('Glow Two', $this->stored()['org']['boxes'][$a]['team']['name']);
        $this->assertSame(['Alpha FB', 'Gamma FB'], $this->sees($staffB));

        // Joining again changes nothing; a box under the team can't join it, nor a team box join another team.
        $v = $this->ver();
        $this->team($ceo, $b, ['join' => $a])->assertOk();
        $this->assertSame($v, $this->ver());
        $this->assertSame(OrgChart::TEAM_NESTED, $this->refusal($this->team($ceo, $sa, ['join' => $b]), 422, 'chart_refused')['message']);
        $c = $this->box($ceo, 'Team Leader C', $this->stored()['boxes'][0]['id']);
        $this->team($ceo, $c, ['name' => 'Kusina', 'pages' => ['beta fb']])->assertOk();
        $this->assertSame(OrgChart::OWN_TEAM_FIRST, $this->refusal($this->team($ceo, $c, ['join' => $a]), 422, 'chart_refused')['message']);
        $this->assertSame(OrgChart::NO_TEAM_TO_JOIN, $this->refusal($this->team($ceo, $c, ['join' => $sa]), 422, 'chart_refused')['message']);
        $this->assertSame(OrgChart::NO_TEAM_TO_JOIN, $this->refusal($this->team($ceo, $c, ['join' => 'nope']), 422, 'chart_refused')['message']);
    }

    public function test_S_417_3_remove_team_on_one_team_leader_box_leaves_the_team_with_the_other(): void
    {
        [$ceo, , , $staffA, $staffB, $a, $b, $sa] = $this->chart();
        $this->team($ceo, $a, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        $rule = $this->stored()['org']['boxes'][$a]['team']['commission'];
        $this->team($ceo, $b, ['join' => $a])->assertOk();

        // The first box leaves: the team, its pages and its rule move to the other box.
        $r = $this->team($ceo, $a, null)->assertOk();
        $stored = $this->stored()['org']['boxes'];
        $this->assertNull($stored[$a]['team']);
        $this->assertSame(['name' => 'Glow', 'pages' => ['Alpha FB'], 'commission' => $rule], $stored[$b]['team']);
        $this->assertSame([['box_id' => $b, 'leaders' => [$b]]], array_map(fn ($t) => ['box_id' => $t['box_id'], 'leaders' => $t['leaders']], $r->json('org.teams')));
        $this->assertNull($this->sees($staffA), 'out of the team');
        $this->assertSame(['Alpha FB'], $this->sees($staffB));

        // A joined box leaves: the team stays with the first box.
        $this->team($ceo, $a, ['join' => $b])->assertOk();
        $this->team($ceo, $a, null)->assertOk();
        $this->assertSame(['Alpha FB'], $this->stored()['org']['boxes'][$b]['team']['pages']);
        $this->assertNull($this->stored()['org']['boxes'][$a]['team']);

        // The last box: the team is gone, its pages are "last held" by that box, as before 417.
        $this->team($ceo, $b, null)->assertOk();
        $this->assertSame([], $this->org($ceo)['teams']);
        $this->assertSame(['alpha fb' => $b], $this->stored()['org']['held']);
        // A box with a team (first or joined) is removed only after its team.
        $this->team($ceo, $b, ['name' => 'Glow', 'pages' => []])->assertOk();
        $this->team($ceo, $a, ['join' => $b])->assertOk();
        $this->w($ceo, 'PATCH', "chart/boxes/{$sa}", ['parent_id' => null])->assertOk();
        $this->w($ceo, 'PATCH', "chart/boxes/{$a}", ['user_id' => null])->assertOk();
        // Spec 419: a box with a team can go: a shared team goes on with the other Team Leader box.
        $this->w($ceo, 'DELETE', "chart/boxes/{$a}", [])->assertOk();
        $this->assertSame('Glow', $this->stored()['org']['boxes'][$b]['team']['name']);
        $this->assertArrayNotHasKey($a, $this->stored()['org']['boxes']);
    }

    public function test_S_417_4_existing_teams_read_the_same_without_a_data_move(): void
    {
        [$ceo, $leadA, , $staffA, , $a, $b, , $sb] = $this->chart();
        // A chart saved before 417: a team on a box, no commission, no joined box.
        $before = $this->stored();
        $before['org'] = ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => 'team-leader', 'roles' => OrgChart::DEFAULT_ROLES,
            'boxes' => [$a => ['level' => 'team-leader', 'team' => ['name' => 'Glow', 'pages' => ['Alpha FB']]], $sb => ['level' => 'staff', 'team' => null]],
            'held' => ['beta fb' => $a]];
        $json = OrgChart::encode($before);
        DB::table('app_settings')->where('key', 'company.likha.org_chart')->update(['value' => $json]);

        $org = $this->org($ceo);
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'Glow', 'pages' => ['Alpha FB']]], $org['boxes'][$a]);
        $this->assertEquals([['box_id' => $a, 'name' => 'Glow', 'leaders' => [$a],
            'commission' => ['active' => false, 'rules' => [['from' => null, 'base' => 'prof_profit', 'team' => 5, 'leaders' => 2.5, 'members' => 2.5, 'member_divisor' => 6]]]]], $org['teams']);
        $this->assertSame([$a, $b], $org['leader_boxes']);
        $this->assertSame(['Alpha FB'], $this->sees($staffA));
        $this->assertSame(['Alpha FB'], $this->sees($leadA));
        $this->assertSame($json, DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'), 'reading moves no data');

        // A later change keeps the old team as it was (it gets no rule until it is saved again).
        $this->level($ceo, $b, 'team-leader')->assertOk();
        $this->assertSame(['name' => 'Glow', 'pages' => ['Alpha FB']], $this->stored()['org']['boxes'][$a]['team']);
        $this->team($ceo, $a, ['name' => 'Glow', 'pages' => ['alpha fb']])->assertOk();
        $this->assertSame(now()->toDateString(), $this->stored()['org']['boxes'][$a]['team']['commission'][0]['from'], 'saved again: dated from then');
    }

    public function test_S_417_5_the_commission_rule_keeps_its_history_by_effective_date(): void
    {
        $chart = OrgChart::parse(['v' => 1, 'boxes' => [['id' => 'aaaaaaaaaaaa', 'title' => 'TL', 'parent_id' => null, 'user_id' => null]], 'adds' => []]);
        $pages = ['p1' => 'P1'];
        $chart = $chart->setTeam('aaaaaaaaaaaa', OrgChart::team(['name' => 'Glow', 'pages' => ['P1']], $pages), $pages, '2026-12-17');
        $this->assertSame([OrgChart::defaultCommission('2026-12-17')], $chart->commission('aaaaaaaaaaaa'));

        $later = ['from' => '2027-02-01', 'base' => 'prof_profit', 'team' => 6, 'leaders' => 3, 'members' => 3, 'member_divisor' => 6];
        $chart = $chart->setCommission('aaaaaaaaaaaa', $later);
        $this->assertSame([OrgChart::defaultCommission('2026-12-17'), $later], $chart->commission('aaaaaaaaaaaa'), 'the old rule is kept');
        $fix = ['from' => '2027-02-01', 'base' => 'prof_profit', 'team' => 5.5, 'leaders' => 2.5, 'members' => 3, 'member_divisor' => 6];
        $chart = $chart->setCommission('aaaaaaaaaaaa', $fix);
        $this->assertSame([OrgChart::defaultCommission('2026-12-17'), $fix], $chart->commission('aaaaaaaaaaaa'), 'the same date replaces its rule');
        $this->assertSame(OrgChart::defaultCommission('2026-12-17'), $chart->commissionOn('aaaaaaaaaaaa', '2027-01-31'));
        $this->assertSame($fix, $chart->commissionOn('aaaaaaaaaaaa', '2027-02-01'));
        $this->assertNull($chart->commissionOn('aaaaaaaaaaaa', '2026-12-16'));

        foreach ([['from' => 'soon'] + $fix, ['team' => -1] + $fix, ['member_divisor' => 0] + $fix, ['base' => 'gross'] + $fix] as $bad) {
            try {
                $chart->setCommission('aaaaaaaaaaaa', $bad);
                $this->fail('refused: ' . json_encode($bad));
            } catch (ChartRefused $e) {
                $this->assertSame(OrgChart::BAD_COMMISSION, $e->getMessage());
            }
        }
        // A stored chart with a broken rule can't be read (as any broken part).
        $raw = $chart->toArray();
        $raw['org']['boxes']['aaaaaaaaaaaa']['team']['commission'][0]['team'] = 'five';
        $this->assertNull(OrgChart::fromStored(OrgChart::encode($raw)));
    }

    public function test_S_417_6_the_org_chart_page_makes_joins_and_removes_teams_as_the_api_does(): void
    {
        [$ceo, , , , $staffB, $a, $b] = $this->chart();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);

        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent();
        // Spec 419: Make team with the Team Leader and its pages only; the members are the boxes under it (the spec 417
        // amendment 1 card and its people form are gone).
        foreach (['Make team', 'Edit team', 'Join an existing team', 'Team Leader: ', 'Team members are the boxes under the Team Leader', 'Commission (off)', 'Remove team',
            'Save team', 'Join team'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        foreach (['No second OIC', 'Facebook Pages assigned to ', 'Marketing staff'] as $gone) {
            $this->assertStringNotContainsString($gone, $html . file_get_contents(public_path('js/org-chart-lib.js')), $gone);
        }

        $this->actingAs($ceo)->json('PATCH', "/org-chart/boxes/{$a}", ['team' => ['name' => 'Glow', 'pages' => ['alpha fb']], 'version' => $this->ver()])->assertOk();
        $r = $this->actingAs($ceo)->json('PATCH', "/org-chart/boxes/{$b}", ['team' => ['join' => $a], 'version' => $this->ver()])->assertOk();
        $this->assertSame([$a, $b], $r->json('org.teams.0.leaders'));
        $this->assertSame(['Alpha FB'], $this->sees($staffB));
        $this->actingAs($ceo)->json('PATCH', "/org-chart/boxes/{$b}", ['team' => null, 'version' => $this->ver()])->assertOk();
        $this->assertNull($this->sees($staffB));

        // The same refusal on the page and the API.
        $page = $this->actingAs($ceo)->json('PATCH', "/org-chart/boxes/{$b}", ['team' => ['join' => $b], 'version' => $this->ver()]);
        $api = $this->team($ceo, $b, ['join' => $b]);
        $this->assertSame([422, 'chart_refused', OrgChart::NO_TEAM_TO_JOIN], [$page->status(), $page->json('error'), $page->json('message')]);
        $this->assertSame([$api->status(), $api->json('error'), $api->json('message')], [$page->status(), $page->json('error'), $page->json('message')]);
    }

    public function test_S_417_7_a_manager_joins_and_edits_only_teams_in_their_part(): void
    {
        $this->pages();
        [$ceo, $manager, , , $a, $b, $m] = $this->teams();
        $this->team($ceo, $b, ['name' => 'Outside', 'pages' => ['beta fb']])->assertOk();
        $a2 = $this->box($ceo, 'Team A2', $m);
        $this->team($manager, $a, ['name' => 'Inside', 'pages' => ['alpha fb']])->assertOk();
        $this->team($manager, $a2, ['join' => $a])->assertOk();
        $this->assertSame([$a, $a2], collect($this->org($ceo)['teams'])->firstWhere('name', 'Inside')['leaders']);

        // A team whose Team Leader box is outside their part: not theirs to join.
        $this->team($manager, $a2, null)->assertOk();
        $this->refusal($this->team($manager, $a2, ['join' => $b]), 403, 'forbidden');
        $this->assertNull($this->stored()['org']['boxes'][$a2]['team']);
    }

    public function test_S_417_8_the_store_view_lists_each_team_once_in_chart_order(): void
    {
        [$ceo, , , , , $a, $b] = $this->chart();
        $this->team($ceo, $b, ['name' => 'Second', 'pages' => []])->assertOk();
        $this->team($ceo, $a, ['name' => 'First', 'pages' => ['alpha fb']])->assertOk();
        [$chart] = OrgChartStore::read('likha');
        $this->assertSame(['First', 'Second'], array_column(OrgChartStore::orgView($chart, 'likha')['teams'], 'name'));
        $this->assertSame([$a, $b], $chart->teamBoxes());
        $this->assertSame($a, $chart->leadOf($a));
        $this->assertNull($chart->leadOf($this->stored()['boxes'][0]['id']));
    }
}

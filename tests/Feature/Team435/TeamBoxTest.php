<?php

namespace Tests\Feature\Team435;

use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\OrgPlaces;
use App\Support\OrgChart\TeamPages;
use App\Support\OrgChart\TeamRoster;

require_once __DIR__ . '/Team435TestCase.php';

/**
 * Spec 435: the Team box, one box with slots for 2 Team Leaders and 6 members. Kept in the chart's own rows (no new
 * table): the Team box is a box holding the team with `kind: "team"`; each filled slot is a box under it with `slot`
 * ("leader" | "member"), so every team rule reads its people as the people of an old-style team.
 */
final class TeamBoxTest extends Team435TestCase
{
    public function test_S_435_1_add_a_box_as_a_team_box_with_a_default_name_and_no_pages(): void
    {
        $w = $this->world();
        $r = $this->addCard($w['ceo'], $w['m2'])->assertOk();
        $card = end($this->stored()['boxes']);
        $this->assertSame(['id' => $card['id'], 'title' => 'Team 2', 'parent_id' => $w['m2'], 'user_id' => null], $card, '"Team <n>": one more than the teams there are');
        $meta = $this->stored()['org']['boxes'][$card['id']];
        $this->assertSame('team', $meta['kind']);
        $this->assertSame('team-leader', $meta['level']);
        $this->assertSame(['Team 2', []], [$meta['team']['name'], $meta['team']['pages']], 'Pages default as Make team: none');
        $entry = collect($r->json('org.teams'))->firstWhere('box_id', $card['id']);
        $this->assertSame(['kind' => 'team', 'slots' => ['leaders' => [], 'members' => []], 'max_leaders' => 2, 'max_members' => 6],
            array_intersect_key($entry, array_flip(['kind', 'slots', 'max_leaders', 'max_members'])));

        // A name and pages given; the same add again makes nothing.
        $key = bin2hex(random_bytes(16));
        $body = ['kind' => 'team', 'parent_id' => $w['m2'], 'add_key' => $key, 'title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]];
        $this->w($w['ceo'], 'POST', 'chart/boxes', $body)->assertOk();
        $count = count($this->stored()['boxes']);
        $this->w($w['ceo'], 'POST', 'chart/boxes', $body)->assertOk();
        $this->assertCount($count, $this->stored()['boxes']);
        $north = end($this->stored()['boxes'])['id'];
        $this->assertSame(['Beta FB'], $this->stored()['org']['boxes'][$north]['team']['pages']);

        // Bad bodies and the team rules.
        $this->refusal($this->addCard($w['ceo'], $w['m2'], ['kind' => 'group']), 422, 'invalid');
        $this->refusal($this->addCard($w['ceo'], $w['m2'], ['user_id' => $w['ana']->id]), 422, 'invalid');
        $this->assertSame(OrgChart::TEAM_NESTED, $this->refusal($this->addCard($w['ceo'], $w['lead']), 422, 'chart_refused')['message']);
        // A Person box is added as before (kind "person" or none).
        $this->w($w['ceo'], 'POST', 'chart/boxes', ['kind' => 'person', 'title' => 'Helper', 'parent_id' => $w['m1'], 'add_key' => bin2hex(random_bytes(16))])->assertOk();
        $this->assertSame(['level', 'team'], array_keys($this->stored()['org']['boxes'][end($this->stored()['boxes'])['id']] ?? ['level' => null, 'team' => null]));
    }

    public function test_S_435_3_a_slot_is_picked_changed_and_emptied(): void
    {
        $w = $this->world();
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North']);
        $leader = $this->seat($w['ceo'], $card, 'leader', $w['ana']);
        $member = $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $this->assertSame([[$w['ana']->id], [$w['staff'][0]->id]], $this->people($card));
        $this->assertSame(['Team Leader', $card, 'team-leader'], [$this->boxRow($leader)['title'], $this->boxRow($leader)['parent_id'], $this->levelOf($leader)]);
        $this->assertSame(['Marketing Staff', $card, 'staff'], [$this->boxRow($member)['title'], $this->boxRow($member)['parent_id'], $this->levelOf($member)]);

        // Change: the slot keeps its box, the person before is in no box.
        $this->slot($w['ceo'], $card, 'leader', $leader, $w['bea']->id)->assertOk();
        $this->assertSame([[$w['bea']->id], [$w['staff'][0]->id]], $this->people($card));
        $this->assertSame($leader, $this->chart()->boxOf($w['bea']->id)['id']);
        $this->assertNull($this->chart()->boxOf($w['ana']->id));

        // Remove from team: the slot goes, its person is back in People not on the chart.
        $org = $this->slot($w['ceo'], $card, 'member', $member, null)->assertOk()->json('org');
        $this->assertSame([[$w['bea']->id], []], $this->people($card));
        $this->assertNull($this->boxRow($member));
        $this->assertContains($w['staff'][0]->id, array_column($this->api('GET', 'chart?org=1', null, $w['ceo'])->json('org.unplaced'), 'id'));
        $this->assertSame([], collect($org['teams'])->firstWhere('box_id', $card)['slots']['members']);

        // A slot of another role or team is not this slot.
        $this->assertSame(OrgChart::NO_SLOT, $this->refusal($this->slot($w['ceo'], $card, 'member', $leader, $w['ana']->id), 422, 'chart_refused')['message']);
        $this->refusal($this->slot($w['ceo'], $card, 'boss', null, $w['ana']->id), 422, 'invalid');
        $this->assertSame(OrgChart::NOT_A_CARD, $this->refusal($this->slot($w['ceo'], $w['lead'], 'member', null, $w['ana']->id), 422, 'chart_refused')['message']);
    }

    public function test_S_435_4_slot_people_are_team_leaders_and_members_for_every_rule(): void
    {
        $w = $this->world();
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]]);
        $la = $this->seat($w['ceo'], $card, 'leader', $w['ana']);
        $lb = $this->seat($w['ceo'], $card, 'leader', $w['bea']);
        $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $this->seat($w['ceo'], $card, 'member', $w['staff'][1]);

        // Page access: the team's pages for its leaders and members; everyone else as before.
        foreach (['ana', 'bea'] as $k) $this->assertSame(['Beta FB'], $this->sees($w[$k]), $k);
        $this->assertSame(['Beta FB'], $this->sees($w['staff'][0]));
        $this->assertSame(['Beta FB'], $this->sees($w['staff'][1]));
        $this->assertNull($this->sees($w['staff'][5]), 'not placed, switch off: every page as before');
        TeamPages::setByChart('likha', true);
        $this->assertSame(['Beta FB'], $this->sees($w['staff'][1]));
        $this->assertSame(['Beta FB'], $this->sees($w['ana']));
        $this->assertSame([], $this->sees($w['staff'][5]));
        TeamPages::setByChart('likha', false);

        // The roster: the leaders are the boxes of the leader slots; members count as the team's staff.
        $chart = $this->chart();
        $this->assertSame($card, $chart->teamBoxOf($la));
        $this->assertSame(2, TeamRoster::staffCount($chart, $card));
        $teams = collect(OrgChartStore::teams($chart))->keyBy('box_id');
        $this->assertSame([$la, $lb], $teams[$card]['leaders']);
        $this->assertSame([$w['ana']->id, $w['bea']->id], array_column($teams[$card]['slots']['leaders'], 'user_id'));
        $this->assertSame([$w['staff'][0]->id, $w['staff'][1]->id], array_column($teams[$card]['slots']['members'], 'user_id'));
        $this->assertSame(OrgChart::defaultCommission(now()->toDateString())['from'], $teams[$card]['commission']['rules'][0]['from']);

        // Their place on the accounts screen, and the Team filter's team.
        $places = OrgPlaces::of('likha', [$w['ana']->id, $w['staff'][0]->id])['places'];
        $this->assertSame(['North', 'Team Leader'], [$places[$w['ana']->id]['team'], $places[$w['ana']->id]['level']]);
        $this->assertSame(['North', 'Marketing Staff'], [$places[$w['staff'][0]->id]['team'], $places[$w['staff'][0]->id]['level']]);
        $this->assertContains($card, array_column($this->api('GET', 'chart?org=1', null, $w['ceo'])->json('org.teams'), 'box_id'));

        // A Team Leader in a slot edits under the Team box as a Team Leader box does: roles of their members, not of the
        // other leader.
        $assigner = \App\Support\OrgChart\RoleAssigner::of($w['ana']->id, 'Marketing - OIC', 'likha');
        $this->assertSame($card, $assigner->branchBox());
        $this->assertSame([$w['staff'][0]->id, $w['staff'][1]->id], $assigner->branchPeople());
        $this->assertFalse($assigner->inBranch($w['bea']->id));
    }

    public function test_S_435_5_the_limits_are_refused_by_the_server(): void
    {
        $w = $this->world();
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North']);
        $this->seat($w['ceo'], $card, 'leader', $w['ana']);
        $this->seat($w['ceo'], $card, 'leader', $w['bea']);
        $this->assertSame('North already has 2 leaders.', $this->refusal($this->slot($w['ceo'], $card, 'leader', null, $w['cy']->id), 422, 'chart_refused')['message']);
        for ($i = 0; $i < 6; $i++) $this->seat($w['ceo'], $card, 'member', $w['staff'][$i]);
        $this->assertSame('North already has 6 members.', $this->refusal($this->slot($w['ceo'], $card, 'member', null, $w['staff'][6]->id), 422, 'chart_refused')['message']);
        $this->assertSame([2, 6], array_map('count', $this->people($card)));
        $this->assertNull($this->chart()->boxOf($w['staff'][6]->id));
        $this->assertNull($this->chart()->boxOf($w['cy']->id));
    }

    public function test_S_435_6_a_person_already_placed_is_refused_and_nothing_goes_around_the_slots(): void
    {
        $w = $this->world();
        $north = $this->card($w['ceo'], $w['m2'], ['title' => 'North']);
        $south = $this->card($w['ceo'], $w['m1'], ['title' => 'South']);
        $leader = $this->seat($w['ceo'], $north, 'leader', $w['ana']);
        $this->seat($w['ceo'], $north, 'member', $w['staff'][0]);
        $this->fill($w['ceo'], $w['s1'], $w['staff'][6]);
        $msg = fn ($r) => $this->refusal($r, 422, 'chart_refused')['message'];
        $this->assertSame('Ana Oic is a Team Leader of the team "North". Change that team first.', $msg($this->slot($w['ceo'], $south, 'leader', null, $w['ana']->id)));
        $this->assertSame('Mia Staff is a member of the team "North". Change that team first.', $msg($this->slot($w['ceo'], $south, 'member', null, $w['staff'][0]->id)));
        $this->assertSame('Enzo Staff is in the box "Marketing Staff 1". Take them out of it first.', $msg($this->slot($w['ceo'], $north, 'member', null, $w['staff'][6]->id)));
        $this->assertSame([[$w['ana']->id], [$w['staff'][0]->id]], $this->people($north), 'nobody moved');

        // People go into a Team box only through its slots; a slot holds one person, no boxes; a slot stays.
        $this->assertSame(OrgChart::TEAM_BOX_PERSON, $msg($this->w($w['ceo'], 'PATCH', "chart/boxes/{$north}", ['user_id' => $w['bea']->id])));
        $this->assertSame(OrgChart::IN_SLOTS, $msg($this->w($w['ceo'], 'POST', 'chart/boxes', ['title' => 'X', 'parent_id' => $north, 'add_key' => bin2hex(random_bytes(16))])));
        $this->assertSame(OrgChart::SLOT_HOLDS_NO_BOX, $msg($this->w($w['ceo'], 'POST', 'chart/boxes', ['title' => 'X', 'parent_id' => $leader, 'add_key' => bin2hex(random_bytes(16))])));
        $this->assertSame(OrgChart::IN_SLOTS, $msg($this->w($w['ceo'], 'PATCH', "chart/boxes/{$w['s2']}", ['parent_id' => $north])));
        $this->assertSame(OrgChart::SLOT_STAYS, $msg($this->w($w['ceo'], 'PATCH', "chart/boxes/{$leader}", ['parent_id' => $w['m1']])));
        $this->assertSame(OrgChart::SLOT_LEVEL, $msg($this->level($w['ceo'], $leader, 'staff')));
        $this->assertSame(OrgChart::SLOT_HOLDS_NO_BOX, $msg($this->team($w['ceo'], $leader, ['name' => 'Inner', 'pages' => []])));
        $tl = $this->box($w['ceo'], 'Team Leader', $w['m2']);
        $this->assertSame(OrgChart::IN_SLOTS, $msg($this->team($w['ceo'], $tl, ['join' => $north])));
        $this->assertSame(OrgChart::IN_SLOTS, $msg($this->w($w['ceo'], 'PATCH', "chart/boxes/{$tl}", ['parent_id' => $north])), 'no co-leader drop on a Team box');
        $this->assertSame(OrgChart::IN_SLOTS, $msg($this->team($w['ceo'], $north, ['name' => 'North', 'pages' => [], 'oics' => [$w['bea']->id], 'staff' => []])));
    }

    public function test_S_435_7_remove_from_team_remove_team_and_remove_the_box_with_history(): void
    {
        $w = $this->world();
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]]);
        $leader = $this->seat($w['ceo'], $card, 'leader', $w['ana']);
        $this->slot($w['ceo'], $card, 'leader', $leader, $w['bea']->id)->assertOk();
        $member = $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $this->slot($w['ceo'], $card, 'member', $member, null)->assertOk();
        $rows = collect($this->api('GET', 'chart/history?kind=chart', null, $w['ceo'])->json('history'))->whereIn('action', ['slot_filled', 'slot_changed', 'slot_emptied'])->values();
        $this->assertSame([
            ['slot_emptied', 'Removed from a team', 'North', 'Mia Staff (member)', null],
            ['slot_filled', 'Added to a team', 'North', null, 'Mia Staff (member)'],
            ['slot_changed', 'Changed in a team', 'North', 'Ana Oic (Team Leader)', 'Bea Oic (Team Leader)'],
            ['slot_filled', 'Added to a team', 'North', null, 'Ana Oic (Team Leader)'],
        ], $rows->map(fn ($r) => [$r['action'], $r['label'], $r['subject'], $r['before'], $r['after']])->all());

        // Remove team: the Team box goes with its slots; its people are in no box; its page is last held above it.
        $this->seat($w['ceo'], $card, 'member', $w['staff'][1]);
        $this->team($w['ceo'], $card, null)->assertOk();
        $this->assertNull($this->boxRow($card));
        $this->assertNull($this->chart()->boxOf($w['bea']->id));
        $this->assertNull($this->chart()->boxOf($w['staff'][1]->id));
        $this->assertSame($w['m2'], $this->stored()['org']['held'][\App\Support\Company::pageKey('Beta FB')] ?? null);
        $actions = array_column($this->api('GET', 'chart/history?kind=chart', null, $w['ceo'])->json('history'), 'action');
        foreach (['team_removed', 'box_removed', 'slot_emptied'] as $a) $this->assertContains($a, array_slice($actions, 0, 4), $a);

        // "Remove team" from the team form (release) and "Remove the box" do the same.
        foreach (['release', 'delete'] as $how) {
            $c = $this->card($w['ceo'], $w['m2'], ['title' => 'North ' . $how]);
            $this->seat($w['ceo'], $c, 'leader', $w['ana']);
            $how === 'release'
                ? $this->w($w['ceo'], 'PATCH', "chart/boxes/{$c}", ['team' => null, 'release' => true])->assertOk()
                : $this->w($w['ceo'], 'DELETE', "chart/boxes/{$c}", [])->assertOk();
            $this->assertNull($this->boxRow($c), $how);
            $this->assertNull($this->chart()->boxOf($w['ana']->id), $how);
            $this->assertSame([], array_values(array_filter($this->stored()['org']['boxes'], fn ($m) => isset($m['slot']))), $how);
        }
    }

    public function test_S_435_8_old_style_teams_answer_exactly_as_before(): void
    {
        $w = $this->world();
        $this->card($w['ceo'], $w['m2'], ['title' => 'North']);
        $org = $this->api('GET', 'chart?org=1', null, $w['ceo'])->json('org');
        $old = collect($org['teams'])->firstWhere('box_id', $w['lead']);
        $this->assertSame(['box_id', 'name', 'leaders', 'commission'], array_keys($old));
        $this->assertSame(['level', 'team'], array_keys($org['boxes'][$w['lead']]));
        $this->assertContains($w['lead'], $org['leader_boxes']);
    }

    public function test_S_435_10_api_shape_rights_and_company_isolation(): void
    {
        $w = $this->world();
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]]);
        $leader = $this->seat($w['ceo'], $card, 'leader', $w['ana']);
        $member = $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $org = $this->api('GET', 'chart?org=1', null, $w['ceo'])->assertOk()->json('org');
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'North', 'pages' => ['Beta FB']], 'kind' => 'team'], $org['boxes'][$card]);
        $this->assertSame(['level' => 'team-leader', 'team' => null, 'slot' => 'leader', 'team_box' => $card], $org['boxes'][$leader]);
        $this->assertSame(['level' => 'staff', 'team' => null, 'slot' => 'member', 'team_box' => $card], $org['boxes'][$member]);
        $entry = collect($org['teams'])->firstWhere('box_id', $card);
        $this->assertSame(['box_id' => $card, 'name' => 'North', 'leaders' => [$leader],
            'commission' => ['active' => false, 'rules' => $entry['commission']['rules']], 'kind' => 'team',
            'slots' => ['leaders' => [['box_id' => $leader, 'user_id' => $w['ana']->id]], 'members' => [['box_id' => $member, 'user_id' => $w['staff'][0]->id]]],
            'max_leaders' => 2, 'max_members' => 6], $entry);
        $this->assertNotContains($card, $org['leader_boxes']);
        $this->assertNotContains($leader, $org['leader_boxes']);

        // Rights as for a team change; the team's own Team Leader only adds people not on the chart and removes members
        // (TeamBoxLeaderTest); its members read only.
        $this->assertSame(OrgChartStore::LEADER_MEMBERS_ONLY, $this->refusal($this->slot($w['ana'], $card, 'leader', null, $w['bea']->id), 403, 'forbidden')['message']);
        $this->refusal($this->slot($w['staff'][0], $card, 'member', null, $w['staff'][1]->id), 403, 'forbidden');
        // A branch editor above it may: a person in Manager 2's box edits under it.
        $mgr = $this->person('likha', 'Marketing - OIC', name: 'Max Manager');
        $this->fill($w['ceo'], $w['m2'], $mgr);
        $this->slot($mgr, $card, 'member', null, $w['staff'][1]->id)->assertOk();
        $this->card($mgr, $w['m2'], ['title' => 'East']);
        $this->refusal($this->addCard($w['ana'], $w['m2']), 403, 'forbidden');

        // Company isolation: another company's actor never reaches this chart, nor a person of another company a slot.
        $inc = $this->person('incepxion', 'CEO', name: 'Ivy Incepxion');
        $other = $this->person('incepxion', 'Marketing', name: 'Oli Other');
        $before = $this->stored();
        $this->refusal($this->slot($inc, $card, 'member', null, $other->id), 404, 'box_missing');
        $this->assertSame(OrgChartStore::CHOOSE_A_PERSON, $this->refusal($this->slot($w['ceo'], $card, 'member', null, $other->id), 422, 'chart_refused')['message']);
        $this->assertSame($before, $this->stored());
        $this->assertSame(['v' => 1, 'boxes' => [], 'adds' => []], $this->stored('incepxion'));
    }
}

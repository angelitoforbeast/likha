<?php

namespace Tests\Feature\Org417;

use App\Models\User;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamRoster;
use Tests\Feature\Org411\Org411TestCase;

require_once __DIR__ . '/../Org411/Org411TestCase.php';

/**
 * Spec 417 amendment 1: a team is one card, set up in one form: its name, 1 or 2 Marketing OICs, up to 6 marketing
 * staff and its pages. Kept in the chart as before (the first OIC's box holds the team, a second OIC's box joined it, a
 * box per staff member under the first), so page access works as now. Pages belong to the team, not a person. Every
 * name is made up.
 */
class TeamCardTest extends Org411TestCase
{
    /** [ceo, manager box, people (8 Marketing), oic1, oic2] */
    private function setUpChart(): array
    {
        $this->fbPage('Home Finds PH', '2001');
        $this->fbPage('Daily Deals PH', '2002');
        $this->fbPage('Beauty Picks PH', '2003');
        $ceo = $this->person('likha', 'CEO');
        $top = $this->box($ceo, 'CEO');
        $this->fill($ceo, $top, $ceo);
        $mgr = $this->box($ceo, 'Manager', $top);
        $people = [];
        foreach (['Mia', 'Ben', 'Kai', 'Ria', 'Luis', 'Joy', 'Enzo', 'Pia'] as $n) $people[] = $this->person('likha', 'Marketing', name: $n . ' Staff');
        $ana = $this->person('likha', 'Marketing - OIC', name: 'Ana Oic');
        $bea = $this->person('likha', 'Marketing - OIC', name: 'Bea Oic');

        return [$ceo, $mgr, $people, $ana, $bea];
    }

    private function save(User $actor, string $box, array $team, bool $confirm = false): \Illuminate\Testing\TestResponse
    {
        return $this->team($actor, $box, $team, $confirm);
    }

    /** The team's people as stored: [oics, staff] by site id (chart order). */
    private function roster(string $lead): array
    {
        $chart = OrgChart::fromStored(json_encode($this->stored()));
        $leaders = $chart->leadersOf($lead);
        $oics = array_map(fn ($id) => $chart->box($id)['user_id'], $leaders);
        $staff = [];
        foreach (TeamRoster::boxesOf($chart, $lead) as $id) {
            if (!in_array($id, $leaders, true) && $chart->box($id)['user_id'] !== null) $staff[] = $chart->box($id)['user_id'];
        }

        return [$oics, $staff];
    }

    private function lead(string $name): string
    {
        foreach ($this->stored()['org']['boxes'] as $id => $m) {
            if (($m['team']['name'] ?? null) === $name) return (string) $id;
        }
        $this->fail('no team ' . $name);
    }

    public function test_S_417_A1_one_save_makes_the_card_with_its_oics_staff_and_pages(): void
    {
        [$ceo, $mgr, $p, $ana] = $this->setUpChart();
        $r = $this->save($ceo, $mgr, ['name' => 'Team A', 'pages' => ['home finds ph', 'daily deals ph'], 'oics' => [$ana->id],
            'staff' => [$p[0]->id, $p[1]->id, $p[2]->id], 'under' => true])->assertOk();
        $a = $this->lead('Team A');
        $this->assertSame($mgr, $this->stored()['boxes'][array_search($a, array_column($this->stored()['boxes'], 'id'))]['parent_id'], 'the card sits under the Manager');
        $this->assertSame([[$ana->id], [$p[0]->id, $p[1]->id, $p[2]->id]], $this->roster($a));
        $this->assertSame([$a], array_column($r->json('org.teams'), 'box_id'));

        // Page access as before: the OIC and the staff see the team's pages; someone outside every page.
        $this->assertSame(['Daily Deals PH', 'Home Finds PH'], $this->sees($ana));
        $this->assertSame(['Daily Deals PH', 'Home Finds PH'], $this->sees($p[2]));
        $this->assertNull($this->sees($p[3]));
    }

    public function test_S_417_A2_two_oics_share_the_staff_and_the_page_list(): void
    {
        [$ceo, $mgr, $p, $ana, $bea] = $this->setUpChart();
        $this->save($ceo, $mgr, ['name' => 'Team B', 'pages' => ['beauty picks ph'], 'oics' => [$ana->id, $bea->id],
            'staff' => [$p[3]->id, $p[4]->id, $p[5]->id, $p[6]->id, $p[7]->id, $p[0]->id], 'under' => true])->assertOk();
        $b = $this->lead('Team B');
        [$oics, $staff] = $this->roster($b);
        $this->assertSame([$ana->id, $bea->id], $oics);
        $this->assertCount(6, $staff);
        $this->assertSame(['Beauty Picks PH'], $this->sees($bea));
        $this->assertSame(['Beauty Picks PH'], $this->sees($ana));
        $org = $this->api('GET', 'chart?org=1', null, $ceo)->json('org');
        $this->assertCount(2, $org['teams'][0]['leaders']);

        // A 7th is refused with a clear message, and nothing changed.
        $before = $this->stored();
        $r = $this->save($ceo, $b, ['name' => 'Team B', 'pages' => ['beauty picks ph'], 'oics' => [$ana->id, $bea->id],
            'staff' => [$p[3]->id, $p[4]->id, $p[5]->id, $p[6]->id, $p[7]->id, $p[0]->id, $p[1]->id]]);
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($r, 422, 'chart_refused')['message']);
        $this->assertSame($before, $this->stored());
        // Nor by adding a 7th box under the team (spec 419: members are the boxes under the Team Leader).
        $r = $this->w($ceo, 'POST', 'chart/boxes', ['title' => 'Extra', 'parent_id' => $b, 'add_key' => str_repeat('e', 32)]);
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($r, 422, 'chart_refused')['message']);

        // One OIC again: the second OIC's box goes, the staff and pages stay.
        $this->save($ceo, $b, ['name' => 'Team B', 'pages' => ['beauty picks ph'], 'oics' => [$bea->id], 'staff' => [$p[3]->id]])->assertOk();
        [$oics, $staff] = $this->roster($b);
        $this->assertSame([[$bea->id], [$p[3]->id]], [$oics, $staff]);
        $this->assertSame(['Beauty Picks PH'], $this->sees($bea));
        $this->assertNull($this->sees($ana), 'back in "Not in a box"');
        $this->assertNull($this->sees($p[4]));
    }

    public function test_S_417_A3_replacing_people_keeps_the_pages_and_moving_one_page_moves_only_it(): void
    {
        [$ceo, $mgr, $p, $ana, $bea] = $this->setUpChart();
        $this->save($ceo, $mgr, ['name' => 'Team A', 'pages' => ['home finds ph', 'daily deals ph'], 'oics' => [$ana->id], 'staff' => [$p[0]->id], 'under' => true])->assertOk();
        $this->save($ceo, $mgr, ['name' => 'Team B', 'pages' => ['beauty picks ph'], 'oics' => [$bea->id], 'staff' => [$p[1]->id], 'under' => true])->assertOk();
        $a = $this->lead('Team A');
        $b = $this->lead('Team B');

        // Ana is replaced by Ria: both of Team A's pages stay with Team A.
        $this->save($ceo, $a, ['name' => 'Team A', 'pages' => ['home finds ph', 'daily deals ph'], 'oics' => [$p[3]->id], 'staff' => [$p[0]->id]])->assertOk();
        $this->assertSame(['Daily Deals PH', 'Home Finds PH'], $this->sees($p[3]));
        $this->assertNull($this->sees($ana));

        // Daily Deals PH moves to Team B (asked first): Home Finds PH stays with Team A.
        $r = $this->save($ceo, $b, ['name' => 'Team B', 'pages' => ['beauty picks ph', 'daily deals ph'], 'oics' => [$bea->id], 'staff' => [$p[1]->id]]);
        $this->assertSame('pages_held', $this->refusal($r, 422, 'pages_held')['error']);
        $this->save($ceo, $b, ['name' => 'Team B', 'pages' => ['beauty picks ph', 'daily deals ph'], 'oics' => [$bea->id], 'staff' => [$p[1]->id]], true)->assertOk();
        $this->assertSame(['Home Finds PH'], $this->sees($p[0]));
        $this->assertSame(['Beauty Picks PH', 'Daily Deals PH'], $this->sees($p[1]));

        // A staff member of another team moves teams; an OIC of another team is refused.
        $this->save($ceo, $a, ['name' => 'Team A', 'pages' => ['home finds ph'], 'oics' => [$p[3]->id], 'staff' => [$p[0]->id, $p[1]->id]])->assertOk();
        $this->assertSame([[$p[3]->id], [$p[0]->id, $p[1]->id]], $this->roster($a));
        $this->assertSame([[$bea->id], []], $this->roster($b));
        $r = $this->save($ceo, $a, ['name' => 'Team A', 'pages' => ['home finds ph'], 'oics' => [$p[3]->id], 'staff' => [$bea->id]]);
        $this->assertSame('Bea Oic is a Marketing OIC of the team "Team B". Change that team first.', $this->refusal($r, 422, 'chart_refused')['message']);
    }

    public function test_S_417_A4_remove_team_returns_its_people_to_not_in_a_box(): void
    {
        [$ceo, $mgr, $p, $ana, $bea] = $this->setUpChart();
        $this->save($ceo, $mgr, ['name' => 'Team B', 'pages' => ['beauty picks ph'], 'oics' => [$ana->id, $bea->id], 'staff' => [$p[0]->id, $p[1]->id], 'under' => true])->assertOk();
        $b = $this->lead('Team B');
        $boxes = count($this->stored()['boxes']);
        $r = $this->w($ceo, 'PATCH', "chart/boxes/{$b}", ['team' => null, 'release' => true])->assertOk();
        $this->assertSame($boxes - 4, count($this->stored()['boxes']), 'both OIC boxes and both staff boxes went');
        $this->assertSame([], $r->json('org.teams'));
        $unplaced = array_column($r->json('org.unplaced') ?? $this->api('GET', 'chart?org=1', null, $ceo)->json('org.unplaced'), 'id');
        foreach ([$ana, $bea, $p[0], $p[1]] as $person) $this->assertContains($person->id, $unplaced);
        $this->assertSame([], $this->stored()['org']['held'] === [] ? [] : array_diff(array_values($this->stored()['org']['held']), [$mgr]), 'its pages are last held by the box above');
    }

    public function test_S_417_A5_an_old_team_leader_box_becomes_a_card_in_place_and_the_form_checks_its_input(): void
    {
        [$ceo, $mgr, $p, $ana] = $this->setUpChart();
        $tl = $this->box($ceo, 'Team Leader', $mgr);
        $s1 = $this->box($ceo, 'Staff', $tl);
        $this->fill($ceo, $tl, $ana);
        $this->fill($ceo, $s1, $p[0]);
        $this->save($ceo, $tl, ['name' => 'Team A', 'pages' => [], 'oics' => [$ana->id], 'staff' => [$p[0]->id, $p[1]->id]])->assertOk();
        $this->assertSame($tl, $this->lead('Team A'));
        $this->assertSame([[$ana->id], [$p[0]->id, $p[1]->id]], $this->roster($tl));
        $this->assertContains($s1, array_column($this->stored()['boxes'], 'id'), 'the staff member stays in their own box');

        foreach ([
            [['oics' => []], TeamRoster::OICS],
            [['oics' => [$ana->id, $p[2]->id, $p[3]->id]], TeamRoster::OICS],
            [['oics' => [$ana->id], 'staff' => [$ana->id]], TeamRoster::TWICE],
        ] as [$given, $message]) {
            $r = $this->save($ceo, $tl, $given + ['name' => 'Team A', 'pages' => [], 'staff' => []]);
            $this->assertSame($message, $this->refusal($r, 422, 'chart_refused')['message']);
        }
        $this->refusal($this->save($ceo, $tl, ['name' => 'Team A', 'pages' => [], 'oics' => ['1']]), 422, 'invalid');
        $this->refusal($this->save($ceo, $tl, ['name' => 'Team A', 'pages' => [], 'oics' => [$ana->id], 'boss' => 1]), 422, 'invalid');

        // Someone in a box outside any team is not taken out by surprise.
        $other = $this->box($ceo, 'Encoder', $mgr);
        $this->fill($ceo, $other, $p[4]);
        $r = $this->save($ceo, $tl, ['name' => 'Team A', 'pages' => [], 'oics' => [$ana->id], 'staff' => [$p[4]->id]]);
        $this->assertSame('Luis Staff is in the box "Encoder". Take them out of it first.', $this->refusal($r, 422, 'chart_refused')['message']);
    }

    public function test_S_417_A6_the_card_moves_as_one(): void
    {
        [$ceo, $mgr, $p, $ana, $bea] = $this->setUpChart();
        $top = $this->stored()['boxes'][0]['id'];
        $this->save($ceo, $mgr, ['name' => 'Team B', 'pages' => [], 'oics' => [$ana->id, $bea->id], 'staff' => [], 'under' => true])->assertOk();
        $b = $this->lead('Team B');
        $this->w($ceo, 'PATCH', "chart/boxes/{$b}", ['parent_id' => $top])->assertOk();
        $boxes = collect($this->stored()['boxes'])->keyBy('id');
        $chart = OrgChart::fromStored(json_encode($this->stored()));
        foreach ($chart->leadersOf($b) as $id) $this->assertSame($top, $boxes[$id]['parent_id']);
    }
}

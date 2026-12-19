<?php

namespace Tests\Feature\Team435;

use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\OrgPlaces;
use App\Support\OrgChart\TeamPages;
use App\Support\OrgChart\TeamRoster;
use Illuminate\Support\Facades\Artisan;

require_once __DIR__ . '/Team435TestCase.php';

/**
 * Spec 435 story 9: `org:team-boxes --company=<slug> [--dry-run]` turns a company's old-style teams into Team boxes.
 * The dry run prints each team's leaders, members and what can't sit in a slot and writes nothing; the run converts in
 * one chart write with History rows, and every rule answers exactly as before.
 */
final class TeamBoxConvertTest extends Team435TestCase
{
    /**
     * Team 1 (from the mockup) with two Team Leaders and 7 boxes under them, one with a box under it; a second team
     * "Solo" with one leader and one member. [world, team 1 lead, second lead, member boxes (7), the box under member 1,
     * solo lead, solo member]
     */
    private function oldTeams(): array
    {
        $w = $this->world();
        $ceo = $w['ceo'];
        $this->fill($ceo, $w['lead'], $w['ana']);
        $tl2 = $this->box($ceo, 'Team Leader 2', $w['m1']);
        $this->fill($ceo, $tl2, $w['bea']);
        $this->team($ceo, $tl2, ['join' => $w['lead']])->assertOk();
        $this->fill($ceo, $w['s1'], $w['staff'][0]);
        $this->fill($ceo, $w['s2'], $w['staff'][1]);
        $members = [$w['s1'], $w['s2']];
        foreach ([2, 3] as $i) {
            $members[] = $b = $this->box($ceo, 'Marketing Staff', $tl2);
            $this->fill($ceo, $b, $w['staff'][$i]);
        }
        $members[] = $b = $this->box($ceo, 'Marketing Staff', $w['lead']);
        $this->fill($ceo, $b, $w['staff'][4]);
        $members[] = $this->box($ceo, 'Marketing Staff', $w['lead']); // vacant
        // The 6-staff cap counts boxes, so a 7th member box and a box under a member come from a stored chart (as an
        // import or an older chart can hold them).
        $stored = $this->stored();
        $seventh = 'aaaaaaaaaaa7';
        $under = 'aaaaaaaaaaa8';
        $stored['boxes'][] = ['id' => $seventh, 'title' => 'Marketing Staff 7', 'parent_id' => $w['lead'], 'user_id' => $w['staff'][5]->id];
        $stored['boxes'][] = ['id' => $under, 'title' => 'Helper', 'parent_id' => $w['s1'], 'user_id' => $w['staff'][6]->id];
        $members[] = $seventh;
        \Illuminate\Support\Facades\DB::table('app_settings')->where('key', 'company.likha.org_chart')->update(['value' => json_encode($stored)]);

        $solo = $this->box($ceo, 'Solo Leader', $w['m2']);
        $this->fill($ceo, $solo, $w['cy']);
        $this->team($ceo, $solo, ['name' => 'Solo', 'pages' => ['beta fb']])->assertOk();
        $soloMember = $this->box($ceo, 'Solo Staff', $solo);

        return [$w, $w['lead'], $tl2, $members, $under, $solo, $soloMember];
    }

    /** Every rule's answer for every person: page access (switch off and on), place, team list, roster, Team filter. */
    private function answers(array $people): array
    {
        $out = [];
        $chart = $this->chart();
        foreach ([false, true] as $byChart) {
            TeamPages::setByChart('likha', $byChart);
            foreach ($people as $p) $out['sees'][$byChart ? 'on' : 'off'][$p->id] = $this->sees($p);
        }
        TeamPages::setByChart('likha', false);
        foreach (OrgPlaces::of('likha', array_map(fn ($p) => $p->id, $people))['places'] as $id => $place) {
            unset($place['box'], $place['title']); // the first leader's own box is now a slot (its title kept)
            $out['places'][$id] = $place;
        }
        foreach (OrgChartStore::teams($chart) as $t) {
            $out['teams'][] = [$t['box_id'], $t['name'], $t['commission']];
            $staff = [];
            foreach (TeamRoster::boxesOf($chart, $t['box_id']) as $box) $staff[] = $chart->box($box)['user_id'];
            $staff = array_values(array_filter($staff)); // the people (a Team box and a vacant box hold none)
            sort($staff);
            $out['team_of'][$t['box_id']] = $staff;
        }
        $out['pages'] = $chart->teamPages(TeamPages::companyPages('likha'));
        $out['held'] = $chart->held();
        $out['api_pages'] = collect($this->api('GET', 'chart?org=1', null, $people[0])->json('org.pages') ?? [])->map(fn ($p) => [$p['name'], $p['team_box_id'] ?? null])->all();

        return $out;
    }

    public function test_S_435_9_the_dry_run_prints_the_plan_and_writes_nothing(): void
    {
        [$w, $lead, $tl2, $members, $under, $solo] = $this->oldTeams();
        $before = $this->stored();
        $version = $this->ver();
        $code = Artisan::call('org:team-boxes', ['--company' => 'likha', '--dry-run' => true]);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertSame($before, $this->stored());
        $this->assertSame($version, $this->ver());
        $expect = [
            'Company likha: 2 old-style teams.',
            'Team "Team 1" (box ' . $lead . ', under "Manager 1"):',
            '  - Becomes a Team box (same box id), pages: Alpha FB.',
            '  - Team Leaders (2 of 2): "Team Leader" (Ana Oic), "Team Leader 2" (Bea Oic).',
            '  - Members (6 of 6): "Marketing Staff 1" (Mia Staff), "Marketing Staff 2" (Ben Staff), "Marketing Staff" (Kai Staff), "Marketing Staff" (Ria Staff), "Marketing Staff" (Luis Staff), "Marketing Staff" (vacant).',
            '  - Stays a box under the Team box: "Helper" (Enzo Staff) (was under "Marketing Staff 1" (Mia Staff); a slot holds no boxes).',
            '  - Stays a box under the Team box: "Marketing Staff 7" (Joy Staff) (more than 6 members).',
            'Team "Solo" (box ' . $solo . ', under "Manager 2"):',
            '  - Becomes a Team box (same box id), pages: Beta FB.',
            '  - Team Leaders (1 of 2): "Solo Leader" (Cy Oic).',
            '  - Members (1 of 6): "Solo Staff" (vacant).',
            'Dry run: nothing was written.',
        ];
        $this->assertSame($expect, array_values(array_filter(array_map('rtrim', explode("\n", $out)), fn ($l) => $l !== '')));
    }

    public function test_S_435_9_the_run_converts_with_history_and_every_answer_stays_the_same(): void
    {
        [$w, $lead, $tl2, $members, $under, $solo, $soloMember] = $this->oldTeams();
        $people = [$w['ana'], $w['bea'], $w['cy'], ...$w['staff']];
        $before = $this->answers($people);
        $this->assertSame(['Alpha FB'], $before['sees']['off'][$w['staff'][6]->id], 'the box under a member is in the team');

        $code = Artisan::call('org:team-boxes', ['--company' => 'likha']);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Done. 2 teams are now Team boxes.', $out);
        $chart = $this->chart();

        // Team 1: the same box id, now a Team box named as its team; Ana in a leader slot with her old box's title,
        // Bea's box the second leader slot, the first 6 boxes member slots, the rest boxes under the Team box.
        $this->assertTrue($chart->isTeamCard($lead));
        $this->assertSame(['Team 1', $w['m1'], null], [$chart->box($lead)['title'], $chart->box($lead)['parent_id'], $chart->box($lead)['user_id']]);
        $slots = $chart->slots($lead);
        $this->assertSame([$w['ana']->id, $w['bea']->id], array_map(fn ($id) => $chart->box($id)['user_id'], $slots['leaders']));
        $this->assertSame('Team Leader', $chart->box($slots['leaders'][0])['title']);
        $this->assertSame($tl2, $slots['leaders'][1]);
        $this->assertSame(array_slice($members, 0, 6), $slots['members']);
        $this->assertSame($lead, $chart->box($members[6])['parent_id']);
        $this->assertNull($chart->slotOf($members[6]));
        $this->assertSame($lead, $chart->box($under)['parent_id']);
        $this->assertSame([$solo], array_values(array_filter([$solo], fn ($b) => $chart->isTeamCard($b))));
        $this->assertSame([$soloMember], $chart->slots($solo)['members']);

        // Identical answers.
        $this->assertEquals($before, $this->answers($people));

        // History: the change's rows plus one row per team.
        $rows = collect($this->api('GET', 'chart/history?kind=chart', null, $w['ceo'])->json('history'));
        $made = $rows->where('action', 'team_box_made')->values();
        $this->assertSame(['Solo', 'Team 1'], $made->pluck('subject')->sort()->values()->all());
        $this->assertSame('Turned into a Team box', $made[0]['label']);
        $this->assertSame('Team box: 2 of 2 Team Leaders, 6 of 6 members, 2 boxes under it', $made->firstWhere('subject', 'Team 1')['after']);
        $this->assertTrue($rows->contains('action', 'slot_filled'));

        // A second run has nothing to do; the other company was never touched.
        $this->assertSame(0, Artisan::call('org:team-boxes', ['--company' => 'likha']));
        $this->assertStringContainsString('Nothing to do.', Artisan::output());
        $this->assertSame(['v' => 1, 'boxes' => [], 'adds' => []], $this->stored('incepxion'));

        // The boxes left under a Team box move up to its boss when it goes.
        $this->w($w['ceo'], 'DELETE', "chart/boxes/{$lead}", [])->assertOk();
        $this->assertSame($w['m1'], $this->boxRow($members[6])['parent_id']);
        $this->assertSame($w['m1'], $this->boxRow($under)['parent_id']);
        $this->assertNull($this->chart()->boxOf($w['ana']->id));
    }

    public function test_S_435_9_refuses_an_unknown_company(): void
    {
        $this->assertSame(1, Artisan::call('org:team-boxes', ['--company' => 'nope']));
        $this->assertStringContainsString('Give --company=<slug>', Artisan::output());
    }
}

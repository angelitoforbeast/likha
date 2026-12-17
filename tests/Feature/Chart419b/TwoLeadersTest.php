<?php

namespace Tests\Feature\Chart419b;

use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamRoster;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b item 6: two Team Leaders in one team. A Team Leader box added under a Manager (it gets the team level) joins
 * an existing team as its second leader; a third is refused (1-2 leaders); the staff of both leaders count toward the 6.
 * The page offers "Make team" and "Join an existing team" side by side (the layout and the panel rules run in Node).
 */
final class TwoLeadersTest extends Chart419bTestCase
{
    public function test_S_419b_6_1_a_new_team_leader_box_joins_an_existing_team_as_its_second_leader(): void
    {
        [$ceo, , $m1, $m2, $lead, $s1, $s2] = $this->mockChart();
        $tl2 = $this->box($ceo, 'Team Leader', $m1);
        $this->assertSame('team-leader', $this->levelOf($tl2), 'added under a Manager: the team level');
        $org = $this->team($ceo, $tl2, ['join' => $lead])->assertOk()->json('org');
        $this->assertSame([$lead, $tl2], $org['teams'][0]['leaders']);
        $tl3 = $this->box($ceo, 'Team Leader', $m2);
        $this->assertSame(OrgChart::leadersFull('Team 1'), $this->refusal($this->team($ceo, $tl3, ['join' => $lead]), 422, 'chart_refused')['message']);

        // A box under the second leader is a member too: 2 + 4 = 6, the 7th is refused.
        for ($i = 0; $i < 4; $i++) $this->box($ceo, 'Marketing Staff', $tl2);
        $r = $this->w($ceo, 'POST', 'chart/boxes', ['title' => 'Marketing Staff', 'parent_id' => $lead, 'add_key' => bin2hex(random_bytes(16))]);
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($r, 422, 'chart_refused')['message']);
        $this->assertNotNull($this->boxRow($s1));
        $this->assertNotNull($this->boxRow($s2));
    }

    public function test_S_419b_6_2_the_page_offers_make_team_and_join_side_by_side(): void
    {
        [$ceo] = $this->mockChart();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#// org-chart:begin(.*?)// org-chart:end#s', $html, $m));
        // Both buttons in one row whenever Make team is offered; Join says why it can't be used when there is no team.
        $this->assertStringContainsString("button('secondary', 'Join an existing team'", $m[1]);
        $this->assertStringContainsString("'No team to join yet.'", $m[1]);
        $this->assertStringContainsString('L.canMakeTeam(org, boxes(), id, personRoles)', $m[1]);
    }
}

<?php

namespace Tests\Feature\Org389;

use App\Models\User;
use App\Support\OrgChart\TeamPages;

/**
 * Spec 389 S-389.B and S-389.D.1: which pages people see by their team (TeamPages, the one helper).
 */
class TeamPagesTest extends Org389TestCase
{
    private User $ceo;
    private User $manager;
    private User $leadA;
    private User $leadB;
    private User $staff;
    private string $a;
    private string $b;

    /** CEO > Manager > Team Leader boxes A and B; staff S1 in team A. P1, P2 in A, P3 in B, P4 in no team. */
    private function twoTeams(): void
    {
        foreach (['P1' => '1001', 'P2' => '1002', 'P3' => '1003', 'P4' => '1004'] as $name => $id) $this->fbPage($name, $id);
        $this->fbPage('Theirs', '2001', 'incepxion');
        $this->ceo = $this->person('likha', 'CEO');
        // A role the CEO puts on the manager level (by default no role is a Manager).
        $this->manager = $this->person('likha', 'Data Encoder - OIC', name: 'Mona Manager');
        $this->leadA = $this->person('likha', 'Marketing - OIC');
        $this->leadB = $this->person('likha', 'Marketing - OIC');
        $this->staff = $this->person('likha', 'Marketing', name: 'Sam Staff');
        $this->w($this->ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Data Encoder - OIC' => 'manager', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']])->assertOk();

        $top = $this->box($this->ceo, 'CEO');
        $this->fill($this->ceo, $top, $this->ceo);
        $m = $this->box($this->ceo, 'Manager', $top);
        $this->level($this->ceo, $m, 'manager')->assertOk();
        $this->fill($this->ceo, $m, $this->manager);
        $this->a = $this->box($this->ceo, 'Team Leader A', $m);
        $this->b = $this->box($this->ceo, 'Team Leader B', $m);
        $this->level($this->ceo, $this->a, 'team-leader')->assertOk();
        $this->level($this->ceo, $this->b, 'team-leader')->assertOk();
        $this->fill($this->ceo, $this->a, $this->leadA);
        $this->fill($this->ceo, $this->b, $this->leadB);
        $s = $this->box($this->ceo, 'Staff', $this->a);
        $this->level($this->ceo, $s, 'staff')->assertOk();
        $this->fill($this->ceo, $s, $this->staff);
        $this->team($this->ceo, $this->a, ['name' => 'A', 'pages' => ['P1', 'P2']])->assertOk();
        $this->team($this->ceo, $this->b, ['name' => 'B', 'pages' => ['P3']])->assertOk();
    }

    public function test_S_389_B_1_staff_see_their_team_the_manager_sees_the_teams_under_them_the_ceo_and_owner_see_all(): void
    {
        $this->twoTeams();
        $owner = $this->person('likha', 'Owner');

        $this->assertSame(['P1', 'P2'], $this->sees($this->staff));
        $this->assertSame(['P1', 'P2'], $this->sees($this->leadA));
        $this->assertSame(['P3'], $this->sees($this->leadB));
        $this->assertSame(['P1', 'P2', 'P3'], $this->sees($this->manager), 'P4 was never held by a team under them');
        $this->assertNull($this->sees($this->ceo));
        $this->assertNull($this->sees($owner));

        // The ids the reads use: the company's own page ids only, ascending.
        $this->assertSame(['1001', '1002'], TeamPages::visibleIds((int) $this->staff->id, 'likha'));
        $this->assertNull(TeamPages::visibleIds((int) $this->ceo->id, 'likha'));
        // Asked about the other company, a person sees none of its pages.
        $this->assertSame([], TeamPages::visibleIds((int) $this->staff->id, 'incepxion'));

        // The answer of the chart API lists who holds each page.
        $org = $this->api('GET', 'chart?org=1', null, $this->staff)->assertOk()->json('org');
        $this->assertSame(['P1', 'P2'], $org['actor_pages']);
        $holders = array_column($org['pages'], 'team_box_id', 'name');
        $this->assertSame(['P1' => $this->a, 'P2' => $this->a, 'P3' => $this->b, 'P4' => null], $holders);
        $this->assertNotContains('Theirs', array_column($org['pages'], 'name'));
    }

    public function test_S_389_B_2_a_page_of_another_team_moves_only_after_confirmation(): void
    {
        $this->twoTeams();
        $v = $this->ver();
        $j = $this->refusal($this->team($this->ceo, $this->b, ['name' => 'B', 'pages' => ['P1', 'P3']]), 422, 'pages_held');
        $this->assertSame('"P1" is in the team "A". Move it to this team?', $j['message']);
        $this->assertSame([['page' => 'P1', 'box_id' => $this->a, 'team' => 'A']], $j['held']);
        $this->assertSame($v, $this->ver(), 'nothing saved before the confirmation');
        $this->assertSame(['P1', 'P2'], $this->sees($this->staff));

        $this->team($this->ceo, $this->b, ['name' => 'B', 'pages' => ['P1', 'P3']], confirm: true)->assertOk();
        $this->assertSame(['P2'], $this->sees($this->staff));
        $this->assertSame(['P2'], $this->sees($this->leadA));
        $this->assertSame(['P1', 'P3'], $this->sees($this->leadB));
        $teams = $this->stored()['org']['boxes'];
        $this->assertSame(['P2'], $teams[$this->a]['team']['pages']);
        $this->assertSame(['P1', 'P3'], $teams[$this->b]['team']['pages']);

        // Several pages from several teams: one sentence naming the teams.
        $c = $this->box($this->ceo, 'Team Leader C', $this->stored()['boxes'][1]['id']);
        $j = $this->refusal($this->team($this->ceo, $c, ['name' => 'C', 'pages' => ['P1', 'P2']]), 422, 'pages_held');
        $this->assertSame('2 pages are in other teams ("B", "A"). Move them to this team?', $j['message']);
    }

    public function test_S_389_B_3_a_team_with_all_pages_sees_a_page_added_later(): void
    {
        $this->fbPage('P1', '1001');
        $this->fbPage('P2', '1002');
        $ceo = $this->person('likha', 'CEO');
        $staff = $this->person('likha', 'Marketing');
        $other = $this->person('likha', 'Marketing');
        $l = $this->box($ceo, 'Likha');
        $s = $this->box($ceo, 'Staff', $l);
        $this->fill($ceo, $s, $staff);
        $this->team($ceo, $l, ['name' => 'Likha', 'pages' => 'all'])->assertOk();
        $this->assertSame('team-leader', $this->stored()['org']['boxes'][$l]['level'], 'a team takes the team level');
        $this->assertSame(['P1', 'P2'], $this->sees($staff));

        $this->fbPage('P3 Later', '1003');
        $this->assertSame(['P1', 'P2', 'P3 Later'], $this->sees($staff));

        // A second team listing P1: the "all" team no longer has it (a page is in one team).
        $x = $this->box($ceo, 'X');
        $xs = $this->box($ceo, 'X staff', $x);
        $this->fill($ceo, $xs, $other);
        $this->refusal($this->team($ceo, $x, ['name' => 'X', 'pages' => ['P1']]), 422, 'pages_held');
        $this->team($ceo, $x, ['name' => 'X', 'pages' => ['P1']], confirm: true)->assertOk();
        $this->assertSame(['P2', 'P3 Later'], $this->sees($staff));
        $this->assertSame(['P1'], $this->sees($other));
        // Only one team holds all pages.
        $this->assertSame(\App\Support\OrgChart\OrgChart::ONE_ALL, $this->refusal($this->team($ceo, $x, ['name' => 'X', 'pages' => 'all']), 422, 'chart_refused')['message']);
    }

    public function test_S_389_D_1_people_not_in_a_team_or_on_no_level_see_every_page_as_before(): void
    {
        $this->fbPage('P1', '1001');
        $this->fbPage('P2', '1002');
        $ceo = $this->person('likha', 'CEO');
        $unplaced = $this->person('likha', 'Marketing');
        $encoder = $this->person('likha', 'Data Encoder');
        $outside = $this->person('likha', 'Marketing');
        $theirs = $this->person('incepxion', 'Marketing');

        // No org part yet (every chart today): everyone sees every page.
        $this->assertNull($this->sees($unplaced));
        $this->assertNull($this->sees($theirs));

        $t = $this->box($ceo, 'T');
        $e = $this->box($ceo, 'Encoder', $t);
        $this->fill($ceo, $e, $encoder);
        $o = $this->box($ceo, 'Outside');
        $this->fill($ceo, $o, $outside);
        $this->team($ceo, $t, ['name' => 'T', 'pages' => ['P1']])->assertOk();

        $this->assertNull($this->sees($unplaced), 'not in the chart');
        $this->assertNull($this->sees($encoder), 'a role on no level, even inside a team');
        $this->assertNull($this->sees($outside), 'in a box under no team');
        $this->assertNull($this->sees($theirs), 'the other company has no teams');

        // Placed in the team: now narrowed. Identity switch off: the whole feature is off.
        $this->w($ceo, 'POST', 'chart/moves', ['user_id' => $outside->id, 'box_id' => $this->box($ceo, 'In T', $t)])->assertOk();
        $this->assertSame(['P1'], $this->sees($outside));
        $this->identityOn(false);
        $this->assertNull($this->sees($outside));
        $this->identityOn(true);

        // A deactivated person sees nothing.
        \Illuminate\Support\Facades\DB::table('employee_profiles')->where('user_id', $outside->id)->update(['status' => 'Inactive']);
        $this->assertSame([], $this->sees($outside));
    }
}

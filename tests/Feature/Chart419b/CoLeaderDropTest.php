<?php

namespace Tests\Feature\Chart419b;

use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamRoster;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b amendment 1: "cut the line, then drag it to the team leader". A box dropped on a Team Leader box of a team
 * (`PATCH {save: true, parent_id}`) joins that team as co-leader when it is on the team level (its own level, else its
 * person's role's) and the team has fewer than 2 leaders; any other box becomes a member (up to 6). "Delete line" with
 * `position` keeps the box where it was drawn.
 */
final class CoLeaderDropTest extends Chart419bTestCase
{
    private function drop(\App\Models\User $actor, string $box, ?string $parent, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->w($actor, 'PATCH', "chart/boxes/{$box}", ['save' => true, 'parent_id' => $parent] + $extra);
    }

    public function test_S_419b_A1_1_a_team_level_box_dropped_on_a_team_leader_joins_as_co_leader(): void
    {
        [$ceo, , $m1, $m2, $lead] = $this->mockChart();
        $tl2 = $this->box($ceo, 'Team Leader', $m2);
        $this->assertSame('team-leader', $this->levelOf($tl2));
        $this->layout($ceo, ['positions' => [$tl2 => ['x' => 900, 'y' => 40]]])->assertOk();
        DB::table('org_change_logs')->delete();

        $r = $this->drop($ceo, $tl2, $lead)->assertOk();
        $this->assertSame([$lead, $tl2], $r->json('org.teams.0.leaders'), 'one more leader of the same team');
        $this->assertNotNull($r->json('chart'));
        $this->assertSame($m1, $this->boxRow($tl2)['parent_id'], 'beside the first leader: under its boss');
        $this->assertSame(['with' => $lead], $this->stored()['org']['boxes'][$tl2]['team']);
        $this->assertArrayNotHasKey($tl2, $this->storedLayout() ?? [], 'its saved place goes');

        $rows = DB::table('org_change_logs')->where('action', 'team_joined')->get();
        $this->assertCount(1, $rows);
        $this->assertSame([null, 'Team 1'], [$rows[0]->before, $rows[0]->after]);
        $row = collect($this->api('GET', 'chart/history', null, $ceo)->json('history'))->firstWhere('action', 'team_joined');
        $this->assertSame('Joined Team 1 as co-leader', $row['label']);
        $this->assertSame('Team Leader', $row['subject']);

        // The web page decides the same way: a third Team Leader box dropped on the joined leader is refused.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $tl3 = $this->box($ceo, 'Team Leader', $m2);
        $web = $this->actingAs($ceo)->patchJson("/org-chart/boxes/{$tl3}", ['save' => true, 'parent_id' => $tl2, 'version' => $this->ver()]);
        $web->assertStatus(422);
        $this->assertSame('Team 1 already has 2 leaders.', $web->json('message'));
    }

    public function test_S_419b_A1_2_a_third_leader_is_refused_by_drop_and_by_join_with_the_team_name(): void
    {
        [$ceo, , , $m2, $lead] = $this->mockChart();
        $tl2 = $this->box($ceo, 'Team Leader', $m2);
        $this->drop($ceo, $tl2, $lead)->assertOk();
        // A box with no level whose person's role is on the team level counts as a Team Leader box.
        $loose = $this->box($ceo, 'Second OIC');
        $this->assertNull($this->levelOf($loose));
        $this->fill($ceo, $loose, $this->person('likha', 'Marketing - OIC', name: 'Olive Oic'));
        $before = [$this->ver(), $this->stored()];

        $refused = $this->refusal($this->drop($ceo, $loose, $tl2), 422, 'chart_refused');
        $this->assertSame('Team 1 already has 2 leaders.', $refused['message']);
        $this->assertSame($before, [$this->ver(), $this->stored()], 'nothing saved');
        $this->assertSame('Team 1 already has 2 leaders.', OrgChart::leadersFull('Team 1'));
        $this->assertSame('Team 1 already has 2 leaders.', $this->refusal($this->team($ceo, $loose, ['join' => $lead]), 422, 'chart_refused')['message']);

        // A box holding a team of its own is refused as Join refuses it.
        $tl4 = $this->box($ceo, 'Team Leader', $m2);
        $this->team($ceo, $tl4, ['name' => 'Team 2', 'pages' => []])->assertOk();
        $this->assertSame(OrgChart::OWN_TEAM_FIRST, $this->refusal($this->drop($ceo, $tl4, $lead), 422, 'chart_refused')['message']);
    }

    public function test_S_419b_A1_3_a_staff_box_or_a_box_with_no_level_becomes_a_member(): void
    {
        [$ceo, , , $m2, $lead, $s1] = $this->mockChart();
        $staff = $this->box($ceo, 'Marketing Staff 3');
        $this->level($ceo, $staff, 'staff')->assertOk();
        $this->fill($ceo, $staff, $this->person('likha', 'Marketing Staff 1', name: 'Sam Staff'));
        $r = $this->drop($ceo, $staff, $lead)->assertOk();
        $this->assertSame($lead, $this->boxRow($staff)['parent_id']);
        $this->assertSame([$lead], $r->json('org.teams.0.leaders'));
        $this->assertNull($this->stored()['org']['boxes'][$staff]['team'] ?? null);

        $plain = $this->box($ceo, 'Helper');
        $this->drop($ceo, $plain, $lead)->assertOk();
        $this->assertSame($lead, $this->boxRow($plain)['parent_id'], 'no level, no person: a member');
        // A team-level box dropped on a box that leads no team (a member): only moved under it, as before.
        $tl2 = $this->box($ceo, 'Team Leader', $m2);
        $this->drop($ceo, $tl2, $s1)->assertOk();
        $this->assertSame($s1, $this->boxRow($tl2)['parent_id']);
        $this->assertNull($this->stored()['org']['boxes'][$tl2]['team'] ?? null);
    }

    public function test_S_419b_A1_4_a_seventh_member_is_refused(): void
    {
        [$ceo, , , , $lead] = $this->mockChart();
        for ($i = 3; $i <= 6; $i++) $this->box($ceo, 'Marketing Staff ' . $i, $lead);
        $seventh = $this->box($ceo, 'Marketing Staff 7');
        $before = [$this->ver(), $this->stored()];
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($this->drop($ceo, $seventh, $lead), 422, 'chart_refused')['message']);
        $this->assertSame($before, [$this->ver(), $this->stored()]);
    }

    public function test_S_419b_A1_5_a_branch_editor_drops_only_inside_their_branch(): void
    {
        [$ceo, , $m1, $m2, $lead] = $this->mockChart();
        $mgr = $this->person('likha', 'Marketing Manager', name: 'Mark Manager');
        $this->fill($ceo, $m1, $mgr);
        $outside = $this->box($ceo, 'Team Leader', $m2);
        $inside = $this->box($ceo, 'Team Leader', $m1);
        $this->assertSame('team-leader', $this->levelOf($inside));

        $this->refusal($this->drop($mgr, $outside, $lead), 403, 'forbidden');
        $this->assertSame($m2, $this->boxRow($outside)['parent_id']);
        $r = $this->drop($mgr, $inside, $lead)->assertOk();
        $this->assertSame([$lead, $inside], $r->json('org.teams.0.leaders'));

        // The Team Leader's own person may not make a co-leader of a box outside their branch either.
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Vina Leader');
        $this->fill($ceo, $lead, $oic);
        $this->refusal($this->drop($oic, $outside, $lead), 403, 'forbidden');
    }

    public function test_S_419b_B2_an_admin_gets_a_readable_refusal_for_a_co_leader_drop_and_may_still_add_members(): void
    {
        [$ceo, , , $m2, $lead] = $this->mockChart();
        $admin = $this->person('likha', 'Admin', name: 'Ada Admin');
        $tl2 = $this->box($ceo, 'Team Leader', $m2);
        $before = [$this->ver(), $this->stored()];
        $r = $this->refusal($this->drop($admin, $tl2, $lead), 403, 'forbidden');
        $this->assertSame("Only the CEO, Owner or the branch's editor can change teams.", $r['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChartStore::TEAM_RIGHTS, $r['message']);
        $this->assertSame($before, [$this->ver(), $this->stored()], 'nothing saved');
        // The web page gives the same words.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $web = $this->actingAs($admin)->patchJson("/org-chart/boxes/{$tl2}", ['save' => true, 'parent_id' => $lead, 'version' => $this->ver()]);
        $web->assertStatus(403);
        $this->assertSame(\App\Support\OrgChart\OrgChartStore::TEAM_RIGHTS, $web->json('message'));
        // A member drop is a plain move.
        $plain = $this->box($ceo, 'Helper');
        $this->drop($admin, $plain, $lead)->assertOk();
        $this->assertSame($lead, $this->boxRow($plain)['parent_id']);
    }

    public function test_S_419b_A2_delete_line_with_position_keeps_the_box_where_it_is(): void
    {
        [$ceo, , , , $lead, $s1, $s2] = $this->mockChart();
        DB::table('org_change_logs')->delete();
        $r = $this->drop($ceo, $s1, null, ['position' => ['x' => 120.4, 'y' => -33.6]])->assertOk();
        $this->assertNull($this->boxRow($s1)['parent_id']);
        $this->assertSame(['x' => 120, 'y' => -34], $this->storedLayout()[$s1]);
        $this->assertSame(['x' => 120, 'y' => -34], $r->json('org.layout.' . $s1));
        $this->assertSame(['line_deleted'], DB::table('org_change_logs')->pluck('action')->all());

        // Only with parent_id null; a bad position is refused; without it the box goes to the automatic layout.
        $this->refusal($this->drop($ceo, $s2, $lead, ['position' => ['x' => 1, 'y' => 2]]), 422, 'invalid');
        $this->refusal($this->drop($ceo, $s2, null, ['position' => ['x' => 'a', 'y' => 2]]), 422, 'invalid');
        $this->refusal($this->w($ceo, 'PATCH', "chart/boxes/{$s2}", ['save' => true, 'position' => ['x' => 1, 'y' => 2]]), 422, 'invalid');
        $this->assertSame($lead, $this->boxRow($s2)['parent_id']);
        $this->drop($ceo, $s2, null)->assertOk();
        $this->assertArrayNotHasKey($s2, $this->storedLayout());
        $this->assertSame(['x' => 100000, 'y' => 5], $this->drop($ceo, $s2, null, ['position' => ['x' => 1e9, 'y' => 5]])->assertOk()->json('org.layout.' . $s2), 'clamped; an unlinked box gets its place');
    }
}

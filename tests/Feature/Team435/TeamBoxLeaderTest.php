<?php

namespace Tests\Feature\Team435;

use App\Support\OrgChart\OrgChartStore;

require_once __DIR__ . '/Team435TestCase.php';

/**
 * Spec 435, the owner's rule for a Team Leader of a Team box (a person in one of its leader slots): they may fill an
 * empty member slot with someone not on the chart and empty a member slot, nothing else; the rights of a team change
 * (CEO, Owner, the branch's editor) are unchanged. Every refusal saves nothing.
 */
final class TeamBoxLeaderTest extends Team435TestCase
{
    /** North under Manager 2 with Ana as its one Team Leader and no members yet. */
    private function north(array $w): string
    {
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]]);
        $this->seat($w['ceo'], $card, 'leader', $w['ana']);

        return $card;
    }

    private function refused(\Illuminate\Testing\TestResponse $r, ?string $message = null): void
    {
        $before = $this->stored();
        $body = $this->refusal($r, 403, 'forbidden');
        if ($message !== null) $this->assertSame($message, $body['message']);
        $this->assertSame($before, $this->stored(), 'nothing saved');
    }

    public function test_S_435_10_a_team_leader_adds_a_person_not_on_the_chart_as_a_member(): void
    {
        $w = $this->world();
        $card = $this->north($w);
        // An empty team's Team Leader may already (their first member), then with members.
        $this->slot($w['ana'], $card, 'member', null, $w['staff'][0]->id)->assertOk();
        $this->slot($w['ana'], $card, 'member', null, $w['staff'][1]->id)->assertOk();
        $this->assertSame([[$w['ana']->id], [$w['staff'][0]->id, $w['staff'][1]->id]], $this->people($card));
        $row = \Illuminate\Support\Facades\DB::table('org_change_logs')->where('action', 'slot_filled')->orderByDesc('id')->first();
        $this->assertSame([(int) $w['ana']->id, 'North', 'Ben Staff (member)'], [(int) $row->actor_id, $row->subject, $row->after]);
    }

    public function test_S_435_10_a_team_leader_cannot_add_someone_placed_elsewhere(): void
    {
        $w = $this->world();
        $card = $this->north($w);
        // In another box, in another team's slot, or a leader elsewhere: refused, as the owner asked.
        $this->fill($w['ceo'], $this->box($w['ceo'], 'Desk', $w['m1']), $w['staff'][2]);
        $south = $this->card($w['ceo'], $w['m2'], ['title' => 'South', 'team' => ['name' => 'South', 'pages' => []]]);
        $this->seat($w['ceo'], $south, 'leader', $w['bea']);
        $this->seat($w['ceo'], $south, 'member', $w['staff'][3]);
        foreach ([$w['staff'][2], $w['staff'][3], $w['bea']] as $p) {
            $this->refused($this->slot($w['ana'], $card, 'member', null, $p->id), OrgChartStore::LEADER_AVAILABLE_ONLY);
        }
        $this->assertSame([[$w['ana']->id], []], $this->people($card));
        // The CEO is still told where they are (the rights of a team change take them out first).
        $this->assertSame('Kai Staff is in the box "Desk". Take them out of it first.', $this->refusal($this->slot($w['ceo'], $card, 'member', null, $w['staff'][2]->id), 422, 'chart_refused')['message']);
    }

    public function test_S_435_10_a_team_leader_removes_a_member(): void
    {
        $w = $this->world();
        $card = $this->north($w);
        $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $member = $this->seat($w['ceo'], $card, 'member', $w['staff'][1]);
        $this->slot($w['ana'], $card, 'member', $member, null)->assertOk();
        $this->assertSame([[$w['ana']->id], [$w['staff'][0]->id]], $this->people($card));
        $this->assertNull($this->chart()->boxOf((int) $w['staff'][1]->id), 'back in People not on the chart');
    }

    public function test_S_435_10_a_team_leader_changes_no_leader_slot_swaps_no_member_and_edits_no_team(): void
    {
        $w = $this->world();
        $card = $this->north($w);
        $member = $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $leader = (string) $this->chart()->boxOf((int) $w['ana']->id)['id'];
        $only = OrgChartStore::LEADER_MEMBERS_ONLY;
        $this->refused($this->slot($w['ana'], $card, 'leader', null, $w['cy']->id), $only);
        $this->refused($this->slot($w['ana'], $card, 'leader', $leader, null), $only);
        $this->refused($this->slot($w['ana'], $card, 'leader', $leader, $w['cy']->id), $only);
        // A member is removed, then someone else added: never replaced directly.
        $this->refused($this->slot($w['ana'], $card, 'member', $member, $w['staff'][4]->id), $only);
        // Not the team's name or pages, not Remove team, not Remove the box.
        $this->refused($this->w($w['ana'], 'PATCH', "chart/boxes/{$card}", ['title' => 'East']));
        $this->refused($this->w($w['ana'], 'PATCH', "chart/boxes/{$card}", ['team' => ['name' => 'East', 'pages' => ['beta fb']]]));
        $this->refused($this->w($w['ana'], 'PATCH', "chart/boxes/{$card}", ['team' => null, 'release' => true]));
        $this->refused($this->w($w['ana'], 'DELETE', "chart/boxes/{$card}", []));
        $this->assertSame([[$w['ana']->id], [$w['staff'][0]->id]], $this->people($card));
    }

    public function test_S_435_10_a_team_leader_of_another_team_and_staff_stay_read_only(): void
    {
        $w = $this->world();
        $card = $this->north($w);
        $member = $this->seat($w['ceo'], $card, 'member', $w['staff'][0]);
        $south = $this->card($w['ceo'], $w['m2'], ['title' => 'South', 'team' => ['name' => 'South', 'pages' => []]]);
        $this->seat($w['ceo'], $south, 'leader', $w['bea']);
        $this->refused($this->slot($w['bea'], $card, 'member', null, $w['staff'][4]->id), OrgChartStore::TEAM_RIGHTS);
        $this->refused($this->slot($w['bea'], $card, 'member', $member, null), OrgChartStore::TEAM_RIGHTS);
        $this->refused($this->slot($w['ana'], $south, 'member', null, $w['staff'][4]->id), OrgChartStore::TEAM_RIGHTS);
        // A member of the team, and someone not on the chart: nothing.
        $this->refused($this->slot($w['staff'][0], $card, 'member', null, $w['staff'][4]->id));
        $this->refused($this->slot($w['staff'][0], $card, 'member', $member, null));
        $this->refused($this->slot($w['staff'][5], $card, 'member', null, $w['staff'][4]->id));
        // The branch editor above it, as before: everything.
        $mgr = $this->person('likha', 'Marketing - OIC', name: 'Max Manager');
        $this->fill($w['ceo'], $w['m2'], $mgr);
        $this->slot($mgr, $card, 'member', $member, $w['staff'][4]->id)->assertOk();
        $this->slot($mgr, $card, 'leader', null, $w['cy']->id)->assertOk();
        $this->assertSame([[$w['ana']->id, $w['cy']->id], [$w['staff'][4]->id]], $this->people($card));
    }

    public function test_S_435_10_the_page_opens_for_a_team_leader_and_shows_only_what_they_may_do(): void
    {
        $w = $this->world();
        $card = $this->north($w);
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        // An empty team's Team Leader opens the page and adds through its own route.
        $html = $this->actingAs($w['ana'])->get('/org-chart')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#// org-chart:begin(.*?)// org-chart:end#s', $html, $m));
        foreach (['L.slotRights(org, boxes(), card, role, slotBox, data.me, organize, people)', 'disabled: !may.pick', 'if (may.remove) {',
            "canOrg(id) || L.ledCard(org, boxes(), data.me) === id", 'L.ledCard(org, boxes(), data.me) === id ? L.LEADER_MEMBERS_ONLY : L.TEAM_RIGHTS',
            "rights.boxes === 'none' && (org === null || L.ledCard(org, boxes(), data.me) === null)"] as $s) $this->assertStringContainsString($s, $m[1], $s);
        $this->actingAs($w['ana'])->patchJson('/org-chart/boxes/' . $card, ['slot' => ['role' => 'member', 'box_id' => null, 'user_id' => $w['staff'][0]->id], 'version' => $this->ver()])->assertOk();
        $r = $this->actingAs($w['ana'])->patchJson('/org-chart/boxes/' . $card, ['title' => 'East', 'version' => $this->ver()]);
        $r->assertStatus(403);
        $this->assertSame([[$w['ana']->id], [$w['staff'][0]->id]], $this->people($card));
        // Someone in no slot and no branch still doesn't get the page.
        $this->actingAs($w['staff'][5])->get('/org-chart')->assertNotFound();
    }
}

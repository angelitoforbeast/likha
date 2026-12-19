<?php

namespace Tests\Feature\Team435;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/Team435TestCase.php';

/**
 * Spec 435 stories 1-3 on /org-chart: the page draws a Team box as one card and asks Person or Team on "Add a box"
 * (the card's rules and texts are in the library, run by tests/js/org-chart.test.cjs); its writes go through the page's
 * own routes with the same answers as the API.
 */
final class TeamBoxPageTest extends Team435TestCase
{
    private function script(string $html): string
    {
        $this->assertSame(1, preg_match('#// org-chart:begin(.*?)// org-chart:end#s', $html, $m));

        return $m[1];
    }

    public function test_S_435_2_the_page_draws_a_team_box_as_one_card_with_its_slots(): void
    {
        $w = $this->world();
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]]);
        $leader = $this->seat($w['ceo'], $card, 'leader', $w['ana']);
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $html = $this->actingAs($w['ceo'])->get('/org-chart')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="org-chart-data">(.*?)</script>#s', $html, $m));
        $data = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('team', $data['org']['boxes'][$card]['kind']);
        $this->assertSame(['level' => 'team-leader', 'team' => null, 'slot' => 'leader', 'team_box' => $card], $data['org']['boxes'][$leader]);
        $this->assertSame([['box_id' => $leader, 'user_id' => $w['ana']->id]], collect($data['org']['teams'])->firstWhere('box_id', $card)['slots']['leaders']);

        $code = $this->script($html);
        foreach ([
            'function cardEl(box) {', 'L.cardView(org, boxes(), box.id, people, personRoles)', "class: 'oc-slot-sub', 'data-slot-sub': '', text: s.sub", "'oc-node oc-teambox'", "'data-kind': 'team'", "class: 'oc-slot-head'",
            "'data-slot-head': 'leader', text: card.leadersLabel", "'data-slot-head': 'member', text: card.membersLabel", "'data-slot': s.role",
            'leave(() => openSlot(box.id, s.role, s.box_id))', "'Remove from team'", 'L.slotBody(role, slotBox, pick.value)', "'Remove the box'",
            "button('secondary', 'Edit team'", "button('danger', 'Remove team'", '.oc-node.oc-teambox { width: 456px; }',
        ] as $s) $this->assertStringContainsString($s, $s === '.oc-node.oc-teambox { width: 456px; }' ? $html : $code, $s);
        // A slot click is its own button (no drag), and nothing is added or dropped into a Team box.
        $this->assertStringContainsString(".oc-addm, .oc-slot')) return;", $code);
        $this->assertStringContainsString('L.isTeamCard(org, parent) || L.slotOf(org, parent) !== null', $code);

        // The page's script still parses.
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $file = tempnam(sys_get_temp_dir(), 'oc435') . '.js';
        file_put_contents($file, $code);
        $p = new Process([$node, '--check', $file]);
        $p->run();
        @unlink($file);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    public function test_S_435_1_add_a_box_asks_person_or_team_and_the_page_routes_write_it(): void
    {
        $w = $this->world();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $code = $this->script($this->actingAs($w['ceo'])->get('/org-chart')->assertOk()->getContent());
        foreach (['L.addKinds(org, boxes(), rights, parent)', "section('Kind', [kindRow, kindWhy])", 'L.defaultTeamName(org, boxes())',
            "kind === 'team' ? L.teamBoxBody(title.value, parent, key)", "'Add Team box'", "'Add box'"] as $s) $this->assertStringContainsString($s, $code, $s);

        // The page's own routes: "Add a box" as Team, then a slot, answered with the org part.
        $r = $this->actingAs($w['ceo'])->postJson('/org-chart/boxes', ['kind' => 'team', 'title' => 'Team 2', 'parent_id' => $w['m2'], 'add_key' => bin2hex(random_bytes(16)),
            'team' => ['name' => 'Team 2', 'pages' => []], 'version' => $this->ver()])->assertOk();
        $card = end($this->stored()['boxes'])['id'];
        $this->assertSame('team', $r->json('org.boxes.' . $card . '.kind'));
        $r = $this->actingAs($w['ceo'])->patchJson('/org-chart/boxes/' . $card, ['slot' => ['role' => 'member', 'box_id' => null, 'user_id' => $w['staff'][0]->id], 'version' => $this->ver()])->assertOk();
        $this->assertSame($w['staff'][0]->id, collect($r->json('org.teams'))->firstWhere('box_id', $card)['slots']['members'][0]['user_id']);
        $r = $this->actingAs($w['ana'])->patchJson('/org-chart/boxes/' . $card, ['slot' => ['role' => 'member', 'box_id' => null, 'user_id' => $w['staff'][1]->id], 'version' => $this->ver()]);
        $this->assertContains($r->status(), [403, 404], 'someone who may not change the chart: refused');
        $this->assertSame([[], [$w['staff'][0]->id]], $this->people($card));
    }
}

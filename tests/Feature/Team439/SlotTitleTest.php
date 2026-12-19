<?php

namespace Tests\Feature\Team439;

use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Team435\Team435TestCase;

require_once __DIR__ . '/../Team435/Team435TestCase.php';

/**
 * Spec 439: the title of a Team box slot (the second line under the person's name on the card). Set in the slot's
 * panel and through the identity API the bot calls for slots: PATCH the Team box with {slot: {role, box_id, title}}.
 * An empty title means none: the card shows the person's role. Every name is made up.
 */
final class SlotTitleTest extends Team435TestCase
{
    /** North under Manager 2: Ana and Bea in its leader slots, Mia and Ben in member slots. */
    private function north(array $w): array
    {
        $card = $this->card($w['ceo'], $w['m2'], ['title' => 'North', 'team' => ['name' => 'North', 'pages' => ['beta fb']]]);

        return ['card' => $card, 'ana' => $this->seat($w['ceo'], $card, 'leader', $w['ana']), 'bea' => $this->seat($w['ceo'], $card, 'leader', $w['bea']),
            'mia' => $this->seat($w['ceo'], $card, 'member', $w['staff'][0]), 'ben' => $this->seat($w['ceo'], $card, 'member', $w['staff'][1])];
    }

    private function titled(\App\Models\User $actor, string $card, string $role, ?string $slotBox, mixed $title): TestResponse
    {
        return $this->w($actor, 'PATCH', "chart/boxes/{$card}", ['slot' => ['role' => $role, 'box_id' => $slotBox, 'title' => $title]]);
    }

    /** The title a box shows in the API's chart (what the page and the bot draw). */
    private function shown(string $box, \App\Models\User $reader): ?string
    {
        $boxes = $this->api('GET', 'chart?org=1', null, $reader)->assertOk()->json('chart.boxes');

        return collect($boxes)->firstWhere('id', $box)['title'] ?? null;
    }

    private function refused(TestResponse $r, int $status, string $code, ?string $message = null): void
    {
        $before = [$this->stored(), $this->ver()];
        $body = $this->refusal($r, $status, $code);
        if ($message !== null) $this->assertSame($message, $body['message']);
        $this->assertSame($before, [$this->stored(), $this->ver()], 'nothing saved');
    }

    public function test_S_439_1_a_filled_slot_gets_a_title_and_only_that_box_changes(): void
    {
        $w = $this->world();
        $n = $this->north($w);
        $before = $this->stored();
        $version = $this->ver();
        $logs = DB::table('org_change_logs')->count();

        $r = $this->titled($w['ceo'], $n['card'], 'leader', $n['ana'], '  Senior Team Leader  ')->assertOk();
        // The answer is the chart and the org part, as every slot write.
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame('Senior Team Leader', collect($r->json('chart.boxes'))->firstWhere('id', $n['ana'])['title']);
        $this->assertSame($version + 1, $this->ver(), 'one chart version');
        // Only that box's title changed.
        $after = $this->stored();
        foreach ($before['boxes'] as $i => $box) {
            if ($box['id'] === $n['ana']) $box['title'] = 'Senior Team Leader';
            $this->assertSame($box, $after['boxes'][$i]);
        }
        $this->assertSame($before['org'], $after['org']);
        // One History row, as any box title change.
        $this->assertSame($logs + 1, DB::table('org_change_logs')->count());
        $row = DB::table('org_change_logs')->orderByDesc('id')->first();
        $this->assertSame(['box_renamed', $n['ana'], 'Team Leader', 'Senior Team Leader', (int) $w['ceo']->id], [$row->action, $row->box_id, $row->before, $row->after, (int) $row->actor_id]);
        // After a reload: the API's chart, and the page's data.
        $this->assertSame('Senior Team Leader', $this->shown($n['ana'], $w['ceo']));
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $html = $this->actingAs($w['ceo'])->get('/org-chart')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="org-chart-data">(.*?)</script>#s', $html, $m));
        $this->assertSame('Senior Team Leader', collect(json_decode($m[1], true)['chart']['boxes'])->firstWhere('id', $n['ana'])['title']);

        // A member slot too; the same title again changes nothing.
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], 'Closer')->assertOk();
        $version = $this->ver();
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], 'Closer')->assertOk();
        $this->assertSame($version, $this->ver(), 'no change, no version');
        // As long as a box title may be (80), and with its refusal.
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], str_repeat('x', 80))->assertOk();
        $this->refused($this->titled($w['ceo'], $n['card'], 'member', $n['mia'], str_repeat('x', 81)), 422, 'chart_refused', OrgChart::TITLE);
        $this->refused($this->titled($w['ceo'], $n['card'], 'member', $n['mia'], "two\nlines"), 422, 'chart_refused', OrgChart::TITLE);
    }

    public function test_S_439_2_an_empty_title_is_none_and_the_card_shows_the_role(): void
    {
        $w = $this->world();
        $n = $this->north($w);
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], 'k')->assertOk();
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], '   ')->assertOk();
        // The chart the page and the bot read: no title (the card's second line is then the person's role).
        $this->assertSame('', $this->shown($n['mia'], $w['ceo']));
        $row = DB::table('org_change_logs')->orderByDesc('id')->first();
        $this->assertSame(['box_renamed', 'k', 'No title'], [$row->action, $row->before, $row->after]);
        // Stored: the slot keeps a title (its level's name, as a new slot gets) and says it has none of its own, so a
        // site version before this one still reads the chart.
        $stored = $this->stored();
        $this->assertSame('Marketing Staff', collect($stored['boxes'])->firstWhere('id', $n['mia'])['title']);
        $this->assertSame(['level' => 'staff', 'team' => null, 'slot' => 'member', 'no_title' => true], $stored['org']['boxes'][$n['mia']]);
        // The org part the bot reads is as in 435 (no new key).
        $org = $this->api('GET', 'chart?org=1', null, $w['ceo'])->json('org.boxes');
        $this->assertSame(['level' => 'staff', 'team' => null, 'slot' => 'member', 'team_box' => $n['card']], $org[$n['mia']]);
        // Empty again: nothing to change.
        $version = $this->ver();
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], '')->assertOk();
        $this->assertSame($version, $this->ver());
        // Another person in the slot: still no title. A title again: shown, and stored as a plain title.
        $this->slot($w['ceo'], $n['card'], 'member', $n['mia'], $w['staff'][2]->id)->assertOk();
        $this->assertSame('', $this->shown($n['mia'], $w['ceo']));
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], 'Closer')->assertOk();
        $this->assertSame('Closer', $this->shown($n['mia'], $w['ceo']));
        $this->assertSame(['level' => 'staff', 'team' => null, 'slot' => 'member'], $this->stored()['org']['boxes'][$n['mia']]);
        // The old way (PATCH the slot box's title) gives it a title of its own too.
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], '')->assertOk();
        $this->w($w['ceo'], 'PATCH', "chart/boxes/{$n['mia']}", ['title' => 'Lead Closer'])->assertOk();
        $this->assertSame('Lead Closer', $this->shown($n['mia'], $w['ceo']));
        $this->assertArrayNotHasKey('no_title', $this->stored()['org']['boxes'][$n['mia']]);
    }

    public function test_S_439_3_who_may_change_a_slot_title(): void
    {
        $w = $this->world();
        $n = $this->north($w);
        // The branch editor above the Team box: any slot.
        $mgr = $this->person('likha', 'Marketing - OIC', name: 'Max Manager');
        $this->fill($w['ceo'], $w['m2'], $mgr);
        $this->titled($mgr, $n['card'], 'leader', $n['bea'], 'Co-lead')->assertOk();
        $this->titled($mgr, $n['card'], 'member', $n['ben'], 'Trainee')->assertOk();
        // The team's own Team Leader: the member slots of their team, not a leader slot (not even their own).
        $this->titled($w['ana'], $n['card'], 'member', $n['mia'], 'Closer')->assertOk();
        $this->titled($w['ana'], $n['card'], 'member', $n['ben'], '')->assertOk();
        $this->assertSame(['Closer', ''], [$this->shown($n['mia'], $w['ceo']), $this->shown($n['ben'], $w['ceo'])]);
        $only = OrgChartStore::LEADER_TITLES_MEMBERS;
        $this->assertSame('A Team Leader can only change the titles of members.', $only);
        $this->refused($this->titled($w['ana'], $n['card'], 'leader', $n['ana'], 'Boss'), 403, 'forbidden', $only);
        $this->refused($this->titled($w['ana'], $n['card'], 'leader', $n['bea'], 'Boss'), 403, 'forbidden', $only);
        // And not through the slot box itself, as before.
        $this->refused($this->w($w['ana'], 'PATCH', "chart/boxes/{$n['mia']}", ['title' => 'Other']), 403, 'forbidden');
        // Another team's Team Leader, a member, someone not on the chart: read only.
        $south = $this->card($w['ceo'], $w['m2'], ['title' => 'South', 'team' => ['name' => 'South', 'pages' => []]]);
        $this->seat($w['ceo'], $south, 'leader', $w['cy']);
        $this->refused($this->titled($w['cy'], $n['card'], 'member', $n['mia'], 'X'), 403, 'forbidden', OrgChartStore::TEAM_RIGHTS);
        $this->refused($this->titled($w['staff'][0], $n['card'], 'member', $n['mia'], 'X'), 403, 'forbidden');
        $this->refused($this->titled($w['staff'][5], $n['card'], 'member', $n['mia'], 'X'), 403, 'forbidden');
        $this->assertSame(['Co-lead', 'Closer'], [$this->shown($n['bea'], $w['ceo']), $this->shown($n['mia'], $w['ceo'])]);
    }

    public function test_S_439_4_the_identity_api_shape_and_its_refusals(): void
    {
        $w = $this->world();
        $n = $this->north($w);
        $other = $this->card($w['ceo'], $w['m2'], ['title' => 'South', 'team' => ['name' => 'South', 'pages' => []]]);
        $south = $this->seat($w['ceo'], $other, 'member', $w['staff'][3]);
        $shape = fn (array $slot) => $this->refused($this->w($w['ceo'], 'PATCH', "chart/boxes/{$n['card']}", ['slot' => $slot]), 422, 'invalid', OrgChartStore::SLOT_SHAPE);
        $shape(['role' => 'member', 'box_id' => $n['mia'], 'user_id' => $w['staff'][0]->id, 'title' => 'Both']);
        $shape(['role' => 'member', 'box_id' => null, 'title' => 'No box']);
        $shape(['role' => 'member', 'box_id' => $n['mia'], 'title' => 12]);
        $shape(['role' => 'member', 'box_id' => $n['mia'], 'title' => null]);
        $shape(['role' => 'member', 'box_id' => $n['mia']]);
        $this->assertSame('Send slot as {"role": "leader" or "member", "box_id": the slot\'s box or null, and "user_id": a person or null, or "title": the slot\'s title ("" for none)}.', OrgChartStore::SLOT_SHAPE);
        // The slot must be this Team box's, of that role.
        $this->refused($this->titled($w['ceo'], $n['card'], 'leader', $n['mia'], 'X'), 422, 'chart_refused', OrgChart::NO_SLOT);
        $this->refused($this->titled($w['ceo'], $n['card'], 'member', $south, 'X'), 422, 'chart_refused', OrgChart::NO_SLOT);
        $this->refused($this->titled($w['ceo'], $n['card'], 'member', 'abcdefabcdef', 'X'), 422, 'chart_refused', OrgChart::NO_SLOT);
        $this->refused($this->titled($w['ceo'], $n['card'], 'member', 'not an id', 'X'), 422, 'invalid', OrgChartStore::SLOT_SHAPE);
        $this->refused($this->titled($w['ceo'], $w['m2'], 'member', $n['mia'], 'X'), 422, 'chart_refused', OrgChart::NOT_A_CARD);
        // The answer: {chart, org}, the slot box's title in chart.boxes, the org part as in 435.
        $j = $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], 'Closer')->assertOk()->json();
        $this->assertSame(['id' => $n['mia'], 'title' => 'Closer', 'parent_id' => $n['card'], 'user_id' => $w['staff'][0]->id], collect($j['chart']['boxes'])->firstWhere('id', $n['mia']));
        $this->assertSame(['level' => 'staff', 'team' => null, 'slot' => 'member', 'team_box' => $n['card']], $j['org']['boxes'][$n['mia']]);
        $this->assertSame($this->ver(), $j['chart']['version']);
        // The page's own route writes the same.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->actingAs($w['ceo'])->patchJson('/org-chart/boxes/' . $n['card'], ['slot' => ['role' => 'member', 'box_id' => $n['ben'], 'title' => 'Trainee'], 'version' => $this->ver()])->assertOk();
        $this->assertSame('Trainee', $this->shown($n['ben'], $w['ceo']));
        $this->actingAs($w['ana'])->patchJson('/org-chart/boxes/' . $n['card'], ['slot' => ['role' => 'leader', 'box_id' => $n['ana'], 'title' => 'Boss'], 'version' => $this->ver()])
            ->assertStatus(403)->assertJsonPath('message', OrgChartStore::LEADER_TITLES_MEMBERS);
    }

    public function test_S_439_5_a_stale_version_is_refused_as_today(): void
    {
        $w = $this->world();
        $n = $this->north($w);
        $seen = $this->ver();
        $this->titled($w['ceo'], $n['card'], 'member', $n['mia'], 'First')->assertOk();
        $j = $this->refusal($this->api('PATCH', "chart/boxes/{$n['card']}", ['slot' => ['role' => 'member', 'box_id' => $n['mia'], 'title' => 'Late'], 'version' => $seen], $w['ceo']), 409, 'stale_chart');
        $this->assertSame('First', collect($j['chart']['boxes'])->firstWhere('id', $n['mia'])['title'], 'the answer has the chart as it is');
        $this->assertSame('First', $this->shown($n['mia'], $w['ceo']));
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->actingAs($w['ceo'])->patchJson('/org-chart/boxes/' . $n['card'], ['slot' => ['role' => 'member', 'box_id' => $n['mia'], 'title' => 'Late'], 'version' => $seen])->assertStatus(409);
        $this->assertSame('First', $this->shown($n['mia'], $w['ceo']));
    }

    public function test_S_439_6_nothing_else_changes(): void
    {
        $w = $this->world();
        $n = $this->north($w);
        $answers = function () use ($w, $n): array {
            $org = $this->api('GET', 'chart?org=1', null, $w['ceo'])->json('org');
            $people = [];
            foreach ([$w['ana'], $w['bea'], $w['staff'][0], $w['staff'][1], $w['cy']] as $p) $people[$p->id] = $this->sees($p);

            return ['teams' => $org['teams'], 'pages' => $org['pages'], 'leader_boxes' => $org['leader_boxes'], 'org_boxes' => $org['boxes'],
                'slots' => $this->people($n['card']), 'sees' => $people, 'unplaced' => $org['unplaced'] ?? null, 'layout' => $org['layout']];
        };
        $before = $answers();
        $this->titled($w['ceo'], $n['card'], 'leader', $n['ana'], 'Head')->assertOk();
        $this->titled($w['ana'], $n['card'], 'member', $n['mia'], '')->assertOk();
        $after = $answers();
        $this->assertSame($before, $after);
        $this->assertSame($n['card'], $after['teams'][array_search($n['card'], array_column($after['teams'], 'box_id'), true)]['box_id'], 'same team id');
    }

    public function test_S_439_1_the_slot_panel_has_a_title_field(): void
    {
        $w = $this->world();
        $this->north($w);
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $html = $this->actingAs($w['ceo'])->get('/org-chart')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#// org-chart:begin(.*?)// org-chart:end#s', $html, $m));
        foreach (['L.slotTitle(org, boxes(), card, role, slotBox, data.me, organize)', "'data-slot-title': ''", "maxlength: String(L.MAX_TITLE)",
            'disabled: !named.edit', 'L.slotTitleBody(role, slotBox, title.value)', "section('Title'", 'named.hint'] as $s) {
            $this->assertStringContainsString($s, $m[1], $s);
        }
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $file = tempnam(sys_get_temp_dir(), 'oc439') . '.js';
        file_put_contents($file, $m[1]);
        $p = new Process([$node, '--check', $file]);
        $p->run();
        @unlink($file);
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }
}

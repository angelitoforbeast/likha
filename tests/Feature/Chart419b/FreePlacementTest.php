<?php

namespace Tests\Feature\Chart419b;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b item 3: free placement. A box dragged anywhere stays there: its position is saved (419b-2 B3: in its own row
 * `company.<co>.org_chart.layout`, outside the chart's org part; the answers give it as `org.layout`) per box, integers clamped to +-100000), version-checked like every chart write, never logged; "Tidy up"
 * clears the positions the actor may change and writes one history row. Branch editors place only boxes in their branch.
 */
final class FreePlacementTest extends Chart419bTestCase
{
    public function test_S_419b_3_1_a_position_is_saved_per_box_read_back_and_not_logged(): void
    {
        [$ceo, $top, $m1, $m2] = $this->mockChart();
        DB::table('org_change_logs')->delete();
        $v = $this->ver();

        $r = $this->layout($ceo, ['positions' => [$m1 => ['x' => 120, 'y' => -40], $m2 => ['x' => 250000, 'y' => -999999]]])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame($v + 1, $r->json('chart.version'), 'one version-checked write');
        $this->assertSame([$m1 => ['x' => 120, 'y' => -40], $m2 => ['x' => 100000, 'y' => -100000]], $r->json('org.layout'), 'clamped to +-100000');
        $this->assertSame($r->json('org.layout'), $this->storedLayout());
        $this->assertArrayNotHasKey('layout', $this->stored()['org'], 'never in the org part');
        $this->assertSame($r->json('org.layout'), $this->api('GET', 'chart?org=1', null, $ceo)->json('org.layout'));
        $this->assertSame(0, DB::table('org_change_logs')->count(), 'dragging is never logged');

        // null forgets a box's position; a box with no entry is laid out automatically.
        $this->layout($ceo, ['positions' => [$m2 => null]])->assertOk();
        $this->assertSame([$m1 => ['x' => 120, 'y' => -40]], $this->storedLayout());

        // The web page saves the same way.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->actingAs($ceo)->putJson('/org-chart/layout', ['positions' => [$top => ['x' => 5, 'y' => 6]], 'version' => $this->ver()])
            ->assertOk()->assertJsonPath("org.layout.{$top}", ['x' => 5, 'y' => 6]);
        // The page opens with the saved positions.
        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="org-chart-data">(.*?)</script>#s', $html, $m));
        $this->assertSame(['x' => 5, 'y' => 6], json_decode($m[1], true)['org']['layout'][$top]);
    }

    public function test_S_419b_3_2_bad_positions_and_a_stale_version_are_refused_and_nothing_is_saved(): void
    {
        [$ceo, , $m1] = $this->mockChart();
        $before = [$this->stored(), $this->storedLayout()];
        $this->refusal($this->layout($ceo, ['positions' => ['aaaaaaaaaaaa' => ['x' => 1, 'y' => 1]]]), 422, 'chart_refused');
        $this->refusal($this->layout($ceo, ['positions' => [$m1 => ['x' => 'left', 'y' => 1]]]), 422, 'invalid');
        $this->refusal($this->layout($ceo, ['positions' => [$m1 => ['x' => 1]]]), 422, 'invalid');
        $this->refusal($this->layout($ceo, []), 422, 'invalid');
        $this->refusal($this->api('PUT', 'chart/layout', ['positions' => [$m1 => ['x' => 1, 'y' => 1]], 'version' => $this->ver() - 1], $ceo), 409, 'stale_chart');
        $this->assertSame($before, [$this->stored(), $this->storedLayout()]);
    }

    public function test_S_419b_3_3_branch_editors_place_only_boxes_in_their_branch(): void
    {
        [$ceo, $top, $m1, , $lead, $s1, $s2] = $this->mockChart();
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Vina Leader');
        $this->fill($ceo, $lead, $oic);
        $this->layout($oic, ['positions' => [$s1 => ['x' => 10, 'y' => 20]]])->assertOk();
        $before = [$this->stored(), $this->storedLayout()];
        // Their own box, a box above, or a mix: 403, nothing saved.
        $this->refusal($this->layout($oic, ['positions' => [$lead => ['x' => 1, 'y' => 1]]]), 403, 'forbidden');
        $this->refusal($this->layout($oic, ['positions' => [$s2 => ['x' => 1, 'y' => 1], $m1 => ['x' => 1, 'y' => 1]]]), 403, 'forbidden');
        $this->assertSame($before, [$this->stored(), $this->storedLayout()]);
        // Someone with no box under theirs: 403.
        $staff = $this->person('likha', 'Marketing Staff 1', name: 'Sam Staff');
        $this->fill($ceo, $s2, $staff);
        $this->refusal($this->layout($staff, ['positions' => [$s2 => ['x' => 1, 'y' => 1]]]), 403, 'forbidden');

        // Tidy up by a branch editor clears only their branch; the CEO's clears all and writes one history row.
        $this->layout($ceo, ['positions' => [$top => ['x' => 0, 'y' => 0], $s2 => ['x' => 50, 'y' => 60]]])->assertOk();
        DB::table('org_change_logs')->delete();
        $this->layout($oic, ['reset' => true])->assertOk();
        $this->assertSame([$top => ['x' => 0, 'y' => 0]], $this->storedLayout());
        $row = DB::table('org_change_logs')->orderByDesc('id')->first();
        $this->assertSame(['layout_reset', 'chart'], [$row->action, $row->kind]);
        $this->layout($ceo, ['reset' => true])->assertOk();
        $this->assertNull($this->storedLayout(), 'no positions: no layout row');
        $this->assertSame(2, DB::table('org_change_logs')->where('action', 'layout_reset')->count());
        $hist = $this->api('GET', 'chart/history', null, $ceo)->json('history');
        $this->assertSame(['layout_reset', 'Tidied up the layout'], [$hist[0]['action'], $hist[0]['label']]);
        // Tidy up with nothing to clear changes nothing.
        $v = $this->ver();
        $this->layout($ceo, ['reset' => true])->assertOk();
        $this->assertSame($v, $this->ver());
    }

    public function test_S_419b_3_4_a_removed_or_moved_box_drops_its_position_and_old_charts_read_the_same(): void
    {
        [$ceo, $top, $m1, $m2, $lead, $s1, $s2] = $this->mockChart();
        $this->layout($ceo, ['positions' => [$s1 => ['x' => 1, 'y' => 2], $s2 => ['x' => 3, 'y' => 4], $m2 => ['x' => 5, 'y' => 6]]])->assertOk();
        $this->w($ceo, 'DELETE', "chart/boxes/{$s1}", [])->assertOk();
        $this->assertArrayNotHasKey($s1, $this->storedLayout());
        // Dropped on another box: it goes into the automatic layout under its new boss.
        $this->w($ceo, 'PATCH', "chart/boxes/{$s2}", ['save' => true, 'parent_id' => $m2])->assertOk();
        $this->assertSame([$m2 => ['x' => 5, 'y' => 6]], $this->storedLayout());

        // The places row is read entry by entry: a bad entry or a box no longer in the chart is left out, the rest kept;
        // the chart row never holds places (an org part with a `layout` key reads without it).
        DB::table('app_settings')->where('key', 'company.likha.org_chart.layout')->update(['value' => json_encode([
            $m2 => ['x' => 1.5, 'y' => 2], $lead => ['x' => 7, 'y' => 8], 'ffffffffffff' => ['x' => 1, 'y' => 1], $top => 'junk',
        ])]);
        $this->assertSame([$lead => ['x' => 7, 'y' => 8]], $this->api('GET', 'chart?org=1', null, $ceo)->assertOk()->json('org.layout'));
        $raw = $this->stored();
        $old = $raw;
        $old['org']['layout'] = [$m2 => ['x' => 1, 'y' => 2]];
        $this->assertSame($raw, \App\Support\OrgChart\OrgChart::fromStored(json_encode($old))->toArray());
        DB::table('app_settings')->where('key', 'company.likha.org_chart.layout')->update(['value' => 'not json']);
        $this->assertSame([], $this->api('GET', 'chart?org=1', null, $ceo)->json('org.layout'));
        // No row (a chart from before 419b): an empty layout object.
        DB::table('app_settings')->where('key', 'company.likha.org_chart.layout')->delete();
        $r = $this->api('GET', 'chart?org=1', null, $ceo)->assertOk();
        $this->assertSame([], $r->json('org.layout'));
        $this->assertStringContainsString('"layout":{}', $r->getContent());
    }
}

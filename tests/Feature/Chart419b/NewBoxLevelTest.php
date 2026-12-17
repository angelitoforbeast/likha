<?php

namespace Tests\Feature\Chart419b;

use App\Support\OrgChart\OrgChart;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b item 8: a box added under a parent gets the level right below the parent's level (under a Team Leader box:
 * the staff level), so a staff box never looks like a Team Leader box; "Make team" shows only on a box of the team level
 * that holds no team and is not inside a team (the rule runs in tests/js/org-chart.test.cjs). Existing boxes are not
 * changed: no data move.
 */
final class NewBoxLevelTest extends Chart419bTestCase
{
    public function test_S_419b_8_1_a_new_box_gets_the_level_right_below_its_parents(): void
    {
        [$ceo, $top, $m1, $m2, $lead, $s1, $s2] = $this->mockChart();
        $this->assertSame(['manager', 'manager', 'team-leader', 'staff', 'staff'], array_map(fn ($id) => $this->levelOf($id), [$m1, $m2, $lead, $s1, $s2]));
        // Under the last level: no level below it, so none. At the top, or under a box with no level: none (as before).
        $under = $this->box($ceo, 'Under staff', $s1);
        $this->assertNull($this->levelOf($under));
        $loose = $this->box($ceo, 'Loose');
        $this->assertNull($this->levelOf($loose));
        $this->assertNull($this->levelOf($this->box($ceo, 'Under loose', $loose)));
        // The page adds the same way; the level follows the company's own list (renamed, reordered).
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $levels = [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'manager', 'name' => 'Head'], ['id' => 'staff', 'name' => 'Marketing Staff'],
            ['id' => 'team-leader', 'name' => 'Team Leader', 'team' => true]];
        $this->w($ceo, 'PUT', 'chart/levels', ['levels' => $levels])->assertOk();
        $this->actingAs($ceo)->postJson('/org-chart/boxes', ['title' => 'New', 'parent_id' => $m2, 'add_key' => bin2hex(random_bytes(16)), 'version' => $this->ver()])->assertOk();
        $boxes = $this->stored()['boxes'];
        $this->assertSame('staff', $this->levelOf(end($boxes)['id']), 'the level right below Head in this list');
        // A branch editor's add gets the level too (it is not a level they chose).
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Vina Leader');
        $this->fill($ceo, $lead, $oic);
        $mine = $this->box($oic, 'Marketing Staff 3', $lead);
        $this->assertNull($this->levelOf($mine), 'under team-leader, the last level in this list');
    }

    public function test_S_419b_8_2_a_chart_with_no_levels_edited_stays_without_an_org_part(): void
    {
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $top = $this->box($ceo, 'CEO');
        $this->box($ceo, 'Staff', $top);
        $this->assertSame(['v', 'boxes', 'adds'], array_keys($this->stored()), 'no org part made by an add');
    }

    public function test_S_419b_8_3_live_shapes_read_the_same_and_nothing_is_moved(): void
    {
        // Spec 419's S_419_7 shape (Likha: 10 boxes, a team on the Team Leader box, the rest with no level) and the 417
        // shape (a Team Leader box with no level whose person's role is on the team level): stored as is, read as is.
        $ids = [];
        for ($i = 0; $i < 10; $i++) $ids[] = sprintf('%012x', $i + 1);
        $likha = ['v' => 1, 'boxes' => [], 'adds' => []];
        foreach ($ids as $i => $id) $likha['boxes'][] = ['id' => $id, 'title' => 'Box ' . $i, 'parent_id' => $i === 0 ? null : ($i < 3 ? $ids[0] : $ids[2]), 'user_id' => null];
        $likha['org'] = OrgChart::defaultOrg();
        $likha['org']['boxes'][$ids[2]] = ['level' => 'team-leader', 'team' => ['name' => 'Glow', 'pages' => ['Alpha FB']]];
        $json = json_encode($likha);
        DB::table('app_settings')->updateOrInsert(['key' => 'company.likha.org_chart'], ['value' => $json]);
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $org = $this->api('GET', 'chart?org=1', null, $ceo)->assertOk()->json('org');
        $this->assertSame([$ids[2]], $org['leader_boxes']);
        $this->assertSame([], $org['layout']);
        $this->assertSame($json, DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'), 'reading moves no data');
    }
}

<?php

namespace Tests\Feature\Chart419b;

use App\Support\OrgChart\OrgChart;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b-2 B3/B4: the saved places live in their own row (`company.<co>.org_chart.layout`), outside the chart's org
 * part: a first drag never makes an org part (so new boxes keep the level rule they had), the places never count toward
 * the chart's MAX_BYTES, and they have their own cap (one per box: OrgChart::MAX_LAYOUT). The answers keep `org.layout`.
 */
final class LayoutStorageTest extends Chart419bTestCase
{
    public function test_S_419b_B3_a_first_drag_on_a_chart_with_no_org_part_makes_none(): void
    {
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $top = $this->box($ceo, 'Chief Executive Officer');
        $m1 = $this->box($ceo, 'Manager 1', $top);
        $this->assertArrayNotHasKey('org', $this->stored());
        $before = $this->box($ceo, 'Before the drag', $m1);
        $this->assertNull($this->levelOf($before), 'no org part: no level below');

        $this->layout($ceo, ['positions' => [$m1 => ['x' => 10, 'y' => 20]]])->assertOk()->assertJsonPath("org.layout.{$m1}", ['x' => 10, 'y' => 20]);
        $this->assertArrayNotHasKey('org', $this->stored(), 'the drag made no org part');
        $this->assertSame([$m1 => ['x' => 10, 'y' => 20]], $this->storedLayout());
        $after = $this->box($ceo, 'After the drag', $m1);
        $this->assertNull($this->levelOf($after), 'the same level behaviour as before the drag');
        $this->assertArrayNotHasKey('org', $this->stored());

        // Delete line keeping the place: no org part either; GET answers org.layout.
        $this->w($ceo, 'PATCH', "chart/boxes/{$after}", ['save' => true, 'parent_id' => null, 'position' => ['x' => 1, 'y' => 2]])->assertOk();
        $this->assertArrayNotHasKey('org', $this->stored());
        $this->assertSame(['x' => 1, 'y' => 2], $this->storedLayout()[$after]);
        $this->assertSame(['x' => 1, 'y' => 2], $this->api('GET', 'chart?org=1', null, $ceo)->json("org.layout.{$after}"));
    }

    public function test_S_419b_B4_places_do_not_count_toward_the_chart_bytes_and_have_their_own_cap(): void
    {
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $this->box($ceo, 'Top');
        // A chart close to MAX_BYTES (long titles), stored as is.
        $boxes = [];
        $i = 0;
        do {
            $boxes[] = ['id' => sprintf('%012x', 0xa00000000000 + $i), 'title' => str_pad('Box ' . $i, OrgChart::MAX_TITLE, 'x'), 'parent_id' => null, 'user_id' => null];
            $i++;
        } while (strlen(OrgChart::encode(['v' => 1, 'boxes' => $boxes, 'adds' => []])) < OrgChart::MAX_BYTES - 200 && count($boxes) < OrgChart::MAX_BOXES);
        $json = OrgChart::encode(['v' => 1, 'boxes' => $boxes, 'adds' => []]);
        $this->assertGreaterThan(OrgChart::MAX_BYTES - 200, strlen($json));
        DB::table('app_settings')->where('key', 'company.likha.org_chart')->update(['value' => $json]);

        // Every box placed at the far corner: accepted; the chart row is unchanged.
        $all = array_fill_keys(array_column($boxes, 'id'), ['x' => -100000, 'y' => -100000]);
        $this->layout($ceo, ['positions' => $all])->assertOk();
        $this->assertCount(count($boxes), $this->storedLayout());
        $this->assertSame($json, DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'));
        // A box can still be renamed (the chart's own bytes are what count).
        $this->w($ceo, 'PATCH', 'chart/boxes/' . $boxes[0]['id'], ['title' => 'Short'])->assertOk();

        // More places than a chart can have boxes: 422 with readable words, nothing saved.
        $this->assertSame(500, OrgChart::MAX_LAYOUT);
        $over = [];
        for ($k = 0; $k <= OrgChart::MAX_LAYOUT; $k++) $over[sprintf('%012x', 0xb00000000000 + $k)] = null;
        $before = $this->storedLayout();
        $r = $this->refusal($this->layout($ceo, ['positions' => $over]), 422, 'invalid');
        $this->assertSame('Send at most 500 places at a time: a chart has at most 500 boxes.', $r['message']);
        $this->assertSame($before, $this->storedLayout());
    }
}

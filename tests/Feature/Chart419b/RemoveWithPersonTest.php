<?php

namespace Tests\Feature\Chart419b;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b item 7: a box with a person in it can be removed. The person goes back to "People not on the chart" (the
 * account and the role stay); the boxes under it move up to its boss; its team as before (spec 419). History: the person
 * removed and the box removed.
 */
final class RemoveWithPersonTest extends Chart419bTestCase
{
    public function test_S_419b_7_1_removing_a_filled_box_unplaces_the_person_and_moves_the_boxes_under_it_up(): void
    {
        [$ceo, $top, $m1, , $lead, $s1] = $this->mockChart();
        $mgr = $this->person('likha', 'Marketing Manager', name: 'Mark Manager');
        $this->fill($ceo, $m1, $mgr);
        DB::table('org_change_logs')->delete();

        $this->w($ceo, 'DELETE', "chart/boxes/{$m1}", [])->assertOk();
        $this->assertNull($this->boxRow($m1));
        $this->assertSame($top, $this->boxRow($lead)['parent_id'], 'the box under it moves up to its boss');
        $org = $this->api('GET', 'chart?org=1', null, $ceo)->json('org');
        $this->assertContains(['id' => $mgr->id, 'name' => 'Mark Manager'], $org['unplaced']);
        $this->assertSame('Marketing Manager', DB::table('employee_profiles')->where('user_id', $mgr->id)->value('role'), 'role unchanged');
        $this->assertSame('Active', DB::table('employee_profiles')->where('user_id', $mgr->id)->value('status'), 'account unchanged');
        $rows = DB::table('org_change_logs')->orderBy('id')->get();
        $this->assertSame(['box_moved', 'person_removed', 'box_removed'], $rows->pluck('action')->all(), 'the box under it moved up, then the person and the box');
        $this->assertSame(['Mark Manager', null], [$rows[1]->before, $rows[1]->after]);

        // The top box with the CEO in it: its boxes become not connected; the web page removes the same way.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->actingAs($ceo)->deleteJson("/org-chart/boxes/{$top}", ['version' => $this->ver()])->assertOk();
        $this->assertNull($this->boxRow($lead)['parent_id']);
        // A Team Leader box with a person and a team: the team goes (alone), the staff move up.
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Vina Leader');
        $this->fill($ceo, $lead, $oic);
        $this->w($ceo, 'DELETE', "chart/boxes/{$lead}", [])->assertOk();
        $this->assertNull($this->boxRow($s1)['parent_id']);
        $this->assertSame([], $this->api('GET', 'chart?org=1', null, $ceo)->json('org.teams'));
    }

    public function test_S_419b_7_2_a_branch_editor_removes_filled_boxes_only_in_their_branch(): void
    {
        [$ceo, , , , $lead, $s1] = $this->mockChart();
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Vina Leader');
        $staff = $this->person('likha', 'Marketing Staff 1', name: 'Sam Staff');
        $this->fill($ceo, $lead, $oic);
        $this->fill($ceo, $s1, $staff);
        $this->refusal($this->w($oic, 'DELETE', "chart/boxes/{$lead}", []), 403, 'forbidden');
        $this->w($oic, 'DELETE', "chart/boxes/{$s1}", [])->assertOk();
        $this->assertNull($this->boxRow($s1));
    }
}

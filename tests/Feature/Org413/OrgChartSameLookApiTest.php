<?php

namespace Tests\Feature\Org413;

use App\Support\OrgChart\TeamPages;
use Tests\Feature\Org411\Org411TestCase;

require_once __DIR__ . '/../Org411/Org411TestCase.php';

/**
 * Spec 413b: the bot's org chart (Forbeast 104b) looks and works as this site's /org-chart, through the identity API.
 * The bot stores nothing, so it needs two things the page has: the people of the company in no box ("Not in a box",
 * `org.unplaced` in GET chart?org=1) and the company's "Page access follows the org chart" switch (PUT chart/page-access).
 */
class OrgChartSameLookApiTest extends Org411TestCase
{
    public function test_S_413b_1_chart_org_lists_the_active_people_in_no_box_for_those_who_edit_the_chart(): void
    {
        [$ceo, $manager, $staffA] = $this->teams();
        $dan = $this->person('likha', 'Marketing Staff 1', name: 'Dan Torres');
        $gina = $this->person('likha', 'Data Encoder', name: 'Gina Ramos');
        $this->person('likha', 'Marketing Staff 1', name: 'Old Leaver', status: 'Inactive');
        $this->person('incepxion', 'Marketing Staff 1', name: 'Their Person');
        $admin = $this->person('likha', 'Admin', name: 'Ada Admin');

        // As the page lists them: active people of the company in no box, by name (the Admin too, who is in no box).
        $expected = [['id' => $admin->id, 'name' => 'Ada Admin'], ['id' => $dan->id, 'name' => 'Dan Torres'], ['id' => $gina->id, 'name' => 'Gina Ramos']];
        foreach ([$ceo, $manager, $admin] as $who) {
            $this->assertSame($expected, $this->api('GET', 'chart?org=1', null, $who)->assertOk()->json('org.unplaced'), $who->name);
        }

        // Someone who can't edit the chart (staff) gets an empty list; GET chart without org stays exactly as in 379.
        $this->assertSame([], $this->api('GET', 'chart?org=1', null, $staffA)->assertOk()->json('org.unplaced'));
        $this->assertSame(['chart'], array_keys($this->api('GET', 'chart', null, $ceo)->assertOk()->json()));

        // Put in a box: no longer listed.
        $box = $this->box($ceo, 'New Box');
        $this->fill($ceo, $box, $dan);
        $this->assertSame(['Ada Admin', 'Gina Ramos'], array_column($this->api('GET', 'chart?org=1', null, $ceo)->json('org.unplaced'), 'name'));
    }

    public function test_S_413b_3_chart_org_lists_every_active_person_of_the_company_for_the_bots_person_picker(): void
    {
        [$ceo, $manager, $staffA] = $this->teams();
        $dan = $this->person('likha', 'Marketing Staff 1', name: 'Dan Torres');
        $old = $this->person('likha', 'Marketing Staff 1', name: 'Old Leaver', status: 'Inactive');
        $theirs = $this->person('incepxion', 'Marketing Staff 1', name: 'Their Person');
        $box = $this->box($ceo, 'New Box');
        $this->fill($ceo, $box, $dan);

        // The bot stores no people: its picker is the site's own list (the /org-chart page's), in a box or not, with
        // only the site id, the name and the role: no email, no phone.
        $people = $this->api('GET', 'chart?org=1', null, $ceo)->assertOk()->json('org.people');
        $expected = [];
        foreach (\App\Support\OrgChart\ChartPeople::active('likha') as $id => $name) {
            $expected[] = $id;
        }
        $this->assertSame($expected, array_column($people, 'id'), 'every active person of the company, by name');
        foreach ([$ceo, $manager, $staffA, $dan] as $in) {
            $this->assertContains($in->id, array_column($people, 'id'), $in->name);
        }
        $this->assertNotContains($old->id, array_column($people, 'id'), 'an inactive person is not offered');
        $this->assertNotContains($theirs->id, array_column($people, 'id'), 'nor another company\'s');
        foreach ($people as $person) {
            $this->assertSame(['id', 'name', 'role'], array_keys($person));
            $this->assertIsInt($person['id']);
        }
        $this->assertSame('Marketing Staff 1', collect($people)->firstWhere('id', $dan->id)['role']);
        $this->assertSame('Dan Torres', collect($people)->firstWhere('id', $dan->id)['name']);
        $this->assertSame($people, $this->api('GET', 'chart?org=1', null, $manager)->json('org.people'), 'a Manager edits the chart too');

        // Someone who can't edit the chart gets an empty list.
        $this->assertSame([], $this->api('GET', 'chart?org=1', null, $staffA)->assertOk()->json('org.people'));
    }

    public function test_S_413b_2_put_chart_page_access_turns_the_switch_for_the_ceo_and_the_owner_only(): void
    {
        [$ceo, $manager, $staffA] = $this->teams();
        $owner = $this->person('likha', 'Owner');
        $admin = $this->person('likha', 'Admin');
        $v = $this->ver();

        $this->assertSame(['page_access_by_chart' => true], $this->api('PUT', 'chart/page-access', ['on' => true], $ceo)->assertOk()->json());
        $this->assertTrue(TeamPages::byChart('likha'));
        $this->assertFalse(TeamPages::byChart('incepxion'), 'the actor\'s company only');
        $this->assertTrue($this->api('GET', 'chart?org=1', null, $ceo)->json('org.page_access_by_chart'));
        $this->assertSame($v, $this->ver(), 'a company setting, not a chart change');

        $this->assertSame(['page_access_by_chart' => false], $this->api('PUT', 'chart/page-access', ['on' => false], $owner)->assertOk()->json());
        $this->assertFalse(TeamPages::byChart('likha'));

        // Anyone else: refused as the page refuses them; nothing changes.
        foreach ([$admin, $manager, $staffA] as $who) {
            $this->refusal($this->api('PUT', 'chart/page-access', ['on' => true], $who), 403, 'forbidden');
        }
        $this->assertFalse(TeamPages::byChart('likha'));

        // Only true or false.
        foreach ([['on' => 'yes'], ['on' => 1], []] as $body) {
            $this->refusal($this->api('PUT', 'chart/page-access', $body, $ceo), 422, 'invalid');
        }
        $this->assertFalse(TeamPages::byChart('likha'));
    }
}

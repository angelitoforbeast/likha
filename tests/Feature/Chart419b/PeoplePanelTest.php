<?php

namespace Tests\Feature\Chart419b;

use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamRoster;

require_once __DIR__ . '/Chart419bTestCase.php';

/**
 * Spec 419b item 4: "People not on the chart". A person dropped on a vacant box fills it (the box panel's Save,
 * {save: true, user_id}); dropped on a Team Leader box adds a member box with them (POST boxes with user_id). Same rights
 * and refusals as Fill; the 6-staff cap holds.
 */
final class PeoplePanelTest extends Chart419bTestCase
{
    private function add(\App\Models\User $actor, ?string $parent, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->w($actor, 'POST', 'chart/boxes', $extra + ['title' => 'Marketing Staff', 'parent_id' => $parent, 'add_key' => bin2hex(random_bytes(16))]);
    }

    public function test_S_419b_4_1_a_person_dropped_on_a_team_leader_gets_a_new_member_box(): void
    {
        [$ceo, , , , $lead] = $this->mockChart();
        $kris = $this->person('likha', 'Marketing Staff 1', name: 'Kris Bautista');
        $this->assertContains(['id' => $kris->id, 'name' => 'Kris Bautista'], $this->api('GET', 'chart?org=1', null, $ceo)->json('org.unplaced'));
        $v = $this->ver();

        $r = $this->add($ceo, $lead, ['user_id' => $kris->id])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()), 'with a person the answer has the org part too');
        $this->assertSame($v + 1, $this->ver(), 'one write');
        $boxes = $this->stored()['boxes'];
        $new = end($boxes);
        $this->assertSame([$lead, $kris->id, 'Marketing Staff'], [$new['parent_id'], $new['user_id'], $new['title']]);
        $this->assertSame('staff', $this->levelOf($new['id']));
        $this->assertNotContains($kris->id, array_column($this->api('GET', 'chart?org=1', null, $ceo)->json('org.unplaced'), 'id'));

        // The same add key again makes nothing more.
        $key = bin2hex(random_bytes(16));
        $paolo = $this->person('likha', 'Marketing Staff 1', name: 'Paolo Mendoza');
        $this->add($ceo, $lead, ['user_id' => $paolo->id, 'add_key' => $key])->assertOk();
        $n = count($this->stored()['boxes']);
        $this->add($ceo, $lead, ['user_id' => $paolo->id, 'add_key' => $key])->assertOk();
        $this->assertCount($n, $this->stored()['boxes']);

        // Someone already in a box moves here (their old box stays, vacant), as Fill does.
        $old = $new['id'];
        $this->add($ceo, $lead, ['user_id' => $kris->id])->assertOk();
        $this->assertNull($this->boxRow($old)['user_id']);
        $boxes = $this->stored()['boxes'];
        $this->assertSame($kris->id, end($boxes)['user_id']);

        // The web page adds the same way.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $jess = $this->person('likha', 'Marketing Staff 1', name: 'Jess Santos');
        $r = $this->actingAs($ceo)->postJson('/org-chart/boxes', ['title' => 'Marketing Staff', 'parent_id' => $lead, 'user_id' => $jess->id,
            'add_key' => bin2hex(random_bytes(16)), 'version' => $this->ver()])->assertOk();
        $boxes = $this->stored()['boxes'];
        $this->assertSame($jess->id, end($boxes)['user_id']);
    }

    public function test_S_419b_4_2_the_six_staff_cap_bad_people_and_rights_are_refused_and_nothing_changes(): void
    {
        [$ceo, $top, $m1, $m2, $lead] = $this->mockChart();
        for ($i = 3; $i <= 6; $i++) $this->add($ceo, $lead)->assertOk();
        $before = $this->stored();
        $kris = $this->person('likha', 'Marketing Staff 1', name: 'Kris Bautista');
        $this->assertSame(TeamRoster::STAFF_FULL, $this->refusal($this->add($ceo, $lead, ['user_id' => $kris->id]), 422, 'chart_refused')['message']);
        $other = $this->person('incepxion', 'Marketing Staff 1', name: 'Other Company');
        $this->assertSame(OrgChartStore::CHOOSE_A_PERSON, $this->refusal($this->add($ceo, $top, ['user_id' => $other->id]), 422, 'chart_refused')['message']);
        $gone = $this->person('likha', 'Marketing Staff 1', status: 'Inactive', name: 'Gone Person');
        $this->assertSame(OrgChartStore::CHOOSE_A_PERSON, $this->refusal($this->add($ceo, $top, ['user_id' => $gone->id]), 422, 'chart_refused')['message']);
        $this->assertSame(OrgChartStore::CHOOSE_A_PERSON, $this->refusal($this->add($ceo, $top, ['user_id' => 'x']), 422, 'chart_refused')['message']);
        $this->assertSame($before, $this->stored());

        // A branch editor adds with a person only in their branch, and takes nobody out of a box outside it.
        $oic = $this->person('likha', 'Marketing - OIC', name: 'Vina Leader');
        $mgrPerson = $this->person('likha', 'Marketing Manager', name: 'Mark Manager');
        $this->fill($ceo, $m1, $mgrPerson);
        $this->refusal($this->add($mgrPerson, $top, ['user_id' => $kris->id]), 403, 'forbidden');
        $this->fill($ceo, $m2, $oic); // a person in a box outside the Manager's branch
        $this->refusal($this->add($mgrPerson, $m1, ['user_id' => $oic->id]), 403, 'forbidden');
        $this->add($mgrPerson, $m1, ['user_id' => $kris->id])->assertOk();
    }

    public function test_S_419b_4_3_a_person_dropped_on_a_vacant_box_fills_it_with_the_one_save(): void
    {
        [$ceo, , , $m2] = $this->mockChart();
        $kris = $this->person('likha', 'Marketing Staff 1', name: 'Kris Bautista');
        $this->w($ceo, 'PATCH', "chart/boxes/{$m2}", ['save' => true, 'user_id' => $kris->id])->assertOk();
        $this->assertSame($kris->id, $this->boxRow($m2)['user_id']);
    }
}

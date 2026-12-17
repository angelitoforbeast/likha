<?php

namespace Tests\Feature\Org389;

/**
 * Spec 389 S-389.D.3: the identity API gives levels, box levels and team pages; the 379 answers are unchanged (the bot's
 * parser takes the chart as exactly {v, version, boxes} and each box as exactly four keys).
 */
class ChartApiOrgTest extends Org389TestCase
{
    public function test_S_389_D_3_chart_with_org_1_adds_the_org_part_and_the_379_answers_stay_exactly_as_they_were(): void
    {
        $this->fbPage('Page B', '1002');
        $this->fbPage('Page A', '1001');
        $ceo = $this->person('likha', 'CEO');
        $lead = $this->person('likha', 'Marketing - OIC');

        // Before any org edit: org=1 gives the defaults, edited false, empty maps as JSON objects.
        $r = $this->api('GET', 'chart?org=1', null, $ceo)->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        // Spec 411 amendment 3 adds page_access_by_chart at the end; spec 417 adds teams and leader_boxes after it; spec 413b adds unplaced (the people in no box) and people (the bot's person picker) last.
        $this->assertSame(['edited', 'levels', 'team_level', 'roles', 'boxes', 'pages', 'actor_pages', 'page_access_by_chart', 'teams', 'leader_boxes', 'roles_see_all', 'unconnected', 'layout', 'unplaced', 'people'], array_keys($r->json('org')));
        $this->assertFalse($r->json('org.edited'));
        $this->assertStringContainsString('"boxes":{}', $r->getContent());
        // Spec 419: every role below the Owner is listed; the default map places three of them.
        $roles = array_fill_keys(\App\Support\OrgChart\OrgChart::mappableRoles(), null);
        $roles = array_merge($roles, ['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing Staff 1' => 'staff']);
        ksort($roles);
        $this->assertSame($roles, collect($r->json('org.roles'))->sortKeys()->all());
        $this->assertSame([['name' => 'Page A', 'page_ids' => ['1001'], 'team_box_id' => null], ['name' => 'Page B', 'page_ids' => ['1002'], 'team_box_id' => null]], $r->json('org.pages'));
        $this->assertNull($r->json('org.actor_pages'));

        // A team: the old answers keep their exact 379 shape.
        $top = $this->box($ceo, 'Top');
        $t = $this->box($ceo, 'Team', $top);
        $this->fill($ceo, $t, $lead);
        $r = $this->team($ceo, $t, ['name' => 'Team One', 'pages' => ['page a']])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'Team One', 'pages' => ['Page A']]], $r->json("org.boxes.{$t}"), 'the company\'s spelling');

        $plain = $this->api('GET', 'chart', null, $ceo)->assertOk()->json();
        $this->assertSame(['chart'], array_keys($plain));
        $this->assertSame(['v', 'version', 'boxes'], array_keys($plain['chart']));
        foreach ($plain['chart']['boxes'] as $box) $this->assertSame(['id', 'title', 'parent_id', 'user_id'], array_keys($box));
        $rename = $this->w($ceo, 'PATCH', "chart/boxes/{$top}", ['title' => 'Top box'])->assertOk()->json();
        $this->assertSame(['chart'], array_keys($rename));
        $this->assertSame(['v', 'version', 'boxes'], array_keys($rename['chart']));
        $this->assertSame(['v', 'boxes', 'adds', 'org'], array_keys($this->stored()));

        // With org=1 after the edit.
        $j = $this->api('GET', 'chart?org=1', null, $lead)->assertOk()->json();
        $this->assertTrue($j['org']['edited']);
        $this->assertSame(['Page A'], $j['org']['actor_pages']);
        $this->assertSame($t, array_column($j['org']['pages'], 'team_box_id', 'name')['Page A']);
        $this->assertSame($plain['chart']['version'] + 1, $j['chart']['version']);

        // The ETag works for both answers and they differ.
        $e1 = $this->api('GET', 'chart', null, $ceo)->headers->get('ETag');
        $e2 = $this->api('GET', 'chart?org=1', null, $ceo)->headers->get('ETag');
        $this->assertNotNull($e1);
        $this->assertNotSame($e1, $e2);
        $this->api('GET', 'chart?org=1', null, $ceo, ['headers' => ['If-None-Match' => $e2]])->assertStatus(304);

        // A bad body: the same 422 `invalid` as 379, naming the new keys.
        $j = $this->refusal($this->w($ceo, 'PATCH', "chart/boxes/{$t}", ['title' => 'X', 'team' => null]), 422, 'invalid');
        $this->assertSame('Send exactly one of title, parent_id, user_id, level or team.', $j['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChart::TEAM_NAME, $this->refusal($this->team($ceo, $t, ['name' => '', 'pages' => []]), 422, 'chart_refused')['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChart::UNKNOWN_PAGE, $this->refusal($this->team($ceo, $t, ['name' => 'T', 'pages' => ['Nope']]), 422, 'chart_refused')['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChart::NO_LEVEL, $this->refusal($this->level($ceo, $t, 'nope'), 422, 'chart_refused')['message']);
        $this->assertSame(\App\Support\OrgChart\OrgChart::TEAM_NESTED, $this->refusal($this->team($ceo, $top, ['name' => 'Outer', 'pages' => []]), 422, 'chart_refused')['message']);
    }

    public function test_S_389_D_3_the_bot_import_and_the_old_shapes_still_work_with_an_org_part(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->api('PUT', 'chart', ['mode' => 'import', 'version' => 0, 'chart' => ['v' => 1, 'boxes' => [['id' => 'aaaaaaaaaaaa', 'title' => 'CEO', 'parent_id' => null, 'user_id' => null]]]], $ceo)
            ->assertOk()->assertExactJson(['chart' => ['v' => 1, 'version' => 1, 'boxes' => [['id' => 'aaaaaaaaaaaa', 'title' => 'CEO', 'parent_id' => null, 'user_id' => null]]]]);
        $this->level($ceo, 'aaaaaaaaaaaa', 'ceo')->assertOk();
        // Removing the box takes its level with it; the chart reads back without the box.
        $this->w($ceo, 'DELETE', 'chart/boxes/aaaaaaaaaaaa', [])->assertOk()->assertExactJson(['chart' => ['v' => 1, 'version' => 3, 'boxes' => []]]);
        $this->assertSame([], (array) $this->stored()['org']['boxes']);

        // A role map edited on the empty chart survives the bot's import, and the import's answer is still the 379 one.
        $this->w($ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Marketing Staff 1' => 'manager']])->assertOk();
        $this->api('PUT', 'chart', ['mode' => 'import', 'version' => 4, 'chart' => ['v' => 1, 'boxes' => [['id' => 'bbbbbbbbbbbb', 'title' => 'Top', 'parent_id' => null, 'user_id' => null]]]], $ceo)
            ->assertOk()->assertExactJson(['chart' => ['v' => 1, 'version' => 5, 'boxes' => [['id' => 'bbbbbbbbbbbb', 'title' => 'Top', 'parent_id' => null, 'user_id' => null]]]]);
        $this->assertSame(['CEO' => 'ceo', 'Marketing Staff 1' => 'manager'], $this->stored()['org']['roles']);
    }
}

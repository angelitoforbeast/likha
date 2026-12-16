<?php

namespace Tests\Feature\Org389;

/**
 * Spec 389 S-389.E.2 on the site page /org-chart: the levels editor and role map (CEO, Owner), team boxes with their page
 * list (search, multi-select, which team holds each), the move confirmation, errors in place; a Manager's page.
 * The screenshots (desktop and phone) are in docs/specs/389-*.png.
 */
class OrgChartPageTeamsTest extends Org389TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    public function test_S_389_E_2_the_ceo_page_has_the_levels_editor_role_map_team_picker_and_move_confirmation(): void
    {
        $this->fbPage('Page One', '1001');
        $this->fbPage('Page Two', '1002');
        $this->fbPage('Not Ours', '2001', 'incepxion');
        $ceo = $this->person('likha', 'CEO');
        $this->actingAs($ceo);

        $html = $this->get('/org-chart')->assertOk()->getContent();
        // Spec 413: the same editors on the canvas's panels (the levels and roles panel, the team pages picker).
        foreach (['Levels', 'Save levels', 'Add level', 'Team level', 'Roles and levels', 'Save roles', 'Save team', 'Search pages',
            'All pages (includes pages added later)', 'Move them', 'Move the pages to this team?', 'Page One', 'Marketing Staff'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('Not Ours', $html, 'only the company\'s pages');
        // Errors in place, and the move confirmation, are in the page's script.
        $this->assertStringContainsString("if (r.status === 422 && j.error === 'pages_held' && opts.onHeld)", $html);
        $this->assertMatchesRegularExpression(\Tests\Feature\SiteIdentity\OrgChartPageTest::STALE_RETURNS, $html);

        // The page's JSON calls.
        $this->postJson('/org-chart/boxes', ['title' => 'Team A', 'parent_id' => null, 'add_key' => str_repeat('1', 32), 'version' => 0])->assertOk();
        $this->postJson('/org-chart/boxes', ['title' => 'Team B', 'parent_id' => null, 'add_key' => str_repeat('2', 32), 'version' => 1])->assertOk();
        [$a, $b] = array_column($this->stored()['boxes'], 'id');
        $r = $this->patchJson("/org-chart/boxes/{$a}", ['team' => ['name' => 'A', 'pages' => ['Page One']], 'version' => 2])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame($a, array_column($r->json('org.pages'), 'team_box_id', 'name')['Page One']);
        $held = $this->patchJson("/org-chart/boxes/{$b}", ['team' => ['name' => 'B', 'pages' => ['Page One', 'Page Two']], 'version' => 3])->assertStatus(422);
        $this->assertSame('pages_held', $held->json('error'));
        $this->assertSame('"Page One" is in the team "A". Move it to this team?', $held->json('message'));
        $this->patchJson("/org-chart/boxes/{$b}", ['team' => ['name' => 'B', 'pages' => ['Page One', 'Page Two']], 'confirm_move' => true, 'version' => 3])->assertOk();
        $this->assertSame([], $this->stored()['org']['boxes'][$a]['team']['pages']);

        $this->putJson('/org-chart/levels', ['levels' => [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'manager', 'name' => 'Manager'], ['name' => 'Supervisor'],
            ['id' => 'team-leader', 'name' => 'Team Leader', 'team' => true], ['id' => 'staff', 'name' => 'Marketing Staff']], 'version' => 4])->assertOk();
        $this->putJson('/org-chart/roles', ['roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'manager', 'Marketing' => 'staff'], 'version' => 5])->assertOk()
            ->assertJsonPath('org.roles.Marketing - OIC', 'manager');
        $bad = $this->putJson('/org-chart/levels', ['levels' => [['id' => 'ceo', 'name' => 'CEO']], 'version' => 6])->assertStatus(422);
        $this->assertSame(\App\Support\OrgChart\OrgChart::LEVELS_COUNT, $bad->json('message'));
    }

    public function test_S_389_E_2_a_managers_page_edits_only_below_their_box_and_never_the_levels(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing - OIC', name: 'Manny Manager');
        $this->w($ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'manager']])->assertOk();
        $mine = $this->box($ceo, 'Manager');
        $this->fill($ceo, $mine, $m);
        // Spec 413: what the canvas shows controls for (not the top, their own box, their role's level).
        $html = $this->actingAs($m)->get('/org-chart')->assertOk()->getContent();
        $this->assertStringContainsString('"rights":{"boxes":"below","org":"below","levels":false,"below":"' . $mine . '","level":"manager"}', $html);
        $this->putJson('/org-chart/levels', ['levels' => [['id' => 'ceo', 'name' => 'X'], ['id' => 'team-leader', 'name' => 'Y']], 'version' => $this->ver()])->assertStatus(403);
        $this->putJson('/org-chart/roles', ['roles' => [], 'version' => $this->ver()])->assertStatus(403);
        $this->postJson('/org-chart/boxes', ['title' => 'Mine', 'parent_id' => $mine, 'add_key' => str_repeat('3', 32), 'version' => $this->ver()])->assertOk();
    }
}

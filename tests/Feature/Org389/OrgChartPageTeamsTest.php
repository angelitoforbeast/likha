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
        foreach (['Levels', 'Save levels', 'Add level', 'Teams sit on this level', 'Roles and levels', 'Save roles', 'Make a team', 'Search pages',
            'All pages (includes pages added later)', 'Move them', 'data-move-confirm', 'Page One', 'Marketing Staff'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('Not Ours', $html, 'only the company\'s pages');
        // Errors in place, and the move confirmation, are in the page's script.
        $this->assertStringContainsString("if (r.status === 422 && j.error === 'pages_held')", $html);
        $this->assertMatchesRegularExpression('/if \(r\.status === 409\) \{\s*\/\/[^\n]*\n\s*this\.conflict = true;\s*return;/', $html);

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
        $html = $this->actingAs($m)->get('/org-chart')->assertOk()->getContent();
        $this->assertStringContainsString('\\u0022top\\u0022:false', $html);
        $this->assertStringContainsString('\\u0022box\\u0022:\\u0022' . $mine . '\\u0022', $html);
        $this->assertStringContainsString('\\u0022level\\u0022:\\u0022manager\\u0022', $html);
        $this->putJson('/org-chart/levels', ['levels' => [['id' => 'ceo', 'name' => 'X'], ['id' => 'team-leader', 'name' => 'Y']], 'version' => $this->ver()])->assertStatus(403);
        $this->putJson('/org-chart/roles', ['roles' => [], 'version' => $this->ver()])->assertStatus(403);
        $this->postJson('/org-chart/boxes', ['title' => 'Mine', 'parent_id' => $mine, 'add_key' => str_repeat('3', 32), 'version' => $this->ver()])->assertOk();
    }
}

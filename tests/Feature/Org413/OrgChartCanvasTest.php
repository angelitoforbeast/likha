<?php

namespace Tests\Feature\Org413;

use App\Models\User;
use App\Support\OrgChart\OrgChart;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Org411\Org411TestCase;

require_once __DIR__ . '/../Org411/Org411TestCase.php';

/**
 * Spec 413: /org-chart is a canvas (boxes and lines, a box panel, the team pages picker, the levels and roles panel), as
 * the bot's spec 104. The page carries the chart, its org part, the company's pages (spec 411's list) and what the person
 * may change; every write goes through the same OrgChartStore and ChartEditor as the identity API, so it works and
 * refuses as the API does. The layout and the panel rules run in Node (tests/js/org-chart.test.cjs). Every name is made up.
 */
class OrgChartCanvasTest extends Org411TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    /** The page's data, read back from the JSON the page embeds (what its script gets). */
    private function data(TestResponse $r): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="org-chart-data">(.*?)</script>#s', $r->getContent(), $m), 'the page embeds its data');

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** The page's own script (between its markers). */
    private function script(string $html): string
    {
        $this->assertSame(1, preg_match('#// org-chart:begin(.*?)// org-chart:end#s', $html, $m), 'the page has its script');

        return $m[1];
    }

    /** A page write with the current version. */
    private function web(string $method, string $uri, array $body): TestResponse
    {
        return $this->json($method, $uri, $body + ['version' => $this->ver()]);
    }

    /**
     * The same write refused by the page and by the identity API, with the same status, code and sentence; nothing
     * changes.
     */
    private function bothRefuse(User $actor, string $method, string $path, array $body, int $status, string $code, ?string $message = null): void
    {
        $v = $this->ver();
        $page = $this->actingAs($actor)->json($method, '/org-chart/' . $path, $body + ['version' => $v]);
        $api = $this->api($method, 'chart/' . $path, $body + ['version' => $v], $actor);
        $page->assertStatus($status);
        $api->assertStatus($status);
        $this->assertSame($code, $page->json('error'), $page->getContent());
        $this->assertSame([$api->json('error'), $api->json('message')], [$page->json('error'), $page->json('message')], 'the page refuses as the API does');
        if ($message !== null) $this->assertSame($message, $page->json('message'));
        $this->assertSame($v, $this->ver(), 'nothing changed');
    }

    public function test_S_413_1_the_page_is_the_canvas_with_its_data_for_each_role(): void
    {
        $this->pages();
        [$ceo, $manager, $staffA, , $a, , $m] = $this->teams();
        $this->team($ceo, $a, ['name' => 'Glow', 'pages' => ['shop walang id']])->assertOk();

        $r = $this->actingAs($ceo)->get('/org-chart')->assertOk();
        $html = $r->getContent();
        $d = $this->data($r);
        // Spec 419b: also who is looking (their folded branches) and each person's role (People not on the chart).
        $this->assertSame(['chart', 'org', 'pages', 'people', 'rights', 'me', 'person_roles'], array_keys($d));
        $this->assertSame($ceo->id, $d['me']);
        $this->assertSame($this->ver(), $d['chart']['version']);
        $this->assertSame(['CEO', 'Manager', 'Team A', 'Team B', 'Staff A', 'Staff B'], array_column($d['chart']['boxes'], 'title'));
        $this->assertSame(['boxes' => 'all', 'org' => 'all', 'levels' => true, 'below' => null, 'level' => 'ceo'], $d['rights']);
        // Spec 411's list: pages without a Facebook id too, each with the team that holds it.
        $this->assertSame([
            ['key' => 'alpha fb', 'name' => 'Alpha FB', 'facebook_page_id' => '1001', 'team_box_id' => null],
            ['key' => 'beta fb', 'name' => 'Beta FB', 'facebook_page_id' => '1003', 'team_box_id' => null],
            ['key' => 'shop walang id', 'name' => 'Shop Walang ID', 'facebook_page_id' => null, 'team_box_id' => $a],
            ['key' => 'testosterone plus', 'name' => 'Testosterone Plus', 'facebook_page_id' => null, 'team_box_id' => null],
        ], $d['pages']);
        $this->assertContains('Ana Staff', $d['people']);
        $this->assertSame(['name' => 'Glow', 'pages' => ['Shop Walang ID']], $d['org']['boxes'][$a]['team']);
        $this->assertSame('team-leader', $d['org']['team_level']);

        // The canvas and its panels, as the bot's 104 (texts), and no old form.
        foreach (['data-org-canvas', 'Add a box', 'Levels and roles', 'Zoom in', 'Zoom out', 'Fit to screen', 'oc-minimap',
            'Drag a box anywhere and it stays there.', "Or drag from a box's bottom dot to this box.", 'Remove the box', 'History', 'Delete line', 'Not connected',
            'Add a box under this one', 'All pages (includes pages added later)', 'Search pages', 'Select shown', 'Clear shown', 'no Facebook id',
            'Save team', 'Remove team', 'Move them', 'Save levels', 'Add level', 'Team level', 'Sees all pages', 'Save roles',
            'Someone else changed the chart. Reload.', 'The box and every box under it move together.'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        foreach (['orgChartUI', 'Teams sit on this level', 'Make a team', 'Directly under the company', 'Move this person to', "'Empty the box'", 'Roles and levels'] as $old) {
            $this->assertStringNotContainsString($old, $html, $old);
        }
        $this->assertStringContainsString('/js/org-chart-lib.js?v=', $html);
        // Opens, and centres a chosen box, where box text reads at 12 px or more (the rules are in the library's node test,
        // as the bot's 104); the smallest box text in the page's CSS is the library's SMALLEST_BOX_TEXT (14 px).
        $this->assertStringContainsString("render();\n    openView();", $html);
        $this->assertStringContainsString('L.openingView(places, cv.clientWidth, cv.clientHeight)', $html);
        $this->assertStringContainsString('const z = clampZ(L.focusZoom(view.z));', $html);
        // Spec 419b: the person card's names at 14 px; the card as wide as the library's NODE_W (216, the owner's mockup).
        $this->assertStringContainsString('.oc-who { margin: 0; padding-right: 24px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 14px;', $html);
        $this->assertStringContainsString('top: 0; width: 216px;', $html, "a box as wide as the library's NODE_W");
        $this->assertStringContainsString('const SMALLEST_BOX_TEXT = 14;', file_get_contents(public_path('js/org-chart-lib.js')));

        // The Owner: everything, as the CEO.
        $owner = $this->person('likha', 'Owner');
        $this->assertSame(['all', 'all', true], array_values(array_slice($this->data($this->actingAs($owner)->get('/org-chart')->assertOk())['rights'], 0, 3)));

        // An Admin: the boxes and people, not levels, teams or the role map.
        $admin = $this->person('likha', 'Admin');
        $this->assertSame(['boxes' => 'all', 'org' => 'none', 'levels' => false, 'below' => null, 'level' => null],
            $this->data($this->actingAs($admin)->get('/org-chart')->assertOk())['rights']);

        // A Manager: strictly below their own box, levels below their own.
        $this->assertSame(['boxes' => 'below', 'org' => 'below', 'levels' => false, 'below' => $m, 'level' => 'manager'],
            $this->data($this->actingAs($manager)->get('/org-chart')->assertOk())['rights']);

        // Anyone else: 404, as before.
        $this->actingAs($staffA)->get('/org-chart')->assertNotFound();
    }

    public function test_S_413b_the_view_moves_as_the_bots_in_150_ms_unless_motion_is_reduced(): void
    {
        [$ceo] = $this->teams();
        $code = $this->script($this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent());

        // Zoom in, Zoom out, Fit to screen and a chosen box move the view over L.VIEW_MS along L.viewAt (the node test);
        // the opening view, the wheel, a pinch and a pan stay immediate, as on the bot.
        $this->assertStringContainsString("matchMedia('(prefers-reduced-motion: reduce)')", $code);
        $this->assertStringContainsString('L.viewAt(from, to, cv.clientWidth, cv.clientHeight, t)', $code);
        $this->assertStringContainsString('reduced() ? 0 : L.VIEW_MS', $code);
        $this->assertSame(5, substr_count($code, 'moveView('), 'the helper, zoom in and out (one call), fit (with its empty-chart case), a chosen box');
        $this->assertStringContainsString("const zoomBy = (f) => moveView(", $code);
        $this->assertStringContainsString('function openView() {', $code);
        $this->assertStringNotContainsString('moveView(L.openingView', $code);
    }

    public function test_S_413b_text_is_set_as_the_bots_tailwind_sizes(): void
    {
        [$ceo] = $this->teams();
        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent();

        // The bot's text-sm (14/20), text-xs (12/16) and text-base (16/24), not the layout's 1.5 line height: the picker
        // rows, the panels and "Not in a box" stand at the same heights on both.
        // Spec 419: 12 px between the line above the chart and the canvas, as the bot's gap-3.
        $this->assertStringContainsString('.oc { display: grid; gap: 12px; min-width: 0; color: #111827; font-size: 14px; line-height: 20px; }', $html);
        $this->assertStringContainsString('.oc-held { margin-left: 4px; font-size: 12px; line-height: 16px; color: #b45309; }', $html);
        $this->assertStringContainsString('.oc-nofb { margin-left: 4px; font-size: 12px; line-height: 16px; color: #6b7280; }', $html);
        $this->assertStringContainsString('.oc-warn { margin: 0; font-size: 12px; line-height: 16px; color: #92400e; }', $html);
        // Spec 419b: "Not in a box" is the People not on the chart panel (its rows at 14/20 and 12/16).
        $this->assertStringContainsString('font-size: 14px; line-height: 20px; font-weight: 600; color: #0f172a; }', $html);
    }

    public function test_S_413b_the_opening_view_follows_the_canvas_size_until_the_view_is_moved(): void
    {
        [$ceo] = $this->teams();
        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent();

        // As the bot's canvas (React Flow measures its box before the first view): a canvas that gets its size after the
        // script ran (styles still loading, a phone turned) opens centred on its real width, not the first one read.
        $this->assertStringContainsString('let opened = viewMove;', $html);
        $this->assertStringContainsString('new ResizeObserver(() => { if (viewMove === opened) { openView(); opened = viewMove; } else if (!panel) drawMap(); }).observe(cv);', $html);
    }

    public function test_S_413_1_an_unreadable_chart_shows_no_canvas(): void
    {
        $ceo = $this->person('likha', 'CEO');
        DB::table('app_settings')->insert(['key' => 'company.likha.org_chart', 'value' => 'not json', 'created_at' => now(), 'updated_at' => now()]);
        $html = $this->actingAs($ceo)->get('/org-chart')->assertOk()->assertSee("The chart can't be read.", false)->getContent();
        $this->assertStringNotContainsString('data-org-canvas', $html);
        $this->assertStringNotContainsString('id="org-chart-data"', $html);
    }

    public function test_S_413_names_titles_and_page_names_are_text_never_html(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $bad = $this->person('likha', 'Marketing', name: '<b>Bold</b> Person');
        $this->fbPage('<img src=x onerror=alert(1)> Page', '1009');
        $top = $this->box($ceo, '<script>alert(1)</script>');
        $this->fill($ceo, $top, $bad);

        $r = $this->actingAs($ceo)->get('/org-chart')->assertOk();
        $html = $r->getContent();
        foreach (['<script>alert(1)</script>', '<b>Bold</b>', '<img src=x'] as $raw) $this->assertStringNotContainsString($raw, $html, $raw);
        $d = $this->data($r);
        $this->assertSame('<script>alert(1)</script>', $d['chart']['boxes'][0]['title']);
        $this->assertContains('<b>Bold</b> Person', $d['people']);

        // The script sets every text as text: no HTML is built from data anywhere in it or in its library.
        $lib = file_get_contents(public_path('js/org-chart-lib.js'));
        foreach ([$this->script($html), $lib] as $code) {
            foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval('] as $sink) $this->assertStringNotContainsString($sink, $code, $sink);
        }
    }

    public function test_S_413_2_every_write_from_the_canvas_works(): void
    {
        $this->pages();
        [$ceo, , $staffA, $staffB, $a, $b, $m] = $this->teams();
        $newbie = $this->person('likha', 'Marketing', name: 'Nina New');
        $this->actingAs($ceo);

        // "Add a box" (top) and "+" (a child), with the add key: a double click makes one box.
        $key = str_repeat('a', 32);
        $this->web('POST', '/org-chart/boxes', ['title' => 'Ops Lead', 'parent_id' => null, 'add_key' => $key])->assertOk()->assertJsonStructure(['chart' => ['v', 'version', 'boxes'], 'org']);
        $this->json('POST', '/org-chart/boxes', ['title' => 'Ops Lead', 'parent_id' => null, 'add_key' => $key, 'version' => $this->ver()])->assertOk();
        $ops = collect($this->stored()['boxes'])->where('title', 'Ops Lead');
        $this->assertCount(1, $ops);
        $ops = $ops->first()['id'];
        $this->web('POST', '/org-chart/boxes', ['title' => 'Encoder', 'parent_id' => $ops, 'add_key' => str_repeat('b', 32)])->assertOk();
        $enc = collect($this->stored()['boxes'])->firstWhere('title', 'Encoder')['id'];

        // Rename; move under (drag and drop, or Under); fill; move the person; empty; remove.
        $this->web('PATCH', "/org-chart/boxes/{$enc}", ['title' => 'Encoder 1'])->assertOk()->assertJsonPath('chart.boxes.' . (count($this->stored()['boxes']) - 1) . '.title', 'Encoder 1');
        $this->web('PATCH', "/org-chart/boxes/{$ops}", ['parent_id' => $m])->assertOk();
        $this->assertSame($m, collect($this->stored()['boxes'])->firstWhere('id', $ops)['parent_id']);
        $this->web('PATCH', "/org-chart/boxes/{$enc}", ['user_id' => $newbie->id])->assertOk();
        $this->web('POST', '/org-chart/moves', ['user_id' => $newbie->id, 'box_id' => $ops])->assertOk();
        $this->assertSame($newbie->id, collect($this->stored()['boxes'])->firstWhere('id', $ops)['user_id']);
        $this->assertNull(collect($this->stored()['boxes'])->firstWhere('id', $enc)['user_id']);
        $this->web('PATCH', "/org-chart/boxes/{$ops}", ['user_id' => null])->assertOk();
        $this->web('DELETE', "/org-chart/boxes/{$enc}", [])->assertOk();
        $this->assertNull(collect($this->stored()['boxes'])->firstWhere('id', $enc));

        // Level, then the team with spec 411's keys (a page without a Facebook id too), pages_held, then confirm_move.
        $this->web('PATCH', "/org-chart/boxes/{$ops}", ['level' => 'team-leader'])->assertOk()->assertJsonPath("org.boxes.{$ops}.level", 'team-leader');
        $r = $this->web('PATCH', "/org-chart/boxes/{$a}", ['team' => ['name' => 'Glow', 'pages' => ['shop walang id', 'alpha fb']]])->assertOk();
        $this->assertSame(['name' => 'Glow', 'pages' => ['Alpha FB', 'Shop Walang ID']], $r->json("org.boxes.{$a}.team"));
        $this->assertSame($a, array_column($r->json('org.pages'), 'team_box_id', 'name')['Shop Walang ID']);
        $held = $this->web('PATCH', "/org-chart/boxes/{$ops}", ['team' => ['name' => 'Ops', 'pages' => ['shop walang id']]])->assertStatus(422);
        $this->assertSame('pages_held', $held->json('error'));
        $this->assertSame('"Shop Walang ID" is in the team "Glow". Move it to this team?', $held->json('message'));
        $this->assertSame([['page' => 'Shop Walang ID', 'box_id' => $a, 'team' => 'Glow']], $held->json('held'));
        $this->web('PATCH', "/org-chart/boxes/{$ops}", ['team' => ['name' => 'Ops', 'pages' => ['shop walang id']], 'confirm_move' => true])->assertOk();
        $this->assertSame(['Alpha FB'], $this->stored()['org']['boxes'][$a]['team']['pages']);
        // "All pages" (top level and owners), then Remove team.
        $this->web('PATCH', "/org-chart/boxes/{$b}", ['team' => ['name' => 'Kusina', 'pages' => 'all']])->assertOk()->assertJsonPath("org.boxes.{$b}.team.pages", 'all');
        $this->web('PATCH', "/org-chart/boxes/{$b}", ['team' => null])->assertOk();
        $this->assertNull($this->stored()['org']['boxes'][$b]['team'] ?? null);

        // Levels and roles panel: rename, reorder, add a level, move the team level; the role map.
        $levels = [['id' => 'ceo', 'name' => 'Chief'], ['id' => 'manager', 'name' => 'Manager'], ['name' => 'Supervisor'],
            ['id' => 'team-leader', 'name' => 'Team Leader', 'team' => true], ['id' => 'staff', 'name' => 'Marketing Staff']];
        $r = $this->web('PUT', '/org-chart/levels', ['levels' => $levels])->assertOk();
        $this->assertSame(['Chief', 'Manager', 'Supervisor', 'Team Leader', 'Marketing Staff'], array_column($r->json('org.levels'), 'name'));
        $this->web('PUT', '/org-chart/roles', ['roles' => ['CEO' => 'ceo', 'Data Encoder - OIC' => 'manager', 'Marketing - OIC' => 'team-leader', 'Marketing' => null]])
            ->assertOk()->assertJsonPath('org.roles.Marketing', null);

        // Stale version: the page's sentence, and the current chart in the answer.
        $v = $this->ver();
        $stale = $this->json('PATCH', "/org-chart/boxes/{$ops}", ['title' => 'Late', 'version' => $v - 1])->assertStatus(409);
        $this->assertSame(['stale_chart', 'Someone else changed the chart. Reload.', $v], [$stale->json('error'), $stale->json('message'), $stale->json('chart.version')]);
        $this->assertSame($v, $this->ver());
    }

    public function test_S_413_3_refusals_are_the_identity_apis_own(): void
    {
        $this->pages();
        [$ceo, $manager, , , $a, $b, $m] = $this->teams();
        $this->team($ceo, $b, ['name' => 'Kusina', 'pages' => ['beta fb']])->assertOk();
        $admin = $this->person('likha', 'Admin');

        // A Manager outside their part, a level not below their own, "all pages", levels and roles.
        $this->bothRefuse($manager, 'PATCH', "boxes/{$b}", ['title' => 'Mine'], 403, 'forbidden', "You can't do this.");
        $this->bothRefuse($manager, 'PATCH', "boxes/{$m}", ['parent_id' => $a], 403, 'forbidden');
        $this->bothRefuse($manager, 'POST', 'boxes', ['title' => 'Top', 'parent_id' => null, 'add_key' => str_repeat('c', 32)], 403, 'forbidden');
        $this->bothRefuse($manager, 'PATCH', "boxes/{$a}", ['level' => 'manager'], 403, 'forbidden');
        $this->bothRefuse($manager, 'PATCH', "boxes/{$a}", ['team' => ['name' => 'A', 'pages' => 'all']], 403, 'forbidden');
        $this->bothRefuse($manager, 'PATCH', "boxes/{$a}", ['team' => ['name' => 'A', 'pages' => ['beta fb']]], 403, 'forbidden');
        $this->bothRefuse($manager, 'PUT', 'levels', ['levels' => [['id' => 'ceo', 'name' => 'X'], ['id' => 'team-leader', 'name' => 'Y', 'team' => true]]], 403, 'forbidden');
        $this->bothRefuse($manager, 'PUT', 'roles', ['roles' => []], 403, 'forbidden');
        // An Admin: boxes and people, never levels or teams.
        $this->bothRefuse($admin, 'PATCH', "boxes/{$a}", ['level' => 'staff'], 403, 'forbidden');
        $this->bothRefuse($admin, 'PATCH', "boxes/{$a}", ['team' => ['name' => 'A', 'pages' => ['alpha fb']]], 403, 'forbidden');
        // The chart's own sentences.
        $this->bothRefuse($ceo, 'PATCH', "boxes/{$m}", ['parent_id' => $a], 422, 'chart_refused', OrgChart::CYCLE);
        // Spec 419b: a box with a person can be removed now; a place for a box that is gone is refused instead.
        $this->bothRefuse($ceo, 'PUT', 'layout', ['positions' => ['ffffffffffff' => ['x' => 1, 'y' => 2]]], 422, 'chart_refused', OrgChart::LAYOUT_BOX);
        $this->bothRefuse($ceo, 'PATCH', "boxes/{$a}", ['team' => ['name' => 'A', 'pages' => ['not a page of ours']]], 422, 'chart_refused', OrgChart::UNKNOWN_PAGE);
        $this->bothRefuse($ceo, 'PATCH', "boxes/{$a}", ['title' => str_repeat('x', 81)], 422, 'chart_refused', OrgChart::TITLE);
        $this->bothRefuse($ceo, 'PUT', 'levels', ['levels' => [['id' => 'ceo', 'name' => 'CEO']]], 422, 'chart_refused', OrgChart::LEVELS_COUNT);
        // pages_held: the same sentence and list on both.
        $this->bothRefuse($ceo, 'PATCH', "boxes/{$a}", ['team' => ['name' => 'A', 'pages' => ['beta fb']]], 422, 'pages_held', '"Beta FB" is in the team "Kusina". Move it to this team?');
    }

    /**
     * Spec 411 amendment 3 on the canvas page: "Page access follows the org chart" at the top of the Levels and roles
     * panel, for the CEO and the Owner only (its template is on their page alone), showing the company's switch from the
     * page's data, wired to PUT /org-chart/page-access (the server checks).
     */
    public function test_S_413_4_the_page_access_switch_for_the_ceo_and_the_owner(): void
    {
        $this->pages();
        [$ceo, $manager] = $this->teams();
        $owner = $this->person('likha', 'Owner');
        $admin = $this->person('likha', 'Admin');
        $sentence = "When on, only the chart gives access to pages: the CEO, the Owner and people on the top level see every page, a team member sees their team's pages, a Manager sees the teams under them, and anyone not placed in a team sees no pages. When off, people not in a team see every page.";

        $r = $this->actingAs($ceo)->get('/org-chart')->assertOk();
        $html = $r->getContent();
        $this->assertSame(1, preg_match('#<template id="oc-access-tpl">\s*<div class="oc-sec" data-page-access>(.*?)</template>#s', $html, $m), 'the switch template, for the CEO');
        $this->assertStringContainsString('Page access follows the org chart', $m[1]);
        $this->assertStringContainsString($sentence, $m[1]);
        $this->assertStringContainsString('<input type="checkbox" data-access-on>', $m[1]);
        $this->assertFalse($this->data($r)['org']['page_access_by_chart']);
        $script = $this->script($html);
        $this->assertStringContainsString("show(org.page_access_by_chart);", $script);
        $this->assertStringContainsString("fetch('/org-chart/page-access'", $script);
        $this->assertStringContainsString('JSON.stringify({on: want})', $script);
        $this->assertStringContainsString('const access = editable ? accessSection() : null;', $script);

        // The Admin and a Manager open the page but never get the switch; the server refuses them anyway.
        foreach ([$admin, $manager] as $who) {
            $page = $this->actingAs($who)->get('/org-chart')->assertOk()->getContent();
            $this->assertStringNotContainsString('oc-access-tpl"', $page);
            $this->assertStringNotContainsString($sentence, $page);
            $this->actingAs($who)->putJson('/org-chart/page-access', ['on' => true])->assertStatus(403);
        }
        $this->assertFalse(\App\Support\OrgChart\TeamPages::byChart('likha'));

        // The CEO turns it on: the Owner's page data shows it on, and a chart write answers with the switch in org.
        $v = $this->ver();
        $this->actingAs($ceo)->putJson('/org-chart/page-access', ['on' => true])->assertOk()->assertExactJson(['page_access_by_chart' => true]);
        $this->assertSame($v, $this->ver(), 'a setting, not a chart change');
        $r = $this->actingAs($owner)->get('/org-chart')->assertOk();
        $this->assertStringContainsString('id="oc-access-tpl"', $r->getContent());
        $this->assertTrue($this->data($r)['org']['page_access_by_chart']);
        $this->actingAs($ceo);
        $this->assertTrue($this->web('POST', '/org-chart/boxes', ['title' => 'New', 'parent_id' => null, 'add_key' => str_repeat('c', 32)])->assertOk()->json('org.page_access_by_chart'));
        $this->actingAs($owner)->putJson('/org-chart/page-access', ['on' => false])->assertOk()->assertExactJson(['page_access_by_chart' => false]);
    }
    public function test_S_413_layout_and_panel_rules_run_in_node(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $p = new Process([$node, '--test', base_path('tests/js/org-chart.test.cjs')]);
        $p->setTimeout(60);
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getOutput() . $p->getErrorOutput());
    }
}

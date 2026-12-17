<?php

namespace Tests\Feature\Chart419;

use Illuminate\Testing\TestResponse;
use Tests\Feature\Org389\Org389TestCase;

require_once __DIR__ . '/../Org389/Org389TestCase.php';

/**
 * Spec 419 on the site page /org-chart (the bot's 108, same labels): full width with the canvas filling the screen, one
 * toolbar (Add a box, Levels and roles, History, zoom), one Save in the box panel with the unsaved-changes question,
 * Make team with the Team Leader and pages only, lines with "Delete line", "Not connected" boxes, "Sees all pages" per
 * role, the History, and "Assign roles" for the Owner, the CEO and branch editors. The panel rules run in Node
 * (tests/js/org-chart.test.cjs). Every name is made up.
 */
final class ChartEasyPageTest extends Org389TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
    }

    private function data(TestResponse $r): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="org-chart-data">(.*?)</script>#s', $r->getContent(), $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private function script(string $html): string
    {
        $this->assertSame(1, preg_match('#// org-chart:begin(.*?)// org-chart:end#s', $html, $m));

        return $m[1];
    }

    /** CEO > Manager > Team Leader (Ana) > Staff; a box "Design Lead" on its own (not connected). */
    private function chart(): array
    {
        $this->fbPage('Alpha FB', '1001');
        $ceo = $this->person('likha', 'CEO', name: 'Cora CEO');
        $ana = $this->person('likha', 'Marketing - OIC', name: 'Ana Lead');
        $top = $this->box($ceo, 'Chief Executive Officer');
        $this->fill($ceo, $top, $ceo);
        $mgr = $this->box($ceo, 'Marketing Manager', $top);
        $lead = $this->box($ceo, 'Team Leader', $mgr);
        $this->fill($ceo, $lead, $ana);
        $this->level($ceo, $lead, 'team-leader')->assertOk();
        $staff = $this->box($ceo, 'Marketing Staff', $lead);
        $loose = $this->box($ceo, 'Design Lead');

        return [$ceo, $ana, $top, $mgr, $lead, $staff, $loose];
    }

    public function test_S_419_the_page_has_the_bots_labels_and_none_of_the_old_forms(): void
    {
        [$ceo, , , , , , $loose] = $this->chart();
        $r = $this->actingAs($ceo)->get('/org-chart')->assertOk();
        $html = $r->getContent();
        $code = $this->script($html);

        // The toolbar, in the bot's order.
        // Spec 419b (the owner's mockup): zoom out, the zoom, zoom in; then Fit to screen, Tidy up, People not on the chart.
        $order = array_map(fn (string $id) => strpos($html, 'id="' . $id . '"'), ['oc-add', 'oc-levels-open', 'oc-history-open', 'oc-zoom-out', 'oc-zoom-in', 'oc-fit', 'oc-tidy', 'oc-people-open']);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'Add a box, Levels and roles, History, Zoom out, Zoom in, Fit to screen, Tidy up, People not on the chart');
        foreach (['Add a box', 'Levels and roles', 'History', 'Zoom in', 'Zoom out', 'Fit to screen', 'Tidy up', 'People not on the chart', 'Delete line', 'data-line-bar'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('Drag a box anywhere and it stays there. Drop it on another box to put it under it. Click a box to change it.', $html);

        // The texts of the panels and the questions, as the bot's (contract 419).
        foreach (["button('primary', 'Save',", "button('secondary', 'Cancel',", "'Discard your changes?', 'You changed this box and did not save.'", "'Discard', 'danger', 'Keep editing'",
            "Or drag from a box's bottom dot to this box.", "'Not connected'", "'This box can lead a team. Members are the boxes under it (up to 6).'",
            "'Join an existing team'", "'Team Leader: ' + leader", "Team members are the boxes under the Team Leader's box. Add boxes under it to add members (up to 6).",
            "'The boxes stay. Its pages are in no team until another team takes them.'", "'Members: '", "'Save team'", "'Join team'", "'Sees all pages'",
            "Sees all pages: with Page access follows the org chart on, people with this role see every page's data. Without it they see only their team's pages. It never opens screens.",
            "section('Roles', roleParts)", "'Save roles'", "see_all: L.seeAllChanges(seeRows, ticked)", "'No changes yet.'", "'Show changes'", "L.historyUrl(filter.value)",
            "if (r.status === 403) $('oc-history-open').hidden = true;", "L.unlinkBody(lower, places[lower])", "Object.assign({save: true}, L.saveBody(read(), now, org !== null))",
            'Its old line up is replaced.', 'L.removeQuestion(org, boxes(), id, people)', 'L.deleteLineQuestion('] as $text) {
            $this->assertStringContainsString($text, $code, $text);
        }
        // No per-field buttons, no roster form (spec 417 amendment 1 undone), no team card.
        foreach (["'Rename'", "'Move under'", "'Set level'", "'Fill'", "'Move person'", "'Empty the box'", 'Marketing OICs', 'No second OIC', 'Facebook Pages assigned to',
            'oc-teamcard', 'L.teamCard', 'L.canvasBoxes', 'release: true', "'Roles and levels'",
            // Spec 419b: a box with a person can be removed; "Not in a box" became the People not on the chart panel.
            'Take the person out first.', 'Not in a box'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, $gone);
        }

        // Full width: not in the layout's max-w-7xl; the canvas takes the rest of the screen; the panel lies over it (400 px).
        $this->assertStringNotContainsString('mx-auto max-w-7xl px-4 py-6', $html);
        $this->assertStringContainsString('<div class="w-full px-3 py-3 sm:px-4">', $html);
        $this->assertStringContainsString('.oc-canvas { position: relative; height: calc(100svh - 7.5rem);', $html);
        $this->assertStringContainsString('.oc-sheet { position: absolute; left: auto; top: 0; right: 0; bottom: 0; z-index: 10; width: 400px;', $html);

        // The page's data: "Not connected" boxes and each role's "Sees all pages".
        $d = $this->data($r);
        $this->assertSame([$loose], $d['org']['unconnected']);
        $roles = array_column($d['org']['roles_see_all'], null, 'role');
        $this->assertSame(['role' => 'CEO', 'sees_all' => true, 'fixed' => true], $roles['CEO']);
        $this->assertFalse($roles['Marketing - OIC']['sees_all']);
    }

    public function test_S_419_assign_roles_for_the_owner_the_ceo_and_branch_editors_only(): void
    {
        [$ceo, $ana] = $this->chart();
        $link = '<a href="' . url('/assign-roles') . '" data-assign-roles>Assign roles</a>';
        $this->assertStringContainsString($link, $this->actingAs($ceo)->get('/org-chart')->assertOk()->getContent());
        $this->assertStringContainsString($link, $this->actingAs($this->person('likha', 'Owner'))->get('/org-chart')->assertOk()->getContent());
        // A Team Leader with a box under theirs edits their branch: the link, and their rights say so.
        $r = $this->actingAs($ana)->get('/org-chart')->assertOk();
        $this->assertStringContainsString($link, $r->getContent());
        $this->assertSame('below', $this->data($r)['rights']['boxes']);
        // An Admin manages boxes but does not assign roles from here.
        $this->assertStringNotContainsString('data-assign-roles', $this->actingAs($this->person('likha', 'Admin'))->get('/org-chart')->assertOk()->getContent());
    }

    public function test_S_419_the_history_the_page_reads(): void
    {
        [$ceo, , , , , $staff] = $this->chart();
        $this->actingAs($ceo)->patchJson("/org-chart/boxes/{$staff}", ['save' => true, 'title' => 'Senior Staff', 'version' => $this->ver()])->assertOk();
        $rows = $this->actingAs($ceo)->getJson('/org-chart/history?kind=chart')->assertOk()->json('history');
        $this->assertSame(['Box renamed', 'Marketing Staff', 'Senior Staff'], [$rows[0]['label'], $rows[0]['before'], $rows[0]['after']]);
        $this->assertSame([], $this->actingAs($ceo)->getJson('/org-chart/history?kind=switch')->assertOk()->json('history'));
    }
}

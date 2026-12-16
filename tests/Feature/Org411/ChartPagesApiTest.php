<?php

namespace Tests\Feature\Org411;

use App\Support\OrgChart\OrgChart;
use Illuminate\Support\Facades\DB;

/**
 * Spec 411 item 2 and done-when 2: the identity API's GET chart/pages, PUT chart/levels, PUT chart/roles and PATCH
 * chart/boxes/{box} with level and team (page keys, pages without a Facebook id, confirm_move). Each: the happy path, a
 * Manager outside their part refused, a stale version 409, pages_held then confirm, and the wrong company refused.
 */
class ChartPagesApiTest extends Org411TestCase
{
    public function test_S_411_2_get_chart_pages(): void
    {
        $this->pages();
        [$ceo, $manager, $staffA, , $a] = $this->teams();
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['shop walang id']])->assertOk();

        $r = $this->api('GET', 'chart/pages', null, $ceo)->assertOk();
        $this->assertSame(['version', 'pages'], array_keys($r->json()));
        $this->assertSame($this->ver(), $r->json('version'));
        $this->assertSame([
            ['key' => 'alpha fb', 'name' => 'Alpha FB', 'facebook_page_id' => '1001', 'team_box_id' => null],
            ['key' => 'beta fb', 'name' => 'Beta FB', 'facebook_page_id' => '1003', 'team_box_id' => null],
            ['key' => 'shop walang id', 'name' => 'Shop Walang ID', 'facebook_page_id' => null, 'team_box_id' => $a],
            ['key' => 'testosterone plus', 'name' => 'Testosterone Plus', 'facebook_page_id' => null, 'team_box_id' => null],
        ], $r->json('pages'));
        $etag = $r->headers->get('ETag');
        $this->assertNotNull($etag);
        $this->api('GET', 'chart/pages', null, $ceo, ['headers' => ['If-None-Match' => $etag]])->assertStatus(304);

        // A Manager in their box may read it (to pick); staff and people outside the chart may not.
        $this->assertSame(array_column($r->json('pages'), 'key'), array_column($this->api('GET', 'chart/pages', null, $manager)->assertOk()->json('pages'), 'key'));
        $this->refusal($this->api('GET', 'chart/pages', null, $staffA), 403, 'forbidden');
        $this->refusal($this->api('GET', 'chart/pages', null, $this->person('likha', 'Data Encoder - OIC')), 403, 'forbidden'); // a Manager's role, no box
        $this->assertSame(['Alpha FB', 'Beta FB', 'Shop Walang ID', 'Testosterone Plus'],
            $this->names($this->api('GET', 'chart/pages', null, $this->person('likha', 'Admin'))->assertOk()->json('pages')));

        // The other company: its own pages only; a Likha person signed as Incepxion is refused at the signature.
        $theirs = $this->person('incepxion', 'CEO');
        $this->assertSame([['key' => 'incepxion shop', 'name' => 'Incepxion Shop', 'facebook_page_id' => null, 'team_box_id' => null],
            ['key' => 'their fb', 'name' => 'Their FB', 'facebook_page_id' => '2001', 'team_box_id' => null]], $this->api('GET', 'chart/pages', null, $theirs)->assertOk()->json('pages'));
        $this->refusal($this->api('GET', 'chart/pages', null, $ceo, ['co' => 'incepxion']), 401, 'unauthorized');

        // An unreadable chart.
        DB::table('app_settings')->where('key', 'company.likha.org_chart')->update(['value' => '{broken']);
        $this->refusal($this->api('GET', 'chart/pages', null, $ceo), 422, 'chart_unreadable');
    }

    public function test_S_411_2_put_chart_levels(): void
    {
        [$ceo, $manager, $staffA] = $this->teams();
        $owner = $this->person('likha', 'Owner');
        $levels = [['id' => 'ceo', 'name' => 'CEO'], ['id' => 'manager', 'name' => 'Manager'], ['name' => 'Supervisor'],
            ['id' => 'team-leader', 'name' => 'Team Leader', 'team' => true], ['id' => 'staff', 'name' => 'Marketing Staff']];

        $v = $this->ver();
        $r = $this->w($ceo, 'PUT', 'chart/levels', ['levels' => $levels])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame(['v', 'version', 'boxes'], array_keys($r->json('chart')));
        $this->assertSame($v + 1, $r->json('chart.version'));
        $this->assertSame(['CEO', 'Manager', 'Supervisor', 'Team Leader', 'Marketing Staff'], array_column($r->json('org.levels'), 'name'));
        $this->assertSame('team-leader', $r->json('org.team_level'));
        $this->w($owner, 'PUT', 'chart/levels', ['levels' => array_slice($levels, 0, 2) + [2 => $levels[3], 3 => $levels[4]]])->assertOk();

        // Only the Owner and the CEO: a Manager, staff are refused and nothing changes.
        $v = $this->ver();
        $this->refusal($this->w($manager, 'PUT', 'chart/levels', ['levels' => $levels]), 403, 'forbidden');
        $this->refusal($this->w($staffA, 'PUT', 'chart/levels', ['levels' => $levels]), 403, 'forbidden');
        $this->assertSame($v, $this->ver());

        // Stale version: 409 with the current chart; no version: 422; a broken list: the chart's own sentence.
        $j = $this->refusal($this->api('PUT', 'chart/levels', ['levels' => $levels, 'version' => $v - 1], $ceo), 409, 'stale_chart');
        $this->assertSame($v, $j['chart']['version']);
        $this->refusal($this->api('PUT', 'chart/levels', ['levels' => $levels], $ceo), 422, 'invalid');
        $this->assertSame(OrgChart::LEVELS_COUNT, $this->refusal($this->w($ceo, 'PUT', 'chart/levels', ['levels' => [['id' => 'ceo', 'name' => 'CEO']]]), 422, 'chart_refused')['message']);
        $this->assertSame(OrgChart::LEVEL_NAME, $this->refusal($this->w($ceo, 'PUT', 'chart/levels', ['levels' => [['id' => 'ceo', 'name' => str_repeat('x', 500)], ...array_slice($levels, 1)]]), 422, 'chart_refused')['message']);

        // The wrong company: refused at the signature; the other company's chart is untouched.
        $this->refusal($this->api('PUT', 'chart/levels', ['levels' => $levels, 'version' => $this->ver()], $ceo, ['co' => 'incepxion']), 401, 'unauthorized');
        $theirs = $this->person('incepxion', 'CEO');
        $this->assertSame(0, $this->ver('incepxion'));
        $this->api('PUT', 'chart/levels', ['levels' => $levels, 'version' => 0], $theirs)->assertOk();
        $this->assertSame(1, $this->ver('incepxion'));
        $this->assertSame('Marketing Staff', $this->stored('likha')['org']['levels'][3]['name'], 'Likha\'s levels as Likha saved them');
    }

    public function test_S_411_2_put_chart_roles(): void
    {
        [$ceo, $manager, $staffA] = $this->teams();

        $r = $this->w($ceo, 'PUT', 'chart/roles', ['roles' => ['CEO' => 'ceo', 'Data Encoder - OIC' => 'manager', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff', 'Admin' => null]])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame('manager', $r->json('org.roles.Data Encoder - OIC'));
        $this->assertNull($r->json('org.roles.Admin'));

        $v = $this->ver();
        $this->refusal($this->w($manager, 'PUT', 'chart/roles', ['roles' => ['Data Encoder - OIC' => 'ceo']]), 403, 'forbidden');
        $this->refusal($this->w($staffA, 'PUT', 'chart/roles', ['roles' => []]), 403, 'forbidden');
        $this->assertSame($v, $this->ver());
        $this->assertSame('manager', $this->stored()['org']['roles']['Data Encoder - OIC']);

        $this->refusal($this->api('PUT', 'chart/roles', ['roles' => ['CEO' => 'ceo'], 'version' => $v + 5], $ceo), 409, 'stale_chart');
        $this->assertSame(OrgChart::NO_ROLE, $this->refusal($this->w($ceo, 'PUT', 'chart/roles', ['roles' => ['Owner' => 'ceo']]), 422, 'chart_refused')['message']);
        $this->assertSame(OrgChart::NO_LEVEL, $this->refusal($this->w($ceo, 'PUT', 'chart/roles', ['roles' => ['Marketing' => 'nope']]), 422, 'chart_refused')['message']);
        $this->refusal($this->api('PUT', 'chart/roles', ['roles' => ['CEO' => 'ceo'], 'version' => $v], $ceo, ['co' => 'incepxion']), 401, 'unauthorized');
    }

    public function test_S_411_2_patch_box_team_by_page_keys_with_pages_held_then_confirm(): void
    {
        $this->pages();
        [$ceo, $manager, $staffA, $staffB, $a, $b, $m] = $this->teams();

        // Keys (as GET chart/pages gives them), a page without a Facebook id among them; the answer is {chart, org}.
        $r = $this->team($ceo, $b, ['name' => 'B', 'pages' => ['shop walang id', 'alpha fb']])->assertOk();
        $this->assertSame(['chart', 'org'], array_keys($r->json()));
        $this->assertSame(['level' => 'team-leader', 'team' => ['name' => 'B', 'pages' => ['Alpha FB', 'Shop Walang ID']]], $r->json("org.boxes.{$b}"));
        $this->assertSame(['Alpha FB', 'Shop Walang ID'], $this->sees($staffB));

        // pages_held, nothing saved; then confirm_move moves it.
        $v = $this->ver();
        $j = $this->refusal($this->team($ceo, $a, ['name' => 'A', 'pages' => ['shop walang id', 'testosterone plus']]), 422, 'pages_held');
        $this->assertSame([['page' => 'Shop Walang ID', 'box_id' => $b, 'team' => 'B']], $j['held']);
        $this->assertSame($v, $this->ver());
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['shop walang id', 'testosterone plus']], confirm: true)->assertOk();
        $this->assertSame(['Shop Walang ID', 'Testosterone Plus'], $this->sees($staffA));
        $this->assertSame(['Alpha FB'], $this->sees($staffB));
        $this->assertSame(['Shop Walang ID', 'Testosterone Plus'], $this->sees($manager), 'the Manager sees the teams under them');

        // The Manager: their own part only (a team box below them), never a page another part holds, never all pages.
        $this->team($manager, $a, ['name' => 'A2', 'pages' => ['testosterone plus']])->assertOk();
        $this->refusal($this->team($manager, $b, ['name' => 'B', 'pages' => []]), 403, 'forbidden');
        $this->refusal($this->level($manager, $b, 'staff'), 403, 'forbidden');
        $this->refusal($this->team($manager, $a, ['name' => 'A', 'pages' => ['alpha fb']], confirm: true), 403, 'forbidden');
        $this->refusal($this->team($manager, $a, ['name' => 'A', 'pages' => 'all']), 403, 'forbidden');
        $this->refusal($this->level($manager, $a, 'manager'), 403, 'forbidden'); // only levels below their own
        $this->refusal($this->team($staffA, $a, ['name' => 'A', 'pages' => []]), 403, 'forbidden');
        $this->level($manager, $this->box($ceo, 'Staff A2', $a), 'staff')->assertOk();

        // Stale version.
        $this->refusal($this->api('PATCH', "chart/boxes/{$a}", ['team' => ['name' => 'A', 'pages' => []], 'version' => $this->ver() - 1], $ceo), 409, 'stale_chart');
        $this->refusal($this->api('PATCH', "chart/boxes/{$a}", ['level' => 'staff', 'version' => $this->ver() - 1], $ceo), 409, 'stale_chart');

        // Untrusted keys: another company's page, junk, a page outside the window, a too long name: not the company's.
        foreach (['their fb', 'incepxion shop', 'test page', 'rare typo', 'old shop', str_repeat('p', 300)] as $key) {
            $this->assertSame(OrgChart::UNKNOWN_PAGE, $this->refusal($this->team($ceo, $a, ['name' => 'A', 'pages' => [$key]]), 422, 'chart_refused')['message'], $key);
        }
        $this->assertSame(OrgChart::UNKNOWN_PAGE, $this->refusal($this->team($ceo, $a, ['name' => 'A', 'pages' => [['x']]]), 422, 'chart_refused')['message']);

        // The wrong company: its CEO can't reach Likha's boxes (404), and a Likha call signed as Incepxion is refused.
        $theirs = $this->person('incepxion', 'CEO');
        $this->refusal($this->api('PATCH', "chart/boxes/{$a}", ['team' => ['name' => 'X', 'pages' => ['incepxion shop']], 'version' => 0], $theirs), 404, 'box_missing');
        $this->refusal($this->api('PATCH', "chart/boxes/{$a}", ['team' => null, 'version' => $this->ver()], $ceo, ['co' => 'incepxion']), 401, 'unauthorized');
        $this->assertSame(['Testosterone Plus'], $this->stored()['org']['boxes'][$a]['team']['pages']);
        $this->assertSame($m, $this->stored()['boxes'][2]['parent_id'] ?? null, 'Team A still under the Manager');
    }
}

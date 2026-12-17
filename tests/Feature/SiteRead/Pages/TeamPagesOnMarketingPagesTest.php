<?php

namespace Tests\Feature\SiteRead\Pages;

use App\Models\User;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Spec 411 amendment 1: the org chart's team pages on the site's own Marketing Summary (/owner/private) and CPP
 * (/ads_manager/cpp) pages and their data, and on the bot's cpp_* reads. A person in a team sees only their team's
 * pages, a Manager the teams under them; the CEO, the Owner and people not placed in a team see every page, as before.
 *
 * The made-up world of MarketingPagesTestCase (Shop A and Shop B), plus a chart: team A holds Shop A, team B Shop B.
 */
class TeamPagesOnMarketingPagesTest extends MarketingPagesTestCase
{
    private const MANAGER = 510; // Marketing - OIC on the Manager level, team A under them
    private const STAFF_B = 511; // Marketing in team B
    private const UNPLACED = 512; // Marketing, in no box
    private const OWNER = 513;
    private const TOP_BOX = 514; // Marketing, in a box on the top level (amendment 3)
    private const PLACED = 515; // Marketing, in a box under the top with no team (amendment 3)

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::MANAGER => 'Marketing - OIC', self::STAFF_B => 'Marketing Staff 1', self::UNPLACED => 'Marketing Staff 1', self::OWNER => 'Owner', self::TOP_BOX => 'Marketing Staff 1', self::PLACED => 'Marketing Staff 1'] as $id => $role) {
            DB::table('users')->insert(['id' => $id, 'name' => "Person {$id}", 'email' => "p{$id}@example.test", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('employee_profiles')->insert(['user_id' => $id, 'name' => "Person {$id}", 'role' => $role, 'status' => 'Active']);
        }
        // The menu shows the pages to every role here (the reads check it).
        foreach (DB::table('nav_link_role_visibility')->where('role', 'Marketing Staff 1')->get() as $v) {
            foreach (['Marketing - OIC', 'Owner'] as $role) {
                DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $v->nav_link_id, 'role' => $role], ['is_visible' => $v->is_visible]);
            }
        }
        $this->chart();
    }

    /** The chart: CEO on top; Manager under it with team A (Shop A, the Marketing person); team B (Shop B) under the top. */
    private function chart(): void
    {
        $co = Company::current();
        $box = fn (int $n) => sprintf('a%011d', $n);
        $chart = [
            'v' => OrgChart::VERSION,
            'boxes' => [
                ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => self::CEO],
                ['id' => $box(2), 'title' => 'Manager', 'parent_id' => $box(1), 'user_id' => self::MANAGER],
                ['id' => $box(3), 'title' => 'Team A', 'parent_id' => $box(2), 'user_id' => null],
                ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => self::MARKETING],
                ['id' => $box(5), 'title' => 'Team B', 'parent_id' => $box(1), 'user_id' => null],
                ['id' => $box(6), 'title' => 'Staff B', 'parent_id' => $box(5), 'user_id' => self::STAFF_B],
                ['id' => $box(7), 'title' => 'Director', 'parent_id' => null, 'user_id' => self::TOP_BOX],
                ['id' => $box(8), 'title' => 'Helper', 'parent_id' => $box(1), 'user_id' => self::PLACED],
            ],
            'adds' => [],
            'org' => [
                'levels' => OrgChart::DEFAULT_LEVELS,
                'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
                'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'manager', 'Marketing Staff 1' => 'staff'],
                'boxes' => [
                    $box(2) => ['level' => 'manager', 'team' => null],
                    $box(7) => ['level' => 'ceo', 'team' => null],
                    $box(3) => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => ['Shop A']]],
                    $box(5) => ['level' => 'team-leader', 'team' => ['name' => 'B', 'pages' => ['Shop B']]],
                ],
                'held' => [],
            ],
        ];
        foreach (["company.{$co}.org_chart" => json_encode($chart), "company.{$co}.org_chart_version" => '1', 'site_identity.enabled' => '1'] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Who sees what: the per-role rule the pages below follow. */
    public function test_S_411_A1_team_pages_per_role(): void
    {
        $sees = function (int $id): ?array {
            Auth::setUser(User::findOrFail($id));

            return TeamScope::signedIn();
        };
        $this->assertSame(['Shop A'], $sees(self::MARKETING));
        $this->assertSame(['Shop A'], $sees(self::MANAGER));
        $this->assertSame(['Shop B'], $sees(self::STAFF_B));
        $this->assertNull($sees(self::CEO));
        $this->assertNull($sees(self::OWNER));
        $this->assertNull($sees(self::UNPLACED));
        Auth::forgetUser();
        $this->assertNull(TeamScope::signedIn());
    }

    /** Amendment 3: the company's "Page access follows the org chart" switch, off (the default) and on, per role. */
    public function test_S_411_A3_switch_off_and_on_per_role(): void
    {
        $co = Company::current();
        $sees = function (int $id): ?array {
            Auth::setUser(User::findOrFail($id));

            return TeamScope::signedIn();
        };
        $this->assertFalse(\App\Support\OrgChart\TeamPages::byChart($co));
        $off = [self::CEO => null, self::OWNER => null, self::TOP_BOX => null, self::MARKETING => ['Shop A'], self::MANAGER => ['Shop A'],
            self::STAFF_B => ['Shop B'], self::UNPLACED => null, self::PLACED => null];
        foreach ($off as $id => $want) $this->assertSame($want, $sees($id), "off, user {$id}");

        \App\Support\OrgChart\TeamPages::setByChart($co, true);
        $this->assertTrue(\App\Support\OrgChart\TeamPages::byChart($co));
        $on = [self::UNPLACED => [], self::PLACED => []] + $off;
        foreach ($on as $id => $want) $this->assertSame($want, $sees($id), "on, user {$id}");

        // Another company's switch is its own.
        $this->assertFalse(\App\Support\OrgChart\TeamPages::byChart($co === 'likha' ? 'incepxion' : 'likha'));
        \App\Support\OrgChart\TeamPages::setByChart($co, false);
        foreach ($off as $id => $want) $this->assertSame($want, $sees($id), "off again, user {$id}");
    }

    /** Amendment 3, switch on: a person not placed sees no page on the site's pages and in the bot's reads. */
    public function test_S_411_A3_switch_on_not_placed_sees_no_pages(): void
    {
        \App\Support\OrgChart\TeamPages::setByChart(Company::current(), true);

        // CPP page and timeline: empty lists.
        $this->assertSame([], $this->web('/ads_manager/cpp?start=2026-12-03&end=2026-12-05', self::UNPLACED)->assertOk()->viewData('matrix'));
        $this->assertSame([], $this->webJson('/ads_manager/cpp/timeline/hourly?date=2026-12-04', self::PLACED)->assertOk()->json('pages'));
        $this->assertSame([], $this->webJson('/ads_manager/cpp/timeline/detail?date=2026-12-04&bucket=10AM', self::UNPLACED)->assertOk()->json('rows'));
        $this->assertSame(['Shop A', 'Shop B'], array_column($this->webJson('/ads_manager/cpp/timeline/hourly?date=2026-12-04', self::TOP_BOX)->assertOk()->json('pages'), 'page'));

        // Bot reads: no pages is 403 actor (the 389 rule); the top-level box reads every page.
        foreach (['cpp_hourly' => 'date=2026-12-04', 'cpp_hourly_totals' => 'start=2026-12-04&end=2026-12-05', 'cpp_timeline' => 'start=2026-12-03&end=2026-12-05'] as $key => $q) {
            $this->assertError($this->pageRead($key, $q, self::UNPLACED), 403, 'actor');
            $this->assertError($this->pageRead($key, $q, self::PLACED), 403, 'actor');
            $this->okData($this->pageRead($key, $q, self::TOP_BOX));
        }
        $this->assertSame(['Shop A', 'Shop B'], array_column($this->okData($this->pageRead('cpp_hourly', 'date=2026-12-04', self::TOP_BOX))['data']['pages'], 'page'));
        $this->assertSame(['Shop A'], array_column($this->okData($this->pageRead('cpp_hourly', 'date=2026-12-04', self::MARKETING))['data']['pages'], 'page'));
        $this->assertError($this->read('cpp', 'from=2026-12-03&to=2026-12-05&site_user=' . self::UNPLACED), 403, 'actor');

        // Marketing Summary: empty lists, one page 403, "all" none.
        $this->standInRead();
        $this->assertSame([], collect($this->web('/owner/private', self::UNPLACED)->assertOk()->viewData('pages'))->values()->all());
        $this->assertSame([], $this->webJson('/owner/private/item-summary', self::UNPLACED)->assertOk()->json('rows'));
        $this->assertSame([], $this->webJson('/owner/private/data?page_name=all', self::UNPLACED)->assertOk()->json('only'));
        $this->webJson('/owner/private/data?page_name=' . urlencode('Shop A'), self::UNPLACED)->assertForbidden();
        $this->webJson('/owner/private/breakdown?page_key=' . urlencode('shop a'), self::PLACED)->assertForbidden();
        $this->assertSame([], $this->web('/owner/private/breakdown', self::UNPLACED)->assertOk()->viewData('pages'));
        $this->assertSame([], $this->web('/owner/private/edit-logs', self::UNPLACED)->assertOk()->viewData('only'));
        $this->assertSame(['Shop A', 'Shop B', 'shop  b'], collect($this->web('/owner/private', self::TOP_BOX)->assertOk()->viewData('pages'))->values()->all());
        $this->assertSame(['Shop A', 'Shop B', 'shop  b'], collect($this->web('/owner/private', self::CEO)->assertOk()->viewData('pages'))->values()->all());
    }

    /** /ads_manager/cpp: the matrix (and its TOTAL) holds the team's pages only. */
    public function test_S_411_A1_cpp_page(): void
    {
        $uri = '/ads_manager/cpp?start=2026-12-03&end=2026-12-05';
        $all = array_keys($this->web($uri, self::CEO)->assertOk()->viewData('matrix'));
        $this->assertContains('Shop A', $all);
        $this->assertContains('Shop B', $all);
        $this->assertSame($all, array_keys($this->web($uri, self::OWNER)->assertOk()->viewData('matrix')));
        $this->assertSame($all, array_keys($this->web($uri, self::UNPLACED)->assertOk()->viewData('matrix')));

        foreach ([self::MARKETING => 'Shop A', self::MANAGER => 'Shop A', self::STAFF_B => 'Shop B'] as $id => $page) {
            $view = $this->web($uri, $id)->assertOk();
            $this->assertSame([$page], array_keys($view->viewData('matrix')), (string) $id);
            $other = $page === 'Shop A' ? 'Shop B' : 'Shop A';
            $this->assertStringNotContainsString($other, (string) $view->getContent(), (string) $id);
        }
    }

    /** The timeline's hourly and hourly totals views and the snapshot detail: the team's pages only. */
    public function test_S_411_A1_cpp_timeline_data(): void
    {
        $hourly = fn (int $id) => array_column($this->webJson('/ads_manager/cpp/timeline/hourly?date=2026-12-04', $id)->assertOk()->json('pages'), 'page');
        $this->assertSame(['Shop A', 'Shop B'], $hourly(self::CEO));
        $this->assertSame(['Shop A'], $hourly(self::MARKETING));
        $this->assertSame(['Shop A'], $hourly(self::MANAGER));
        $this->assertSame(['Shop B'], $hourly(self::STAFF_B));
        $this->assertSame(['Shop A', 'Shop B'], $hourly(self::UNPLACED));
        $this->assertSame(['Shop A', 'Shop B'], $hourly(self::OWNER));

        $totals = fn (int $id) => $this->webJson('/ads_manager/cpp/timeline/hourly-totals?start=2026-12-04&end=2026-12-05', $id)->assertOk()->json();
        $this->assertEquals($totals(self::CEO), $totals(self::UNPLACED));
        $this->assertEquals($totals(self::MARKETING), $totals(self::MANAGER));
        $this->assertNotEquals($totals(self::CEO), $totals(self::STAFF_B));
        $this->assertNotEquals($totals(self::MARKETING), $totals(self::STAFF_B));

        $detail = fn (int $id) => array_column($this->webJson('/ads_manager/cpp/timeline/detail?date=2026-12-04&bucket=10AM', $id)->assertOk()->json('rows') ?? [], 'page_name');
        $this->assertSame(['Shop A'], $detail(self::CEO));
        $this->assertSame(['Shop A'], $detail(self::MARKETING));
        $this->assertSame([], $detail(self::STAFF_B));

        $grid = fn (int $id) => $this->webJson('/ads_manager/cpp/timeline/data?start=2026-12-03&end=2026-12-05', $id)->assertOk()->json('cells');
        $this->assertSame($grid(self::CEO), $grid(self::UNPLACED));
        $this->assertNotSame($grid(self::CEO), $grid(self::STAFF_B));
        $this->assertSame($grid(self::MARKETING), $grid(self::MANAGER));
    }

    /** The bot's cpp_* reads: the same team pages for the signed site user. */
    public function test_S_411_A1_bot_cpp_reads(): void
    {
        $hourly = fn (int $id) => array_column($this->okData($this->pageRead('cpp_hourly', 'date=2026-12-04', $id))['data']['pages'], 'page');
        $this->assertSame(['Shop A', 'Shop B'], $hourly(self::CEO));
        $this->assertSame(['Shop A'], $hourly(self::MARKETING));
        $this->assertSame(['Shop B'], $hourly(self::STAFF_B));
        $this->assertSame(['Shop A', 'Shop B'], $hourly(self::UNPLACED));

        $totals = fn (int $id) => $this->okData($this->pageRead('cpp_hourly_totals', 'start=2026-12-04&end=2026-12-05', $id))['data'];
        $this->assertEquals($totals(self::CEO), $totals(self::UNPLACED));
        $this->assertEquals($totals(self::MARKETING), $totals(self::MANAGER));
        $this->assertNotEquals($totals(self::CEO), $totals(self::MANAGER)); // Shop B's orders are not the Manager's
        $this->assertNotEquals($totals(self::CEO), $totals(self::STAFF_B));

        $grid = fn (int $id) => $this->okData($this->pageRead('cpp_timeline', 'start=2026-12-03&end=2026-12-05', $id))['data'];
        $this->assertEquals($grid(self::CEO), $grid(self::UNPLACED));
        $this->assertNotEquals($grid(self::CEO), $grid(self::STAFF_B));
        $this->assertEquals($grid(self::MARKETING), $grid(self::MANAGER));

        // The CPP table read (/reads/cpp): by name, the team's rows only.
        $cpp = fn (int $id) => (string) $this->read('cpp', 'from=2026-12-03&to=2026-12-05&site_user=' . $id)->assertOk()->getContent();
        $this->assertStringContainsString('Shop A', $cpp(self::CEO));
        $this->assertStringContainsString('Shop B', $cpp(self::CEO));
        $this->assertSame($cpp(self::CEO), $cpp(self::UNPLACED));
        $this->assertStringContainsString('Shop A', $cpp(self::MARKETING));
        $this->assertStringNotContainsString('Shop B', $cpp(self::MARKETING));
        $this->assertStringContainsString('Shop B', $cpp(self::STAFF_B));
        $this->assertStringNotContainsString('Shop A', $cpp(self::STAFF_B));
    }

    /**
     * /owner/private and its data routes: what the read answers (a stand-in for OwnerPrivateRead with two pages, Shop A
     * and Shop B, as the 395 pin tests hold the read itself) is kept to the team's pages; one page outside the team is
     * refused; "all" is the team's pages.
     */
    public function test_S_411_A1_marketing_summary(): void
    {
        $this->standInRead();
        $roles = [self::CEO => null, self::OWNER => null, self::UNPLACED => null, self::MARKETING => 'a', self::MANAGER => 'a', self::STAFF_B => 'b'];
        foreach ($roles as $id => $team) {
            $mine = ['a' => ['Shop A'], 'b' => ['Shop B'], null => ['Shop A', 'Shop B', 'shop  b']][$team ?? null];
            $keys = array_values(array_unique(array_map(fn ($p) => strtolower(preg_replace('/\s+/', '', $p)), $mine)));
            $label = "user {$id}";

            // The page list: every spelling of a team page (matched without case and spaces).
            $this->assertSame(['a' => ['Shop A'], 'b' => ['Shop B', 'shop  b'], '' => ['Shop A', 'Shop B', 'shop  b']][$team ?? ''],
                collect($this->web('/owner/private', $id)->assertOk()->viewData('pages'))->values()->all(), $label);
            $mine = array_slice($mine, 0, 2);

            $items = $this->webJson('/owner/private/item-summary', $id)->assertOk();
            $this->assertSame($keys, array_values(array_unique(array_map(fn ($k) => str_replace(' ', '', $k), array_column($items->json('rows'), 'page_key')))), $label);
            $this->assertSame(count($items->json('skipped_pages')), $items->json('skipped_count'), $label);
            $this->assertSame($team === null ? ['Shop A', 'Shop B'] : $mine, $items->json('skipped_pages'), $label);

            // "all": every page for the CEO, the Owner and people not placed (as before); the team's pages for a team.
            $this->assertSame($team === null ? null : ['a' => ['Shop A'], 'b' => ['Shop B']][$team],
                $this->webJson('/owner/private/data?page_name=all', $id)->assertOk()->json('only'), $label);
            $mineOrForbidden = fn ($r, string $page) => in_array($page, $mine, true) ? $r->assertOk() : $r->assertForbidden();
            foreach (['Shop A', 'Shop B'] as $page) {
                $mineOrForbidden($this->webJson('/owner/private/data?page_name=' . urlencode($page), $id), $page);
                $mineOrForbidden($this->webJson('/owner/private/page-range-breakdown?page_key=' . urlencode(strtolower($page)), $id), $page);
                $mineOrForbidden($this->webJson('/owner/private/breakdown?page_key=' . urlencode(strtolower($page)), $id), $page);
            }

            $matrix = $this->web('/owner/private/breakdown', $id)->assertOk();
            $this->assertSame($keys, array_map(fn ($k) => str_replace(' ', '', $k), array_column($matrix->viewData('pages'), 'page_key')), $label);
            $this->assertSame($team === 'a' ? ['Tripod'] : ($team === 'b' ? ['Fan', 'Lamp'] : ['Tripod', 'Fan', 'Lamp']), $matrix->viewData('allItems'), $label);

            $this->assertSame($team === null ? null : array_map('strtolower', ['a' => ['Shop A'], 'b' => ['Shop B']][$team]),
                $this->web('/owner/private/edit-logs', $id)->assertOk()->viewData('only'), $label);

            $delivery = $this->actingAs(User::findOrFail($id))->postJson('/owner/private/ad-delivery', ['pages' => ['Shop A', 'Shop B']])->assertOk()->json();
            $this->assertSame($team === null ? ['Shop A', 'Shop B'] : $mine, $delivery['pages'] ?? [], $label);
        }
    }

    /** OwnerPrivateRead with fixed answers for two pages; its views print what they are given. */
    private function standInRead(): void
    {
        $dir = storage_path('framework/testing/views-411');
        @mkdir($dir . '/owner', 0777, true);
        foreach (['private', 'private-breakdown-matrix', 'edit_logs'] as $v) file_put_contents("{$dir}/owner/{$v}.blade.php", 'ok');
        app('view')->getFinder()->prependLocation($dir);
        $this->app->instance(\App\Services\OwnerPrivate\OwnerPrivateRead::class, new class extends \App\Services\OwnerPrivate\OwnerPrivateRead {
            public function checkAccess(): void {}

            public function checkLogsAccess(): void {}

            public function index()
            {
                return view('owner.private', ['pages' => collect(['Shop A', 'Shop B', 'shop  b'])]);
            }

            public function data(\Illuminate\Http\Request $request, ?array $onlyPageKeys = null)
            {
                return response()->json(['page' => $request->input('page_name', 'all'), 'only' => $onlyPageKeys]);
            }

            public function itemSummary(\Illuminate\Http\Request $request)
            {
                return response()->json(['rows' => [['page_key' => 'shop a', 'page_name' => 'Shop A'], ['page_key' => 'shop b', 'page_name' => 'Shop B']],
                    'skipped_count' => 2, 'skipped_pages' => ['Shop A', 'Shop B']]);
            }

            public function editLogsData(\Illuminate\Http\Request $request, ?array $onlyPageKeys = null, ?int $pageNumber = null): array
            {
                return ['only' => $onlyPageKeys];
            }

            public function breakdownMatrixFor(\Illuminate\Http\Request $request): ?array
            {
                if ((string) $request->input('page_key', '') !== '') return null;

                return ['pages' => [['page_key' => 'shop a', 'anchor_item' => 'Tripod', 'cells' => []], ['page_key' => 'shop b', 'anchor_item' => 'Fan', 'cells' => [['item_name' => 'Lamp']]]],
                    'allItems' => ['Tripod', 'Fan', 'Lamp']];
            }

            public function breakdownPage(\Illuminate\Http\Request $request)
            {
                $m = $this->breakdownMatrixFor($request);

                return $m !== null ? view('owner.private-breakdown-matrix', $m) : response()->json(['page' => $request->input('page_key')]);
            }

            public function pageRangeBreakdown(\Illuminate\Http\Request $request)
            {
                return response()->json(['ok' => true]);
            }

            public function adDelivery(\Illuminate\Http\Request $request, \App\Services\AdDeliveryStatus $status)
            {
                return response()->json(['ok' => true, 'pages' => $request->input('pages')]);
            }
        });
    }
}

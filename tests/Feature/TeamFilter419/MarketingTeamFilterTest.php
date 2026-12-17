<?php

namespace Tests\Feature\TeamFilter419;

use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\TeamFilter;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SiteRead\Pages\MarketingPagesTestCase;

/**
 * Spec 419 amendment 2: the Team filter on CPP (/ads_manager/cpp and the timeline's calls) and the Marketing Summary
 * (/owner/private and its data calls), the screens scoped by team always (TeamScope::signedIn).
 *
 * The made-up world of MarketingPagesTestCase (Shop A, Shop B) and a chart: team Alpha holds Shop A (the Marketing
 * person), team Beta Shop B (a second Marketing person); both under a Manager ("Marketing - OIC"); the CEO on top.
 */
class MarketingTeamFilterTest extends MarketingPagesTestCase
{
    private const MANAGER = 520;
    private const STAFF_B = 521;
    private const A = 'a00000000003';
    private const B = 'a00000000005';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::MANAGER => 'Marketing - OIC', self::STAFF_B => 'Marketing'] as $id => $role) {
            DB::table('users')->insert(['id' => $id, 'name' => "Person {$id}", 'email' => "p{$id}@example.test", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('employee_profiles')->insert(['user_id' => $id, 'name' => "Person {$id}", 'role' => $role, 'status' => 'Active']);
        }
        foreach (DB::table('nav_link_role_visibility')->where('role', 'Marketing')->get() as $v) {
            DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $v->nav_link_id, 'role' => 'Marketing - OIC'], ['is_visible' => $v->is_visible]);
        }
        $co = Company::current();
        $box = fn (int $n) => sprintf('a%011d', $n);
        $chart = ['v' => OrgChart::VERSION, 'adds' => [], 'boxes' => [
            ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => self::CEO],
            ['id' => $box(2), 'title' => 'Manager', 'parent_id' => $box(1), 'user_id' => self::MANAGER],
            ['id' => $box(3), 'title' => 'Team Alpha', 'parent_id' => $box(2), 'user_id' => null],
            ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => self::MARKETING],
            ['id' => $box(5), 'title' => 'Team Beta', 'parent_id' => $box(2), 'user_id' => null],
            ['id' => $box(6), 'title' => 'Staff B', 'parent_id' => $box(5), 'user_id' => self::STAFF_B],
        ], 'org' => ['levels' => OrgChart::DEFAULT_LEVELS, 'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
            'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff'],
            'boxes' => [
                $box(2) => ['level' => 'manager', 'team' => null],
                $box(3) => ['level' => 'team-leader', 'team' => ['name' => 'Alpha', 'pages' => ['Shop A']]],
                $box(5) => ['level' => 'team-leader', 'team' => ['name' => 'Beta', 'pages' => ['Shop B']]],
            ], 'held' => []]];
        foreach (["company.{$co}.org_chart" => json_encode($chart), "company.{$co}.org_chart_version" => '1', 'site_identity.enabled' => '1'] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
        TeamFilter::flush();
    }

    private static function teams(string ...$ids): string
    {
        return implode('&', array_map(fn ($id) => 'teams[]=' . urlencode($id), $ids));
    }

    /** @return list<string> the CPP table's pages */
    private function cpp(int $user, string $teams = ''): array
    {
        return array_keys($this->web('/ads_manager/cpp?start=2026-12-03&end=2026-12-05' . ($teams !== '' ? '&' . $teams : ''), $user)->assertOk()->viewData('matrix'));
    }

    public function test_cpp_shows_the_filter_only_to_people_spanning_two_teams(): void
    {
        $uri = '/ads_manager/cpp?start=2026-12-03&end=2026-12-05';
        foreach ([self::CEO => true, self::MANAGER => true, self::MARKETING => false, self::STAFF_B => false] as $id => $shows) {
            $html = (string) $this->web($uri, $id)->assertOk()->getContent();
            $this->assertSame($shows, str_contains($html, 'data-team-filter'), "user {$id}");
        }
        $html = (string) $this->web($uri . '&' . self::teams(self::B), self::MANAGER)->getContent();
        $this->assertStringContainsString('<span class="tf-text truncate">Beta</span>', $html);
        $this->assertStringContainsString('data-screen="cpp"', $html);
        $this->assertStringContainsString('data-user="' . self::MANAGER . '"', $html);
    }

    public function test_cpp_narrows_to_the_picked_teams_and_never_widens(): void
    {
        $this->assertSame(['Shop A', 'Shop B'], $this->cpp(self::CEO));
        $this->assertSame(['Shop B'], $this->cpp(self::CEO, self::teams(self::B)));
        $this->assertSame(['Shop A', 'Shop B'], $this->cpp(self::CEO, self::teams(self::A, self::B)));
        $this->assertSame(['Shop A', 'Shop B'], $this->cpp(self::MANAGER));
        $this->assertSame(['Shop A'], $this->cpp(self::MANAGER, self::teams(self::A)));
        $this->assertStringNotContainsString('Shop B', (string) $this->web('/ads_manager/cpp?start=2026-12-03&end=2026-12-05&' . self::teams(self::A), self::MANAGER)->getContent());
        // Never wider: team Alpha's staff asking for Beta, a forged id.
        $this->assertSame(['Shop A'], $this->cpp(self::MARKETING, self::teams(self::B)));
        $this->assertSame(['Shop A', 'Shop B'], $this->cpp(self::CEO, self::teams('a99999999999')));
        // The switch on: the same.
        TeamPages::setByChart(Company::current(), true);
        $this->assertSame(['Shop B'], $this->cpp(self::MANAGER, self::teams(self::B)));
        $this->assertSame(['Shop A'], $this->cpp(self::MARKETING, self::teams(self::B)));
        $this->assertSame(['Shop A', 'Shop B'], $this->cpp(self::CEO));
    }

    public function test_cpp_timeline_calls_follow_the_header(): void
    {
        $hourly = fn (int $id, array $h = []) => array_column($this->actingAs(\App\Models\User::findOrFail($id))
            ->getJson('/ads_manager/cpp/timeline/hourly?date=2026-12-04', $h)->assertOk()->json('pages'), 'page');
        $this->assertSame(['Shop A', 'Shop B'], $hourly(self::CEO));
        $this->assertSame(['Shop B'], $hourly(self::CEO, [TeamFilter::HEADER => self::B]));
        $this->assertSame(['Shop A'], $hourly(self::MANAGER, [TeamFilter::HEADER => self::A]));
        $this->assertSame(['Shop A'], $hourly(self::MARKETING, [TeamFilter::HEADER => self::B]));
        $detail = fn (int $id, array $h = []) => array_column($this->actingAs(\App\Models\User::findOrFail($id))
            ->getJson('/ads_manager/cpp/timeline/detail?date=2026-12-04&bucket=10AM', $h)->assertOk()->json('rows') ?? [], 'page_name');
        $this->assertSame(['Shop A'], $detail(self::CEO));
        $this->assertSame([], $detail(self::CEO, [TeamFilter::HEADER => self::B]));
        $totals = fn (int $id, array $h = []) => $this->actingAs(\App\Models\User::findOrFail($id))
            ->getJson('/ads_manager/cpp/timeline/hourly-totals?start=2026-12-04&end=2026-12-05', $h)->assertOk()->json();
        $this->assertEquals($totals(self::MARKETING), $totals(self::CEO, [TeamFilter::HEADER => self::A]));
        $this->assertEquals($totals(self::CEO), $totals(self::CEO, [TeamFilter::HEADER => self::A . ',' . self::B]));
    }

    public function test_marketing_summary_narrows_to_the_picked_teams(): void
    {
        $this->standInRead();
        $pages = fn (int $id, string $t = '') => collect($this->web('/owner/private' . ($t !== '' ? '?' . $t : ''), $id)->assertOk()->viewData('pages'))->values()->all();
        $only = fn (int $id, string $t = '') => $this->webJson('/owner/private/data?page_name=all' . ($t !== '' ? '&' . $t : ''), $id)->assertOk()->json('only');
        $this->assertSame(['Shop A', 'Shop B'], $pages(self::CEO));
        $this->assertSame(['Shop B'], $pages(self::CEO, self::teams(self::B)));
        $this->assertNull($only(self::CEO));
        $this->assertSame(['Shop A'], $only(self::CEO, self::teams(self::A)));
        $this->assertSame(['Shop A', 'Shop B'], $only(self::MANAGER));
        $this->assertSame(['Shop B'], $only(self::MANAGER, self::teams(self::B)));
        $rows = fn (int $id, string $t = '') => array_column($this->webJson('/owner/private/item-summary' . ($t !== '' ? '?' . $t : ''), $id)->assertOk()->json('rows'), 'page_key');
        $this->assertSame(['shop a', 'shop b'], $rows(self::CEO));
        $this->assertSame(['shop b'], $rows(self::CEO, self::teams(self::B)));
        // Never wider.
        $this->assertSame(['Shop A'], $only(self::MARKETING, self::teams(self::B)));
        $this->assertSame(['shop a'], $rows(self::MARKETING, self::teams(self::B)));
        $this->assertNull($only(self::CEO, self::teams('forged')));
        // One page outside the picked teams is refused like a page outside the team; the person's own still reads.
        $this->webJson('/owner/private/data?page_name=' . urlencode('Shop A') . '&' . self::teams(self::B), self::MANAGER)->assertForbidden();
        $this->webJson('/owner/private/data?page_name=' . urlencode('Shop A'), self::MANAGER)->assertOk();
    }

    /** OwnerPrivateRead with fixed answers for two pages (as TeamPagesOnMarketingPagesTest); its views print "ok". */
    private function standInRead(): void
    {
        $dir = storage_path('framework/testing/views-419tf');
        @mkdir($dir . '/owner', 0777, true);
        foreach (['private', 'private-breakdown-matrix', 'edit_logs'] as $v) file_put_contents("{$dir}/owner/{$v}.blade.php", 'ok');
        app('view')->getFinder()->prependLocation($dir);
        $this->app->instance(\App\Services\OwnerPrivate\OwnerPrivateRead::class, new class extends \App\Services\OwnerPrivate\OwnerPrivateRead {
            public function checkAccess(): void {}

            public function index()
            {
                return view('owner.private', ['pages' => collect(['Shop A', 'Shop B'])]);
            }

            public function data(\Illuminate\Http\Request $request, ?array $onlyPageKeys = null)
            {
                return response()->json(['page' => $request->input('page_name', 'all'), 'only' => $onlyPageKeys]);
            }

            public function itemSummary(\Illuminate\Http\Request $request)
            {
                return response()->json(['rows' => [['page_key' => 'shop a', 'page_name' => 'Shop A'], ['page_key' => 'shop b', 'page_name' => 'Shop B']],
                    'skipped_count' => 0, 'skipped_pages' => []]);
            }
        });
    }
}

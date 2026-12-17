<?php

namespace Tests\Feature\Roles419;

use App\Models\NavLink;
use App\Models\User;
use App\Support\NavAccess;
use App\Support\OrgChart\RolePageAccess;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bB\SliceBTestCase;

require_once __DIR__ . '/../Company/368b/B/SliceBTestCase.php';

/**
 * Spec 419 amendment 1: "Sees all pages" covers only which Facebook Pages' data a person sees. It never opens a route or a
 * nav item: with the company's "Page access follows the org chart" switch on and the identity switch on, a role with
 * "Sees all pages" (QA, Data Encoder, as seeded by migration 419200) still gets 403/404 and no nav link on the screens its
 * role can't open.
 */
class SeesAllNeverOpensRoutesTest extends SliceBTestCase
{
    private const SCREENS = ['/roles/index', '/org-chart', '/owner/private', '/owner/nav-settings', '/owner/users', '/accounts/create'];

    private User $qa;
    private User $encoder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        DB::table('app_settings')->updateOrInsert(['key' => 'site_identity.enabled'], ['value' => '1']);
        $this->qa = $this->userOf('likha', 'QA');
        $this->encoder = $this->userOf('likha', 'Data Encoder');
        TeamPages::setByChart('likha', true);
    }

    public function test_the_roles_see_every_page_with_the_switches_on(): void
    {
        $this->assertTrue(TeamPages::byChart('likha'));
        foreach ([$this->qa, $this->encoder] as $u) {
            $role = $u->employeeProfile->role;
            $this->assertTrue(RolePageAccess::seesAll('likha', $role), $role);
            $this->assertNull(TeamPages::visibleTo((int) $u->id, 'likha'), "{$role} sees every page");
        }
    }

    public function test_sees_all_pages_opens_no_screen_the_role_cannot_open(): void
    {
        foreach ([$this->qa, $this->encoder] as $u) {
            $role = $u->employeeProfile->role;
            foreach (self::SCREENS as $url) {
                $status = $this->actingAs($u->fresh())->get($url)->getStatusCode();
                $this->assertContains($status, [403, 404], "{$role} {$url} answered {$status}");
                $this->assertFalse(NavAccess::allows($role, $url), "{$role} {$url}");
            }
            $links = NavLink::visibleFor($role)->pluck('route_url')->map(fn ($u) => '/' . ltrim((string) $u, '/'))->all();
            foreach (self::SCREENS as $url) $this->assertNotContains($url, $links, "{$role} nav {$url}");
        }
    }

    public function test_the_nav_stays_what_nav_settings_give(): void
    {
        // QA is new: no nav row, so no link and no nav-guarded page.
        $this->assertSame([], NavLink::visibleFor('QA')->all());
        $this->assertSame(0, DB::table('nav_link_role_visibility')->where('role', 'QA')->count());
        $this->assertFalse(NavAccess::allows('QA', '/chatblast'));
        $this->actingAs($this->qa->fresh())->get('/chatblast')->assertNotFound();
        // Data Encoder keeps exactly its ticked links (sees all pages adds none).
        $ticked = DB::table('nav_link_role_visibility as v')->join('nav_links as l', 'l.id', '=', 'v.nav_link_id')
            ->where('v.role', 'Data Encoder')->where('v.is_visible', true)->where('l.is_active', true)->orderBy('l.id')->pluck('l.id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame($ticked, NavLink::visibleFor('Data Encoder')->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all());
    }
}

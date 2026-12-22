<?php

namespace Tests\Feature\Owner385;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Support\AccountRoles;
use App\Support\NavMenu;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';

/**
 * Spec 385 A.3: the menus and buttons a CEO sees, the Owner of the same company sees: the sidebar (the nav rows of the
 * CEO column, which the Owner reads: there is no Owner column), /owner/nav-settings, the "view as role" menu, and the
 * buttons of /owner/users and /assign-roles.
 */
class OwnerMenusTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        Route::middleware(['web', 'auth'])->get('/owner-385-nav-probe', fn () => Blade::render('<x-layout><x-slot name="heading">Probe</x-slot><p>probe body</p></x-layout>'));
    }

    /** @return list<string> the active nav links (by url) that the page's sidebar shows */
    private function sidebarUrls(string $html): array
    {
        // Spec 462: the top bar has Users and Settings buttons by the actual role (not "view nav as"); they are not the sidebar.
        $html = preg_replace('~<header class="lk-topbar">.*?</header>~s', '', $html);
        $urls = DB::table('nav_links')->where('is_active', true)->orderBy('id')->pluck('route_url')->filter()->unique()->values()->all();

        return array_values(array_filter($urls, fn ($u) => str_contains($html, '"' . $u . '"') || str_contains($html, json_encode($u))
            || str_contains($html, '"' . url($u) . '"') || str_contains($html, json_encode(url($u)))));
    }

    private function probe(): string
    {
        return $this->get('/owner-385-nav-probe')->assertOk()->getContent();
    }

    public function test_S_385_A_3_the_owner_sees_the_sidebar_a_ceo_of_the_same_company_sees(): void
    {
        $this->assertSame(NavMenu::links('CEO')->pluck('key')->all(), NavMenu::links('Owner')->pluck('key')->all());
        $this->assertNotEmpty(NavMenu::links('Owner'));

        foreach (['likha', 'incepxion'] as $co) {
            $this->signIn($co, 'CEO');
            $ceo = $this->sidebarUrls($this->probe());
            $this->signIn($co, 'Owner');
            $owner = $this->sidebarUrls($this->probe());
            $this->signIn($co, 'Marketing Staff 1');
            $marketing = $this->sidebarUrls($this->probe());

            $this->assertGreaterThan(10, count($ceo), "{$co}: the CEO's sidebar was read");
            $this->assertSame($ceo, $owner, "{$co}: the Owner's sidebar is the CEO's");
            $this->assertNotSame($ceo, $marketing, "{$co}: the probe tells roles apart");
        }
    }

    public function test_S_385_A_3_nav_settings_opens_for_the_owner_and_names_the_owner_on_the_ceo_column(): void
    {
        // Spec 368d: the nav is the server's: its company's CEO (and now its Owner) opens it; the other company's gets 404.
        $server = \App\Support\Company::default();
        foreach (['likha', 'incepxion'] as $co) {
            $this->signIn($co, 'CEO');
            $ceo = $this->get('/owner/nav-settings')->status();
            $this->signIn($co, 'Owner');
            $res = $this->get('/owner/nav-settings');
            $this->assertSame($ceo, $res->status(), "{$co}: the Owner gets the CEO's status");
            $this->assertSame($co === $server ? 200 : 404, $res->status(), $co);
            if ($co === $server) $this->assertStringContainsString('and Owner', $res->getContent());
            $this->signIn($co, 'Marketing Staff 1');
            $this->assertContains($this->get('/owner/nav-settings')->status(), [403, 404]);
        }
    }

    public function test_S_385_A_3_the_owner_has_the_view_as_menu_and_it_works_as_for_a_ceo(): void
    {
        $this->signIn('likha', 'Marketing Staff 1');
        $marketing = $this->sidebarUrls($this->probe());

        $this->signIn('likha', 'Owner');
        $html = $this->probe();
        $this->assertStringContainsString('id="nav-view-as"', $html);
        $this->assertStringContainsString('Owner (actual)', $html);
        $this->post('/nav/view-as', ['role' => 'Marketing Staff 1'])->assertRedirect();
        $this->assertSame($marketing, $this->sidebarUrls($this->probe()), 'viewing as Marketing shows the Marketing sidebar');
        $this->post('/nav/view-as', ['role' => ''])->assertRedirect();
        $this->assertNotSame($marketing, $this->sidebarUrls($this->probe()));

        $this->signIn('likha', 'CEO');
        $html = $this->probe();
        $this->assertStringContainsString('id="nav-view-as"', $html);
        $this->assertStringContainsString('CEO (actual)', $html);
        $this->signIn('likha', 'Marketing Staff 1');
        $this->assertStringNotContainsString('id="nav-view-as"', $this->probe());
    }

    public function test_S_385_A_3_the_buttons_of_owner_users_and_assign_roles(): void
    {
        $ceo = $this->signIn('likha', 'CEO');
        $marketing = $this->signIn('likha', 'Marketing Staff 1');
        $owner = $this->signIn('likha', 'Owner');

        // The Owner resets a CEO's and a Marketing user's password, as a CEO does.
        $html = $this->get('/owner/users')->assertOk()->getContent();
        $this->assertStringContainsString('data-reset="' . $ceo->id . '"', $html);
        $this->assertStringContainsString('data-reset="' . $marketing->id . '"', $html);
        // On /assign-roles the Owner gets every row's role menu, with Owner offered.
        $html = $this->get('/assign-roles')->assertOk()->getContent();
        $this->assertStringContainsString('data-user-id="' . $ceo->id . '"', $html);
        $this->assertStringContainsString('<option value="Owner"', $html);

        // A CEO gets the CEO's buttons, but no reset and no role menu on the Owner's row, and Owner is not offered.
        $this->actingAs($ceo->fresh());
        $html = $this->get('/owner/users')->assertOk()->getContent();
        $this->assertStringContainsString('data-reset="' . $marketing->id . '"', $html);
        $this->assertStringNotContainsString('data-reset="' . $owner->id . '"', $html);
        $this->assertStringContainsString('only the Owner resets this account', $html);
        $html = $this->get('/assign-roles')->assertOk()->getContent();
        $this->assertStringContainsString('data-user-id="' . $marketing->id . '"', $html);
        $this->assertStringNotContainsString('data-user-id="' . $owner->id . '"', $html);
        $this->assertStringNotContainsString('<option value="Owner"', $html);
        $this->assertSame(AccountRoles::OWNER, DB::table('employee_profiles')->where('user_id', $owner->id)->value('role'));
    }
}

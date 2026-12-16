<?php

namespace Tests\Feature\SiteIdentity;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Spec 392 S-392.1: GET menu, the site's sidebar for one person, for the bot. Compared with the sidebar itself, rendered
 * for that person by the real layout: the same sections, links, labels and order.
 */
class SiteMenuTest extends SiteIdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->botSignOnOn(true);
        Route::middleware(['web', 'auth'])->get('/menu-probe', fn () => Blade::render('<x-layout><x-slot name="heading">Probe</x-slot><p>probe</p></x-layout>'));
    }

    protected function botSignOnOn(bool $on): void
    {
        DB::table('app_settings')->where('key', 'bot_sign_on.enabled')->delete();
        if ($on) DB::table('app_settings')->insert(['key' => 'bot_sign_on.enabled', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The sidebar as the layout renders it for $user: [section => [[url, label], ...]] in order. */
    private function sidebar(User $user): array
    {
        $html = $this->actingAs($user)->get('/menu-probe')->assertOk()->getContent();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->app['auth']->forgetGuards();
        preg_match_all('/data-nav-section="([^"]+)"(.*?)<\/section>/s', $html, $sections, PREG_SET_ORDER);
        $out = [];
        foreach ($sections as [, $name, $body]) {
            preg_match_all('/data-nav-link="([^"]*)"\s+data-nav-tip="([^"]*)"/', $body, $links, PREG_SET_ORDER);
            $out[html_entity_decode($name)] = array_map(fn ($l) => [html_entity_decode($l[1]), html_entity_decode($l[2])], $links);
        }

        return $out;
    }

    /** The menu answer as the same shape. */
    private function menuShape(array $menu): array
    {
        $out = [];
        foreach ($menu['sections'] as $s) $out[$s['name']] = array_map(fn ($i) => [$i['path'], $i['label']], $s['items']);

        return $out;
    }

    public function test_S_392_1_the_CEO_gets_the_sections_links_and_order_the_sidebar_shows_them(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $r = $this->api('GET', 'menu', null, $ceo)->assertOk();
        $menu = $r->json();

        $this->assertSame(['company', 'sections'], array_keys($menu));
        $this->assertSame('likha', $menu['company']);
        $sidebar = $this->sidebar($ceo);
        $this->assertNotEmpty($sidebar);
        $this->assertGreaterThan(5, count($sidebar, COUNT_RECURSIVE));
        $this->assertSame($sidebar, $this->menuShape($menu));
        foreach ($menu['sections'] as $s) {
            $this->assertSame(['name', 'icon', 'items'], array_keys($s));
            $this->assertSame(\App\Support\NavSections::ICONS[$s['name']], $s['icon']);
            foreach ($s['items'] as $i) {
                $this->assertSame(['key', 'label', 'icon', 'path', 'active'], array_keys($i));
                $this->assertTrue($i['active']);
                $this->assertStringStartsWith('/', $i['path']);
                $this->assertIsString($i['icon']);
            }
        }
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_S_392_1_a_Marketing_user_gets_only_their_visible_links(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $mkt = $this->person('incepxion', 'Marketing');
        $menu = $this->api('GET', 'menu', null, $mkt)->assertOk()->json();

        $this->assertSame('incepxion', $menu['company']);
        $this->assertSame($this->sidebar($mkt), $this->menuShape($menu));
        $paths = collect($menu['sections'])->flatMap(fn ($s) => array_column($s['items'], 'path'))->all();
        $ceoPaths = collect($this->api('GET', 'menu', null, $ceo)->json('sections'))->flatMap(fn ($s) => array_column($s['items'], 'path'))->all();
        $this->assertContains('/ads_manager/cpp', $paths);
        $this->assertNotContains('/finance', $paths);
        $this->assertNotContains('/owner/nav-settings', $paths);
        $this->assertContains('/finance', $ceoPaths);
        $this->assertLessThan(count($ceoPaths), count($paths));
    }

    public function test_S_392_1_a_link_hidden_or_turned_off_on_the_site_is_not_in_the_menu(): void
    {
        $mkt = $this->person('likha', 'Marketing');
        $cpp = DB::table('nav_links')->where('route_url', '/ads_manager/cpp')->value('id');
        DB::table('nav_link_role_visibility')->where('nav_link_id', $cpp)->where('role', 'Marketing')->update(['is_visible' => false]);
        DB::table('nav_links')->where('route_url', '/jnt_upload')->update(['is_active' => false]);

        $paths = collect($this->api('GET', 'menu', null, $mkt)->assertOk()->json('sections'))->flatMap(fn ($s) => array_column($s['items'], 'path'))->all();

        $this->assertNotContains('/ads_manager/cpp', $paths);
        $this->assertNotContains('/jnt_upload', $paths);
    }

    public function test_S_392_1_a_link_that_is_not_a_path_on_the_site_is_left_out(): void
    {
        $ceo = $this->person('likha', 'CEO');
        DB::table('nav_links')->where('route_url', '/finance')->update(['route_url' => 'https://elsewhere.example/finance']);

        $paths = collect($this->api('GET', 'menu', null, $ceo)->assertOk()->json('sections'))->flatMap(fn ($s) => array_column($s['items'], 'path'))->all();

        $this->assertNotContains('https://elsewhere.example/finance', $paths);
        foreach ($paths as $p) $this->assertMatchesRegularExpression('#^/(?![/\\\\])#', $p);
    }

    public function test_S_392_1_refused_like_other_identity_calls(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $inactive = $this->person('likha', 'Marketing', status: 'Inactive');

        // Unsigned, a bad signature, the other company's secret (signer binding).
        $this->assertError($this->send('GET', self::PREFIX . 'menu', [], ''), 401, 'unauthorized');
        $this->assertError($this->api('GET', 'menu', null, $ceo, ['signature' => 'v1=' . str_repeat('0', 64)]), 401, 'unauthorized');
        $this->assertError($this->api('GET', 'menu', null, $ceo, ['co' => 'incepxion']), 401, 'unauthorized');
        // Unknown user, deactivated user, actor 0.
        $this->assertError($this->api('GET', 'menu', null, 999999, ['co' => 'incepxion']), 403, 'forbidden');
        $this->assertError($this->api('GET', 'menu', null, $inactive), 403, 'forbidden');
        $this->assertError($this->api('GET', 'menu', null, 0), 403, 'forbidden');
    }

    public function test_S_392_1_either_switch_off_is_404(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->botSignOnOn(false);
        $this->assertError($this->api('GET', 'menu', null, $ceo), 404, 'not_found');
        DB::table('app_settings')->insert(['key' => 'bot_sign_on.enabled', 'value' => '0', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertError($this->api('GET', 'menu', null, $ceo), 404, 'not_found');

        $this->botSignOnOn(true);
        $this->identityOn(false);
        $this->assertError($this->api('GET', 'menu', null, $ceo), 404, 'not_found');
    }

    public function test_the_switch_command_turns_bot_sign_on_on_and_off(): void
    {
        $this->botSignOnOn(false);
        $this->assertSame(0, Artisan::call('site-identity:bot-sign-on', ['state' => 'on']));
        $this->assertSame('1', DB::table('app_settings')->where('key', 'bot_sign_on.enabled')->value('value'));
        $this->assertTrue(\App\Services\SiteIdentity\BotSignOn::enabled());
        $this->assertSame(0, Artisan::call('site-identity:bot-sign-on', ['state' => 'off']));
        $this->assertNull(DB::table('app_settings')->where('key', 'bot_sign_on.enabled')->value('value'));
        $this->assertFalse(\App\Services\SiteIdentity\BotSignOn::enabled());
        $this->assertSame(2, Artisan::call('site-identity:bot-sign-on', ['state' => 'maybe']));
    }
}

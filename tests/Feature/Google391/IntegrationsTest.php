<?php

namespace Tests\Feature\Google391;

use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Google391TestCase.php';

/** Amendment 391-1, S-391.E.1: the Integrations card of the Owner and the CEO (own company's Pages, no token). */
class IntegrationsTest extends Google391TestCase
{
    private const TOKEN = 'EAABtesttoken391abcdWXYZ';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_17_100000_create_page_settings_table.php']]);
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->page('Glow Skin PH', '5001', 'likha');
        $this->page('Pet Haven', '5007', 'likha');
        $this->page('Ina Shop', '6001', 'incepxion');
        $s = app(PageSettings::class);
        $s->set('Glow Skin PH', 'incepxionbot', 'token', self::TOKEN, true, null, true);
        $s->set('Glow Skin PH', 'incepxionbot', 'token_status', 'ok · Incepxionbot connected (Glow Skin PH) 2026-12-15 09:00', false, null, true);
        $s->set('Glow Skin PH', 'incepxionbot', 'webhook_secret', 'whsec-391-hidden', true, null, true);
        $s->set('Ina Shop', 'incepxionbot', 'token', 'EAABinatoken0000', true, null, true);
        $s->set('Ina Shop', 'incepxionbot', 'token_status', 'invalid · token expired', false, null, true);
    }

    private function page(string $name, string $pageId, string $co): void
    {
        DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $pageId,
            'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->tagPage($name, $co);
    }

    public function test_E_1_the_ceo_sees_their_companys_pages_and_states_and_no_token(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $html = $this->actingAs($ceo)->get(self::LIKHA . '/owner/integrations')->assertOk()->getContent();
        $this->assertStringContainsString('data-facebook-card', $html);
        $this->assertStringContainsString('data-page="Glow Skin PH"', $html);
        $this->assertStringContainsString('data-page="Pet Haven"', $html);
        $this->assertStringContainsString('data-gateway-state="incepxionbot:connected"', $html);
        $this->assertStringContainsString('data-gateway-state="incepxionbot:not_connected"', $html);
        $this->assertStringNotContainsString('Ina Shop', $html);
        $this->assertStringNotContainsString('6001', $html);
        foreach ([self::TOKEN, 'WXYZ', 'whsec-391-hidden', 'EAAB'] as $secret) $this->assertStringNotContainsString($secret, $html);
    }

    public function test_E_1_the_other_companys_owner_sees_only_their_own_pages(): void
    {
        $owner = $this->person('incepxion', 'Owner', 'owner@incepxion.test');
        $html = $this->actingAs($owner)->get(self::INCEPXION . '/owner/integrations')->assertOk()->getContent();
        $this->assertStringContainsString('data-page="Ina Shop"', $html);
        $this->assertStringContainsString('data-gateway-state="incepxionbot:failing"', $html);
        $this->assertStringNotContainsString('Glow Skin PH', $html);
        $this->assertStringNotContainsString('EAABinatoken0000', $html);
    }

    public function test_E_1_the_connect_button_follows_the_address_and_opens_a_new_tab(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $this->assertStringNotContainsString('data-connect-facebook', $this->actingAs($ceo)->get(self::LIKHA . '/owner/integrations')->getContent());
        config(['services.facebook_connect.url' => 'http://incepxionbot.test/pages/connect']);
        $this->assertStringNotContainsString('data-connect-facebook', $this->actingAs($ceo)->get(self::LIKHA . '/owner/integrations')->getContent(), 'https only');
        config(['services.facebook_connect.url' => 'https://incepxionbot.test/pages/connect']);
        $html = $this->actingAs($ceo)->get(self::LIKHA . '/owner/integrations')->getContent();
        $this->assertMatchesRegularExpression('#<a href="https://incepxionbot\.test/pages/connect" target="_blank" rel="noopener noreferrer"[^>]*data-connect-facebook#', $html);
    }

    public function test_E_1_only_the_owner_and_the_ceo_open_it(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder'] as $role) {
            $this->actingAs($this->person('likha', $role))->get(self::LIKHA . '/owner/integrations')->assertNotFound();
        }
        $this->actingAs($this->person('likha', 'Owner', 'owner@example.test'))->get(self::LIKHA . '/owner/integrations')->assertOk();
        $this->signOut();
        $this->get(self::LIKHA . '/owner/integrations')->assertRedirect();

        // The accounts screen links it for the Owner and the CEO only.
        $this->assertStringContainsString('data-integrations-link', $this->actingAs($this->person('likha', 'CEO'))->get(self::LIKHA . '/owner/users')->getContent());
        $this->assertStringNotContainsString('data-integrations-link', $this->actingAs($this->person('likha', 'Admin'))->get(self::LIKHA . '/owner/users')->getContent());
    }
}

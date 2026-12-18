<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\FacebookName;
use App\Services\MetaAds\Connections;
use App\Services\PageSettings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 430 D. The nightly chatbot:connections-check asks the Meta Ads connections for a page's name only when that page
 * ID was never checked: every nightly retry failed and only used up the Meta app's request limit. The gateway probes,
 * Save and Test are as before. Fake HTTP only.
 */
class FacebookNameNightlyTest extends ChatblastTestCase
{
    private const GW = 'https://gw.example.test/api';
    private const BEFORE = '2026-10-30 22:15:00';
    private const NOW = '2026-10-31 10:00:00';
    private const NOT_READABLE = ['error' => ['message' => '(#100) Object does not exist, cannot be loaded due to missing permission or reviewable feature', 'type' => 'GraphMethodException', 'code' => 100]];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['app.url' => 'https://app.example.test/', 'services.gateway.url' => self::GW, 'services.gateway.key' => '',
            'services.meta_ads.app_secret' => 'meta-app-secret-test', 'services.meta_ads.graph_version' => 'v25.0']);
        $this->travelTo(self::NOW);
        $this->actingAs($this->user());
        app(Connections::class)->save(1, 'EAAmeta-user-token-first-5d4c', ['fb_user_name' => 'Ads User 1', 'ad_accounts' => [], 'status' => 'ok']);
        app(Connections::class)->save(2, 'EAAmeta-user-token-second-9h8g', ['fb_user_name' => 'Ads User 2', 'ad_accounts' => [], 'status' => 'ok']);
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function checked(string $page, string $source, string $pageId, ?string $name = null): void
    {
        if ($name !== null) $this->settings()->set($page, 'facebook', 'name', $name, false, null, true);
        $this->settings()->set($page, 'facebook', 'name_checked', self::BEFORE . ' · ' . $source . ' · ' . $pageId, false, null, true);
    }

    private function fake(array $extra = []): void
    {
        Http::fake(self::setupOkFakes() + ['botcake.io/*' => Http::response(['success' => true, 'data' => []])] + $extra
            + ['graph.facebook.com/*' => Http::response(self::NOT_READABLE, 400)]);
    }

    /** @return list<string> the Graph URLs asked, without the query */
    private function graphUrls(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com'))
            ->map(fn ($p) => strtok($p[0]->url(), '?'))->values()->all();
    }

    private function gatewayCalls(string $pageId): int
    {
        return Http::recorded(fn (HttpRequest $r) => $r->url() === self::GW . '/v1/pages/' . $pageId)->count();
    }

    public function test_430_D1_a_page_id_already_checked_gets_no_meta_call_and_is_stamped_as_today(): void
    {
        $this->page('Page Tres', '3003');
        $this->checked('Page Tres', FacebookName::UNKNOWN, '3003');
        $this->page('Page Dos', '2002');
        $this->checked('Page Dos', FacebookName::META_ADS, '2002', 'Page Dos Shop');
        // A gateway-only page whose gateway cannot read it: the gateway is still probed, Meta is not asked.
        $this->settings()->set('Page Gw', 'botcake', 'page_id', '5005');
        $this->settings()->set('Page Gw', 'forbeast', 'token', 'fbp_gateway_only_token_5h5h', true);
        $this->checked('Page Gw', FacebookName::UNKNOWN, '5005');
        $this->fake([self::GW . '/v1/pages/5005' => Http::response(['error' => 'revoked'], 401)]);

        $this->artisan('chatbot:connections-check')->assertExitCode(0);

        $this->assertSame([], $this->graphUrls(), 'no Meta Ads connection is asked');
        $this->assertSame(1, $this->gatewayCalls('5005'), 'the gateway probe runs as before');
        $s = $this->settings();
        foreach (['Page Tres' => '3003', 'Page Dos' => '2002', 'Page Gw' => '5005'] as $page => $id) {
            $this->assertSame(self::NOW . ' · unknown · ' . $id, $s->get($page, 'facebook', 'name_checked'), $page . ': stamped as a check today');
        }
        $this->assertSame('Page Dos Shop', $s->get('Page Dos', 'facebook', 'name'), 'the last known name is kept, as when Meta could not read it');
    }

    public function test_430_D2_a_page_id_never_checked_or_changed_gets_one_meta_try_through_every_connection(): void
    {
        $this->page('Page Uno', '1001');                         // new: never checked
        $this->page('Page Cinco', '5050');
        $this->checked('Page Cinco', FacebookName::UNKNOWN, '9999'); // its page ID changed since the last check
        $this->page('Page Seis', '6006');                        // new: the second connection reads it
        $this->fake(['graph.facebook.com/v25.0/6006*' => fn (HttpRequest $r) => str_contains((string) $r->header('Authorization')[0], 'second')
            ? Http::response(['name' => 'Page Seis Shop', 'id' => '6006']) : Http::response(self::NOT_READABLE, 400)]);

        $this->artisan('chatbot:connections-check')->assertExitCode(0);

        $urls = $this->graphUrls();
        sort($urls);
        $this->assertSame(['https://graph.facebook.com/v25.0/1001', 'https://graph.facebook.com/v25.0/1001',
            'https://graph.facebook.com/v25.0/5050', 'https://graph.facebook.com/v25.0/5050',
            'https://graph.facebook.com/v25.0/6006', 'https://graph.facebook.com/v25.0/6006'], $urls, 'each connection once, in order');
        $s = $this->settings();
        $this->assertSame(self::NOW . ' · unknown · 1001', $s->get('Page Uno', 'facebook', 'name_checked'));
        $this->assertSame(self::NOW . ' · unknown · 5050', $s->get('Page Cinco', 'facebook', 'name_checked'));
        $this->assertSame(self::NOW . ' · meta-ads · 6006', $s->get('Page Seis', 'facebook', 'name_checked'));
        $this->assertSame('Page Seis Shop', $s->get('Page Seis', 'facebook', 'name'));

        // The next night all three IDs are checked: no Meta call at all.
        $this->travelTo('2026-10-31 22:15:00');
        $before = count($urls);
        $this->artisan('chatbot:connections-check')->assertExitCode(0);
        $this->assertCount($before, $this->graphUrls(), 'the second night asks Meta nothing');
        $this->assertSame('2026-10-31 22:15:00 · unknown · 1001', $s->get('Page Uno', 'facebook', 'name_checked'));
    }

    public function test_430_D3_save_and_test_still_try_meta_for_an_id_already_checked(): void
    {
        $this->page('Page Tres', '3003');
        $this->checked('Page Tres', FacebookName::UNKNOWN, '3003');
        $this->fake();

        $this->postJson('/chatbot/connections/botcake-test', ['page_name' => 'Page Tres'])->assertOk();

        $this->assertSame(['https://graph.facebook.com/v25.0/3003', 'https://graph.facebook.com/v25.0/3003'], $this->graphUrls(), 'each connection once');
        $this->assertSame(self::NOW . ' · unknown · 3003', $this->settings()->get('Page Tres', 'facebook', 'name_checked'));
    }

    public function test_430_D4_a_saved_name_with_a_gateway_that_reads_it_keeps_refreshing_from_the_gateway(): void
    {
        $this->settings()->set('Page Gw', 'botcake', 'page_id', '5005');
        $this->settings()->set('Page Gw', 'forbeast', 'token', 'fbp_gateway_only_token_5h5h', true);
        $this->checked('Page Gw', 'forbeast', '5005', 'Page Gw Old');
        $this->fake([self::GW . '/v1/pages/5005' => Http::response(['id' => '5005', 'name' => 'Page Gw New', 'webhook' => null])]);

        $this->artisan('chatbot:connections-check')->assertExitCode(0);

        $this->assertSame('Page Gw New', $this->settings()->get('Page Gw', 'facebook', 'name'));
        $this->assertSame(self::NOW . ' · forbeast · 5005', $this->settings()->get('Page Gw', 'facebook', 'name_checked'));
        $this->assertSame([], $this->graphUrls());
    }
}

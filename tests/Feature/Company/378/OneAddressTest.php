<?php

namespace Tests\Feature\Company\S378;

use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\PageTransfers;
use App\Services\PageSettings;
use App\Services\SiteRead\SiteIdentity;
use App\Support\Company;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378, likhaaitech.com dropped: both companies are served at https://incepxion.pro (APP_URL, and Likha's url row).
 * The address names no single company, so a signed call is the company whose secret matches; callbacks are built at
 * incepxion.pro and routed by page id; Company::host() stays one key per company. Shop L (1001) is Likha's, Shop I (2001)
 * Incepxion's.
 */
class OneAddressTest extends ChatblastTestCase
{
    use SecondCompany;

    private const GW = 'https://gw.example.test/api';
    private const INCEPXION_SECRET = 'incepxion-env-site-secret-378-test';
    private const EVENTS = 'https://incepxion.pro/api/gateway/events';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.gateway.url' => self::GW, 'services.gateway.key' => '', 'services.forbeast_site.key' => 'fbs_incepxion',
            'services.forbeast_site.secret' => self::INCEPXION_SECRET, 'services.incepxionbot.url' => 'https://ixb.example.test/api']);
        $this->likhaOnIncepxion();
        $this->oneAddress();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
    }

    public function test_378_one_address_signed_calls_are_the_company_whose_secret_matches(): void
    {
        $ranAs = [];
        $this->mock(PageTransfers::class, function ($m) use (&$ranAs) {
            $m->shouldReceive('activate')->andReturnUsing(function () use (&$ranAs) {
                $ranAs[] = Company::current();

                return ['http' => 200, 'body' => ['ok' => true]];
            });
        });
        $call = function (string $id, string $secret) {
            $raw = '{}';
            $ts = time();

            return $this->call('POST', 'https://incepxion.pro/api/gateway/site/pages/' . $id . '/activate', [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_TRANSFER' => '77',
                'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $secret)], $raw);
        };

        $this->assertNull(Company::ofRequestHost(\Illuminate\Http\Request::create('https://incepxion.pro/x')), 'one address: no company by host');
        $call('1001', self::$likhaSecret)->assertOk();
        $call('2001', self::INCEPXION_SECRET)->assertOk();
        $call('2001', self::$likhaSecret)->assertStatus(404);
        $call('1001', self::INCEPXION_SECRET)->assertStatus(404);

        $this->assertSame(['likha', 'incepxion'], $ranAs);
    }

    public function test_378_one_address_callbacks_are_built_at_incepxion_pro_and_routed_by_page_id(): void
    {
        $this->assertSame(self::EVENTS, Gateways::eventsUrl('forbeast', 'Shop L'));
        $this->assertSame(self::EVENTS . '/incepxionbot', Gateways::eventsUrl('incepxionbot', 'Shop L'));
        $this->assertSame(self::EVENTS, Gateways::eventsUrl('forbeast', 'Shop I'));
        $this->assertSame('https://incepxion.pro/api/botcake/chat', app(\App\Services\BotcakeChatBlock::class)->block('k', 'Shop L')['cards'][0]['config']['url']);
        // Inbound events and Botcake chats find their company by the page id (HandleGatewayEvent, BotcakeChatController).
        $this->assertSame('likha', Company::ofPageId('1001'));
        $this->assertSame('incepxion', Company::ofPageId('2001'));

        // The nightly re-test of a Likha page whose webhook is at incepxion.pro: ours.
        app(PageSettings::class)->set('Shop L', 'forbeast', 'token', 'fbp_tok_l', true);
        Http::fake([self::GW . '/v1/pages/1001' => Http::response(['id' => '1001', 'name' => 'Shop L', 'connected' => true, 'webhook' => ['url' => self::EVENTS], 'can_send' => true])]);
        $this->assertSame('ok', Company::runAs('likha', fn () => app(ForbeastPageSetup::class)->retest('Shop L')));
    }

    public function test_378_one_address_keeps_one_key_per_company(): void
    {
        // Company::host() is the company key of fee rates and cache keys: never the same for two companies.
        $this->assertSame('incepxion.pro', Company::host('incepxion'));
        $this->assertSame('likha', Company::host('likha'));
        $this->assertSame('incepxion', Company::ofHost('incepxion.pro'));
        $this->assertSame('likha', Company::ofHost(Company::host('likha')));
        $this->assertSame('likha', Company::as('likha', fn () => \App\Models\FeeSetting::scopeOf(Company::host())));
        $this->assertSame('incepxion', \App\Models\FeeSetting::scopeOf(Company::host()));
        // The read API's site is the server's own company.
        $this->assertSame('incepxion', SiteIdentity::current());
        // Old links written with likhaaitech.com still open here (checklist text).
        $this->assertContains('likhaaitech.com', Company::siteHosts());
        $this->assertStringContainsString('href="/daily-output"', (string) \App\Support\ChecklistText::render('Open likhaaitech.com/daily-output'));
    }
}

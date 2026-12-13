<?php

namespace Tests\Feature\Company\S378;

use App\Http\Controllers\ChatblastChatController;
use App\Models\AppSetting;
use App\Services\BotcakeChatBlock;
use App\Services\BotcakeClient;
use App\Services\Chatbot\ChatbotConnections;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\Gateways;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378 item 2: a page's callback URLs (the gateway events webhook, the Botcake chat block) are built from the address
 * of the page's company, and the checks that ask "is this webhook / block ours" compare with that address. Incepxion is
 * the server's company (APP_URL https://incepxion.pro); Shop L (1001) is Likha's (https://likhaaitech.com), Shop I
 * (2001) Incepxion's.
 */
class CallbackUrlSecondCompanyTest extends ChatblastTestCase
{
    use SecondCompany;

    private const GW = 'https://gw.example.test/api';
    private const LIKHA_EVENTS = 'https://likhaaitech.com/api/gateway/events';
    private const INCEPXION_EVENTS = 'https://incepxion.pro/api/gateway/events';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.gateway.url' => self::GW, 'services.gateway.key' => '', 'services.incepxionbot.url' => 'https://ixb.example.test/api']);
        $this->likhaOnIncepxion();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->tagPage('Shop L', 'likha');
        $this->tagPage('Shop I', 'incepxion');
        foreach (['Shop L', 'Shop I'] as $p) app(PageSettings::class)->set($p, 'forbeast', 'token', 'fbp_tok_' . strtolower(substr($p, -1)), true);
    }

    /** The gateway's GET /v1/pages/{id} answers with the webhook it has for the page. */
    private function gatewayHas(string $pageId, ?string $webhook): void
    {
        Http::fake([
            self::GW . '/v1/pages/' . $pageId => Http::response(['id' => $pageId, 'name' => $pageId === '1001' ? 'Shop L' : 'Shop I', 'connected' => true,
                'webhook' => $webhook === null ? null : ['url' => $webhook], 'can_send' => true]),
            self::GW . '/v1/pages/' . $pageId . '/webhook' => Http::response(['ok' => true]),
        ]);
    }

    public function test_378_2_the_events_url_is_the_pages_company_address(): void
    {
        $this->assertSame(self::LIKHA_EVENTS, Gateways::eventsUrl('forbeast', 'Shop L'));
        $this->assertSame(self::LIKHA_EVENTS . '/incepxionbot', Gateways::eventsUrl('incepxionbot', 'Shop L'));
        $this->assertSame(self::INCEPXION_EVENTS, Gateways::eventsUrl('forbeast', 'Shop I'));
        $this->assertSame(self::INCEPXION_EVENTS, Gateways::eventsUrl('forbeast'), 'no page: the current company (the server\'s)');
    }

    public function test_378_2_the_nightly_retest_of_a_likha_page_accepts_its_own_webhook(): void
    {
        $this->gatewayHas('1001', self::LIKHA_EVENTS);

        $this->assertSame('ok', Company::runAs('likha', fn () => app(ForbeastPageSetup::class)->retest('Shop L')));
        $this->assertStringStartsWith('ok', (string) app(PageSettings::class)->get('Shop L', 'forbeast', 'token_status'));
    }

    public function test_378_2_a_likha_page_whose_webhook_points_at_the_server_address_is_not_ours(): void
    {
        $this->gatewayHas('1001', self::INCEPXION_EVENTS);

        $this->assertSame('error', app(ForbeastPageSetup::class)->retest('Shop L'));
        $this->assertStringContainsString('Webhook points to incepxion.pro', (string) app(PageSettings::class)->get('Shop L', 'forbeast', 'token_status'));
    }

    public function test_378_2_the_default_companys_page_is_checked_as_before(): void
    {
        $this->gatewayHas('2001', self::INCEPXION_EVENTS);

        $this->assertSame('ok', app(ForbeastPageSetup::class)->retest('Shop I'));
    }

    public function test_378_2_connect_writes_the_likha_address_as_the_webhook(): void
    {
        $this->gatewayHas('1001', null);

        $this->assertSame('ok', app(ForbeastPageSetup::class)->connect('Shop L')['status']);

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && $r->url() === self::GW . '/v1/pages/1001/webhook' && $r['url'] === self::LIKHA_EVENTS);
    }

    public function test_378_2_saving_a_likha_token_whose_webhook_is_already_likhas_asks_nothing(): void
    {
        $this->gatewayHas('1001', self::LIKHA_EVENTS);

        $res = app(ChatbotConnections::class)->saveForbeast('Shop L', '1001', 'fbp_new_token_l', false, null);

        $this->assertSame(200, $res['http'], json_encode($res['body']));
        $this->assertSame('ok', $res['body']['status']);
    }

    public function test_378_2_the_botcake_chat_block_points_at_the_pages_company(): void
    {
        $block = app(BotcakeChatBlock::class);
        $this->assertSame('https://likhaaitech.com/api/botcake/chat', $block->block('k', 'Shop L')['cards'][0]['config']['url']);
        $this->assertSame('https://incepxion.pro/api/botcake/chat', $block->block('k', 'Shop I')['cards'][0]['config']['url']);
    }

    public function test_378_2_the_botcake_ours_check_reads_the_likha_block_as_ours(): void
    {
        $card = fn (string $url) => ['name' => 'Default reply', 'blocks' => [['key' => 'chat_to_site', 'cards' => [['plugin_id' => 'json_api',
            'config' => ['method' => 'post', 'url' => $url], 'headers' => [['key' => 'X-Chat-Key', 'value' => 'key-l']]]]]]];
        $content = $card('https://likhaaitech.com/api/botcake/chat');
        Http::fake(['botcake.io/*/pages/1001/default_reply/content' => function () use (&$content) { return Http::response($content); }]);
        $c = app(ChatbotConnections::class);

        $this->assertSame('ours', $c->blockState(app(BotcakeClient::class), '1001', self::TOKEN, 'key-l', 'Shop L'));
        $this->assertNull($c->guard('1001', self::TOKEN, 'key-l', false, 'Shop L'), 'no "another site" question for its own block');

        $content = $card('https://incepxion.pro/api/botcake/chat');
        $this->assertSame('incepxion.pro', $c->blockState(app(BotcakeClient::class), '1001', self::TOKEN, 'key-l', 'Shop L'));
    }

    public function test_378_2_the_chat_screen_shows_the_signed_in_companys_address(): void
    {
        $user = $this->user();
        AppSetting::set(Company::USER_PREFIX . $user->id, 'likha');
        Company::flush();
        $this->actingAs($user);

        $setup = (fn () => $this->setup())->call(app(ChatblastChatController::class));

        $this->assertSame('https://likhaaitech.com/api/botcake/chat', $setup['url']);
    }
}

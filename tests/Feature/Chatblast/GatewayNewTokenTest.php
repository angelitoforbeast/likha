<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\PageSettings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spec 354: a page whose gateway token is missing (or failing) gets a new one from incepxionbot with one button.
 * - S-354.1: adopt with mode "token" writes only the gateway token and connects (signed, as every adopt).
 * - S-354.2: the CEO's "Get a new token from incepxionbot" asks Forbeast (POST /v1/site/pages/{id}/token {actor}).
 * - S-354.3: "Add the Forbeast token first" names the button.
 * Forbeast is faked (HTTP) and ForbeastPageSetup::connect is a fake that records the page.
 */
class GatewayNewTokenTest extends ChatblastTestCase
{
    private const SECRET = 'site-secret-for-tests-z9x8c7v6';
    private const IXB_SECRET = 'ixb-site-secret-for-tests-q1w2e3';
    private const API = 'https://forbeast.example.test/api/v1/site';
    private const NEW_TOKEN = 'fbp_new_token_from_incepxionbot_7h8j9k';
    private const OLD_TOKEN = 'fbp_old_token_that_was_lost_1a2b3c';
    private const BUTTON = 'Get a new token from incepxionbot';

    /** @var array<int, string> the pages the fake connect connected (gateway:page) */
    private array $connected = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ]]);
        config(['services.gateway.url' => 'https://forbeast.example.test/api', 'services.forbeast_site.key' => 'fbs_test_key',
            'services.forbeast_site.secret' => self::SECRET, 'app.url' => 'https://likhaaitech.com']);
        $connected = &$this->connected;
        $this->app->instance(ForbeastPageSetup::class, new class(app(PageSettings::class), $connected) extends ForbeastPageSetup {
            public function __construct(PageSettings $s, private array &$calls)
            {
                parent::__construct($s);
            }

            public function connect(string $page, ?int $userId = null): array
            {
                $this->calls[] = $this->gateway() . ':' . $page;

                return ['status' => 'ok', 'name' => $page, 'error' => null, 'written' => []];
            }
        });
        $this->page('Page Uno', '1001');
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function signed(array $body, string $metaPageId = '1001', string $secret = self::SECRET)
    {
        $raw = json_encode($body);
        $ts = time();
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts, 'HTTP_X_GATEWAY_TRANSFER' => '88',
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $secret)];

        return $this->call('POST', '/api/gateway/site/pages/' . $metaPageId . '/adopt', [], [], [], $server, $raw);
    }

    private function tokenAdopt(string $metaPageId = '1001', string $secret = self::SECRET)
    {
        return $this->signed(['name' => 'Name In Meta', 'token' => self::NEW_TOKEN, 'mode' => 'token'], $metaPageId, $secret);
    }

    /** The ids of every active row except the gateway tokens (the only rows a token adopt may write). */
    private function otherRows(): array
    {
        return PageSetting::where('active', true)->where(fn ($q) => $q->where('key', '!=', 'token')->orWhere('provider', 'botcake'))->orderBy('id')->pluck('id')->all();
    }

    private function navLink(string $url, array $roles): void
    {
        if (!Schema::hasTable('nav_links')) {
            Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        }
        $id = DB::table('nav_links')->insertGetId(['key' => 'chatblast', 'label' => 'Chatblast', 'route_url' => $url, 'icon' => 'fa-solid fa-link',
            'active_pattern' => 'chatblast*', 'is_active' => true, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($roles as $role) DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => $role, 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---- S-354.1: adopt with mode token ----

    public function test_S_354_1_a_token_adopt_writes_only_the_gateway_token_and_connects(): void
    {
        $s = $this->settings();
        $s->set('Page Uno', 'chatbot', 'provider', 'gateway', false, null, true);
        $s->set('Page Uno', 'chatbot', 'active', '1', false, null, true);
        $s->set('Page Uno', 'chatbot', 'gateway', 'forbeast', false, null, true);
        $s->set('Page Uno', 'transfer', 'adopted', '12', false, null, true);
        $s->set('Page Uno', 'transfer', 'hold', '13', false, null, true);
        $s->set('Page Uno', 'forbeast', 'token', self::OLD_TOKEN, true);
        $others = $this->otherRows();
        $count = PageSetting::count();

        $res = $this->tokenAdopt()->assertOk()->assertJson(['ok' => true, 'page' => 'Page Uno', 'bot' => 'on']);

        $this->assertStringNotContainsString(self::NEW_TOKEN, $res->getContent());
        $this->assertSame(self::NEW_TOKEN, $s->get('Page Uno', 'forbeast', 'token'));
        $row = PageSetting::where('page_name', 'Page Uno')->where('provider', 'forbeast')->where('key', 'token')->where('active', true)->first();
        $this->assertTrue((bool) $row->is_secret);
        $this->assertSame('new token from incepxionbot', $row->source);
        $this->assertSame($others, $this->otherRows(), 'provider, active, page_id, gateway, hold and adopted rows are untouched');
        $this->assertSame($count + 1, PageSetting::count(), 'one new row: the token');
        $this->assertSame(['gateway', '1', 'forbeast', '1001'], [$s->get('Page Uno', 'chatbot', 'provider'), $s->get('Page Uno', 'chatbot', 'active'),
            $s->get('Page Uno', 'chatbot', 'gateway'), $s->get('Page Uno', 'botcake', 'page_id')]);
        $this->assertSame(0, PageSetting::where('page_name', 'Name In Meta')->count(), 'the page keeps its own name');
        $this->assertSame(['forbeast:Page Uno'], $this->connected);
    }

    public function test_S_354_1_an_unknown_page_is_404_and_no_page_is_created(): void
    {
        $count = PageSetting::count();

        $this->tokenAdopt('9009')->assertStatus(404)->assertJson(['error' => 'unknown_page']);

        $this->assertSame($count, PageSetting::count());
        $this->assertSame(0, PageSetting::where('page_name', 'Name In Meta')->count());
        $this->assertSame([], $this->connected);
    }

    public function test_S_354_1_a_token_adopt_with_a_bad_signature_is_refused_and_nothing_is_saved(): void
    {
        $count = PageSetting::count();

        $this->tokenAdopt('1001', 'wrong-secret')->assertStatus(401)->assertJson(['error' => 'bad_signature']);

        $this->assertSame($count, PageSetting::count());
        $this->assertNull($this->settings()->get('Page Uno', 'forbeast', 'token'));
        $this->assertSame([], $this->connected);
    }

    public function test_S_354_1_a_page_on_botcake_gets_the_token_and_stays_on_botcake(): void
    {
        $s = $this->settings();
        $s->set('Page Uno', 'chatbot', 'provider', 'botcake', false, null, true);

        $this->tokenAdopt()->assertOk();

        $this->assertSame('botcake', $s->get('Page Uno', 'chatbot', 'provider'));
        $this->assertNull($s->get('Page Uno', 'chatbot', 'gateway'));
        $this->assertSame(self::NEW_TOKEN, $s->get('Page Uno', 'forbeast', 'token'));
        $this->assertSame(['forbeast:Page Uno'], $this->connected);
    }

    public function test_S_354_1_a_token_signed_by_incepxionbot_is_written_to_the_incepxionbot_token(): void
    {
        config(['services.incepxionbot.url' => 'https://incepxionbot.example.test/api', 'services.incepxionbot.site_key' => 'ixb_site_key',
            'services.incepxionbot.site_secret' => self::IXB_SECRET]);

        $this->tokenAdopt('1001', self::IXB_SECRET)->assertOk();

        $this->assertSame(self::NEW_TOKEN, $this->settings()->get('Page Uno', 'incepxionbot', 'token'));
        $this->assertNull($this->settings()->get('Page Uno', 'forbeast', 'token'));
        $this->assertNull($this->settings()->get('Page Uno', 'chatbot', 'gateway'), 'the active gateway is not changed');
        $this->assertSame(['incepxionbot:Page Uno'], $this->connected);
    }

    public function test_A_354_1_a_retried_token_adopt_with_the_same_token_changes_nothing_more(): void
    {
        $s = $this->settings();
        $this->tokenAdopt()->assertOk();
        // The page works on the new token (the real connect writes this; the fake does not).
        $s->set('Page Uno', 'forbeast', 'token_status', 'ok · Forbeast connected (Page Uno)', false, null, true);
        $count = PageSetting::count();

        // Forbeast's SiteCall retries up to 3 times with the same token.
        $this->tokenAdopt()->assertOk()->assertJson(['ok' => true, 'page' => 'Page Uno']);
        $this->tokenAdopt()->assertOk();

        $this->assertSame($count, PageSetting::count(), 'no new row');
        $this->assertSame(1, PageSetting::where('page_name', 'Page Uno')->where('provider', 'forbeast')->where('key', 'token')->count());
        $this->assertSame(['forbeast:Page Uno'], $this->connected, 'a working page is not connected again (a new webhook secret)');

        // The same token on a page whose last test failed: connected again, still no new token row.
        $s->set('Page Uno', 'forbeast', 'token_status', 'error · no answer', false, null, true);
        $this->tokenAdopt()->assertOk();
        $this->assertSame(['forbeast:Page Uno', 'forbeast:Page Uno'], $this->connected);
        $this->assertSame(1, PageSetting::where('page_name', 'Page Uno')->where('provider', 'forbeast')->where('key', 'token')->count());
    }

    public function test_A_354_1_a_token_record_in_the_forbeast_history_is_shown_as_a_new_token_and_never_as_a_move(): void
    {
        Http::fake([
            self::API . '/pages' => Http::response(['site' => 'likha', 'pages' => [
                ['meta_page_id' => '1001', 'name' => 'Page Uno', 'picture_url' => null, 'owner' => 'likha', 'connected_at' => '2026-10-01T00:00:00Z', 'pending' => [
                    ['id' => 61, 'direction' => 'token', 'from' => null, 'to' => 'likha', 'requested_by' => 'CEO User', 'requested_at' => '2026-12-05T01:00:00Z'],
                ]],
                ['meta_page_id' => '3003', 'name' => 'Page Tres', 'picture_url' => null, 'owner' => null, 'connected_at' => '2026-10-03T00:00:00Z', 'pending' => []],
            ]]),
            self::API . '/transfers?page=1001' => Http::response(['transfers' => [
                ['id' => 61, 'direction' => 'token', 'from' => null, 'to' => 'likha', 'status' => 'done', 'requested_by' => 'CEO User',
                    'requested_at' => '2026-12-05T01:00:00Z', 'steps' => [['step' => 'switch', 'status' => 'ok', 'actor' => 'CEO User', 'at' => '2026-12-05T01:00:05Z']]],
                ['id' => 40, 'direction' => 'pull', 'from' => 'incepxion', 'to' => 'likha', 'status' => 'done', 'requested_by' => 'Ana Reyes',
                    'requested_at' => '2026-11-20T01:00:00Z', 'steps' => []],
            ]]),
            // A take of Page Tres is running (#50); Forbeast's history of that page holds only a failed token record with the same id.
            self::API . '/transfers?page=3003' => Http::response(['transfers' => [
                ['id' => 50, 'direction' => 'token', 'from' => null, 'to' => 'likha', 'status' => 'failed', 'requested_by' => 'CEO User', 'requested_at' => '2026-12-05T01:00:00Z'],
            ]]),
        ]);
        $this->actingAs($this->user());

        $html = $this->get('/chatbot/owners?history=1001')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~#61 · New token from incepxionbot → Likha · done~', $html);
        $this->assertMatchesRegularExpression('~#40 · pull Incepxion → Likha · done~', $html, 'moves are shown as before');
        $this->assertStringNotContainsString('token  →', $html);
        $this->assertStringNotContainsString('asks to move it', $html, 'a token record is never a request to answer');
        $this->assertStringNotContainsString('data-target="61"', $html, 'no accept, decline or cancel for it');

        \Illuminate\Support\Facades\Cache::put('chatbot-owners:busy:3003', ['action' => 'take', 'transfer' => '50'], now()->addMinutes(2));
        $html = $this->get('/chatbot/owners')->assertOk()->getContent();
        $this->assertStringContainsString('data-claiming="50"', $html, 'the take is still claiming');
        $this->assertStringNotContainsString('data-claim-error', $html, 'the failed token record is not the take');
    }

    public function test_S_354_4_the_mode_is_take_transfer_or_token(): void
    {
        $this->signed(['name' => 'Page Uno', 'token' => 'fbp_x', 'mode' => 'steal'])->assertStatus(422)
            ->assertJsonPath('errors.mode', 'The mode is take, transfer or token.');
        $this->assertSame([], $this->connected);
    }

    // ---- S-354.2: the button ----

    public function test_S_354_2_a_ceo_asks_forbeast_for_a_new_token_for_the_page_with_the_user_name_as_actor(): void
    {
        Http::fake([self::API . '/pages/1001/token' => Http::response(['ok' => true], 202)]);
        $this->actingAs($this->user());
        $count = PageSetting::count();

        $res = $this->postJson('/chatbot/new-token', ['page_name' => 'Page Uno'])->assertStatus(202)->assertJson(['status' => 'requested']);

        $this->assertStringStartsWith('Requested', $res->json('message'));
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API . '/pages/1001/token'
            && $r->hasHeader('Authorization', 'Bearer fbs_test_key') && $r->data() === ['actor' => 'CEO User']);
        $this->assertSame($count, PageSetting::count(), 'asking writes nothing here; the token comes through adopt');
    }

    public function test_S_354_2_the_button_is_in_the_forbeast_panel_for_the_ceo_only(): void
    {
        Http::fake();
        $this->actingAs($this->user());
        $html = $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<form class="conn-card[^"]*" data-provider="forbeast".*?</form>~s', $html, $card));
        $this->assertMatchesRegularExpression('~class="conn-new-token[^"]*"[^>]*hidden[^>]*>' . preg_quote(self::BUTTON, '~') . '</button>~', $card[0]);
        $this->assertStringContainsString('data-new-token-url="' . route('chatbot.new-token') . '"', $html);
        $this->assertSame(1, substr_count($html, 'class="conn-new-token'), 'one button, in the Forbeast panel');

        $this->navLink('/chatblast', ['Marketing']);
        $this->actingAs($this->user('Marketing', 'mkt@example.test'));
        $html = $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::BUTTON . '</button>', $html);
        $this->assertStringNotContainsString('data-new-token-url', $html);
        $this->postJson('/chatbot/new-token', ['page_name' => 'Page Uno'])->assertForbidden();
        Http::assertNothingSent();
    }

    public static function refusals(): array
    {
        return [
            '404 unknown_page' => [404, ['error' => 'unknown_page', 'message' => 'Forbeast has no connected page with that id.'],
                'Forbeast does not have this page for this site, so no token was sent. (HTTP 404)'],
            '409 not_owner' => [409, ['error' => 'not_owner', 'message' => 'This site does not own this page.'],
                'This site is not the owner of this page in Forbeast, so no token was sent. Take or move the page to this site first (Owners). (HTTP 409)'],
            '409 moving' => [409, ['error' => 'moving', 'message' => 'This page is being moved right now. Try again when the move is finished.'],
                'This page is being moved, or is already getting a new token, right now, so no new token was asked for. Try again in a minute. (HTTP 409)'],
            '409 moving, a token on its way' => [409, ['error' => 'moving', 'message' => 'This page is getting a new token right now. Try again in a minute.'],
                'This page is being moved, or is already getting a new token, right now, so no new token was asked for. Try again in a minute. (HTTP 409)'],
            '422 invalid_request' => [422, ['error' => 'invalid_request', 'message' => 'The actor is required.'],
                'Forbeast did not accept the request. Reload the page and try again. (HTTP 422)'],
            '409 not_connected' => [409, ['error' => 'not_connected', 'message' => 'Reconnect the page first.'],
                'This page is not connected to Meta in Forbeast, so no token was sent. Reconnect the page in Forbeast first, then try again. (HTTP 409)'],
            '429 rate' => [429, ['error' => 'too_many_requests', 'message' => 'Too many requests.'],
                'Too many new token requests for this page: Forbeast allows 3 an hour. Wait, then try again. (HTTP 429)'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_S_354_2_each_forbeast_refusal_is_shown_in_plain_words(int $status, array $body, string $shown): void
    {
        Http::fake([self::API . '/pages/1001/token' => Http::response($body, $status)]);
        $this->actingAs($this->user());

        $this->postJson('/chatbot/new-token', ['page_name' => 'Page Uno'])->assertStatus(422)->assertExactJson(['error' => $shown]);
    }

    /** The helpers of the button (new-token, from the rendered page) in Node. */
    private function helpers(string $js): mixed
    {
        Http::fake();
        $this->actingAs($this->user());
        $html = $this->get('/chatbot/pages/table')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~// new-token:start(.*?)// new-token:end~s', $html, $m), 'the helpers are on the page');
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $base = tempnam(sys_get_temp_dir(), 'ntk');
        $file = $base . '.mjs';
        file_put_contents($file, $m[1] . "\nconsole.log(JSON.stringify(" . $js . '));');
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        @unlink($base);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true);
    }

    public function test_S_354_2_the_button_shows_when_the_token_is_missing_or_the_last_test_failed_and_the_test_shows_when_the_token_arrives(): void
    {
        $out = $this->helpers('{
            shown: [newTokenShown({token: null, status: null}), newTokenShown({token: "••••a1b2", status: "invalid · token expired"}),
                newTokenShown({token: "••••a1b2", status: "error · no answer"}), newTokenShown({token: "••••a1b2", status: "ok · Forbeast connected (Page Uno)"}),
                newTokenShown({token: "••••a1b2", status: null})],
            arrived: [newTokenArrived({token: null, status: null, tested_at: null}, {token: "••••9k8j", status: "ok · Forbeast connected (Page Uno)", tested_at: "2026-12-05 10:00"}),
                newTokenArrived({token: "••••a1b2", status: "invalid · x", tested_at: "2026-12-05 09:00"}, {token: "••••a1b2", status: "invalid · x", tested_at: "2026-12-05 09:00"})],
            ok: newTokenResult({token: "••••9k8j", status: "ok · Forbeast connected (Page Uno)"}),
            bad: newTokenResult({token: "••••9k8j", status: "invalid · Invalid page token."}),
            late: NEW_TOKEN_LATE
        }');

        $this->assertSame([true, true, true, false, false], $out['shown']);
        $this->assertSame([true, false], $out['arrived']);
        $this->assertSame(['New token arrived. Test: ok · Forbeast connected (Page Uno)', true], $out['ok']);
        $this->assertSame(['New token arrived. Test: invalid · Invalid page token.', false], $out['bad']);
        $this->assertStringContainsString('no new token yet', $out['late']);
    }

    public function test_S_354_2_no_token_reaches_the_page_or_the_answers(): void
    {
        Http::fake([self::API . '/pages/1001/token' => Http::response(['ok' => true], 202)]);
        $this->tokenAdopt()->assertOk();
        $this->actingAs($this->user());

        $bodies = [$this->postJson('/chatbot/new-token', ['page_name' => 'Page Uno'])->getContent(), $this->get('/chatbot/pages/table')->getContent(),
            $this->getJson('/chatbot/connections?page_name=Page%20Uno')->getContent(), $this->getJson('/chatbot/changes?page=Page%20Uno')->assertOk()->getContent()];
        foreach ($bodies as $body) $this->assertStringNotContainsString(self::NEW_TOKEN, $body);
    }

    // ---- S-354.3: the move message ----

    public function test_S_354_3_add_the_forbeast_token_first_names_the_button(): void
    {
        Http::fake();
        $this->actingAs($this->user());
        $hint = 'A CEO can get one with "' . self::BUTTON . '" in the page\'s Connections.';

        $this->postJson('/chatbot/provider', ['page_name' => 'Page Uno', 'provider' => 'gateway'])->assertStatus(422)
            ->assertExactJson(['error' => 'Add the Forbeast token first: Page Uno. ' . $hint]);
        $this->assertSame('botcake', \App\Services\Chatbot\ChatbotProvider::name('Page Uno'), 'nothing moves');
        $this->get('/chatbot/pages/table')->assertOk()->assertSee('data-new-token-hint="' . e($hint) . '"', false);
    }
}

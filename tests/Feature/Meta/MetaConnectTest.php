<?php

namespace Tests\Feature\Meta;

use App\Models\PageSetting;
use App\Models\User;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Company\ActiveCompanies;
use Tests\Unit\Meta\MetaPortedTest;

/**
 * Spec 454 part D: connecting pages to the server's Meta app (S-02), reconnect and Meta's deauthorize callback (S-11),
 * the data-deletion callback (S-12) and two companies on one server (S-13). Fake Graph only.
 */
class MetaConnectTest extends MetaTestCase
{
    private const USER_TOKEN = 'EAAUserLongLivedTest0987654321';
    private const FB_USER = '7700000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php']]);
        $this->metaApp();
        config(['services.meta_app.login_config_id' => '555000111']);
        \App\Services\Meta\MetaApp::forget();
    }

    /** @param list<array{id: string, name: string, tasks?: list<string>}> $pages */
    private function fakeLogin(array $pages, array $subscribe = ['success' => true], int $subscribeStatus = 200): void
    {
        Http::fake(function (Request $r) use ($pages, $subscribe, $subscribeStatus) {
            $u = $r->url();
            if (str_contains($u, 'oauth/access_token')) return Http::response(['access_token' => self::USER_TOKEN, 'token_type' => 'bearer']);
            if (str_contains($u, '/me/accounts')) return Http::response(['data' => array_map(fn ($p) => [
                'id' => $p['id'], 'name' => $p['name'], 'access_token' => 'EAAPage' . $p['id'] . 'Token', 'tasks' => $p['tasks'] ?? ['MANAGE', 'MESSAGING']], $pages)]);
            if (str_contains($u, '/me?') || str_ends_with($u, '/me')) return Http::response(['id' => self::FB_USER, 'name' => 'Ana Owner']);
            if (str_contains($u, '/subscribed_apps')) return Http::response($subscribe, $subscribeStatus);

            return Http::response(['error' => ['message' => 'unexpected', 'code' => 1]], 500);
        });
    }

    private function signIn(?User $user = null): User
    {
        $user ??= $this->user('CEO');
        $this->actingAs($user);
        $start = $this->get('/meta/pages/connect');
        $start->assertRedirect();
        parse_str((string) parse_url($start->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->get('/meta/pages/callback?' . http_build_query(['code' => 'code-from-dialog', 'state' => $q['state']]))->assertRedirect('/meta/pages');

        return $user;
    }

    private function activeRow(string $page, string $provider, string $key): ?PageSetting
    {
        return app(PageSettings::class)->pageQuery($page)->where('provider', $provider)->where('key', $key)->where('active', true)->first();
    }

    public function test_S_454_02_1_only_the_owner_and_ceos_reach_meta_pages(): void
    {
        $this->get('/meta/pages')->assertRedirect();
        $this->actingAs($this->user('Encoder', 'enc@example.test'))->get('/meta/pages')->assertForbidden();
        $this->actingAs($this->user('Encoder', 'enc2@example.test'))->get('/meta/pages/connect')->assertForbidden();
        $this->actingAs($this->user('CEO'))->get('/meta/pages')->assertOk()->assertSee('Connect pages');
    }

    public function test_S_454_02_2_connect_signs_in_with_the_login_configuration_and_a_state(): void
    {
        $r = $this->actingAs($this->user('CEO'))->get('/meta/pages/connect');
        $url = (string) $r->headers->get('Location');
        $this->assertStringStartsWith('https://www.facebook.com/v26.0/dialog/oauth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame([self::APP_ID, '555000111', 'code'], [$q['client_id'], $q['config_id'], $q['response_type']]);
        $this->assertSame(url('/meta/pages/callback'), $q['redirect_uri']);
        $this->assertSame(40, strlen($q['state']));
        $this->assertStringNotContainsString(self::SECRET, $url);

        // A callback without the session's state is refused, and nothing is asked of Meta.
        Http::fake();
        $this->get('/meta/pages/callback?code=x&state=forged')->assertRedirect('/meta/pages')->assertSessionHas('error');
        // Cancelled in the Facebook dialog (no code): a clear message, nothing stored.
        parse_str((string) parse_url((string) $this->get('/meta/pages/connect')->headers->get('Location'), PHP_URL_QUERY), $q2);
        $this->get('/meta/pages/callback?' . http_build_query(['error' => 'access_denied', 'state' => $q2['state']]))
            ->assertSessionHas('error', 'Facebook sign-in was cancelled.');
        Http::assertNothingSent();
        $this->assertSame(0, PageSetting::count());
    }

    public function test_S_454_02_3_connecting_subscribes_the_app_and_writes_the_page_rows(): void
    {
        $this->fakeLogin([['id' => '1001', 'name' => 'Page Uno'], ['id' => '1002', 'name' => 'Page Dos', 'tasks' => ['MODERATE', 'MESSAGING']]]);
        $user = $this->signIn();
        $this->get('/meta/pages')->assertOk()->assertSee('Pick the pages to connect')->assertSee('Page Uno')
            ->assertSee('you need full control of this page')->assertDontSee('EAAPage1001Token');

        $this->post('/meta/pages/connect', ['pages' => ['1001', '1002']])->assertRedirect('/meta/pages');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with(strtok($r->url(), '?'), '/1001/subscribed_apps')
            && $r['subscribed_fields'] === 'messages,messaging_postbacks,messaging_optins,messaging_referrals,message_echoes,message_deliveries,message_reads,feed');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '1002/subscribed_apps'));
        $s = app(PageSettings::class);
        $this->assertSame(['1001', '1001', 'EAAPage1001Token', 'ok', (string) $user->id, self::FB_USER, 'meta'], [
            $s->get('Page Uno', 'botcake', 'page_id'), $s->get('Page Uno', 'meta', 'page_id'), $s->get('Page Uno', 'meta', 'token'),
            $s->get('Page Uno', 'meta', 'token_status'), $s->get('Page Uno', 'meta', 'connected_by'), $s->get('Page Uno', 'meta', 'fb_user'),
            ChatbotProvider::name('Page Uno')]);
        $token = $this->activeRow('Page Uno', 'meta', 'token');
        $this->assertTrue((bool) $token->is_secret);
        $this->assertStringNotContainsString('EAAPage1001Token', (string) DB::table('page_settings')->where('id', $token->id)->value('value'));
        $this->assertSame('meta-connect', $this->activeRow('Page Uno', 'botcake', 'page_id')->source);
        $this->assertNull($s->get('Page Dos', 'meta', 'page_id'));
        $results = session('results');
        $this->assertTrue($results[0]['ok']);
        $this->assertSame([false, 'You need full control of this page on Facebook to connect it.'], [$results[1]['ok'], $results[1]['message']]);
        $this->get('/meta/pages')->assertSee('Connected')->assertDontSee('Pick the pages to connect');
        // The sign-in's page tokens are gone once used: posting again is refused.
        $this->post('/meta/pages/connect', ['pages' => ['1001']])->assertSessionHas('error');
    }

    public function test_S_454_02_4_a_refused_subscription_writes_nothing(): void
    {
        $this->fakeLogin([['id' => '1001', 'name' => 'Page Uno']], ['error' => ['message' => '(#200) Permissions error', 'code' => 200]], 400);
        $this->signIn();
        $this->post('/meta/pages/connect', ['pages' => ['1001']]);

        $this->assertSame(0, PageSetting::where('page_name', 'Page Uno')->count());
        $this->assertFalse(session('results')[0]['ok']);
        $this->assertStringContainsString('Meta did not subscribe the page to the app', session('results')[0]['message']);
    }

    public function test_S_454_02_5_disconnect_stops_the_webhooks_and_puts_the_page_back(): void
    {
        $this->metaPage();
        Http::fake([self::GRAPH . '1001/subscribed_apps*' => Http::response(['success' => true])]);
        $this->actingAs($this->user('CEO'))->post('/meta/pages/disconnect', ['page' => 'Page Uno'])->assertRedirect('/meta/pages');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '1001/subscribed_apps'));
        $s = app(PageSettings::class);
        $this->assertSame([null, null, null, 'botcake'], [$s->get('Page Uno', 'meta', 'token'), $s->get('Page Uno', 'meta', 'page_id'),
            $s->get('Page Uno', 'botcake', 'page_id'), ChatbotProvider::name('Page Uno')]);
        $this->get('/meta/pages')->assertSee('No page is connected yet.');
        $this->post('/meta/pages/disconnect', ['page' => 'Page Uno'])->assertNotFound();
    }

    public function test_S_454_02_6_a_gateway_page_connected_to_meta_goes_back_to_the_gateway_on_disconnect(): void
    {
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'botcake', 'page_id', '1001', false, null, true);
        $s->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->fakeLogin([['id' => '1001', 'name' => 'Page Uno']]);
        $this->signIn();
        $this->post('/meta/pages/connect', ['pages' => ['1001']]);
        $this->assertSame(['meta', 'gateway'], [$s->get('Page Uno', 'chatbot', 'provider'), $s->get('Page Uno', 'meta', 'previous_provider')]);
        // Reconnecting keeps the way it had before Meta.
        $this->signIn(User::first());
        $this->post('/meta/pages/connect', ['pages' => ['1001']]);
        $this->assertSame('gateway', $s->get('Page Uno', 'meta', 'previous_provider'));

        $this->post('/meta/pages/disconnect', ['page' => 'Page Uno'])->assertRedirect('/meta/pages');

        $this->assertSame(['gateway', null, '1001'], [$s->get('Page Uno', 'chatbot', 'provider'), $s->get('Page Uno', 'meta', 'previous_provider'), $s->get('Page Uno', 'botcake', 'page_id')]);
    }

    public function test_S_454_11_1_a_page_meta_refused_shows_reconnect_and_connecting_again_heals_it(): void
    {
        $this->metaPage();
        app(PageSettings::class)->set('Page Uno', 'meta', 'token_status', 'reconnect_needed', false, null, true);
        $this->actingAs($this->user('CEO'))->get('/meta/pages')->assertSee('Reconnect needed')->assertSee('Reconnect page');

        $this->fakeLogin([['id' => '1001', 'name' => 'Page Uno on Facebook']]);
        $this->signIn(User::first());
        $this->post('/meta/pages/connect', ['pages' => ['1001']]);

        $s = app(PageSettings::class);
        $this->assertSame(['ok', 'EAAPage1001Token', 'Reconnected.'], [$s->get('Page Uno', 'meta', 'token_status'), $s->get('Page Uno', 'meta', 'token'), session('results')[0]['message']]);
        $this->assertSame(0, PageSetting::where('page_name', 'Page Uno on Facebook')->count()); // the same page, not a new one
    }

    public function test_S_454_11_3_deauthorize_removes_that_persons_tokens_and_a_bad_signature_is_403(): void
    {
        $this->metaPage();
        $this->metaPage('Page Dos', '1002', 'EAAPageDos');
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'meta', 'fb_user', self::FB_USER, false, null, true);
        $s->set('Page Dos', 'meta', 'fb_user', '7700000000000002', false, null, true);
        Http::fake();

        $this->post('/api/meta/deauthorize', ['signed_request' => MetaPortedTest::signed(['user_id' => self::FB_USER, 'algorithm' => 'HMAC-SHA256'], 'wrong-secret')])->assertForbidden();
        $this->post('/api/meta/deauthorize', [])->assertForbidden();
        $this->assertSame(self::PAGE_TOKEN, $s->get('Page Uno', 'meta', 'token'));

        $this->post('/api/meta/deauthorize', ['signed_request' => MetaPortedTest::signed(['user_id' => self::FB_USER, 'algorithm' => 'HMAC-SHA256'], self::SECRET)])->assertOk();
        $this->assertSame([null, 'reconnect_needed', 'EAAPageDos', 'ok'], [$s->get('Page Uno', 'meta', 'token'), $s->get('Page Uno', 'meta', 'token_status'),
            $s->get('Page Dos', 'meta', 'token'), $s->get('Page Dos', 'meta', 'token_status')]);
        Http::assertNothingSent();

        $this->metaApp(false);
        $this->post('/api/meta/deauthorize', ['signed_request' => MetaPortedTest::signed(['user_id' => self::FB_USER, 'algorithm' => 'HMAC-SHA256'], self::SECRET)])->assertForbidden();
    }

    public function test_S_454_12_1_data_deletion_answers_meta_with_a_url_and_a_code_that_repeats(): void
    {
        $this->metaPage();
        app(PageSettings::class)->set('Page Uno', 'meta', 'fb_user', self::FB_USER, false, null, true);
        $signed = MetaPortedTest::signed(['user_id' => self::FB_USER, 'algorithm' => 'HMAC-SHA256'], self::SECRET);
        Log::spy();

        $one = $this->post('/api/meta/data-deletion', ['signed_request' => $signed])->assertOk()->json();
        $two = $this->post('/api/meta/data-deletion', ['signed_request' => $signed])->assertOk()->json();

        $this->assertSame(['url', 'confirmation_code'], array_keys($one));
        $this->assertSame($one, $two);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{20}\z/', $one['confirmation_code']);
        $this->assertSame(url('/meta/data-deletion/' . $one['confirmation_code']), $one['url']);
        $this->assertNull(app(PageSettings::class)->get('Page Uno', 'meta', 'token'));
        $this->get('/meta/data-deletion/' . $one['confirmation_code'])->assertOk()->assertSee('carried out');
        $this->get('/meta/data-deletion/0123456789abcdef0123')->assertNotFound();
        $this->get('/meta/data-deletion/not-a-code')->assertNotFound();
        $this->post('/api/meta/data-deletion', ['signed_request' => 'x.y'])->assertForbidden();
        Log::shouldNotHaveReceived('info', [\Mockery::any(), \Mockery::on(fn ($c) => str_contains(json_encode($c), self::FB_USER))]);
    }

    public function test_S_454_12_2_the_privacy_and_data_deletion_pages_are_public(): void
    {
        // Amendment 454-1: public (no sign-in) while the server has a Meta app (setUp), 404 without one.
        $this->get('/privacy')->assertOk()->assertSee('Privacy Policy');
        $this->get('/data-deletion')->assertOk()->assertSee('Data deletion');
        $this->get('/terms')->assertOk()->assertSee('Terms of Service');
        $this->metaApp(false);
        $this->get('/privacy')->assertNotFound();
        $this->get('/data-deletion')->assertNotFound();
    }

    private function twoMetaCompanies(): array
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_10_368000_seed_company_rows.php']]);
        ActiveCompanies::activate('incepxion');
        $likha = $this->user('CEO', 'ceo-l@example.test');
        $incepxion = $this->user('CEO', 'ceo-i@example.test');
        \App\Models\AppSetting::set(Company::USER_PREFIX . $incepxion->id, 'incepxion');
        Company::flush();
        Company::as('incepxion', function () {
            app(PageSettings::class)->set('Shop I', Company::PROVIDER, Company::KEY, 'incepxion', false, null, true);
            $this->metaPage('Shop I', '2002', 'EAAShopI');
        });
        app(PageSettings::class)->set('Shop L', Company::PROVIDER, Company::KEY, 'likha', false, null, true);
        $this->metaPage('Shop L', '1001', 'EAAShopL');
        Company::flush();

        return [$likha, $incepxion];
    }

    public function test_S_454_13_1_each_company_sees_and_changes_only_its_own_meta_pages(): void
    {
        [$likha, $incepxion] = $this->twoMetaCompanies();

        $this->actingAs($likha)->get('/meta/pages')->assertSee('Shop L')->assertDontSee('Shop I');
        $this->actingAs($incepxion)->get('/meta/pages')->assertSee('Shop I')->assertDontSee('Shop L');
        $this->actingAs($likha)->post('/meta/pages/disconnect', ['page' => 'Shop I'])->assertNotFound();
        $this->assertSame('EAAShopI', Company::as('incepxion', fn () => app(PageSettings::class)->get('Shop I', 'meta', 'token')));

        // Likha's CEO signs in with a Facebook account that also manages Incepxion's page: it is refused, not moved.
        $this->fakeLogin([['id' => '2002', 'name' => 'Shop I'], ['id' => '3003', 'name' => 'Shop L2']]);
        $this->signIn($likha);
        $this->get('/meta/pages')->assertSee('used by another company');
        $this->post('/meta/pages/connect', ['pages' => ['2002', '3003']]);
        $this->assertSame([false, 'This Facebook page is used by another company on this server.'], [session('results')[0]['ok'], session('results')[0]['message']]);
        $this->assertTrue(session('results')[1]['ok']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '2002/subscribed_apps'));
        $this->assertSame('likha', Company::tagOf('Shop L2'));
        $this->assertSame('EAAShopI', Company::as('incepxion', fn () => app(PageSettings::class)->get('Shop I', 'meta', 'token')));
    }

    public function test_S_454_13_3_saving_a_meta_page_id_refreshes_the_company_map_as_a_botcake_page_id_does(): void
    {
        $this->twoMetaCompanies();
        $this->assertNull(Company::tagOf('Shop I3')); // the company map is read and kept
        // A company row written past the model (no event): the kept map does not know it yet.
        DB::table('page_settings')->insert(['page_name' => 'Shop I3', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion',
            'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(Company::tagOf('Shop I3'));

        Company::as('incepxion', fn () => app(PageSettings::class)->set('Shop I3', 'meta', 'page_id', '4004', false, null, true));

        $this->assertSame('incepxion', Company::tagOf('Shop I3'));
        $this->assertContains('4004', Company::pageIds('incepxion'));
    }

    public function test_S_454_13_2_an_event_of_each_companys_page_answers_with_that_pages_own_token(): void
    {
        $this->twoMetaCompanies();
        Company::as('incepxion', fn () => $this->greeting('Shop I'));
        $this->greeting('Shop L');
        Http::fake([self::GRAPH . '*/messages*' => Http::sequence()->push(['recipient_id' => self::PSID, 'message_id' => 'm_i'])->push(['recipient_id' => self::PSID, 'message_id' => 'm_l']),
            self::GRAPH . '*' => Http::response(['first_name' => 'Ana', 'last_name' => 'Cruz'])]);

        $this->inbound(self::delivery([self::message('m_in_i', 'Hi I', [], self::PSID, '2002')], '2002'));
        $this->inbound(self::delivery([self::message('m_in_l', 'Hi L', [], self::PSID, '1001')], '1001'));

        $sends = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/messages'))->values();
        $this->assertCount(2, $sends);
        $this->assertSame(['Bearer EAAShopI', 'Bearer EAAShopL'], [$sends[0]->header('Authorization')[0], $sends[1]->header('Authorization')[0]]);
        $this->assertSame(['2002', '1001'], \App\Models\ChatbotReply::orderBy('id')->pluck('page_id')->map(fn ($v) => (string) $v)->all());
    }
}

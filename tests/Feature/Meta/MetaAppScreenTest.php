<?php

namespace Tests\Feature\Meta;

use App\Models\User;
use App\Services\Meta\MetaApp;
use App\Services\Meta\MetaAppSettings;
use App\Support\PlatformAdmins;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 454 part E (S-01): /platform/meta-app, the server's Meta app values as app_settings rows, for the platform admins
 * only (404 for everyone else, as the other platform screens: review fix 8). The secrets are encrypted, never sent back (not in the page, a redirect, the session or a log), and a field with
 * no row uses the server file (.env).
 */
class MetaAppScreenTest extends MetaTestCase
{
    private const NEW_SECRET = 'brand-new-app-secret-0a9s8d7f';
    private const NEW_VERIFY = 'brand-new-verify-token-5g4h';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
    }

    private function admin(): User
    {
        $u = $this->user('CEO', 'admin@example.test');
        DB::table('app_settings')->updateOrInsert(['key' => PlatformAdmins::KEY], ['value' => json_encode([$u->id])]);

        return $u;
    }

    public function test_S_454_01_1_only_a_platform_admin_opens_or_saves_the_meta_app(): void
    {
        $this->get('/platform/meta-app')->assertRedirect();
        $ceo = $this->user('CEO', 'ceo-only@example.test');
        $this->actingAs($ceo)->get('/platform/meta-app')->assertNotFound(); // as the other platform screens
        $this->actingAs($ceo)->post('/platform/meta-app', ['app_id' => '111222333'])->assertNotFound();
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'meta_app.%')->count());
        $this->actingAs($this->admin())->get('/platform/meta-app')->assertOk()->assertSee('App values')->assertSee('Meta app');
    }

    public function test_S_454_01_2_saved_values_win_over_the_env_and_the_secrets_are_encrypted_and_never_shown(): void
    {
        $this->metaApp(); // the env has an app
        $this->actingAs($this->admin());
        $page = $this->get('/platform/meta-app')->assertOk();
        $page->assertSee(self::APP_ID)->assertSee('From the server file (.env)')->assertDontSee(self::SECRET)->assertDontSee(self::VERIFY);
        Log::spy();

        $r = $this->post('/platform/meta-app', ['app_id' => '111222333444', 'app_secret' => self::NEW_SECRET, 'verify_token' => self::NEW_VERIFY,
            'graph_version' => 'v26.0', 'login_config_id' => '999888777']);
        $r->assertRedirect('/platform/meta-app');
        $this->assertStringNotContainsString(self::NEW_SECRET, json_encode(session()->all()));

        $app = MetaApp::current();
        $this->assertSame(['111222333444', self::NEW_SECRET, self::NEW_VERIFY, 'v26.0', '999888777'], [$app->appId, $app->secret, $app->verifyToken, $app->graphVersion, $app->loginConfigId]);
        $stored = DB::table('app_settings')->where('key', 'meta_app.app_secret')->value('value');
        $this->assertNotSame(self::NEW_SECRET, $stored);
        $this->assertSame(self::NEW_SECRET, Crypt::decryptString($stored));
        $this->assertNull(DB::table('app_settings')->where('key', 'meta_app.graph_version')->value('value')); // the same as the env: no row
        $this->get('/platform/meta-app')->assertSee('111222333444')->assertSee('Saved here')->assertDontSee(self::NEW_SECRET)->assertDontSee(self::NEW_VERIFY)
            ->assertSee('/api/meta/webhook')->assertSee('/api/meta/deauthorize')->assertSee('/api/meta/data-deletion')->assertSee('/meta/pages/callback')
            ->assertSee('/privacy')->assertSee('/terms');
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => $m === 'Meta app settings saved')->once();
        Log::shouldNotHaveReceived('info', [\Mockery::any(), \Mockery::on(fn ($c) => str_contains(json_encode($c), self::NEW_SECRET))]);

        // An empty secret keeps the one in use; "use the server file" removes the saved row.
        $this->post('/platform/meta-app', ['app_id' => '111222333444', 'app_secret' => '', 'verify_token' => '', 'forget' => ['verify_token']]);
        $this->assertSame([self::NEW_SECRET, self::VERIFY], [MetaApp::current()->secret, MetaApp::current()->verifyToken]);
    }

    public function test_S_454_01_3_a_bad_value_is_refused_without_echoing_a_secret(): void
    {
        $this->actingAs($this->admin());
        $r = $this->post('/platform/meta-app', ['app_id' => 'not-digits', 'app_secret' => 'short s3cret value!!']);
        $r->assertRedirect('/platform/meta-app')->assertSessionHas('error', 'The App ID is digits only.');
        $this->assertStringNotContainsString('short s3cret', json_encode(session()->all()));
        $this->post('/platform/meta-app', ['app_id' => '123', 'app_secret' => 'has a space'])->assertSessionHas('error', 'The App Secret is 8 to 200 characters with no spaces.');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'meta_app.%')->count());
        $this->assertFalse(MetaApp::on());
    }

    public function test_S_454_01_5_a_bots_meta_app_id_is_refused(): void
    {
        config(['services.gateway.app_ids' => 'ixb2=880011223344']);
        $this->actingAs($this->admin());
        $this->post('/platform/meta-app', ['app_id' => '1115162827653315', 'app_secret' => self::NEW_SECRET])
            ->assertSessionHas('error', "This App ID is the Meta app of Bot (Forbeast). Use the server's own Meta app.");
        $this->post('/platform/meta-app', ['app_id' => '556376998159104'])->assertSessionHas('error', "This App ID is the Meta app of Botcake. Use the server's own Meta app.");
        $this->post('/platform/meta-app', ['app_id' => '880011223344'])->assertSessionHas('error');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'meta_app.%')->count());
    }

    public function test_S_454_01_6_the_app_is_read_once_per_few_seconds_and_a_save_is_seen_at_once(): void
    {
        $this->metaApp();
        $this->assertSame(self::APP_ID, MetaApp::current()->appId);
        $reads = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\QueryExecuted::class, function () use (&$reads) { $reads++; });
        config(['services.meta_app.app_id' => '111000111']); // a read now would see this
        for ($i = 0; $i < 50; $i++) $this->assertSame(self::APP_ID, MetaApp::current()->appId);
        $this->assertSame(0, $reads);

        $this->actingAs($this->admin())->post('/platform/meta-app', ['app_id' => '222000222']);
        $this->assertSame('222000222', MetaApp::current()->appId);
    }

    public function test_S_454_01_4_an_app_saved_on_the_screen_turns_the_webhook_on(): void
    {
        $this->actingAs($this->admin())->post('/platform/meta-app', ['app_id' => self::APP_ID, 'app_secret' => self::SECRET, 'verify_token' => self::VERIFY]);
        auth()->logout();

        $this->get('/api/meta/webhook?' . http_build_query(['hub_mode' => 'subscribe', 'hub_verify_token' => self::VERIFY, 'hub_challenge' => '12345']))
            ->assertOk()->assertSeeText('12345');
        $this->webhook(self::delivery([]))->assertOk();
        $this->webhook(self::delivery([]), 'another-secret')->assertForbidden();
        MetaAppSettings::save([], ['app_secret'], 1);
        $this->webhook(self::delivery([]))->assertForbidden(); // no secret any more: fail closed
    }
}

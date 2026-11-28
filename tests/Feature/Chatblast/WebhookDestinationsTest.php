<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Services\Chatbot\WebhookDestinations;
use App\Services\Chatbot\WebhookHosts;
use App\Services\ChatblastSetupCheck;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;

/**
 * Spec 321, S-321.1 and S-321.5 at save time: the webhook destinations on /chatbot/webhooks. Rows in page_settings of the
 * reserved page "_all" (like the AI key pool), the key encrypted and shown masked, the built-in TeleSMS read-only, the URL
 * https only and never to a private, loopback or link-local address, and the CEO only.
 */
class WebhookDestinationsTest extends ChatblastTestCase
{
    private const KEY = 'whk_live_secret_0001';
    private const KEY2 = 'whk_live_secret_0002';
    private const URL = 'https://hooks.example.com/orders';

    /** @var array<string, array<int, string>> */
    private array $dns = ['hooks.example.com' => ['93.184.216.34'], 'other.example.com' => ['93.184.216.35'], 'inside.example.com' => ['10.0.0.7'],
        'localhost' => ['127.0.0.1'], 'meta.example.com' => ['169.254.169.254'], 'mixed.example.com' => ['93.184.216.34', '192.168.1.4']];

    protected function setUp(): void
    {
        parent::setUp();
        $dns = $this->dns;
        $this->app->instance(WebhookHosts::class, new class($dns) extends WebhookHosts {
            public function __construct(private array $dns)
            {
            }

            public function resolve(string $host): array
            {
                return $this->dns[strtolower($host)] ?? [];
            }
        });
        config(['services.telesms.url' => 'https://telesms.example.test', 'services.telesms.order_feed_key' => 'tsk_test_order_feed_key_0000']);
        $this->actingAs($this->user());
    }

    private function add(array $over = [])
    {
        return $this->post('/chatbot/webhooks', $over + ['name' => 'Hooks', 'url' => self::URL, 'format' => 'order_json', 'key' => self::KEY]);
    }

    private function rows(string $like)
    {
        return PageSetting::where('page_name', ChatblastSetupCheck::ALL_PAGE)->where('provider', WebhookDestinations::PROVIDER)->where('key', 'like', $like)->orderBy('id')->get();
    }

    private function only(): array
    {
        $all = app(WebhookDestinations::class)->all();
        $this->assertCount(1, $all);

        return reset($all);
    }

    public function test_s_321_1_1_the_ceo_adds_a_destination_saved_as_rows_with_the_key_encrypted_and_shown_masked(): void
    {
        $this->add()->assertRedirect('/chatbot/webhooks')->assertSessionHas('status');

        $d = $this->only();
        $this->assertSame(['Hooks', self::URL, 'order_json', '0001', self::KEY], [$d['name'], $d['url'], $d['format'], $d['last4'], $d['secret']]);
        $secret = $this->rows('%.secret')->sole();
        $this->assertTrue($secret->is_secret);
        $this->assertNotSame(self::KEY, $secret->getRawOriginal('value'));
        $this->assertSame(self::KEY, Crypt::decryptString($secret->getRawOriginal('value')));
        $this->assertStringNotContainsString(self::KEY, (string) $this->rows('%.info')->sole()->value);

        $this->get('/chatbot/webhooks')->assertOk()
            ->assertSee('Hooks')->assertSee(self::URL)->assertSee('Order JSON')->assertSee('•••• 0001')
            ->assertDontSee(self::KEY);
    }

    public function test_s_321_1_2_an_edit_with_the_key_left_blank_keeps_the_key_and_a_new_key_replaces_it_with_history(): void
    {
        $this->add();
        $id = $this->only()['id'];

        $this->post('/chatbot/webhooks/' . $id, ['name' => 'Hooks EU', 'url' => 'https://other.example.com/in', 'format' => 'telesms', 'key' => ''])->assertRedirect('/chatbot/webhooks');
        $d = $this->only();
        $this->assertSame(['Hooks EU', 'https://other.example.com/in', 'telesms', self::KEY, '0001'], [$d['name'], $d['url'], $d['format'], $d['secret'], $d['last4']]);
        $this->assertCount(1, $this->rows('%.secret'));

        $this->post('/chatbot/webhooks/' . $id, ['name' => 'Hooks EU', 'url' => 'https://other.example.com/in', 'format' => 'telesms', 'key' => self::KEY2]);
        $this->assertSame([self::KEY2, '0002'], [$this->only()['secret'], $this->only()['last4']]);
        $this->assertSame([false, true], $this->rows('%.secret')->pluck('active')->map(fn ($a) => (bool) $a)->all());
        $this->assertGreaterThanOrEqual(3, $this->rows('%.info')->count()); // history rows of each change
    }

    public function test_s_321_1_3_the_built_in_telesms_is_listed_read_only_from_the_server_settings(): void
    {
        $this->get('/chatbot/webhooks')->assertOk()
            ->assertSee('TeleSMS')->assertSee('Built in')->assertSee('https://telesms.example.test')->assertSee('TeleSMS order')
            ->assertDontSee('tsk_test_order_feed_key_0000');

        $this->post('/chatbot/webhooks/telesms', ['name' => 'X', 'url' => self::URL, 'format' => 'order_json', 'key' => self::KEY])->assertNotFound();
        $this->delete('/chatbot/webhooks/telesms')->assertNotFound();
        $this->assertSame([], app(WebhookDestinations::class)->all());
        $this->assertSame(['telesms', 'TeleSMS', 'telesms'], array_values(array_intersect_key(app(WebhookDestinations::class)->find('telesms'), array_flip(['id', 'name', 'format']))));
    }

    public function test_s_321_1_4_the_name_format_and_key_are_checked(): void
    {
        $this->add(['name' => ''])->assertSessionHasErrors('name');
        $this->add(['name' => str_repeat('n', 61)])->assertSessionHasErrors('name');
        $this->add(['format' => 'xml'])->assertSessionHasErrors('format');
        $this->add(['key' => ''])->assertSessionHasErrors('key'); // a new destination needs its key
        $this->add(['key' => 'short'])->assertSessionHasErrors('key');
        $this->add(['key' => 'has space in it'])->assertSessionHasErrors('key');
        $this->assertSame([], app(WebhookDestinations::class)->all());
    }

    public function test_s_321_1_5_delete_removes_it_and_wipes_its_key(): void
    {
        $this->add();
        $id = $this->only()['id'];

        $this->delete('/chatbot/webhooks/' . $id)->assertRedirect('/chatbot/webhooks');
        $this->assertSame([], app(WebhookDestinations::class)->all());
        $this->assertNull(app(WebhookDestinations::class)->find($id));
        $this->assertSame([null], $this->rows('%.secret')->map(fn ($r) => $r->getRawOriginal('value'))->all());
        $this->get('/chatbot/webhooks')->assertOk()->assertDontSee(self::URL);
    }

    public function test_s_321_5_1_only_https_to_a_public_address_is_saved(): void
    {
        foreach ([
            'http://hooks.example.com/orders' => 'https',
            'ftp://hooks.example.com/x' => 'https',
            'https://user:pass@hooks.example.com/x' => 'user',
            'https://inside.example.com/x' => 'private',
            'https://localhost/x' => 'private',
            'https://meta.example.com/x' => 'private',
            'https://mixed.example.com/x' => 'private',
            'https://127.0.0.1/x' => 'private',
            'https://10.1.1.1/x' => 'private',
            'https://[::1]/x' => 'private',
            'https://[fe80::1]/x' => 'private',
            'https://nowhere.example.com/x' => 'resolve',
            'not a url' => 'https',
        ] as $url => $why) {
            $res = $this->add(['url' => $url]);
            $res->assertSessionHasErrors('url');
            $this->assertStringContainsString($why, strtolower(session('errors')->first('url')), $url);
        }
        $this->assertSame([], app(WebhookDestinations::class)->all());

        $this->add()->assertSessionHasNoErrors();
        $id = $this->only()['id'];
        $this->post('/chatbot/webhooks/' . $id, ['name' => 'Hooks', 'url' => 'https://inside.example.com/x', 'format' => 'order_json', 'key' => ''])->assertSessionHasErrors('url');
        $this->assertSame(self::URL, $this->only()['url']);
    }

    public function test_s_321_5_3_only_the_ceo_sees_or_changes_destinations(): void
    {
        $this->add();
        $id = $this->only()['id'];

        foreach (['Marketing - OIC', 'Marketing', 'Encoder'] as $i => $role) {
            $this->actingAs($this->user($role, 'u' . $i . '@example.test'));
            $this->get('/chatbot/webhooks')->assertForbidden();
            $this->post('/chatbot/webhooks', ['name' => 'X', 'url' => self::URL, 'format' => 'order_json', 'key' => self::KEY2])->assertForbidden();
            $this->post('/chatbot/webhooks/' . $id, ['name' => 'X', 'url' => self::URL, 'format' => 'order_json', 'key' => self::KEY2])->assertForbidden();
            $this->delete('/chatbot/webhooks/' . $id)->assertForbidden();
        }
        $this->assertSame(['Hooks', self::KEY], [$this->only()['name'], $this->only()['secret']]);
    }

    public function test_s_321_5_2_the_key_is_never_logged(): void
    {
        $logged = [];
        Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message . json_encode($e->context);
        });
        $this->add();
        $this->post('/chatbot/webhooks/' . $this->only()['id'], ['name' => 'Hooks', 'url' => self::URL, 'format' => 'order_json', 'key' => self::KEY2]);
        $this->add(['url' => 'http://hooks.example.com/x', 'key' => 'whk_live_bad_url_9999']);

        $this->assertNotEmpty($logged);
        foreach ([self::KEY, self::KEY2, 'whk_live_bad_url_9999'] as $key) $this->assertStringNotContainsString($key, implode("\n", $logged));
    }
}

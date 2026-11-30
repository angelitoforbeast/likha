<?php

namespace Tests\Feature\OrderEncode;

use App\Services\Chatbot\GatewayProvider;
use App\Services\Chatbot\GatewayProviderBefore327;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/GatewayProviderBefore327.php';

/**
 * Spec 327, amendment 2 (T): ang GatewayProvider::request() pagkatapos ilipat ang address at key sa target(), laban sa eksaktong
 * kopya ng dating klase (2d2a3531, GatewayProviderBefore327): ang resulta, ang last, ang lastRoute, ang timeout at ang error, pati ang
 * exception at ang kulang na key. Walang HTTP na tawag sa alinman.
 */
class GatewayProviderTargetTest extends PurchaseEventsTestCase
{
    protected array $allowed = [];

    private static function throwing(string $key): \Closure
    {
        return function (self $t) use ($key) {
            $real = app(PageSettings::class);
            $mock = \Mockery::mock($real)->makePartial();
            $mock->shouldReceive('get')->andReturnUsing(fn ($page, $provider, $k) => $k === $key ? throw new \RuntimeException('settings: ' . $k) : $real->get($page, $provider, $k));
            $t->app->instance(PageSettings::class, $mock);
        };
    }

    /** @return array<string, array{0: ?string, 1: \Closure, 2?: array}> gateway ng constructor, ang ayos, ang mga message */
    public static function paths(): array
    {
        $incepxion = function (self $t, array $config = []) {
            config(['services.incepxionbot' => $config + ['url' => 'https://incx.example.test/api/', 'key' => 'fbs_incx', 'timeout' => 7]]);
        };
        $none = fn () => null;

        return [
            'the active gateway' => [null, $none],
            'forbeast, given' => ['forbeast', $none],
            'an unknown gateway, given' => ['nope', $none],
            'an empty gateway, given' => ['', $none],
            'incepxionbot, not set up' => ['incepxionbot', fn () => config(['services.incepxionbot' => null])],
            'incepxionbot, gateway-wide key' => ['incepxionbot', $incepxion],
            'incepxionbot, no key' => ['incepxionbot', fn (self $t) => $incepxion($t, ['key' => ''])],
            'incepxionbot, the key is missing' => ['incepxionbot', fn () => config(['services.incepxionbot' => ['url' => 'https://incx.example.test/api']])],
            'incepxionbot, its own token' => ['incepxionbot', function (self $t) use ($incepxion) {
                $incepxion($t);
                $t->setting('incepxionbot', 'token', 'fbp_incx', true);
            }],
            'the page picks incepxionbot' => [null, function (self $t) use ($incepxion) {
                $incepxion($t);
                $t->setting('chatbot', 'gateway', 'incepxionbot');
            }],
            'no URL' => [null, fn () => config(['services.gateway.url' => ''])],
            'the URL is missing' => [null, fn () => config(['services.gateway' => []])],
            'no config at all' => [null, fn () => config(['services.gateway' => null])],
            'no token and no key' => [null, fn (self $t) => $t->clear('forbeast', 'token')],
            'no token, gateway-wide key' => [null, function (self $t) {
                $t->clear('forbeast', 'token');
                config(['services.gateway.key' => ' fbs_global ']);
            }],
            'a page route' => [null, function (self $t) {
                config(['services.gateway.urls' => 'incepxion=https://second.example.test/api/']);
                $t->setting('chatbot', 'gateway_app', 'incepxion');
            }],
            'an unknown page route' => [null, fn (self $t) => $t->setting('chatbot', 'gateway_app', 'gone')],
            'a page route and no default URL' => [null, function (self $t) {
                config(['services.gateway.url' => '', 'services.gateway.urls' => 'incepxion=https://second.example.test/api']);
                $t->setting('chatbot', 'gateway_app', 'incepxion');
            }],
            'timeout 0' => [null, fn () => config(['services.gateway.timeout' => 0])],
            'timeout -5' => [null, fn () => config(['services.gateway.timeout' => -5])],
            'timeout as text' => [null, fn () => config(['services.gateway.timeout' => '25'])],
            'timeout null' => [null, fn () => config(['services.gateway.timeout' => null])],
            'reading the gateway fails' => [null, self::throwing('gateway')],
            'reading the route fails' => [null, self::throwing('gateway_app')],
            'reading the token fails' => [null, self::throwing('token')],
            'a message that is not an array' => [null, $none, ['text']],
            'a message without a type' => [null, $none, [['text' => 'Hi']]],
        ];
    }

    private function run1(object $provider, array $messages, string $type): array
    {
        $private = fn (string $name) => (new \ReflectionProperty($provider, $name))->getValue($provider);
        try {
            $out = ['result' => $provider->request(self::PAGE, '10 01', '7001', $messages, 'ref-1', $type)];
        } catch (\Throwable $e) {
            $out = ['exception' => [$e::class, str_replace('Before327', '', $e->getMessage())]];
        }

        return $out + ['last' => $private('last'), 'lastRoute' => $private('lastRoute'), 'gateway()' => $provider->gateway(), 'route()' => $provider->route()];
    }

    /** Ang error ng padala kapag walang request (walang tawag). */
    private function error(object $provider): mixed
    {
        try {
            return $provider->send(self::PAGE, '1001', '7001', [['type' => 'text', 'text' => 'Hi']], 'ref-1');
        } catch (\Throwable $e) {
            return [$e::class, $e->getMessage()];
        }
    }

    #[DataProvider('paths')]
    public function test_s_327_a2_t_request_is_the_same_as_before_on_every_path(?string $gateway, \Closure $setUp, array $messages = [['type' => 'text', 'text' => 'Hi']]): void
    {
        $make = fn () => [new GatewayProvider($gateway), new GatewayProviderBefore327($gateway)];
        [$new, $old] = $make();
        [$usedNew, $usedOld] = $make();
        foreach ([$usedNew, $usedOld] as $p) $p->request(self::PAGE, '1001', '7001', [], 'first'); // may naunang padala: ang last at lastRoute ay may laman na
        $setUp($this);

        foreach (['RESPONSE', 'UPDATE', 'other'] as $type) {
            Cache::flush(); // ang warning ng hindi kilalang address ay isang beses lang kada araw
            $after = $this->run1($new, $messages, $type);
            Cache::flush();
            $before = $this->run1($old, $messages, $type);
            $this->assertEquals($before, $after);
            $this->assertEquals($this->run1($usedOld, $messages, $type), $this->run1($usedNew, $messages, $type));
            $this->assertSame($before['lastRoute'], $after['lastRoute']);
        }
        if (array_key_exists('result', $before) && $before['result'] === null) {
            $this->assertSame($this->error($old), $this->error($new));
            $this->assertSame('failed', $this->error($new)['status']);
        } elseif (isset($before['result'])) {
            $this->assertSame([$before['result']['timeout'], $before['result']['url'], $before['result']['key']], [$after['result']['timeout'], $after['result']['url'], $after['result']['key']]);
        }
        $this->assertSame([], $this->strays);
    }
}

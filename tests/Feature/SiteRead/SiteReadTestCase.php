<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Base of the spec 354 read API tests (sqlite in memory, no network). Both gateways are linked with test-only root
 * secrets; the API is on for forbeast:42 unless a test changes the row. Requests are signed by this class's own
 * signer, written apart from App\Services\SiteRead\SiteReadSigning so a bug there can't hide in both. The clock is
 * 2026-12-05 10:00 Manila. Every test runs once per site line (likha, incepxion) through the data provider.
 *
 * The cache is a recording array store, so a test can list every key written (to prove nothing is written before
 * the signature passes).
 */
abstract class SiteReadTestCase extends TestCase
{
    /** Test-only secrets from the spec's test vector; never used in an environment. */
    protected const SECRET = 'test-root-secret';
    protected const OTHER_SECRET = 'test-root-secret-incepxionbot';
    protected const NOW = '2026-12-05 10:00:00';
    protected const HOSTS = ['likha' => 'https://likhaaitech.com', 'incepxion' => 'https://incepxion.pro'];

    protected string $site = 'likha';
    private int $nonceSeq = 0;

    public static function sites(): array
    {
        return ['likha' => ['likha'], 'incepxion' => ['incepxion']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_04_10_000003_create_app_settings_table.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
            'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php',
            'database/migrations/2026_11_27_100000_add_nav_sections_and_pins.php',
        ]]);
        $this->useRecordingCache();
        $this->travelTo(\Carbon\Carbon::parse(self::NOW, 'Asia/Manila'));
        config([
            'services.gateway.url' => 'https://gateway.test', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => self::SECRET,
            'services.incepxionbot.url' => 'https://incepxionbot.test', 'services.incepxionbot.site_key' => 'ibs_test', 'services.incepxionbot.site_secret' => self::OTHER_SECRET,
        ]);
        $this->onSite('likha');
        $this->actors('forbeast:42');
    }

    protected function onSite(string $site): void
    {
        $this->site = $site;
        config(['app.url' => self::HOSTS[$site]]);
    }

    protected function actors(?string $value): void
    {
        DB::table('app_settings')->where('key', 'site_read.actors')->delete();
        if ($value !== null) DB::table('app_settings')->insert(['key' => 'site_read.actors', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function useRecordingCache(): void
    {
        config(['cache.stores.recording' => ['driver' => 'recording'], 'cache.default' => 'recording', 'cache.limiter' => 'recording']);
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        $this->app->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        Cache::clearResolvedInstances();
        $store = new RecordingStore();
        Cache::extend('recording', fn ($app) => Cache::repository($store));
        RecordingStore::$written = [];
    }

    /** Keys written to the cache since the last reset, without the rate-limit counters. */
    protected function writtenKeys(): array
    {
        return array_values(array_filter(RecordingStore::$written, fn ($k) => !str_contains($k, 'site-read:ip:') && !str_contains($k, 'site-read:actor:') && !str_contains($k, 'site-read:refusal-log')));
    }

    // ---- Signing, written independently of the app's signer ----

    public static function canonical(string $q): ?string
    {
        if ($q === '') return '';
        $pairs = [];
        foreach (explode('&', $q) as $part) {
            $at = strpos($part, '=');
            if ($part === '' || $at === false) return null;
            $n = substr($part, 0, $at);
            $v = substr($part, $at + 1);
            if ($n === '' || preg_match('/%(?![0-9A-Fa-f]{2})/', $n . $v)) return null;
            $n = rawurldecode($n);
            $v = rawurldecode($v);
            if (!preg_match('//u', $n) || !preg_match('//u', $v) || strpbrk($n, '[]') !== false || isset($pairs[$n])) return null;
            $pairs[$n] = $v;
        }
        $enc = [];
        foreach ($pairs as $n => $v) {
            $e = fn (string $s) => preg_replace_callback('/[^A-Za-z0-9\-._~]/', fn ($m) => '%' . strtoupper(bin2hex($m[0])), $s);
            $enc[] = [$e((string) $n), $e($v)];
        }
        usort($enc, fn ($a, $b) => strcmp($a[0], $b[0]));

        return implode('&', array_map(fn ($p) => $p[0] . '=' . $p[1], $enc));
    }

    public static function signature(string $secret, string $path, string $query, string $ts, string $nonce, string $actor, string $method = 'GET', string $body = ''): string
    {
        $k = hash_hmac('sha256', 'forbeast-site-read-v1', $secret, true);
        $text = "v1\n" . strtoupper($method) . "\n" . $path . "\n" . (self::canonical($query) ?? $query) . "\n" . $ts . "\n" . $nonce . "\n" . $actor . "\n" . hash('sha256', $body);

        return hash_hmac('sha256', $text, $k);
    }

    protected function nonce(): string
    {
        return md5('nonce-' . (++$this->nonceSeq) . '-' . $this->name());
    }

    /**
     * Headers for a signed read. $o overrides: secret, ts, nonce, actor, method (signed), query (signed), path (signed),
     * body (signed), version, signature.
     */
    protected function signedHeaders(string $route, string $query = '', array $o = []): array
    {
        $path = $o['path'] ?? '/api/gateway/site/reads/' . $route;
        $ts = (string) ($o['ts'] ?? now()->getTimestamp());
        $nonce = $o['nonce'] ?? $this->nonce();
        $actor = (string) ($o['actor'] ?? '42');
        $sig = $o['signature'] ?? 'v1=' . self::signature($o['secret'] ?? self::SECRET, $path, $o['signed_query'] ?? $query, $ts, $nonce, $actor, $o['method'] ?? 'GET', $o['body'] ?? '');

        return ['X-Site-Read-Version' => $o['version'] ?? '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce,
            'X-Site-Read-Actor' => $actor, 'X-Site-Read-Signature' => $sig];
    }

    /** Sends a request through the HTTP kernel with the raw URI kept exactly as given. */
    protected function send(string $method, string $uri, array $headers = [], string $content = '', array $server = []): TestResponse
    {
        $request = Request::create(self::HOSTS[$this->site] . $uri, $method, [], [], [], $server, $content);
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    protected function read(string $route, string $query = '', array $o = []): TestResponse
    {
        $uri = ($o['uri_path'] ?? '/api/gateway/site/reads/' . $route) . ($query !== '' || isset($o['empty_qmark']) ? '?' . $query : '');

        return $this->send($o['send_method'] ?? 'GET', $uri, $this->signedHeaders($route, $query, $o) + ($o['headers'] ?? []), $o['content'] ?? '', $o['server'] ?? []);
    }

    protected function assertError(TestResponse $r, int $status, string $code): void
    {
        $r->assertStatus($status);
        $this->assertSame(['v' => 1, 'error' => $code], json_decode($r->getContent(), true), $r->getContent());
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
    }

    /** The decoded success envelope, checked. */
    protected function okData(TestResponse $r, int $status = 200): array
    {
        $r->assertStatus($status);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['v', 'site', 'generated_at', 'data'], array_keys($j));
        $this->assertSame(1, $j['v']);
        $this->assertSame($this->site, $j['site']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+08:00$/', $j['generated_at']);

        return $j['data'];
    }

    // ---- Made-up data ----

    protected function page(string $name, string $pageId): void
    {
        DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $pageId,
            'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Cache::forget(\App\Models\BotcakeChat::PAGE_MAP_CACHE);
    }

    protected function reply(array $over = []): int
    {
        return (int) DB::table('chatbot_replies')->insertGetId($over + [
            'page_id' => 1001, 'psid' => 24680135791113, 'chat_id' => 7, 'flow_id' => 3, 'node_id' => 'n1', 'kind' => 'send',
            'content' => json_encode([['type' => 'text', 'text' => 'Hello po']]), 'status' => 'sent', 'error' => null, 'http' => 200,
            'sent_at' => '2026-12-05 09:00:00', 'via' => 'botcake',
        ]);
    }
}

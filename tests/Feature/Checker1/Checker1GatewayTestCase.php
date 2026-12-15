<?php

namespace Tests\Feature\Checker1;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Spec 394: the signed page reads and writes of Checker 1, through the HTTP kernel with the raw URI kept. Writes are
 * signed by this class's own signer (written apart from App\Services\SiteWrite\SiteWriteSigning, so a bug there can't
 * hide in both) with a test-only key; reads with the read API's test secret (actor forbeast:42). Both are on.
 */
abstract class Checker1GatewayTestCase extends Checker1TestCase
{
    protected const WRITE_KEY = 'test-write-key-394-0123456789abcdef';
    protected const READ_SECRET = 'test-root-secret';
    protected const HOST = 'https://likhaaitech.com';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => self::HOST,
            'site_writes.key' => self::WRITE_KEY,
            'services.gateway.url' => 'https://gateway.test', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => self::READ_SECRET,
        ]);
        DB::table('app_settings')->updateOrInsert(['key' => 'company.likha.url'], ['value' => self::HOST]);
        DB::table('app_settings')->updateOrInsert(['key' => 'company.likha.name'], ['value' => 'Likha']);
        DB::table('app_settings')->updateOrInsert(['key' => 'site_read.actors'], ['value' => 'forbeast:42']);
        $this->writes(true);
        \App\Support\Company::flush();
    }

    protected function writes(bool $on): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'site_writes.enabled'], ['value' => $on ? '1' : '0']);
    }

    protected function send(string $method, string $uri, array $headers = [], string $content = ''): TestResponse
    {
        $request = Request::create(self::HOST . $uri, $method, [], [], [], [], $content);
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    /** A new Idempotency-Key. */
    protected function idem(): string
    {
        return 'idem-' . str_pad((string) (++$this->seq), 12, '0', STR_PAD_LEFT) . '-' . substr(md5($this->name()), 0, 8);
    }

    /**
     * A signed write. $o overrides: key, ts, nonce, actor, idem, path (signed), body (sent; signed unless signed_body),
     * method, signature.
     */
    protected function write(string $action, array $input, User $as, array $o = []): TestResponse
    {
        $path = '/api/gateway/site/writes/' . $action;
        $body = $o['body'] ?? json_encode($input);
        $ts = (string) ($o['ts'] ?? now()->getTimestamp());
        $nonce = $o['nonce'] ?? md5('n' . (++$this->seq) . $this->name());
        $actor = (string) ($o['actor'] ?? $as->id);
        $idem = $o['idem'] ?? $this->idem();
        $k = hash_hmac('sha256', 'forbeast-site-write-v1', $o['key'] ?? self::WRITE_KEY, true);
        $text = "v1\nPOST\n" . ($o['path'] ?? $path) . "\n{$ts}\n{$nonce}\n{$actor}\n{$idem}\n" . hash('sha256', $o['signed_body'] ?? $body);
        $sig = $o['signature'] ?? 'v1=' . hash_hmac('sha256', $text, $k);

        return $this->send($o['method'] ?? 'POST', $path, [
            'X-Site-Write-Version' => '1', 'X-Site-Write-Timestamp' => $ts, 'X-Site-Write-Nonce' => $nonce, 'X-Site-Write-Actor' => $actor,
            'X-Site-Write-Signature' => $sig, 'Idempotency-Key' => $idem, 'Content-Type' => 'application/json',
        ], $body);
    }

    /** A signed page read of $key for $as (the query is sent as given, canonical: sorted, RFC 3986). */
    protected function pageRead(string $key, array $params, ?User $as): TestResponse
    {
        if ($as !== null) $params['site_user'] = (string) $as->id;
        $enc = [];
        foreach ($params as $n => $v) $enc[rawurlencode((string) $n)] = rawurlencode((string) $v);
        ksort($enc, SORT_STRING);
        $query = implode('&', array_map(fn ($n) => $n . '=' . $enc[$n], array_keys($enc)));
        $path = '/api/gateway/site/reads/page/' . $key;
        $ts = (string) now()->getTimestamp();
        $nonce = md5('r' . (++$this->seq) . $this->name());
        $k = hash_hmac('sha256', 'forbeast-site-read-v1', self::READ_SECRET, true);
        $text = "v1\nGET\n{$path}\n{$query}\n{$ts}\n{$nonce}\n42\n" . hash('sha256', '');

        return $this->send('GET', $path . ($query === '' ? '' : '?' . $query), [
            'X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce, 'X-Site-Read-Actor' => '42',
            'X-Site-Read-Signature' => 'v1=' . hash_hmac('sha256', $text, $k),
        ]);
    }

    protected function assertWriteError(TestResponse $r, int $status, string $code): void
    {
        $r->assertStatus($status);
        $this->assertSame($code, $r->json('error'), (string) $r->getContent());
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    /** The raw updated_at of a row (the token a read hands out; null for a row written without one). */
    protected function token(int $id): ?string
    {
        $v = DB::table('macro_output')->where('id', $id)->value('updated_at');

        return $v === null ? null : (string) $v;
    }
}

<?php

namespace Tests\Feature\SiteRead;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 354, case 354.11: the existing signed APIs answer exactly as in a sample recorded on the live commit before this
 * change (Fixtures/existing-apis-sample.json, recorded on 3b62b709 with SITE_READ_RECORD=1); they refuse a read
 * signature, and the read API refuses theirs.
 */
class SiteReadIsolationTest extends SiteReadTestCase
{
    private const FIXTURE = __DIR__ . '/Fixtures/existing-apis-sample.json';

    /** The page-transfer signature: HMAC-SHA256("<ts>.<body>", root secret). */
    private function transferHeaders(string $secret, string $body = ''): array
    {
        // Their check uses the real clock (time()), not the test clock.
        $ts = (string) time();

        return ['X-Gateway-Timestamp' => $ts, 'X-Gateway-Signature' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret)];
    }

    /** @return array<string, array{0: string, 1: string, 2: array, 3: string}> name => method, uri, headers, body */
    private function sample(): array
    {
        $readOnTransfer = $this->signedHeaders('nav', '', ['path' => '/api/gateway/site/pages/123456/export']);

        return [
            'export signed, unknown page' => ['GET', '/api/gateway/site/pages/123456/export?part=values', $this->transferHeaders(self::SECRET), ''],
            'export signed by the other gateway' => ['GET', '/api/gateway/site/pages/123456/export?part=values', $this->transferHeaders(self::OTHER_SECRET), ''],
            'export bad signature' => ['GET', '/api/gateway/site/pages/123456/export?part=values', $this->transferHeaders('wrong'), ''],
            'export with a read signature' => ['GET', '/api/gateway/site/pages/123456/export?part=values', $readOnTransfer, ''],
            'export with a read signature in its headers' => ['GET', '/api/gateway/site/pages/123456/export?part=values',
                ['X-Gateway-Timestamp' => $readOnTransfer['X-Site-Read-Timestamp'], 'X-Gateway-Signature' => 'sha256=' . substr($readOnTransfer['X-Site-Read-Signature'], 3)], ''],
            'hold bad page id' => ['POST', '/api/gateway/site/pages/abc/hold', $this->transferHeaders(self::SECRET, '{}'), '{}'],
            'hold no signature' => ['POST', '/api/gateway/site/pages/123456/hold', [], '{}'],
            'page values, unknown page' => ['GET', '/api/gateway/pages/123456/values', $this->transferHeaders('page-secret'), ''],
            'page flow, unknown page' => ['GET', '/api/gateway/pages/123456/flow', $this->transferHeaders('page-secret'), ''],
            'events, bad signature' => ['POST', '/api/gateway/events', ['X-Gateway-Signature' => 'sha256=' . str_repeat('0', 64), 'Content-Type' => 'application/json'], '{"kind":"message"}'],
            'events, read signature' => ['POST', '/api/gateway/events', $readOnTransfer + ['Content-Type' => 'application/json'], '{"kind":"message"}'],
        ];
    }

    private function run354(string $method, string $uri, array $headers, string $body): array
    {
        $server = $body !== '' ? ['CONTENT_LENGTH' => (string) strlen($body), 'CONTENT_TYPE' => $headers['Content-Type'] ?? 'application/json'] : [];
        $r = $this->send($method, $uri, $headers, $body, $server);

        return ['status' => $r->getStatusCode(), 'body' => json_decode($r->getContent(), true) ?? $r->getContent()];
    }

    public function test_354_11_the_existing_signed_apis_answer_as_before(): void
    {
        $got = [];
        foreach ($this->sample() as $name => [$method, $uri, $headers, $body]) $got[$name] = $this->run354($method, $uri, $headers, $body);
        if (getenv('SITE_READ_RECORD')) {
            file_put_contents(self::FIXTURE, json_encode($got, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestIncomplete('recorded');
        }
        $this->assertSame(json_decode(file_get_contents(self::FIXTURE), true), $got);
        // The read signature is refused there.
        $this->assertSame(401, $got['export with a read signature']['status']);
        $this->assertSame(401, $got['export with a read signature in its headers']['status']);
    }

    #[DataProvider('sites')]
    public function test_354_11_the_read_api_refuses_their_signature(string $site): void
    {
        $this->onSite($site);
        // The real clock on both sides, so only the signature can fail.
        $this->travelBack();
        $this->read('nav')->assertOk();
        $h = $this->transferHeaders(self::SECRET);
        $this->assertError($this->send('GET', '/api/gateway/site/reads/nav', $h), 401, 'refused');
        // Their signature in our headers (their HMAC of "<ts>." with the root secret).
        $ts = $h['X-Gateway-Timestamp'];
        $r = $this->read('nav', '', ['ts' => $ts, 'signature' => 'v1=' . substr($h['X-Gateway-Signature'], 7)]);
        $this->assertError($r, 401, 'refused');
    }
}

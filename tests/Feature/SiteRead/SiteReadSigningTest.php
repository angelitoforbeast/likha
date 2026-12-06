<?php

namespace Tests\Feature\SiteRead;

use App\Services\SiteRead\SiteReadSigning;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 357, case 357.2 and section 8: every signed part, the headers, the query rules and the body; and the test vectors
 * shared with Forbeast spec 075 (computed before the build with PHP and Node, separately).
 */
class SiteReadSigningTest extends SiteReadTestCase
{
    private const VECTOR = [
        'k' => '3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946',
        'path' => '/api/gateway/site/reads/replies',
        'ts' => '1764547200',
        'nonce' => '00112233445566778899aabbccddeeff',
        'actor' => '42',
        'body_sha' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
        // raw query => [canonical query, sha256 of the signed text, signature]
        'cases' => [
            'status=sent&date=2026-12-01' => ['date=2026-12-01&status=sent', '5ab18735debcf50ff4388f8ac231b1feedbf46d297d8f0bdebea799adf84e9ce', '9a353a00d833e135bcf4bb2fab05f5ff3383556aa5a91ea5bebb35c3c8758626'],
            '' => ['', 'a24cde8edf2ae35b585b2ee98087d9d14ab3270102c824ea0a6c2dd4ffb997d8', '52b6be56f4563a46c696bdbcf3f238e3495d06f3dc720dd2bca09e6380c3e0a5'],
            'date=2026-12-01&status=%C3%B1' => ['date=2026-12-01&status=%C3%B1', 'a0eeebff20531fe69e87fadae32931706990ec1474be0f24c9f82cef86aeb05e', 'cb0fcb7ea556ea0f7a025340ef962e935005807a74c5f087e5e6c65abf65919a'],
            'date=2026-12-01&status=%c3%b1' => ['date=2026-12-01&status=%C3%B1', 'a0eeebff20531fe69e87fadae32931706990ec1474be0f24c9f82cef86aeb05e', 'cb0fcb7ea556ea0f7a025340ef962e935005807a74c5f087e5e6c65abf65919a'],
            'date=2026-12-01&status=%2B' => ['date=2026-12-01&status=%2B', '13ff712d092e653979a2a4bab6d3fa705c1503f3f4c2d686ae7df59f3b3fbe8a', '1a61fdd97f7de2937fe468dd1360d2ba58fcd7ba9ad39d9cd12badb2d2714cfe'],
            'date=2026-12-01&status=+' => ['date=2026-12-01&status=%2B', '13ff712d092e653979a2a4bab6d3fa705c1503f3f4c2d686ae7df59f3b3fbe8a', '1a61fdd97f7de2937fe468dd1360d2ba58fcd7ba9ad39d9cd12badb2d2714cfe'],
        ],
    ];

    public function test_357_2_vector_the_signer_gives_the_agreed_values(): void
    {
        $k = SiteReadSigning::key('test-root-secret');
        $this->assertSame(self::VECTOR['k'], bin2hex($k));
        foreach (self::VECTOR['cases'] as $raw => [$canonical, $textSha, $signature]) {
            $this->assertSame($canonical, SiteReadSigning::canonical($raw)[0], $raw);
            $text = SiteReadSigning::text('GET', self::VECTOR['path'], $canonical, self::VECTOR['ts'], self::VECTOR['nonce'], self::VECTOR['actor'], hash('sha256', ''));
            $this->assertSame($textSha, hash('sha256', $text), $raw);
            $this->assertSame($signature, SiteReadSigning::sign($k, $text), $raw);
            // The test's own independent signer agrees too.
            $this->assertSame($signature, self::signature('test-root-secret', self::VECTOR['path'], $raw, self::VECTOR['ts'], self::VECTOR['nonce'], '42'));
        }
        $this->assertSame(self::VECTOR['body_sha'], hash('sha256', ''));
        $this->assertSame("v1\nGET\n/api/gateway/site/reads/replies\ndate=2026-12-01&status=sent\n1764547200\n00112233445566778899aabbccddeeff\n42\n" . self::VECTOR['body_sha'],
            SiteReadSigning::text('GET', self::VECTOR['path'], 'date=2026-12-01&status=sent', '1764547200', '00112233445566778899aabbccddeeff', '42', hash('sha256', '')));
    }

    #[DataProvider('sites')]
    public function test_357_2_vector_the_request_passes_the_signature_and_stops_at_its_future_date(string $site): void
    {
        $this->onSite($site);
        $this->travelTo(\Carbon\Carbon::createFromTimestamp(1764547200));
        foreach (self::VECTOR['cases'] as $raw => [, , $signature]) {
            $this->setUpNonceFree();
            $r = $this->send('GET', self::VECTOR['path'] . ($raw !== '' ? '?' . $raw : ''), ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => self::VECTOR['ts'],
                'X-Site-Read-Nonce' => self::VECTOR['nonce'], 'X-Site-Read-Actor' => '42', 'X-Site-Read-Signature' => 'v1=' . $signature]);
            // Past the signature, nonce and actor: the date (or the missing one, or "ñ"/"+") is refused as a filter.
            $this->assertError($r, 422, 'filters');
        }
    }

    /** The vector reuses one nonce; each request gets a fresh cache so only the signature is under test. */
    private function setUpNonceFree(): void
    {
        $this->useRecordingCache();
    }

    #[DataProvider('sites')]
    public function test_357_2_changing_any_signed_part_is_refused(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        $q = 'date=2026-12-05&status=sent';
        $this->read('replies', $q)->assertOk();
        $refused = [
            'method' => ['method' => 'POST'],
            'path' => ['path' => '/api/gateway/site/reads/results'],
            'value' => ['signed_query' => 'date=2026-12-04&status=sent'],
            'status value' => ['signed_query' => 'date=2026-12-05&status=failed'],
            'name' => ['signed_query' => 'day=2026-12-05&status=sent'],
            'added filter' => ['signed_query' => 'date=2026-12-05&status=sent&cursor=x'],
            'removed filter' => ['signed_query' => 'date=2026-12-05'],
            'body hash' => ['body' => 'x'],
            'wrong secret' => ['secret' => 'not-the-secret'],
            'empty secret' => ['secret' => ''],
        ];
        foreach ($refused as $why => $o) $this->assertError($this->read('replies', $q, $o), 401, 'refused');

        // Headers sent differently from what was signed.
        $h = $this->signedHeaders('replies', $q);
        foreach (['X-Site-Read-Timestamp' => (string) (now()->getTimestamp() - 1), 'X-Site-Read-Nonce' => str_repeat('a', 32), 'X-Site-Read-Actor' => '43'] as $name => $value) {
            $this->assertError($this->send('GET', '/api/gateway/site/reads/replies?' . $q, array_replace($h, [$name => $value])), 401, 'refused');
        }
        foreach (['2', '01', '', 'v1'] as $version) {
            $this->assertError($this->read('replies', $q, ['version' => $version]), 401, 'refused');
        }
        // The other gateway's root secret signs for that gateway: refused unless its actor is listed (403), never 200 as forbeast.
        $this->assertError($this->read('replies', $q, ['secret' => self::OTHER_SECRET]), 403, 'actor');
        // Only the order of the filters changed: still valid.
        $this->read('replies', 'status=sent&date=2026-12-05')->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_2_secrets_from_another_site_or_an_unlinked_gateway_are_refused(string $site): void
    {
        $this->onSite($site);
        // An unlinked gateway (no URL) has no secret: its signature is never tried.
        config(['services.incepxionbot.url' => '']);
        $this->actors('incepxionbot:42,forbeast:42');
        $this->assertError($this->read('nav', '', ['secret' => self::OTHER_SECRET]), 401, 'refused');
        // The same root secret on both gateways: two matches, refused.
        config(['services.incepxionbot.url' => 'https://incepxionbot.test', 'services.incepxionbot.site_secret' => self::SECRET]);
        $this->assertError($this->read('nav'), 401, 'refused');
        // No linked gateway at all.
        config(['services.incepxionbot.url' => '', 'services.gateway.url' => '']);
        $this->assertError($this->read('nav'), 401, 'refused');
        // The root secret itself (not K) as the HMAC key: refused.
        config(['services.gateway.url' => 'https://gateway.test', 'services.incepxionbot.url' => 'https://incepxionbot.test', 'services.incepxionbot.site_secret' => self::OTHER_SECRET]);
        $ts = (string) now()->getTimestamp();
        $nonce = $this->nonce();
        $raw = hash_hmac('sha256', "v1\nGET\n/api/gateway/site/reads/nav\n\n$ts\n$nonce\n42\n" . hash('sha256', ''), self::SECRET);
        $this->assertError($this->read('nav', '', ['ts' => $ts, 'nonce' => $nonce, 'signature' => 'v1=' . $raw]), 401, 'refused');
        $this->read('nav')->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_2_missing_repeated_or_malformed_headers_are_refused(string $site): void
    {
        $this->onSite($site);
        $good = $this->signedHeaders('nav');
        foreach (array_keys($good) as $name) {
            $h = $good;
            unset($h[$name]);
            $this->assertError($this->send('GET', '/api/gateway/site/reads/nav', $h), 401, 'refused');
        }
        $bad = [
            'X-Site-Read-Timestamp' => ['', 'abc', '1764547200.5', '-1', '+1764547200', '1234567890123'],
            'X-Site-Read-Nonce' => ['', 'ABCDEF00112233445566778899AABBCC', str_repeat('a', 31), str_repeat('a', 33), str_repeat('g', 32)],
            'X-Site-Read-Actor' => ['', '0', '042', '-42', '4 2', '42a', '12345678901234567890'],
            'X-Site-Read-Signature' => ['', 'v2=' . str_repeat('a', 64), 'v1=' . str_repeat('A', 64), 'v1=' . str_repeat('a', 63), str_repeat('a', 64), 'sha256=' . str_repeat('a', 64)],
        ];
        foreach ($bad as $name => $values) {
            foreach ($values as $value) {
                $this->assertError($this->send('GET', '/api/gateway/site/reads/nav', array_replace($this->signedHeaders('nav'), [$name => $value])), 401, 'refused');
            }
        }
        // A header sent twice, even with the same value.
        foreach (array_keys($good) as $name) {
            $h = $this->signedHeaders('nav');
            $h[$name] = [$h[$name], $h[$name]];
            $this->assertError($this->send('GET', '/api/gateway/site/reads/nav', $h), 401, 'refused');
        }
        // A 19-digit actor is a valid header (listed: allowed).
        $this->actors('forbeast:1234567890123456789');
        $this->read('nav', '', ['actor' => '1234567890123456789'])->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_2_queries_that_break_the_rules_are_refused(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        foreach (['date=2026-12-05&&status=sent', 'date=2026-12-05&', '&date=2026-12-05', 'date', '=2026-12-05', 'date=2026-12-05&date=2026-12-04',
            'date=2026-12-05&%64ate=2026-12-04', 'date[]=2026-12-05', 'da%5Bte=2026-12-05', 'date=2026-12-05&status=%ZZ', 'date=2026-12-05&status=%', 'date=2026-12-05&status=%C3',
            'date=2026-12-05&status=%FF', 'date=2026-12-05&a%5D=1'] as $q) {
            // Signed exactly as sent (the test signer passes a raw query it can't canonicalise through unchanged).
            $this->assertError($this->read('replies', $q), 401, 'refused');
        }
        // Encoded differently, signed canonically: the same request.
        $this->read('replies', '%64ate=2026%2D12%2D05')->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_2_a_request_with_a_body_gets_413_and_the_body_is_not_used(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        $json = '{"date":"2026-12-05","marker":"BODY-MARKER-357"}';
        foreach ([['CONTENT_LENGTH' => (string) strlen($json), 'CONTENT_TYPE' => 'application/json'], ['CONTENT_LENGTH' => '1'], ['HTTP_TRANSFER_ENCODING' => 'chunked'],
            ['CONTENT_LENGTH' => 'abc']] as $server) {
            $r = $this->read('replies', 'date=2026-12-05', ['content' => $json, 'server' => $server, 'body' => $json]);
            $this->assertError($r, 413, 'body');
            $this->assertStringNotContainsString('BODY-MARKER', $r->getContent());
        }
        // Content-Length: 0 is an empty body.
        $this->read('replies', 'date=2026-12-05', ['server' => ['CONTENT_LENGTH' => '0']])->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_2_the_raw_path_must_be_exactly_the_route(string $site): void
    {
        $this->onSite($site);
        foreach (['/api/gateway/site/reads/%6Eav', '/api/gateway/site/reads/nav/', '/api//gateway/site/reads/nav'] as $path) {
            $r = $this->send('GET', $path, $this->signedHeaders('nav', '', ['path' => $path]));
            $this->assertContains($r->getStatusCode(), [401, 404], $path);
            $this->assertStringNotContainsString('"data"', $r->getContent());
        }
    }

    public function test_357_2_the_signer_canonical_query_matches_the_test_signer(): void
    {
        foreach (['', 'b=2&a=1', 'a=%7e&b=~', 'a=x%20y&b=x+y', 'z=%E2%82%AC&y=%f0%9f%98%80', 'a=', 'a==b', 'A=1&a=2', 'b=1&a.b=2&a-b=3&a_b=4'] as $q) {
            $this->assertSame(self::canonical($q), SiteReadSigning::canonical($q)[0], $q);
        }
        foreach (['a', 'a=1&a=1', '&', 'a[]=1', 'a=%G0'] as $q) $this->assertNull(SiteReadSigning::canonical($q), $q);
        $this->assertSame('a=%2B', SiteReadSigning::canonical('a=+')[0]);
        $this->assertSame(['a' => '+'], SiteReadSigning::canonical('a=+')[1]);
    }
}

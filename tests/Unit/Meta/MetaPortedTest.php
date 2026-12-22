<?php

namespace Tests\Unit\Meta;

use App\Services\Meta\GraphException;
use App\Services\Meta\SendFailure;
use App\Services\Meta\SignedRequest;
use App\Services\Meta\WebhookSignature;
use PHPUnit\Framework\TestCase;

/** Spec 454: the bot's generic Meta code as ported into the site (S-03 signature, S-08 error mapping, S-11/S-12 signed_request). */
class MetaPortedTest extends TestCase
{
    public static function signed(array $payload, string $secret): string
    {
        $p = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $p, $secret, true)), '+/', '-_'), '=');

        return $sig . '.' . $p;
    }

    public function test_S_454_03_7_the_signature_is_the_hmac_of_the_raw_body_with_a_strict_header(): void
    {
        $body = '{"object":"page"}';
        $good = 'sha256=' . hash_hmac('sha256', $body, 's3cret');

        $this->assertTrue(WebhookSignature::isValid($body, $good, 's3cret'));
        $this->assertFalse(WebhookSignature::isValid($body . ' ', $good, 's3cret'));
        $this->assertFalse(WebhookSignature::isValid($body, $good, ''));
        $this->assertFalse(WebhookSignature::isValid($body, $good, null));
        $this->assertFalse(WebhookSignature::isValid($body, strtoupper($good), 's3cret'));
        $this->assertFalse(WebhookSignature::isValid($body, null, 's3cret'));
    }

    public static function errors(): array
    {
        return [
            '551' => [551, null, SendFailure::UNAVAILABLE],
            '10/2018278' => [10, 2018278, SendFailure::WINDOW_CLOSED],
            '10/2018065' => [10, 2018065, SendFailure::WINDOW_CLOSED],
            '10/1893063' => [10, 1893063, SendFailure::PAGE_RESTRICTED],
            '368' => [368, null, SendFailure::PAGE_RESTRICTED],
            '190' => [190, 460, SendFailure::RECONNECT_PAGE],
            '10/1404170' => [10, 1404170, SendFailure::RECONNECT_PAGE],
            '230' => [230, null, SendFailure::RECONNECT_PAGE],
            '4' => [4, null, SendFailure::RATE_LIMITED],
            '9' => [9, null, SendFailure::RATE_LIMITED],
            '17' => [17, null, SendFailure::RATE_LIMITED],
            '32' => [32, null, SendFailure::RATE_LIMITED],
            '613' => [613, null, SendFailure::RATE_LIMITED],
            '80006' => [80006, null, SendFailure::RATE_LIMITED],
            'no code (timeout, unreadable answer)' => [null, null, SendFailure::UNSURE],
            'unmapped 100' => [100, 33, SendFailure::UNKNOWN],
        ];
    }

    /** @dataProvider errors */
    public function test_S_454_08_1_meta_codes_map_as_in_the_bot($code, $sub, string $reason): void
    {
        $this->assertSame($reason, SendFailure::reason($code, $sub));
    }

    public function test_S_454_08_2_a_timeout_is_never_retryable_and_a_connect_failure_is(): void
    {
        $this->assertFalse(GraphException::network('sendMessage', 'timeout')->isRetryable());
        $this->assertFalse(GraphException::network('sendMessage', 'other')->isRetryable());
        $this->assertTrue(GraphException::network('sendMessage', 'connect')->isRetryable());
        $this->assertTrue(GraphException::make('sendMessage', ['error' => ['code' => 613]], 400)->isRetryable());
        $this->assertFalse(GraphException::make('sendMessage', ['error' => ['code' => 551]], 400)->isRetryable());
    }

    public function test_S_454_08_3_metas_text_is_masked_and_never_in_the_message(): void
    {
        $e = GraphException::make('sendMessage', ['error' => ['code' => 100, 'message' => 'Bad access_token=EAAsecret12345678 for psid 6012345678901234 https://x.test/?a=b']], 400);

        $this->assertSame('sendMessage failed (code 100)', $e->getMessage());
        $this->assertStringNotContainsString('EAAsecret', (string) $e->metaMessage);
        $this->assertStringNotContainsString('6012345678901234', (string) $e->metaMessage);
        $this->assertStringNotContainsString('https://', (string) $e->metaMessage);
    }

    public function test_S_454_11_1_a_signed_request_is_read_only_with_the_apps_secret(): void
    {
        $good = self::signed(['algorithm' => 'HMAC-SHA256', 'user_id' => '10203040506070'], 'app-secret');

        $this->assertSame('10203040506070', SignedRequest::userId($good, 'app-secret'));
        $this->assertNull(SignedRequest::userId($good, 'other-secret'));
        $this->assertNull(SignedRequest::userId(self::signed(['algorithm' => 'none', 'user_id' => '1'], 'app-secret'), 'app-secret'));
        $this->assertNull(SignedRequest::userId('not.a.request!', 'app-secret'));
        $this->assertNull(SignedRequest::userId(['array'], 'app-secret'));
        $this->assertNull(SignedRequest::userId($good, ''));
    }
}

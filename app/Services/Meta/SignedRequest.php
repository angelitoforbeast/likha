<?php

namespace App\Services\Meta;

/**
 * Meta's `signed_request` (the data deletion and deauthorize callbacks, spec 046 S7): base64url of
 * the HMAC-SHA256 signature, a dot, base64url of a JSON payload. Checked with the app's secret, in
 * constant time, with the algorithm the payload names; anything else is null. Untrusted until then.
 */
final class SignedRequest
{
    private const MAX_LENGTH = 8192;

    /**
     * The app-scoped Facebook user id the request is about, or null when it is not a valid request.
     */
    public static function userId(mixed $signedRequest, #[\SensitiveParameter] string $secret): ?string
    {
        if ($secret === '' || ! is_string($signedRequest) || strlen($signedRequest) > self::MAX_LENGTH
            || preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/', $signedRequest, $parts) !== 1) {
            return null;
        }

        $signature = self::decode($parts[1]);
        $payload = json_decode((string) self::decode($parts[2]), true);

        if ($signature === null || ! hash_equals(hash_hmac('sha256', $parts[2], $secret, true), $signature)) {
            return null;
        }

        if (! is_array($payload) || ! is_string($payload['algorithm'] ?? null) || strtoupper($payload['algorithm']) !== 'HMAC-SHA256') {
            return null;
        }

        return MetaId::isValid($payload['user_id'] ?? null) ? (string) $payload['user_id'] : null;
    }

    private static function decode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}

<?php

namespace App\Services\Meta;

/**
 * Checks Meta's X-Hub-Signature-256 header against the raw request body.
 */
final class WebhookSignature
{
    public static function isValid(string $rawBody, ?string $header, ?string $secret): bool
    {
        if ($secret === null || $secret === '') {
            return false;
        }

        // \z, not $: "$" would also accept a trailing newline.
        if ($header === null || preg_match('/\Asha256=([0-9a-f]{64})\z/', $header, $matches) !== 1) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $matches[1]);
    }
}

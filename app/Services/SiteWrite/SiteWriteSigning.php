<?php

namespace App\Services\SiteWrite;

/**
 * Spec 394: the write signature, shared with the Forbeast client (bot spec 097). Its own key: K is derived from the
 * write key (env FORBEAST_SITE_WRITES_KEY, the same value on the bot), so no read, identity or page-transfer signature
 * is ever a write signature, and the env value itself signs nothing.
 *
 * Signed text, one field per line: v1, POST, the path, the timestamp, the nonce, the actor (the site user id), the
 * Idempotency-Key, and the lowercase hex sha256 of the exact body bytes.
 */
final class SiteWriteSigning
{
    public const VERSION = '1';
    public const CONTEXT = 'forbeast-site-write-v1';
    public const PREFIX = '/api/gateway/site/writes/';
    public const ACTION = '/^[a-z0-9][a-z0-9-]{0,63}$/D';
    public const ACTOR = '/^[1-9][0-9]{0,18}$/D';
    public const NONCE = '/^[0-9a-f]{32}$/D';
    public const IDEMPOTENCY_KEY = '/^[A-Za-z0-9_-]{16,64}$/D';

    /** K: 32 raw bytes; null when no write key is set (writes are off). */
    public const MIN_KEY = 32;

    public static function key(#[\SensitiveParameter] mixed $writeKey): ?string
    {
        // At least MIN_KEY characters (the bot refuses a shorter one too): a short key is no key.
        return is_string($writeKey) && strlen($writeKey) >= self::MIN_KEY ? hash_hmac('sha256', self::CONTEXT, $writeKey, true) : null;
    }

    public static function text(string $path, string $timestamp, string $nonce, string $actor, string $idempotencyKey, string $body): string
    {
        return implode("\n", ['v1', 'POST', $path, $timestamp, $nonce, $actor, $idempotencyKey, hash('sha256', $body)]);
    }

    /** Lowercase hex of HMAC-SHA256(K, signed text). */
    public static function sign(#[\SensitiveParameter] string $k, string $text): string
    {
        return hash_hmac('sha256', $text, $k);
    }
}

<?php

namespace App\Services\SiteIdentity;

use App\Services\SiteRead\SiteReadSigning;

/**
 * Spec 379: the signature of the identity API, shared with the bot (Forbeast spec 090). The read API's scheme
 * (SiteReadSigning: headers, canonical query, signed text) with its own key: K = HMAC-SHA256(root, CONTEXT), so a read
 * signature never passes here and an identity signature never passes a read. The signed text is the bot's
 * ReadSigner::signedText byte for byte, and covers sha256 of the exact body bytes:
 *
 *   v1\nMETHOD\npath\ncanonical-query\ntimestamp\nnonce\nactor\nsha256hex(body)
 */
final class IdentitySigning
{
    public const VERSION = '1';
    public const CONTEXT = 'forbeast-site-identity-v1';
    public const PREFIX = '/api/gateway/site/identity/';
    /** The acting site user id: 0 (no one signed in yet, the sign-in calls) or a positive id of at most 19 digits. */
    public const ACTOR = '/^(0|[1-9][0-9]{0,18})$/D';

    /** K: 32 raw bytes. */
    public static function key(#[\SensitiveParameter] string $rootSecret): string
    {
        return hash_hmac('sha256', self::CONTEXT, $rootSecret, true);
    }

    public static function text(string $method, string $path, string $canonicalQuery, string $timestamp, string $nonce, string $actor, string $body): string
    {
        return SiteReadSigning::text($method, $path, $canonicalQuery, $timestamp, $nonce, $actor, hash('sha256', $body));
    }

    /** Lowercase hex of HMAC-SHA256(K, signed text). */
    public static function sign(string $k, string $text): string
    {
        return hash_hmac('sha256', $text, $k);
    }
}

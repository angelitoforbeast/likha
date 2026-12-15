<?php

namespace App\Services\SiteRead;

/**
 * Spec 357 section 2: the read signature shared with the Forbeast client (spec 075). Version 1 only.
 *
 * K is derived from the gateway's site-wide root secret, so reads are signed with a key that no other API accepts,
 * and the root secret itself never verifies a read. The canonical query makes the signature independent of the order
 * of the filters and of how they were percent-encoded, while refusing every form the two sides could read differently.
 */
final class SiteReadSigning
{
    public const VERSION = '1';
    public const CONTEXT = 'forbeast-site-read-v1';
    public const CURSOR_CONTEXT = 'cursor-v1';
    public const PATHS = ['replies' => '/api/gateway/site/reads/replies', 'results' => '/api/gateway/site/reads/results', 'nav' => '/api/gateway/site/reads/nav',
        'cpp' => '/api/gateway/site/reads/cpp',
        // The shared contract's page reads and spec 397's exports: the prefix; the signed path is the prefix, "/" and the key.
        'page' => '/api/gateway/site/reads/page', 'export' => '/api/gateway/site/reads/export'];

    /** A page key: lowercase letters, digits and dashes, 1 to 64. */
    public const KEY = '/^[a-z0-9][a-z0-9-]{0,63}$/D';

    /** The exact path a read of $route signs (for `page` and `export`, with the route's key), or null. */
    public static function pathOf(string $route, mixed $key): ?string
    {
        if (!isset(self::PATHS[$route])) return null;
        if ($route !== 'page' && $route !== 'export') return self::PATHS[$route];

        return is_string($key) && preg_match(self::KEY, $key) ? self::PATHS[$route] . '/' . $key : null;
    }

    /** K: 32 raw bytes. */
    public static function key(string $rootSecret): string
    {
        return hash_hmac('sha256', self::CONTEXT, $rootSecret, true);
    }

    /** The cursor key: derived from K, so a cursor is bound to the gateway that signed the read. */
    public static function cursorKey(string $k): string
    {
        return hash_hmac('sha256', self::CURSOR_CONTEXT, $k, true);
    }

    /**
     * The canonical query and the decoded parameters, or null when the raw query breaks a rule (the caller answers 401).
     * @return array{0: string, 1: array<string, string>}|null
     */
    public static function canonical(string $raw): ?array
    {
        if ($raw === '') return ['', []];
        $pairs = [];
        foreach (explode('&', $raw) as $part) {
            if ($part === '' || !str_contains($part, '=')) return null;
            [$name, $value] = explode('=', $part, 2);
            if ($name === '') return null;
            $name = self::decode($name);
            $value = self::decode($value);
            if ($name === null || $value === null || $name === '') return null;
            if (str_contains($name, '[') || str_contains($name, ']') || array_key_exists($name, $pairs)) return null;
            $pairs[$name] = $value;
        }
        $encoded = [];
        foreach ($pairs as $name => $value) $encoded[rawurlencode((string) $name)] = rawurlencode($value);
        uksort($encoded, 'strcmp');
        $out = [];
        foreach ($encoded as $name => $value) $out[] = $name . '=' . $value;

        return [implode('&', $out), array_map('strval', $pairs)];
    }

    /** One RFC 3986 decode: "+" stays "+"; a "%" without two hex digits, or bytes that aren't UTF-8, refuse it. */
    private static function decode(string $s): ?string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $s)) return null;
        $d = rawurldecode($s);

        return mb_check_encoding($d, 'UTF-8') ? $d : null;
    }

    public static function text(string $method, string $path, string $canonicalQuery, string $timestamp, string $nonce, string $actor, string $bodySha256): string
    {
        return implode("\n", ['v1', strtoupper($method), $path, $canonicalQuery, $timestamp, $nonce, $actor, $bodySha256]);
    }

    /** Lowercase hex of HMAC-SHA256(K, signed text). */
    public static function sign(string $k, string $text): string
    {
        return hash_hmac('sha256', $text, $k);
    }
}

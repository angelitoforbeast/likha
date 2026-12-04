<?php

namespace App\Services\SiteRead;

/**
 * Spec 354: which site this install is, for the read API's envelope and nonce keys. Taken only from the app's own
 * APP_URL, never from the request. An exact host list, because the older ForbeastSite::self() guess (any other host is
 * likha) would let a misconfigured install answer as the wrong site; an unknown host answers nothing (503).
 */
final class SiteIdentity
{
    public const HOSTS = [
        'likhaaitech.com' => 'likha',
        'www.likhaaitech.com' => 'likha',
        'incepxion.pro' => 'incepxion',
        'www.incepxion.pro' => 'incepxion',
    ];

    /** 'likha', 'incepxion', or null when the host isn't one of the two sites. */
    public static function current(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? (self::HOSTS[strtolower($host)] ?? null) : null;
    }
}

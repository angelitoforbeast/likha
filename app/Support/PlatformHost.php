<?php

namespace App\Support;

use Illuminate\Http\Request;
use Throwable;

/**
 * Amendments 441-1 and 441-2: the platform screens (/platform/companies, /platform/page-defaults) answer only on the
 * platform's own host (incepxion.pro): the host of the server's own company's address (Company::default(), its `url`
 * row) or of APP_URL, with or without `www.`, while no other company has that address. Any other host of this app
 * (likhaaitech.com, another company's own address) is 404 there, even for a platform admin. The bot's identity API is
 * not bound by this (it is signed per site, not a browser screen).
 */
final class PlatformHost
{
    public static function is(Request $request): bool
    {
        $host = self::bare('//' . trim((string) $request->getHost()));
        if ($host === '') return false;
        try {
            $default = Company::default();
            $own = self::bare(Company::url($default));
            foreach (array_keys(Company::companies()) as $co) {
                if ($co !== $default && self::bare(Company::url($co)) === $host && $own !== $host) return false;
            }
            $hosts = array_filter([$own, self::bare((string) config('app.url'))]);
        } catch (Throwable) {
            $hosts = array_filter([self::bare((string) config('app.url'))]);
        }

        return in_array($host, $hosts, true);
    }

    private static function bare(string $url): string
    {
        $h = mb_strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}

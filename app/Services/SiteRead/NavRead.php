<?php

namespace App\Services\SiteRead;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 357 section 6: the site's own active nav rows, read live (never a saved list), as label, relative path, section
 * and order. No role checks, ids, keys, icons or patterns: a link doesn't give access, the site's login, roles and IP
 * allowlist still decide when it is opened. A path that could leave the site, or be read as something else once decoded,
 * is left out; only how many were left out is logged.
 */
final class NavRead
{
    public const MAX_LINKS = 200;
    /** A path is decoded at most this many times; one that still changes after that is treated as unsafe. */
    private const DECODES = 3;

    /** @return array<int, array{label: string, path: string, section: ?string, order: int}>|null null = more than 200 */
    public function links(): ?array
    {
        $hasSection = Schema::hasColumn('nav_links', 'section');
        $rows = DB::table('nav_links')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->limit(self::MAX_LINKS + 1)
            ->get($hasSection ? ['label', 'route_url', 'sort_order', 'section'] : ['label', 'route_url', 'sort_order']);
        if ($rows->count() > self::MAX_LINKS) return null;

        $out = [];
        $left = 0;
        foreach ($rows as $r) {
            $path = (string) $r->route_url;
            $label = (string) $r->label;
            if (!self::safe($path) || !mb_check_encoding($label, 'UTF-8')) {
                $left++;
                continue;
            }
            $section = $hasSection && $r->section !== null ? (string) $r->section : null;
            $out[] = ['label' => $label, 'path' => $path, 'section' => $section !== null && mb_check_encoding($section, 'UTF-8') ? $section : null,
                'order' => (int) $r->sort_order];
        }
        if ($left > 0) Log::warning('site read nav: unsafe paths left out', ['count' => $left]);

        return $out;
    }

    /**
     * Exactly one leading "/", and no scheme, host, user info, backslash, control character, query, fragment or dot
     * segment, in the stored text or in any of its percent-decoded forms.
     */
    public static function safe(string $path): bool
    {
        $layer = $path;
        for ($i = 0; $i <= self::DECODES; $i++) {
            if (!self::layerSafe($layer)) return false;
            $next = rawurldecode($layer);
            if ($next === $layer) return true;
            $layer = $next;
        }

        return false;
    }

    private static function layerSafe(string $p): bool
    {
        if ($p === '' || strlen($p) > 255 || !mb_check_encoding($p, 'UTF-8')) return false;
        if ($p[0] !== '/' || str_starts_with($p, '//') || str_contains($p, '//')) return false;
        if (preg_match('/[\\\\?#:@]|\p{Cc}/u', $p)) return false;
        foreach (explode('/', $p) as $segment) {
            if ($segment === '.' || $segment === '..') return false;
        }

        return true;
    }
}

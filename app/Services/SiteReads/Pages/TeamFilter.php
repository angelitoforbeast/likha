<?php

namespace App\Services\SiteReads\Pages;

use App\Support\Company;

/**
 * Spec 393: the 389 team scope on a page read's rows. null = every page (the site page's own behaviour); a list of page
 * names = only those pages. In SQL by the page column (`IN`, the database's own comparison, as the page's company scope);
 * in PHP by Company::pageKey (case and spaces folded). An empty list keeps nothing.
 */
final class TeamFilter
{
    /** @param list<string>|null $pages */
    public static function sql($query, string $column, ?array $pages)
    {
        if ($pages === null) return $query;

        return $pages === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $pages);
    }

    /** @param list<string>|null $pages */
    public static function keeps(?array $pages, mixed $page): bool
    {
        if ($pages === null) return true;
        $key = Company::pageKey((string) $page);
        foreach ($pages as $p) {
            if (Company::pageKey($p) === $key) return true;
        }

        return false;
    }
}

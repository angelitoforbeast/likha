<?php

namespace App\Support\OrgChart;

use App\Support\Company;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 411 amendment 1: a team's pages on the site's own Marketing Summary (/owner/private) and CPP (/ads_manager/cpp)
 * pages. The list is TeamPages::visibleTo (one list per team: the pages it handles, sees and is counted on): a person in
 * a team sees only those pages, a Manager the teams under them; the CEO, the Owner and people not placed see every page
 * (null, the pages as before).
 *
 * Pages are matched by the CPP page's key: lower case with all whitespace removed, so a page without a Facebook page id
 * matches by name whatever the spelling of its rows (spaces, case), as the CPP and the hourly timeline match pages.
 */
final class TeamScope
{
    /** The signed-in person's team page names, or null for every page (no user, CEO/Owner, not placed, switch off). */
    public static function signedIn(): ?array
    {
        $user = Auth::user();
        if ($user === null) return null;
        // The CEO and the Owner see every page (TeamPages::resolve's first rule), read from the profile the page loads.
        if (\App\Support\AccountRoles::isCeoOrOwner($user->employeeProfile?->role)) return null;

        return TeamPages::visibleTo((int) $user->id, Company::ofUser($user));
    }

    /**
     * Spec 415: the signed-in person's team page names on the pages whose data is by page (Chatblast, sequences,
     * order-encode final), only while their company's "Page access follows the org chart" switch (spec 411 amendment 3)
     * is on; null (every page of the company, as before) while it is off.
     */
    public static function byChart(): ?array
    {
        $user = Auth::user();
        if ($user === null || !TeamPages::byChart(Company::ofUser($user))) return null;

        return self::signedIn();
    }

    /** Spec 415: as byChart(), the team's Facebook page ids (for reads by page id); null while the switch is off. */
    public static function byChartIds(): ?array
    {
        $user = Auth::user();
        if ($user === null) return null;
        $co = Company::ofUser($user);
        if (!TeamPages::byChart($co) || \App\Support\AccountRoles::isCeoOrOwner($user->employeeProfile?->role)) return null;

        return TeamPages::visibleIds((int) $user->id, $co);
    }

    /**
     * Spec 419 amendment 2: $names (signedIn() or byChart()) narrowed to the teams the request picks with the Team filter
     * (TeamFilter::requested). Only narrows: no team picked, or none the person reaches, gives $names unchanged. For the
     * screen's lists and reads, not for the checks on one page (those keep what the person sees).
     */
    public static function picked(?array $names): ?array
    {
        $user = Auth::user();
        $ids = TeamFilter::requested();
        if ($user === null || $ids === []) return $names;

        return TeamFilter::apply($names, $ids, $user);
    }

    /** Spec 419 amendment 2: as picked(), for Facebook page ids (byChartIds()). */
    public static function pickedIds(?array $ids): ?array
    {
        $user = Auth::user();
        $teams = TeamFilter::requested();
        if ($user === null || $teams === []) return $ids;

        return TeamFilter::applyIds($ids, $teams, $user);
    }

    /** Spec 415: a query on a page id column kept to $ids (null: no narrowing; none: no row). */
    public static function narrowIds($query, string $column, ?array $ids)
    {
        if ($ids === null) return $query;
        if ($ids === []) return $query->whereRaw('1 = 0');

        return $query->whereIn($column, $ids);
    }

    public static function key(mixed $page): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', (string) $page) ?? '', 'UTF-8');
    }

    /** @return array<string, true>|null the team's page keys (key()), null for every page */
    public static function keys(?array $names): ?array
    {
        if ($names === null) return null;
        $out = [];
        foreach ($names as $n) {
            $k = self::key($n);
            if ($k !== '') $out[$k] = true;
        }

        return $out;
    }

    /** Whether $page (a name or a page key) is one of the team's pages (null: every page). */
    public static function has(?array $names, mixed $page): bool
    {
        if ($names === null) return true;

        return isset(self::keys($names)[self::key($page)]);
    }

    /** $byPage (page name => anything) without the pages outside the team. */
    public static function byPage(?array $names, array $byPage): array
    {
        if ($names === null) return $byPage;
        $keys = self::keys($names);

        return array_filter($byPage, fn ($page) => isset($keys[self::key($page)]), ARRAY_FILTER_USE_KEY);
    }

    /** $rows (arrays or objects) without those whose $field names a page outside the team, as a list. */
    public static function rows(?array $names, iterable $rows, string $field): array
    {
        $out = [];
        $keys = self::keys($names);
        foreach ($rows as $r) {
            $page = is_array($r) ? ($r[$field] ?? '') : ($r->{$field} ?? '');
            if ($keys === null || isset($keys[self::key($page)])) $out[] = $r;
        }

        return $out;
    }

    /** Page names (a list) without those outside the team. */
    public static function names(?array $names, iterable $pages): array
    {
        $out = [];
        foreach ($pages as $p) {
            if (self::has($names, $p)) $out[] = $p;
        }

        return $out;
    }

    /**
     * The breakdown matrix (OwnerPrivateRead::breakdownMatrixFor) kept to the team's pages: its pages, and the item
     * filter's list to the items of those pages (as the bot's marketing-summary-breakdown read keeps it).
     */
    public static function breakdown(?array $names, array $data): array
    {
        if ($names === null) return $data;
        $data['pages'] = self::rows($names, $data['pages'] ?? [], 'page_key');
        $itemKey = fn ($i) => strtolower(trim((string) $i));
        $seen = [];
        foreach ($data['pages'] as $p) {
            if (isset($p['anchor_item'])) $seen[$itemKey($p['anchor_item'])] = true;
            foreach (($p['cells'] ?? []) as $cell) {
                if (is_array($cell) && isset($cell['item_name'])) $seen[$itemKey($cell['item_name'])] = true;
            }
        }
        $data['allItems'] = array_values(array_filter((array) ($data['allItems'] ?? []), fn ($i) => isset($seen[$itemKey($i)])));

        return $data;
    }

    /**
     * Narrows a query on a page name column to the team's pages, compared as key() in SQL (REPLACE of the usual
     * whitespace, LOWER). Null: no narrowing; none: no row.
     */
    public static function narrow($query, string $column, ?array $names)
    {
        if ($names === null) return $query;
        $keys = array_keys(self::keys($names));
        if ($keys === []) return $query->whereRaw('1 = 0');
        $driver = $query->getConnection()->getDriverName();
        if ($driver === 'pgsql') {
            $expr = "LOWER(REGEXP_REPLACE(COALESCE({$column},''), '\\s', '', 'g'))";
        } else {
            // MySQL: CHAR(n USING utf8mb4), so the text stays text (a binary string would not be lower-cased).
            [$tab, $lf, $cr] = array_map(fn (int $n) => $driver === 'mysql' ? "CHAR({$n} USING utf8mb4)" : "CHAR({$n})", [9, 10, 13]);
            $expr = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE({$column},''), ' ', ''), {$tab}, ''), {$lf}, ''), {$cr}, ''))";
        }

        return $query->whereRaw("{$expr} IN (" . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
    }
}

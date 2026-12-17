<?php

namespace App\Support\OrgChart;

use App\Support\Company;
use Illuminate\Http\Request;

/**
 * Spec 419 amendment 2: the "Team" filter of the screens scoped by team (CPP, Marketing Summary, chat inbox, chats,
 * macro orders, Chatblast, sequences, order-encode final, bookings).
 *
 * A person whose pages on a screen span two or more of the company's teams (a Manager over two teams, the CEO/Owner, a
 * role with "Sees all pages", anyone not narrowed) may pick one or more teams to see only those teams' pages. The filter
 * only narrows: the result is always (what the person already sees) ∩ (the picked teams' pages). A team the person does
 * not reach, or an id that is no team, is ignored; when no picked id is valid it is "All teams" (the list as given).
 *
 * The choice lives in the browser (localStorage, per person per screen; no table) and comes with each request as
 * `teams[]=<team box id>` (page loads, forms) or the `X-Team-Filter: <id>,<id>` header (the screen's own calls).
 */
final class TeamFilter
{
    public const PARAM = 'teams';
    public const HEADER = 'X-Team-Filter';
    /** The most ids read from one request (a company has far fewer teams). */
    private const MAX_IDS = 50;

    /**
     * The company's teams the person reaches on a screen: {id (the team's box id), name, pages (page names)}, in chart
     * order, only those with at least one page inside $visible (null: every page, so every team with a page).
     *
     * @param  list<string>|null  $visible  the page names the person sees on the screen (TeamScope), null for every page
     * @return list<array{id: string, name: string, pages: list<string>}>
     */
    public static function teamsFor(mixed $user, ?array $visible): array
    {
        $out = [];
        $keys = TeamScope::keys($visible);
        foreach (self::companyTeams($user) as $team) {
            $pages = $keys === null ? $team['pages'] : array_values(array_filter($team['pages'], fn ($p) => isset($keys[TeamScope::key($p)])));
            if ($pages !== []) $out[] = ['id' => $team['id'], 'name' => $team['name'], 'pages' => $pages];
        }

        return $out;
    }

    /** Whether the person gets the filter on a screen: their pages there span two or more teams. */
    public static function shows(mixed $user, ?array $visible): bool
    {
        return $user !== null && count(self::teamsFor($user, $visible)) >= 2;
    }

    /**
     * The page names a screen lists once the picked teams are applied: null in (every page) gives the picked teams' pages;
     * a list in gives the part of it in the picked teams. No valid team picked: $visible unchanged.
     *
     * @param  list<string>|null  $visible
     * @param  array<mixed>  $teamIds
     * @return list<string>|null
     */
    public static function apply(?array $visible, array $teamIds, mixed $user): ?array
    {
        $picked = self::picked(self::teamsFor($user, $visible), $teamIds);
        if ($picked === null) return $visible;
        $names = [];
        foreach ($picked as $team) {
            foreach ($team['pages'] as $p) $names[TeamScope::key($p)] ??= $p;
        }

        return array_values($names);
    }

    /**
     * As apply(), for reads by Facebook page id: null in gives the picked teams' page ids; a list in gives the part of it
     * whose page is in a picked team. No valid team picked: $visibleIds unchanged.
     *
     * @param  list<string>|null  $visibleIds
     * @param  array<mixed>  $teamIds
     * @return list<string>|null
     */
    public static function applyIds(?array $visibleIds, array $teamIds, mixed $user): ?array
    {
        $co = Company::ofUser($user);
        $byKey = TeamPages::companyPageIds($co);
        // The teams the person reaches by id: a team counts when one of its pages has an id inside $visibleIds.
        $seen = $visibleIds === null ? null : array_flip(array_map('strval', $visibleIds));
        $reached = [];
        foreach (self::companyTeams($user) as $team) {
            $ids = [];
            foreach ($team['pages'] as $p) {
                foreach ($byKey[Company::pageKey($p)] ?? [] as $id) {
                    if ($seen === null || isset($seen[(string) $id])) $ids[(string) $id] = true;
                }
            }
            // Every page: every team with a page is reached (one whose pages have no Facebook id then lists none).
            if ($ids !== [] || ($seen === null && $team['pages'] !== [])) $reached[] = ['id' => $team['id'], 'name' => $team['name'], 'pages' => array_keys($ids)];
        }
        $picked = self::picked($reached, $teamIds);
        if ($picked === null) return $visibleIds;
        $out = [];
        foreach ($picked as $team) {
            foreach ($team['pages'] as $id) $out[(string) $id] = true;
        }
        $out = array_map('strval', array_keys($out));
        usort($out, fn ($a, $b) => [strlen($a), $a] <=> [strlen($b), $b]);

        return $out;
    }

    /**
     * The team ids a request asks for: `teams[]` (or `teams=a,b`) in the query or body, else the X-Team-Filter header.
     * Only short id-like strings; at most MAX_IDS.
     *
     * @return list<string>
     */
    public static function requested(?Request $request = null): array
    {
        $request ??= request();
        if ($request === null) return [];
        $raw = $request->input(self::PARAM);
        if ($raw === null || $raw === '' || $raw === []) $raw = (string) $request->header(self::HEADER, '');
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $out = [];
        foreach ($list as $id) {
            if (!is_string($id) && !is_int($id)) continue;
            $id = trim((string) $id);
            if ($id !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1) $out[$id] = true;
            if (count($out) >= self::MAX_IDS) break;
        }

        return array_map('strval', array_keys($out));
    }

    /** The teams of $reached that $teamIds names; null when none (All teams). */
    private static function picked(array $reached, array $teamIds): ?array
    {
        $want = [];
        foreach ($teamIds as $id) {
            if (is_string($id) || is_int($id)) $want[(string) $id] = true;
        }
        if ($want === []) return null;
        $picked = array_values(array_filter($reached, fn ($t) => isset($want[$t['id']])));

        return $picked === [] ? null : $picked;
    }

    /** @var \WeakMap<object, array<string, list<array{id: string, name: string, pages: list<string>}>>>|null per request: company => its teams */
    private static ?\WeakMap $memo = null;

    /**
     * The company's teams as the chart holds them: {id, name, pages (page names, by OrgChart::teamPages)}. None while the
     * chart can't be read or has no team. Read once per request.
     *
     * @return list<array{id: string, name: string, pages: list<string>}>
     */
    private static function companyTeams(mixed $user): array
    {
        $co = Company::ofUser($user);
        $req = app()->bound('request') ? app('request') : null;
        self::$memo ??= new \WeakMap();
        if ($req !== null && isset(self::$memo[$req][$co])) return self::$memo[$req][$co];

        // The org chart's teams count only while the site's identity switch is on (as TeamPages::visibleTo, and the chart
        // page itself); off: no team, no filter, and the chart is not read.
        $chart = \App\Services\SiteIdentity\IdentitySwitch::enabled() ? OrgChartStore::read($co)[0] : null;
        $out = [];
        if ($chart !== null && $chart->teamBoxes() !== []) {
            $byTeam = $chart->teamPages(TeamPages::companyPages($co));
            foreach ($chart->teamBoxes() as $box) {
                $out[] = ['id' => $box, 'name' => (string) ($chart->meta($box)['team']['name'] ?? ''), 'pages' => array_values($byTeam[$box] ?? [])];
            }
        }
        if ($req !== null) self::$memo[$req] = [$co => $out] + (self::$memo[$req] ?? []);

        return $out;
    }

    /** @var \WeakMap<object, true>|null per request: a Team filter was drawn on the page */
    private static ?\WeakMap $drawn = null;

    /** The x-team-filter component tells that it drew the filter (the page's own script may then carry the choice). */
    public static function markDrawn(): void
    {
        $req = app()->bound('request') ? app('request') : null;
        if ($req === null) return;
        self::$drawn ??= new \WeakMap();
        self::$drawn[$req] = true;
    }

    /**
     * $code when a Team filter was drawn earlier on this page, else ''. A screen's script line that carries the choice
     * (e.g. on its own navigation) goes through this, so a page without the filter is byte for byte as before.
     */
    public static function onPage(string $code): string
    {
        $req = app()->bound('request') ? app('request') : null;

        return $req !== null && isset(self::$drawn[$req]) ? $code : '';
    }

    /** Forgets the per-request reads (a test that changes the chart within one request). */
    public static function flush(): void
    {
        self::$memo = null;
        self::$drawn = null;
    }
}

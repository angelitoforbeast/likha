<?php

namespace App\Support\OrgChart;

use App\Services\MetaAds\AdPages;
use App\Services\SiteIdentity\IdentitySwitch;
use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 389: the one place that says which of a company's pages a person sees by the org chart's teams.
 *
 * null means "every page of the company, no team rule" (the behaviour before 389); a list narrows it. In order:
 * - the identity switch is off, the person is an Owner or a CEO, the chart can't be read, has no org part or no team,
 *   the person's role maps to no level or to the top level, or the person sits in no box: null;
 * - else the teams the person reaches: the team of the nearest team box at or above their box, and every team box
 *   below it. None: null (not placed in a team yet, so nobody loses access until the CEO places them);
 * - their pages ("all pages" = every company page no other team lists); a manager level adds the pages in no team
 *   whose last team box is theirs or below it.
 * Only pages of the company's page list are ever returned. A person of another company, or a deactivated one, sees none.
 *
 * The company's pages are its pages with a Facebook page id (AdPages::pageList: the list the bot's reads and the CPP
 * read use), by page key (Company::pageKey).
 */
final class TeamPages
{
    /** @return array<int, string> page id => name (none before the page settings exist, as in a bare test database) */
    private static function pageList(string $co): array
    {
        return Schema::hasTable('page_settings') ? AdPages::pageList($co) : [];
    }

    /** @return array<string, string> page key => name, the company's pages, sorted by name */
    public static function companyPages(string $co): array
    {
        $out = [];
        foreach (self::pageList($co) as $name) {
            $key = Company::pageKey($name);
            if ($key !== '') $out[$key] ??= $name;
        }
        uasort($out, fn ($a, $b) => strnatcasecmp($a, $b));

        return $out;
    }

    /** @return array<string, list<string>> page key => the page's Facebook page ids */
    public static function companyPageIds(string $co): array
    {
        $out = [];
        foreach (self::pageList($co) as $id => $name) {
            $out[Company::pageKey($name)][] = (string) $id;
        }

        return $out;
    }

    /**
     * The page names $userId sees in $co (default: the person's company), or null for every page.
     *
     * @return list<string>|null
     */
    public static function visibleTo(int $userId, ?string $co = null): ?array
    {
        $keys = self::visibleKeys($userId, $co);
        if ($keys === null) return null;

        return array_values($keys);
    }

    /**
     * The Facebook page ids $userId sees in $co, ascending (the read API's list order), or null for every page.
     *
     * @return list<string>|null
     */
    public static function visibleIds(int $userId, string $co): ?array
    {
        $keys = self::visibleKeys($userId, $co);
        if ($keys === null) return null;
        $ids = self::companyPageIds($co);
        $out = [];
        foreach (array_keys($keys) as $key) {
            foreach ($ids[(string) $key] ?? [] as $id) $out[$id] = true;
        }
        $out = array_map('strval', array_keys($out));
        usort($out, fn ($a, $b) => [strlen($a), $a] <=> [strlen($b), $b]);

        return $out;
    }

    /** @return array<string, string>|null page key => name */
    private static function visibleKeys(int $userId, ?string $co): ?array
    {
        if (!IdentitySwitch::enabled()) return null;
        $co ??= Company::ofUser($userId);
        $person = People::find($co, $userId);
        if ($person === null || People::inactive($person['profile']?->status)) return [];
        [$chart] = OrgChartStore::read($co);
        if ($chart === null) return null; // unreadable: as before 389 (the page says the chart can't be read)

        return self::resolve($chart, $userId, $person['profile']?->role, self::companyPages($co));
    }

    /**
     * The rule itself, on a chart already read (no database).
     *
     * @param  array<string, string>  $companyPages  page key => name
     * @return array<string, string>|null page key => name, sorted by name; null for every page
     */
    public static function resolve(OrgChart $chart, int $userId, ?string $role, array $companyPages): ?array
    {
        if (AccountRoles::isCeoOrOwner($role) || !$chart->hasOrg() || $chart->teamBoxes() === []) return null;
        $level = $chart->roleLevel($role);
        $index = $chart->levelIndex($level);
        if ($index === null || $index === 0) return null;
        $box = $chart->boxOf($userId);
        if ($box === null) return null;
        $own = (string) $box['id'];

        $teams = [];
        $up = $chart->teamBoxOf($own);
        if ($up !== null) $teams[$up] = true;
        foreach ($chart->below($own) as $b) {
            if ($chart->meta((string) $b['id'])['team'] !== null) $teams[(string) $b['id']] = true;
        }
        if ($teams === []) return null;

        $byTeam = $chart->teamPages($companyPages);
        $out = [];
        foreach (array_keys($teams) as $team) {
            foreach ($byTeam[$team] ?? [] as $key => $name) $out[(string) $key] = $name;
        }
        if ($chart->isManagerLevel($level)) {
            $holders = $chart->holders($companyPages);
            foreach ($chart->held() as $key => $heldBy) {
                if (isset($holders[$key]) || !isset($companyPages[$key]) || $chart->box($heldBy) === null) continue;
                if ($heldBy === $own || in_array($own, $chart->above($heldBy), true)) $out[$key] = $companyPages[$key];
            }
        }
        uasort($out, fn ($a, $b) => strnatcasecmp($a, $b));

        return $out;
    }
}

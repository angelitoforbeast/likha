<?php

namespace App\Support\OrgChart;

use App\Services\MetaAds\AdPages;
use App\Services\SiteIdentity\IdentitySwitch;
use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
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
 * The company's pages, by page key (Company::pageKey):
 * - its pages with a Facebook page id (AdPages::pageList: the list the bot's reads and the CPP read use);
 * - spec 411: its pages without one, the pages its orders name (the Page Settings grid's order pages: macro_output.PAGE
 *   of the last 30 days, the company's orders by OrderPages::scope, the grid's own cached statement), when a page has at
 *   least MIN_ORDERS orders there and its name is not junk (orderPage()). Kept by name like the others; visibleIds()
 *   gives Facebook ids only, so such a page counts in visibleTo() (names) and never in the id reads.
 */
final class TeamPages
{
    /** Spec 411: orders a page without a Facebook page id needs in the grid's window to be listed (fewer: a typo or a test). */
    public const MIN_ORDERS = 5;

    /** Spec 411: the longest page name listed (a team keeps names of at most this length, OrgChart::team). */
    public const MAX_NAME = 255;

    /** @var \WeakMap<object, bool>|null per database connection (its PDO): the orders table exists */
    private static ?\WeakMap $orders = null;

    /** Whether macro_output exists, read once per database connection (as OrderPages::hasTable): no schema read per call. */
    private static function hasOrders(): bool
    {
        $pdo = \Illuminate\Support\Facades\DB::connection()->getPdo();
        self::$orders ??= new \WeakMap();
        if (!isset(self::$orders[$pdo])) self::$orders[$pdo] = Schema::hasTable('macro_output');

        return self::$orders[$pdo];
    }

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
        foreach (self::orderPages($co) as $key => $name) $out[$key] ??= $name;
        uasort($out, fn ($a, $b) => strnatcasecmp($a, $b));

        return $out;
    }

    /**
     * Spec 411: the company's pages without a Facebook page id: page key => name (the grid's most used spelling), from
     * the company's order pages. None without the orders table (a bare test database); a failed read lists none and is
     * logged (the pages with a Facebook id still are).
     *
     * @return array<string, string>
     */
    public static function orderPages(string $co): array
    {
        if (!self::hasOrders()) return [];
        try {
            $counts = app(\App\Services\PageSettingsGrid::class)->orderCounts($co);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ORG_CHART_ORDER_PAGES_FAILED', ['company' => $co, 'class' => get_class($e)]);

            return [];
        }
        $out = [];
        foreach ($counts as $key => $c) {
            $name = (string) ($c['name'] ?? '');
            if ((int) ($c['orders'] ?? 0) < self::MIN_ORDERS || !self::orderPage($name)) continue;
            $key = Company::pageKey($name);
            if ($key !== '') $out[$key] ??= $name;
        }

        return $out;
    }

    /**
     * Spec 411: an order page name that may be listed: not blank, at most MAX_NAME characters, valid text without control
     * characters, with a letter or a digit; not a company's "all pages" name, not the ads' placeholders ("Page <id>",
     * "Page (no page id)"), and not a test or dummy name ("test" or "dummy" as a word: "TEST", "Test Page", "test2";
     * not "Testosterone").
     */
    public static function orderPage(string $name): bool
    {
        $name = trim($name);
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > self::MAX_NAME) return false;
        if (preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $name) === 1 || preg_match('/[\p{L}\p{N}]/u', $name) !== 1) return false;
        if (in_array(Company::pageKey($name), array_map(fn ($n) => Company::pageKey($n), Company::allPages()), true)) return false;
        if ($name === AdPages::NO_PAGE_ID_NAME || preg_match('/^Page \d+$/iD', $name) === 1) return false;

        return preg_match('/(^|[^\p{L}])(test|dummy)([^\p{L}]|$)/iu', $name) !== 1;
    }

    /**
     * Spec 411: the company's pages for a team picker, sorted by name: {key, name, facebook_page_id (the lowest of the
     * page's ids, null for a page without one), team_box_id (the team holding it in $chart, or null)}.
     *
     * @return list<array{key: string, name: string, facebook_page_id: ?string, team_box_id: ?string}>
     */
    public static function pickerList(OrgChart $chart, string $co): array
    {
        $pages = self::companyPages($co);
        $ids = self::companyPageIds($co);
        $holders = $chart->holders($pages);
        $out = [];
        foreach ($pages as $key => $name) {
            $mine = $ids[(string) $key] ?? [];
            usort($mine, fn ($a, $b) => [strlen($a), $a] <=> [strlen($b), $b]);
            $out[] = ['key' => (string) $key, 'name' => $name, 'facebook_page_id' => $mine[0] ?? null, 'team_box_id' => $holders[(string) $key] ?? null];
        }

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
        $role = $person['profile']?->role;
        $byChart = self::byChart($co);
        [$chart] = OrgChartStore::read($co);
        // Unreadable: as before 389 (the page says the chart can't be read); with the amendment 3 switch on, closed
        // (no pages) for everyone but the CEO and the Owner.
        if ($chart === null) return $byChart && !AccountRoles::isCeoOrOwner($role) ? [] : null;

        // Spec 419: with the switch on, a role with "Sees all pages" sees every page (pages only, never routes).
        $seesAll = $byChart && RolePageAccess::seesAll($co, $role);

        return self::resolve($chart, $userId, $role, self::companyPages($co), $byChart, $seesAll);
    }

    /**
     * Spec 411 amendment 3: the company setting "Page access follows the org chart", the app_settings row
     * `company.<co>.org_chart.page_access_by_chart` (CompanySetting::companyKey; always the company's own row, like the
     * chart itself, never the plain key, so one company's switch is never another's). Unset or 0 = off, today's rule
     * (people not placed see every page). On: only the chart opens pages.
     */
    public const BY_CHART = 'org_chart.page_access_by_chart';

    public static function byChart(string $co): bool
    {
        try {
            return trim((string) DB::table('app_settings')->where('key', \App\Support\CompanySetting::companyKey(self::BY_CHART, $co))->value('value')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function setByChart(string $co, bool $on): void
    {
        $key = \App\Support\CompanySetting::companyKey(self::BY_CHART, $co);
        $now = now();
        if (self::byChart($co) !== $on) ChartLog::write($co, ChartLog::KIND_SWITCH, $on ? 'page_access_on' : 'page_access_off', 'Page access follows the org chart', $on ? 'Off' : 'On', $on ? 'On' : 'Off');
        if (DB::table('app_settings')->where('key', $key)->exists()) {
            DB::table('app_settings')->where('key', $key)->update(['value' => $on ? '1' : '0', 'updated_at' => $now]);
        } else {
            DB::table('app_settings')->insert(['key' => $key, 'value' => $on ? '1' : '0', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * The rule itself, on a chart already read (no database).
     *
     * @param  array<string, string>  $companyPages  page key => name
     * @return array<string, string>|null page key => name, sorted by name; null for every page
     */
    public static function resolve(OrgChart $chart, int $userId, ?string $role, array $companyPages, bool $byChart = false, bool $seesAll = false): ?array
    {
        if (AccountRoles::isCeoOrOwner($role)) return null;
        $level = $chart->roleLevel($role);
        $box = $chart->boxOf($userId);
        // Spec 435: a Team Leader's slot stands at its Team box (its line up, its team), as a Team Leader box does.
        $own = $box === null ? null : $chart->placeOf((string) $box['id']);
        if ($byChart) {
            // Spec 411 amendment 3 (the company's "page access follows the org chart" switch on): only the chart opens
            // pages. A box on the top level (its own level, else the role's) sees every page; a team member their
            // team's pages; a Manager the teams under them; anyone else (not placed, or placed with no team) none.
            // Spec 419: a role with "Sees all pages" sees every page wherever it sits (pages only, never routes); a box
            // connected to no box above it (a deleted line, or never connected) and not on the top level counts as not
            // placed: none.
            if ($seesAll) return null;
            if ($box === null) return [];
            $top = $chart->org()['levels'][0]['id'] ?? null;
            if ($top !== null && ($chart->meta((string) $box['id'])['level'] ?? $level) === $top) return null;
            if ($chart->box($own)['parent_id'] === null) return [];

            return self::teamsOf($chart, $own, $level, $companyPages) ?? [];
        }
        if (!$chart->hasOrg() || $chart->teamBoxes() === []) return null;
        $index = $chart->levelIndex($level);
        if ($index === null || $index === 0) return null;
        if ($box === null) return null;

        return self::teamsOf($chart, $own, $level, $companyPages);
    }

    /** The pages of the teams at or above box $own and below it (and a Manager's held pages); null when no team. */
    private static function teamsOf(OrgChart $chart, string $own, ?string $level, array $companyPages): ?array
    {
        $teams = [];
        $up = $chart->teamBoxOf($own);
        if ($up !== null) $teams[$up] = true;
        foreach ($chart->below($own) as $b) {
            // Spec 417: a joined Team Leader box below counts as its team (by the team's first box).
            $lead = $chart->leadOf((string) $b['id']);
            if ($lead !== null) $teams[$lead] = true;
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

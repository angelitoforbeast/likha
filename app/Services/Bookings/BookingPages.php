<?php

namespace App\Services\Bookings;

use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Services\MetaAds\AdPages;
use App\Support\Company;
use App\Support\PageType;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 412: the pages of a company the booking screens pick from. A page is named by its key (Company::pageKey), so a
 * page with no Facebook id works too: the company's page list (pages with a Facebook id), its pages with settings rows,
 * and the pages that already have services or staff. The page picker narrows them by the org chart's teams
 * (TeamPages::visibleTo, spec 389; null = every page). Spec 411 (org chart API and team pages) replaces that filter when
 * it lands: the one call to change is visibleTo() here. Spec 424: the picker and the flow API take Appointments pages
 * only (PageType: the page's own type, else its company's).
 */
class BookingPages
{
    /** @return array<string, string> page key => name, sorted by name */
    public static function ofCompany(string $co): array
    {
        $out = [];
        $add = function (?string $name) use (&$out, $co) {
            $name = trim((string) $name);
            $key = Company::pageKey($name);
            if ($key === '' || str_starts_with($key, Company::ALL_PAGE)) return;
            if (!isset($out[$key]) && Company::ofPage($name) === $co) $out[$key] = $name;
        };
        foreach (AdPages::pageList($co) as $name) $add($name);
        if (Schema::hasTable('page_settings')) {
            foreach (Company::scope(DB::table('page_settings')->where('active', true), 'page_name', $co)->distinct()->limit(2000)->pluck('page_name') as $n) $add($n);
        }
        foreach ([BookingService::class, BookingStaff::class] as $model) {
            $q = $model::query()->select('page_name')->distinct();
            Company::scopeHost($q, 'host_scope', $co);
            foreach ($q->limit(500)->pluck('page_name') as $n) $add($n);
        }
        uasort($out, fn ($a, $b) => strnatcasecmp($a, $b));

        return $out;
    }

    /** @return array<string, string> page key => name of the company's Appointments pages (spec 424) */
    public static function appointmentsOf(string $co): array
    {
        $all = self::ofCompany($co);
        $types = PageType::ofPages(array_values($all), $co);

        return array_filter($all, fn ($name) => ($types[$name] ?? null) === \App\Support\BusinessType::APPOINTMENTS);
    }

    /** @return array<string, string> the Appointments pages $userId may pick (their team's pages; every page for a CEO or Owner) */
    public static function forUser(int $userId, string $co): array
    {
        $all = self::appointmentsOf($co);
        $visible = self::visibleTo($userId, $co);
        if ($visible === null) return $all;
        $keys = array_flip(array_map(fn ($n) => Company::pageKey($n), $visible));

        return array_filter($all, fn ($name, $key) => isset($keys[$key]), ARRAY_FILTER_USE_BOTH);
    }

    /** The team rule (spec 389): null = every page. */
    public static function visibleTo(int $userId, string $co): ?array
    {
        return TeamPages::visibleTo($userId, $co);
    }

    /** The name of page $page (any spelling) among the pages $userId may pick, or null. */
    public static function pick(int $userId, string $co, mixed $page): ?string
    {
        $key = Company::pageKey(is_string($page) ? $page : '');
        if ($key === '') return null;

        return self::forUser($userId, $co)[$key] ?? null;
    }

    /** The name of $page when it is a page of $co (the flow API: any page of the company), else null. */
    public static function ofCompanyPage(string $co, mixed $page): ?string
    {
        $name = is_string($page) ? trim((string) preg_replace('/\s+/u', ' ', $page)) : '';
        if ($name === '' || mb_strlen($name) > 255 || str_starts_with(Company::pageKey($name), Company::ALL_PAGE)) return null;
        if (Company::ofPage($name) !== $co) return null;

        return self::appointmentsOf($co)[Company::pageKey($name)] ?? null;
    }
}

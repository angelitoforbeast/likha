<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\SiteIdentity\People;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamPages;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Specs 393/394: the signed site user of a page read or write. The person (active, of $co), their role as the site's
 * menu reads it, whether the menu shows them a page, their team's page names (spec 389) and a run "as them" (the Auth
 * user, so the services the web controllers call log, stamp and scope exactly as for the web page).
 */
final class SiteUser
{
    /** The active person $id of company $co, or null. */
    public static function find(string $co, mixed $id): ?User
    {
        $person = People::find($co, $id);
        if ($person === null || People::inactive($person['profile']?->status)) return null;

        return User::find((int) $person['user']->id);
    }

    /** The role as the menu reads it: the first employee profile's, spaces folded. */
    public static function role(User $user): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) ($user->employeeProfile?->role ?? '')));
    }

    /** The site menu shows $user the page of $navPath (the CEO and Owner always). */
    public static function mayOpen(User $user, string $navPath): bool
    {
        return NavAccess::allows(self::role($user), $navPath);
    }

    /**
     * Spec 389: the page names $user sees by their team, or null for every page of the company. [] = none (refused).
     *
     * @return list<string>|null
     */
    public static function teamPages(User $user, string $co): ?array
    {
        return TeamPages::visibleTo((int) $user->id, $co);
    }

    /**
     * Narrows $query to rows whose page name column is one of $names (whatever its case and surrounding spaces, as
     * Company::scope compares page names). Null = no narrowing.
     *
     * @param  list<string>|null  $names
     */
    public static function narrow($query, string $column, ?array $names)
    {
        if ($names === null) return $query;
        $keys = [];
        foreach ($names as $n) {
            $keys[Company::sqlKey($n)] = true;
            $keys[Company::pageKey($n)] = true;
        }
        $keys = array_values(array_filter(array_keys($keys), fn ($k) => $k !== ''));
        if ($keys === []) return $query->whereRaw('1 = 0');

        return $query->whereIn(DB::raw("LOWER(TRIM(COALESCE({$column},'')))"), $keys);
    }

    /**
     * Spec 398 (integration): a spec 394 page read inside the spec 393 controller. Runs $work as $user in the read's
     * company (as the 394 controller did, so the page's own role checks see the person), and answers a PageRefused as
     * the PageReadRefused the 393 controller turns into its error code.
     */
    public static function readAs(User $user, Closure $work): mixed
    {
        try {
            return self::runAs($user, Company::current(), $work);
        } catch (PageRefused $e) {
            throw new PageReadRefused($e->reason);
        }
    }

    /** Runs $work as $user (the Auth user) inside $co, then puts the previous Auth user back. */
    public static function runAs(User $user, string $co, Closure $work): mixed
    {
        $guard = Auth::guard();
        $before = $guard->user();
        $guard->setUser($user);
        try {
            return Company::runAs($co, $work);
        } finally {
            if ($before !== null) {
                $guard->setUser($before);
            } else {
                $guard->forgetUser();
            }
        }
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Spec 385 B.3: a company has at most one active Owner. The one read of who that is, for every place that gives the
 * Owner role or brings an Owner back (the identity API, /accounts/create, /assign-roles, users:set-owner). Scoped to the
 * company with UserCompanies::scope, never by an id range. Bounded: the employee profiles with the role Owner, of one
 * company (a handful of rows).
 */
final class CompanyOwners
{
    public const TAKEN = 'owner_taken';
    public const TAKEN_MESSAGE = 'This company already has an active Owner. A company has one Owner.';
    public const OTHER_COMPANY_MESSAGE = 'The Owner role is given only within your own company.';

    /**
     * The user ids of $co's active Owners other than $exceptUserId, in id order. With $lock, read as a locking read inside
     * the caller's transaction (the rows found stay locked until it ends).
     *
     * @return list<int>
     */
    public static function activeIds(string $co, int $exceptUserId = 0, bool $lock = false): array
    {
        $q = UserCompanies::scope(DB::table('employee_profiles as ep'), 'ep.user_id', $co)
            ->whereRaw("LOWER(TRIM(ep.role)) = 'owner'")
            ->where(fn ($w) => $w->whereNull('ep.status')->orWhereRaw("LOWER(TRIM(ep.status)) <> 'inactive'"))
            ->where('ep.user_id', '<>', $exceptUserId)
            ->orderBy('ep.user_id')
            ->limit(50);
        if ($lock) $q->lockForUpdate();

        return array_values(array_unique(array_map('intval', $q->pluck('ep.user_id')->all())));
    }

    /** Whether $co already has an active Owner other than $exceptUserId. */
    public static function taken(string $co, int $exceptUserId = 0, bool $lock = false): bool
    {
        return self::activeIds($co, $exceptUserId, $lock) !== [];
    }
}

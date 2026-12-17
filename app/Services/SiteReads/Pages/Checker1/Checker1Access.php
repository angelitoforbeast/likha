<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\User;
use App\Support\AccountRoles;
use App\Support\Roles;

/**
 * Spec 394: what the Checker 1 page shows a role (macro_output/index.blade.php), so the page read and the writes
 * show and accept exactly that: ITEM NAME and COD for the CEO, the Owner, Marketing - OIC and Data Encoder - OIC; the
 * STATUS LOGS column for everyone but a Data Encoder. The page reads the profile's role as stored.
 */
final class Checker1Access
{
    public const NAV = '/encoder/checker_1';

    /** The page's STATUS choices ('' = the blank choice). */
    public const STATUSES = ['', 'PROCEED', 'CANNOT PROCEED', 'ODZ'];

    /** The grid's editable columns, in the page's order (ITEM_NAME and COD only for canEditItemAndCod). */
    public const FIELDS = ['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY', 'STATUS', 'ITEM_NAME', 'COD'];

    public const ITEM_FIELDS = ['ITEM_NAME', 'COD'];

    private static function rawRole(User $user): ?string
    {
        return $user->employeeProfile?->role;
    }

    public static function canEditItemAndCod(User $user): bool
    {
        $role = self::rawRole($user);

        // Spec 419-5: the OIC roles of the marketing and encoding departments (Roles), as the two OICs before.
        return AccountRoles::isCeoOrOwner($role) || Roles::isMarketingOic($role) || Roles::isEncodingOic($role);
    }

    /** Spec 419-5: hidden from every encoding role but the OICs (Roles), as from the Data Encoder before. */
    public static function showsStatusLogs(User $user): bool
    {
        return !Roles::isEncodingStaff(self::rawRole($user));
    }

    /** @return list<string> the columns $user may see and edit */
    public static function fields(User $user): array
    {
        return self::canEditItemAndCod($user) ? self::FIELDS : array_values(array_diff(self::FIELDS, self::ITEM_FIELDS));
    }
}

<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * Spec 423: a page read whose site page is not opened by the role's menu but by its own rule (Supply Finance: a
 * per-user grant, SupplyAccess). SitePageReadController asks allowsPerson() in place of NavAccess::allows on navPath();
 * false is 403 `actor`. Every other check of the guard stays. Reads without this interface are unchanged.
 */
interface PageReadAccess
{
    /** Whether this person may read the page, by the page's own rule. */
    public function allowsPerson(User $user, string $role): bool;
}

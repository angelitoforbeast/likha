<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * The shared contract's generic read (GET /api/gateway/site/reads/page/{key}): one site page, read for the bot as the
 * signed site user. The controller checks the key, the parameters against rules(), the site user, NavAccess on navPath()
 * and the 389 team scope before read() runs, inside the key's time limit, and caps `data.rows`.
 */
interface PageRead
{
    public function key(): string;

    /** The site menu's route_url this read mirrors (NavAccess::allows on the site user's role). */
    public function navPath(): string;

    /** Laravel validation rules of the query parameters (no other parameter is accepted). */
    public function rules(): array;

    /**
     * The page's data. `data.rows` is the list the row cap counts. $params also holds `_team_pages`: the site user's
     * team pages (389), or null for every page.
     *
     * @return array<string, mixed>
     */
    public function read(array $params, User $siteUser): array;
}

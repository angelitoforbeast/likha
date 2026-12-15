<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * Shared contract (sections 393/395/...): one site page's data for the bot's own screens, read through
 * GET /api/gateway/site/reads/page/{key} (SitePageReadController, behind SiteReadGuard). Registered by key in
 * config/site_page_reads.php.
 *
 * Before read() runs, the controller has checked the signature, the signed `site_user` (an active person of the read's
 * company), NavAccess for navPath() with that person's role, and the parameters against rules(). read() answers what
 * the site page shows that person, from the same code the page runs (never a copy of its queries).
 *
 * Optional class constants the controller honours (spec 395):
 *   LIMIT_MS  the key's time limit in ms (default 4000, at most 15000)
 *   ROW_CAP   the most rows the key's list may hold (default 2000)
 *   ROWS      the data key that holds the list counted in meta.rows ('rows' by default; null: none)
 */
interface PageRead
{
    /** The key in the URL and the registry: lower case letters, digits and dashes. */
    public function key(): string;

    /** The site menu route_url this read mirrors (NavAccess decides who may read it). */
    public function navPath(): string;

    /** Laravel validation rules of the query parameters (site_user is the controller's, never a read's). */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $params  the validated parameters
     * @return array the page's data (JSON-safe)
     *
     * @throws PageReadRefused
     */
    public function read(array $params, User $siteUser): array;
}

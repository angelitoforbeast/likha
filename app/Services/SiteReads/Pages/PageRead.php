<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * Spec 393 (shared contract): one site page the bot reads through GET /api/gateway/site/reads/page/{key}. Registered in
 * config/site_page_reads.php. SitePageReadController checks, before read(): the parameters against rules() (and no
 * other names), the signed site user (an active person of the read's company), NavAccess on their role for navPath(),
 * and their team pages (spec 389). read() runs as the read's company, inside the read's time budget.
 */
interface PageRead
{
    /** The key in the path, e.g. "pending-rate". */
    public function key(): string;

    /** The site menu route_url this read mirrors, e.g. "/encoder/pending-rate". */
    public function navPath(): string;

    /** Laravel validation rules for the query parameters (site_user excluded). */
    public function rules(): array;

    /**
     * The page's data: the same rows and totals as the site page for the same filters. $params holds the validated
     * parameters and `_team_pages`, the page names of the person's team (spec 389), or null for every page.
     *
     * @throws PageReadRefused
     */
    public function read(array $params, User $siteUser): array;
}

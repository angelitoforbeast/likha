<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * Shared contract (specs 393/394): one site page's signed read, GET /api/gateway/site/reads/page/{key}, registered in
 * config/site_page_reads.php. The controller has checked the signature, the signed site user (active, of the read's
 * company), NavAccess::allows(their role, navPath()) and their team (spec 389) before read() runs; read() runs as that
 * user. It reuses the site page's own query (a service the web controller also calls), bounded and time-limited.
 *
 * read() answers the page's data. Its `rows` (a list) gives meta.rows, its `capped` (bool) meta.capped. A refusal is a
 * PageRefused.
 */
interface PageRead
{
    public function key(): string;

    /** The site menu route_url this read mirrors (nav_links.route_url). */
    public function navPath(): string;

    /** Laravel validation of the query parameters (site_user excluded); anything else is refused (422). */
    public function rules(): array;

    public function read(array $params, User $siteUser): array;
}

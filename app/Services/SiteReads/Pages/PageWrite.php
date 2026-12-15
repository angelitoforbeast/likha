<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * Shared contract (spec 394): one site page action, POST /api/gateway/site/writes/{action}, registered in
 * config/site_page_writes.php. SiteWriteGuard has checked the signature, nonce, switch and the acting site user; the
 * controller checks NavAccess::allows(their role, navPath()), their team (spec 389), the Idempotency-Key and rules()
 * before write() runs, as that user (Auth user and company), through the same service the web controller calls, so the
 * audit (logs, created_by, staff events) is the web page's. A refusal is a PageRefused.
 */
interface PageWrite
{
    public function action(): string;

    /** The site menu route_url of the page the action belongs to (nav_links.route_url). */
    public function navPath(): string;

    /** Laravel validation of the JSON body. */
    public function rules(): array;

    public function write(array $input, User $siteUser): array;
}

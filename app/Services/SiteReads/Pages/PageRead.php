<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * The shared contract's generic page read (GET /api/gateway/site/reads/page/{key}): one class per key, listed in
 * config/site_page_reads.php. SiteReadController::page checks the signature (SiteReadGuard), the signed site user, their
 * role against navPath() (NavAccess, the site menu's own rule) and their team before read() runs, validates the query
 * with rules() (nothing else reaches read()), and runs read() inside a time budget (QueryBudget).
 *
 * A class may declare `public const LIMIT_MS` (default QueryBudget::DEFAULT_MS) for its budget. It throws
 * PageReadRefused for a refusal (too_large, too_slow, filters, actor), never a partial answer.
 */
interface PageRead
{
    /** The key in the path, [a-z0-9_]. */
    public function key(): string;

    /** The site menu's route_url this read mirrors: a role may read it only when its menu shows that link. */
    public function navPath(): string;

    /** @return array<string, mixed> Laravel validation rules of the query parameters (site_user excepted). */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $params  the validated parameters
     * @return array{data: array<string, mixed>, rows: int, capped?: bool}
     */
    public function read(array $params, User $siteUser): array;
}

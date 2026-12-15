<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;

/**
 * Spec 397: a site page's file download for the bot (GET /api/gateway/site/reads/export/{key}), with the same checks as
 * PageRead. The answer is the site's own file, streamed back by the bot without keeping it.
 */
interface PageExport
{
    public function key(): string;

    public function navPath(): string;

    public function rules(): array;

    /** The export's whole time limit in ms (at most 15,000). */
    public function limitMs(): int;

    /**
     * The file, exactly as the site page's export sends it, or null when nothing matches. Over the row cap:
     * PageReadRefused too_large.
     *
     * @return array{filename: string, content: string, type: string}|null
     */
    public function export(array $params, User $siteUser): ?array;
}

<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\Pancake\Retrieve2Report;
use App\Support\Company;
use Illuminate\Support\Facades\Cache;

/**
 * Spec 396 S-396.2: the Retrieve export (Copy All) for the bot. The export is every row of the range with its chat text
 * (several MB for a month), so it can't pass the shared read's 1 MiB answer; this read answers a short-lived one-time
 * URL on the site instead (SiteExportController). The URL's only key is a random 256-bit token kept in the cache for
 * TTL seconds with the company, the person and the settled filters; the bot hands it to its browser, which fetches the
 * site's JSON directly, so the bot never holds the rows.
 */
final class RetrieveExportRead implements PageRead
{
    use CountsOwnRows;

    /** Spec 398: the 393 controller never cuts a list of this read (it refuses too_large itself). */
    public const ROWS = null;

    public const TTL = 120;

    public const CACHE_PREFIX = 'site-export:v1:';

    public function __construct(private readonly Retrieve2Report $report)
    {
    }

    public function key(): string
    {
        return 'retrieve_export';
    }

    public function navPath(): string
    {
        return '/pancake/retrieve2';
    }

    public function rules(): array
    {
        return RetrieveFilters::rules();
    }

    /** Spec 398: in the 393 controller, the data with its own row count (CountsOwnRows). */
    public function read(array $params, User $siteUser): array
    {
        return self::unwrap($this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $f = RetrieveFilters::settle($this->report, $params);
        // The company's own address (Company::url, the default company's is the app's); none set: no link.
        $base = Company::url(Company::current());
        if ($base === '') throw new PageReadRefused('unavailable');
        $token = bin2hex(random_bytes(32));
        $expires = now()->addSeconds(self::TTL);
        Cache::put(self::CACHE_PREFIX . $token, ['company' => Company::current(), 'user' => (int) $siteUser->getKey(), 'nav' => $this->navPath(),
            'filters' => $f], $expires);

        return ['rows' => 0, 'data' => [
            'url' => $base . '/api/gateway/site/exports/' . $token,
            'expires_at' => $expires->copy()->setTimezone('Asia/Manila')->format('Y-m-d\TH:i:sP'),
            'date_from' => $f['from'], 'date_to' => $f['to'],
        ]];
    }

}

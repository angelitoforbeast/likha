<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;
use App\Services\SiteReads\Pages\AsSiteUser;
use App\Services\SiteReads\Pages\PageReadRefused;

/**
 * Spec 395 key `marketing-summary-daily`: the Daily Summary (/owner/private/daily/data), per day and totals. CEO only,
 * as on the site (the page's own check). The page answers its errors as 200 with the error text; this read never
 * passes that on: it is `unavailable`.
 */
final class Daily extends MarketingSummaryRead
{
    /** Measured on live-sized data: 7 days 2.3-4.7 s; 31 days 16-20 s (over 15 s: see the result's pre-aggregation proposal). */
    public const LIMIT_MS = 12000;
    public const MAX_DAYS = 7;
    public const ROW_CAP = 400;
    public const ROWS = 'rows';

    public function key(): string
    {
        return 'marketing-summary-daily';
    }

    public function rules(): array
    {
        return self::rangeRules();
    }

    /** Spec 398: through MarketingSummaryRead::timed (team pages as keys, the late-answer check). */
    public function read(array $params, User $siteUser): array
    {
        return $this->timed($params, fn (array $params) => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        self::checkRange($params);
        // The Daily Summary is the whole company's, per day: someone the 389 teams narrow never reads it (the page serves
        // the CEO only, who is never narrowed; this is the second guard).
        if ($params['_team_pages'] !== null) throw new PageReadRefused('actor');
        $query = ['start_date' => $params['start_date'], 'end_date' => $params['end_date']];
        [, $data] = AsSiteUser::json(self::asPage($siteUser, '/owner/private/daily/data', $query, fn ($p, $r) => $p->dailyData($r)));
        if (array_key_exists('error', $data)) throw new PageReadRefused('unavailable');

        return $data;
    }
}

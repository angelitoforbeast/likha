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
    public const LIMIT_MS = 15000;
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

    public function read(array $params, User $siteUser): array
    {
        self::checkRange($params);
        $query = ['start_date' => $params['start_date'], 'end_date' => $params['end_date']];
        [, $data] = AsSiteUser::json(self::asPage($siteUser, '/owner/private/daily/data', $query, fn ($p, $r) => $p->dailyData($r)));
        if (array_key_exists('error', $data)) throw new PageReadRefused('unavailable');

        return $data;
    }
}

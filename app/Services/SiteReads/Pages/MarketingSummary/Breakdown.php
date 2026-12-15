<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;

/**
 * Spec 395 key `marketing-summary-breakdown`: the breakdown matrix (/owner/private/breakdown without a page: every page x
 * every date of the range, the primary item of each day with its settings), as its view gets it; `item` = the page's
 * item filter (one item name).
 */
final class Breakdown extends MarketingSummaryRead
{
    public const LIMIT_MS = 10000;
    public const ROW_CAP = 1000;
    public const ROWS = 'pages';

    public function key(): string
    {
        return 'marketing-summary-breakdown';
    }

    public function rules(): array
    {
        return self::rangeRules() + ['item' => ['sometimes', 'string', 'min:1', 'max:200']];
    }

    public function read(array $params, User $siteUser): array
    {
        self::checkRange($params);
        $query = ['start_date' => $params['start_date'], 'end_date' => $params['end_date']];
        if (isset($params['item'])) $query['items'] = [$params['item']];
        $data = self::asPage($siteUser, '/owner/private/breakdown', $query, function ($page, $r) {
            $page->checkAccess();

            return $page->breakdownMatrixFor($r);
        });
        $data['pages'] = self::teamRows($params['_team_pages'], $data['pages'] ?? [], 'page_key');

        return $data;
    }
}

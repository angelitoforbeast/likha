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
    /** Measured on live-sized data: 14 days 2.2 s warm, 9.6 s on a cold buffer pool. */
    public const LIMIT_MS = 12000;
    public const ROW_CAP = 1000;
    public const ROWS = 'pages';
    /** Every page x every day of the range: 7 days of 100 pages is ~380 KB, so 14 days stays under the 1 MiB answer. */
    public const MAX_DAYS = 14;

    public function key(): string
    {
        return 'marketing-summary-breakdown';
    }

    public function rules(): array
    {
        return self::rangeRules() + ['item' => ['sometimes', 'string', 'min:1', 'max:200']];
    }

    /** Spec 398: through MarketingSummaryRead::timed (team pages as keys, the late-answer check). */
    public function read(array $params, User $siteUser): array
    {
        return $this->timed($params, fn (array $params) => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        self::checkRange($params);
        $query = ['start_date' => $params['start_date'], 'end_date' => $params['end_date']];
        if (isset($params['item'])) $query['items'] = [$params['item']];
        $data = self::asPage($siteUser, '/owner/private/breakdown', $query, function ($page, $r) {
            $page->checkAccess();

            return $page->breakdownMatrixFor($r);
        });
        $team = $params['_team_pages'];
        $data['pages'] = self::teamRows($team, $data['pages'] ?? [], 'page_key');
        if ($team !== null) {
            // The item filter's list: only items of the team's pages (each day's item and the page's anchor item), matched
            // without case or outer spaces, as the list keeps one spelling of each item across all pages.
            $itemKey = fn ($i) => strtolower(trim((string) $i));
            $seen = [];
            foreach ($data['pages'] as $p) {
                if (isset($p['anchor_item'])) $seen[$itemKey($p['anchor_item'])] = true;
                foreach (($p['cells'] ?? []) as $cell) {
                    if (is_array($cell) && isset($cell['item_name'])) $seen[$itemKey($cell['item_name'])] = true;
                }
            }
            $data['allItems'] = array_values(array_filter((array) ($data['allItems'] ?? []), fn ($i) => isset($seen[$itemKey($i)])));
        }

        return $data;
    }
}

<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;
use App\Services\SiteReads\Pages\AsSiteUser;
use App\Services\SiteReads\Pages\PageReadRefused;

/**
 * Spec 395 key `marketing-summary-page`: one page's per-date breakdown (/owner/private/page-range-breakdown, what the
 * page's breakdown screen loads, and the bot's expanded row). A page outside the person's teams is refused `actor`.
 */
final class PageBreakdown extends MarketingSummaryRead
{
    public const LIMIT_MS = 8000;
    public const ROW_CAP = 400;
    public const ROWS = 'rows';

    public function key(): string
    {
        return 'marketing-summary-page';
    }

    public function rules(): array
    {
        return self::rangeRules() + ['page_key' => ['required', 'string', 'min:1', 'max:255']];
    }

    /** Spec 398: through MarketingSummaryRead::timed (team pages as keys, the late-answer check). */
    public function read(array $params, User $siteUser): array
    {
        return $this->timed($params, fn (array $params) => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        self::checkRange($params);
        if (!self::inTeam($params['_team_pages'], $params['page_key'])) throw new PageReadRefused('actor');
        $query = ['page_key' => $params['page_key'], 'start_date' => $params['start_date'], 'end_date' => $params['end_date']];
        [, $data] = AsSiteUser::json(self::asPage($siteUser, '/owner/private/page-range-breakdown', $query, fn ($p, $r) => $p->pageRangeBreakdown($r)));

        return $data;
    }
}

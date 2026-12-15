<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;
use App\Services\SiteReads\Pages\AsSiteUser;

/** Spec 395 key `marketing-summary-data`: /owner/private/data (the page summary by page) for the range and page filter. */
final class Data extends MarketingSummaryRead
{
    public const LIMIT_MS = 15000;
    public const ROW_CAP = 1000;
    public const ROWS = 'rows';

    public function key(): string
    {
        return 'marketing-summary-data';
    }

    public function rules(): array
    {
        return self::rangeRules() + ['page_name' => ['sometimes', 'string', 'min:1', 'max:255']];
    }

    public function read(array $params, User $siteUser): array
    {
        self::checkRange($params);
        $team = $params['_team_pages'];
        $page = $params['page_name'] ?? 'all';
        if ($page !== 'all' && !self::inTeam($team, $page)) throw new \App\Services\SiteReads\Pages\PageReadRefused('actor');
        $query = ['start_date' => $params['start_date'], 'end_date' => $params['end_date'], 'page_name' => $page];
        [, $data] = AsSiteUser::json(self::asPage($siteUser, '/owner/private/data', $query, fn ($p, $r) => $p->data($r)));
        if ($team !== null) $data['rows'] = self::teamRows($team, $data['rows'] ?? [], 'page_key');

        return $data;
    }
}

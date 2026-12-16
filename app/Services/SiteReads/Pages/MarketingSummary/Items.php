<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;
use App\Services\SiteReads\Pages\AsSiteUser;

/**
 * Spec 395 key `marketing-summary`: the page's table, /owner/private/item-summary exactly as the page asks for it
 * (async=1, for=owner_private): every page row with its numbers for the range, the 1D/3D/7D windows and the partial
 * date. While the range's days are still being computed the page's answer is 202 {status: calculating, ready, total},
 * and so is this read's (the bot asks again, as the page does).
 */
final class Items extends MarketingSummaryRead
{
    public const LIMIT_MS = 12000;
    public const ROW_CAP = 1000;
    public const ROWS = 'rows';

    public function key(): string
    {
        return 'marketing-summary';
    }

    public function rules(): array
    {
        return self::rangeRules() + [
            'partial_date' => ['sometimes', 'date_format:Y-m-d'],
            'view_as' => ['sometimes', 'in:ceo,marketing'],
        ];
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
        if (isset($params['partial_date'])) $query['partial_date'] = $params['partial_date'];
        if (isset($params['view_as'])) $query['view_as'] = $params['view_as'];
        $query += ['async' => '1', 'for' => 'owner_private'];

        [$status, $data] = AsSiteUser::json(
            self::asPage($siteUser, '/owner/private/item-summary', $query, fn ($page, $r) => $page->itemSummary($r)),
            true,
        );
        if ($status === 202) return $data + ['_status' => 202];

        $team = $params['_team_pages'];
        if ($team !== null) {
            $data['rows'] = self::teamRows($team, $data['rows'] ?? [], 'page_key');
            $data['skipped_pages'] = array_values(array_filter($data['skipped_pages'] ?? [], fn ($p) => self::inTeam($team, $p)));
            $data['skipped_count'] = count($data['skipped_pages']);
        }

        return $data;
    }
}

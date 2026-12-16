<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;
use App\Support\OwnerPrivateColumns;

/**
 * Spec 395 key `marketing-summary-columns`: what shapes the page's table for this person, as /owner/private builds it
 * (OwnerPrivateRead::indexData, from OwnerColumnSettingsController): the columns in catalog order for their view
 * (OwnerPrivateColumns::forPage, the page's defaultCols), the saved order and hidden columns for their role, the
 * conditional formatting by column, the breakeven %, today's fees, the role flags and view-as, and the page filter
 * list. Read only; no write.
 */
final class Columns extends MarketingSummaryRead
{
    public const LIMIT_MS = 4000;
    public const ROWS = null;

    public function key(): string
    {
        return 'marketing-summary-columns';
    }

    public function rules(): array
    {
        return ['view_as' => ['sometimes', 'in:ceo,marketing']];
    }

    /** Spec 398: through MarketingSummaryRead::timed (team pages as keys, the late-answer check). */
    public function read(array $params, User $siteUser): array
    {
        return $this->timed($params, fn (array $params) => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $query = isset($params['view_as']) ? ['view_as' => $params['view_as']] : [];
        $d = self::asPage($siteUser, '/owner/private', $query, function ($page) {
            $page->checkAccess();

            return $page->indexData();
        });
        $team = $params['_team_pages'];

        return [
            'columns' => OwnerPrivateColumns::forPage((bool) $d['effectiveIsCEO'], null, (bool) $d['claudeActionText']),
            'config' => $d['ownerPrivateColsConfig'],
            'formats' => (object) $d['colFormatRules'],
            'breakeven_pct' => $d['breakevenTargetPct'],
            'fees' => ['shipping' => $d['feeShipping'], 'cod_rate' => $d['feeCodRate'], 'vat_rate' => $d['feeVatRate']],
            'is_ceo' => (bool) $d['isCEO'],
            'is_marketing_oic' => (bool) $d['isMarketingOIC'],
            'view_as' => $d['viewAs'],
            'effective_is_ceo' => (bool) $d['effectiveIsCEO'],
            'claude_action_text' => (bool) $d['claudeActionText'],
            'pages' => array_values(array_filter(array_map('strval', is_array($d['pages']) ? $d['pages'] : $d['pages']->all()), fn ($p) => self::inTeam($team, $p))),
        ];
    }
}

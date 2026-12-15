<?php

namespace App\Services\SiteReads\Pages\MarketingSummary;

use App\Models\User;

/**
 * Spec 395 key `marketing-summary-edit-logs`: the RTS / COGS / promo edit log (/owner/private/edit-logs), 50 a page,
 * newest first, with the page's filters. CEO and Marketing - OIC, as on the site (the page's own check). The CEO value
 * columns stay the CEO's (isCeoView, as the view hides them). With a team scope the rows, totals, users and page list
 * are only the team's pages.
 */
final class EditLogs extends MarketingSummaryRead
{
    public const LIMIT_MS = 6000;
    public const ROW_CAP = 50;
    public const ROWS = 'rows';

    public function key(): string
    {
        return 'marketing-summary-edit-logs';
    }

    public function rules(): array
    {
        $text = ['sometimes', 'string', 'min:1', 'max:255'];

        return [
            'user' => $text, 'page' => $text, 'item' => $text,
            'from_date' => ['sometimes', 'date_format:Y-m-d'], 'to_date' => ['sometimes', 'date_format:Y-m-d'],
            'scope' => ['sometimes', 'in:rts,promo,cogs,cogs_ceo,all'],
            'source' => ['sometimes', 'in:owner_private,item_cogs,cogs_sync'],
            'changed_only' => ['sometimes', 'in:0,1'],
            'p' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /** Spec 398: through MarketingSummaryRead::timed (team pages as keys, the late-answer check). */
    public function read(array $params, User $siteUser): array
    {
        return $this->timed($params, fn (array $params) => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $team = $params['_team_pages'];
        unset($params['_team_pages']);
        // On the page `page` is both its page-name filter and the paginator's page number (Laravel's default name). Here
        // `page` is only the filter; the number is `p`, given to the paginator itself. The team's pages are kept before
        // paging, so the totals, the page count and the user and page lists are the team's too.
        $query = $params;
        unset($query['p']);
        $number = isset($params['p']) ? (int) $params['p'] : 1;
        $d = self::asPage($siteUser, '/owner/private/edit-logs', $query, function ($page, $r) use ($team, $number) {
            $page->checkLogsAccess();

            return $page->editLogsData($r, $team, $number);
        });
        $paged = $d['rows'];
        $rows = array_map(fn ($r) => (array) $r, $paged->items());
        if (!$d['isCeoView']) {
            $rows = array_map(fn ($r) => array_diff_key($r, array_flip(['old_item_value_ceo', 'new_item_value_ceo'])), $rows);
        }
        unset($d['rows']);

        return [
            'rows' => self::teamRows($team, $rows, 'page_name'),   // already the team's; kept as a second guard
            'page' => $paged->currentPage(),
            'last_page' => $paged->lastPage(),
            'total' => $paged->total(),
            'per_page' => $paged->perPage(),
            'all_users' => array_values(array_map('strval', $d['allUsers']->all())),
            'all_pages' => array_values(array_filter(array_map('strval', $d['allPages']->all()), fn ($p) => self::inTeam($team, $p))),
        ] + array_diff_key($d, array_flip(['allUsers', 'allPages']));
    }
}

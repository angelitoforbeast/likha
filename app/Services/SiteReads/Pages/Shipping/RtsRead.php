<?php

namespace App\Services\SiteReads\Pages\Shipping;

use App\Services\SiteReads\Pages\WholeTimeLimit;
use App\Models\User;
use App\Services\Jnt\RtsReport;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use Carbon\Carbon;

/**
 * Spec 397: /jnt_rts for the bot. `from` and `to` (Y-m-d) as the page: each optional (from: the 1st of this month, to:
 * today, Manila), over RtsReport::MAX_DAYS no rows and the page's notice. The rows are the page's groups in the order the
 * page shows them (its table sorts by RTS% high to low); the page's Search, Item (exact) and column filters work on these
 * rows in the bot as they do in the page's browser.
 */
class RtsRead implements PageRead, PageReadLimits, WholeTimeLimit
{
    public function key(): string
    {
        return 'rts';
    }

    public function navPath(): string
    {
        return '/jnt_rts';
    }

    public function rules(): array
    {
        return ['from' => ['bail', 'string', 'date_format:Y-m-d'], 'to' => ['bail', 'string', 'date_format:Y-m-d']];
    }

    public function maxRows(): int
    {
        return 5000;
    }

    public function limitMs(): int
    {
        return 8000;
    }

    public function read(array $params, User $siteUser): array
    {
        $from = $params['from'] ?? Carbon::now('Asia/Manila')->startOfMonth()->toDateString();
        $to = $params['to'] ?? Carbon::now('Asia/Manila')->toDateString();
        $out = app(RtsReport::class)->forTeam($params['_team_pages'] ?? null)->build($from, $to);
        $rows = collect($out['results'])->values()->all();
        // The page's table order (DataTables `order: [[8, 'desc']]`, RTS%), stable for ties; the cap keeps the top rows.
        $order = array_keys($rows);
        array_multisort(array_column($rows, 'rts_percent'), SORT_DESC, SORT_NUMERIC, $order, SORT_ASC, $rows);

        return [
            'from' => $from,
            'to' => $to,
            'notice' => $out['rangeNotice'] ?? null,
            'rows' => $rows,
            'full' => $out['full'] ?? null,
            'projection' => $out['projection'] ?? null,
            'item_options' => array_values($out['itemOptions'] ?? []),
        ];
    }
}

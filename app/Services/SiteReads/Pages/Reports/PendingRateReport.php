<?php

namespace App\Services\SiteReads\Pages\Reports;

use App\Services\SiteReads\Pages\TeamFilter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * /encoder/pending-rate's rows (EncoderPendingRateController), moved here in spec 393 so the page and the bot's page read
 * (PendingRateRead) use one query: per order date (ts_date, indexed) the orders by status and the two pending rates.
 */
final class PendingRateReport
{
    /**
     * @param  list<string>|null  $teamPages  spec 389 team scope (page read only); null = every page
     * @return Collection<int, object> ts_date, proceed, cannot_proceed, odz, blank, total, pending_rate, total_pending_rate
     */
    public static function rows(string $startDate, string $endDate, ?array $teamPages = null, bool $read = false): Collection
    {
        // Spec 368b: the orders of the signed-in user's company.
        $query = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE')
            ->selectRaw("
                ts_date,
                SUM(CASE WHEN STATUS = 'Proceed' THEN 1 ELSE 0 END) AS proceed_count,
                SUM(CASE WHEN STATUS = 'Cannot Proceed' THEN 1 ELSE 0 END) AS cannot_proceed_count,
                SUM(CASE WHEN STATUS = 'ODZ' THEN 1 ELSE 0 END) AS odz_count,
                SUM(CASE WHEN STATUS IS NULL OR TRIM(STATUS) = '' THEN 1 ELSE 0 END) AS blank_count,
                COUNT(*) AS total_count
            ")
            ->whereNotNull('ts_date')
            ->whereBetween('ts_date', [$startDate, $endDate]);
        TeamFilter::sql($query, 'PAGE', $teamPages);
        // Spec 393: the page read (not the page) is told to use the ts_date index.
        if ($read) TsDateIndex::force($query);
        $rows = $query->groupBy('ts_date')
            ->orderBy('ts_date', 'asc')
            ->get();

        // Add rates (avoid division by zero)
        return $rows->map(function ($r) {
            $total = (int) ($r->total_count ?? 0);
            $cannot = (int) ($r->cannot_proceed_count ?? 0);
            $odz = (int) ($r->odz_count ?? 0);

            $pendingRate = $total > 0 ? ($cannot / $total) * 100 : 0;
            $totalPendingRate = $total > 0 ? (($cannot + $odz) / $total) * 100 : 0;

            return (object) [
                'ts_date' => $r->ts_date,
                'proceed' => (int) ($r->proceed_count ?? 0),
                'cannot_proceed' => $cannot,
                'odz' => $odz,
                'blank' => (int) ($r->blank_count ?? 0),
                'total' => $total,
                'pending_rate' => $pendingRate,
                'total_pending_rate' => $totalPendingRate,
            ];
        });
    }
}

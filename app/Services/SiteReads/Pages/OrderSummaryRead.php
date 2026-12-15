<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\SiteReads\Pages\Reports\OrderSummaryReport;
use Carbon\Carbon;

/**
 * Spec 393: /encoder/summary for the bot (key order-summary). The page's filters: start and end date (both or neither;
 * neither = today; at most the page's 60 days) and one page name. Rows as the page lists them (dates as met, pages A to Z
 * within a date), with the page's TOTAL line and its "No Waybill" (PROCEED - matched, never below 0).
 */
final class OrderSummaryRead implements PageRead, PageReadLimits
{
    /** Order rows read at most (the page reads every order of the range); more is too_large. */
    public const MAX_ORDERS = 200000;

    public function key(): string
    {
        return 'order-summary';
    }

    public function navPath(): string
    {
        return '/encoder/summary';
    }

    public function rules(): array
    {
        return [
            'start_date' => ['required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['required_with:start_date', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'string', 'min:1', 'max:200'],
        ];
    }

    public function maxRows(): int
    {
        return 3000;
    }

    public function limitMs(): int
    {
        return 4000;
    }

    public function read(array $params, User $siteUser): array
    {
        $start = $params['start_date'] ?? now()->toDateString();
        $end = $params['end_date'] ?? $start;
        if ($start > $end) throw new PageReadRefused('filters');
        $startDate = Carbon::parse($start)->startOfDay();
        $endDate = Carbon::parse($end)->endOfDay();
        // The page's own limit, its own test.
        if ($startDate->diffInDays($endDate) > 60) throw new PageReadRefused('filters');
        $page = $params['page'] ?? null;

        ['summary' => $summary, 'totalCounts' => $t] = OrderSummaryReport::build($startDate, $endDate, $page, $params['_team_pages'] ?? null, self::MAX_ORDERS);

        $rows = [];
        foreach ($summary as $date => $pages) {
            foreach ($pages as $name => $c) {
                $rows[] = [
                    'date' => (string) $date,
                    'page' => (string) $name,
                    'total' => (int) $c['TOTAL'],
                    'proceed' => (int) $c['PROCEED'],
                    'cannot_proceed' => (int) $c['CANNOT PROCEED'],
                    'odz' => (int) $c['ODZ'],
                    'blank' => (int) $c['BLANK'],
                    'downloaded_by' => $c['downloaded_by'] === null ? null : (string) $c['downloaded_by'],
                    'downloaded_at' => $c['downloaded_at'] ? Carbon::parse($c['downloaded_at'])->format('Y-m-d H:i') : null,
                    'scanned_waybills' => (int) ($c['SCANNED_WAYBILLS'] ?? 0),
                    'matched_waybills' => (int) ($c['MATCHED_WAYBILLS'] ?? 0),
                    'no_waybill' => max(($c['PROCEED'] ?? 0) - ($c['MATCHED_WAYBILLS'] ?? 0), 0),
                ];
            }
        }

        return [
            'start_date' => $start,
            'end_date' => $end,
            'page' => $page,
            'rows' => $rows,
            'total' => [
                'total' => (int) $t['TOTAL'],
                'proceed' => (int) $t['PROCEED'],
                'cannot_proceed' => (int) $t['CANNOT PROCEED'],
                'odz' => (int) $t['ODZ'],
                'blank' => (int) $t['BLANK'],
                'scanned_waybills' => (int) $t['SCANNED_WAYBILLS'],
                'matched_waybills' => (int) $t['MATCHED_WAYBILLS'],
                'no_waybill' => max(($t['PROCEED'] ?? 0) - ($t['MATCHED_WAYBILLS'] ?? 0), 0),
            ],
        ];
    }
}

<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\SiteReads\Pages\Reports\PurchasesReport;
use Carbon\Carbon;

/**
 * Spec 393: /ads_manager/pancake-subscription-checker for the bot (key purchases): per page the ads' purchases and the
 * orders, A to Z, and the TOTAL line. The page's filter: from and to (both or neither; neither = today). The read allows
 * at most MAX_DAYS and reads the orders by the indexed ts_date range (PurchasesReport, $bounded). `diff_pct` is the page's
 * row colour measure: |purchases - orders| / orders x 100 (by purchases when there are no orders; 0 when both are 0).
 */
final class PurchasesRead implements PageRead, PageReadLimits
{
    public const MAX_DAYS = 31;
    public const MAX_ORDERS = 300000;

    public function key(): string
    {
        return 'purchases';
    }

    public function navPath(): string
    {
        return '/ads_manager/pancake-subscription-checker';
    }

    public function rules(): array
    {
        return [
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d'],
        ];
    }

    public function maxRows(): int
    {
        return 2000;
    }

    public function limitMs(): int
    {
        return 4000;
    }

    public function read(array $params, User $siteUser): array
    {
        $from = $params['from'] ?? now()->toDateString();
        $to = $params['to'] ?? $from;
        if ($from > $to) throw new PageReadRefused('filters');
        if ((int) round(Carbon::parse($from)->diffInDays(Carbon::parse($to))) + 1 > self::MAX_DAYS) throw new PageReadRefused('filters');

        ['rows' => $rows, 'totals' => $totals] = PurchasesReport::build($from, $to, true, $params['_team_pages'] ?? null, self::MAX_ORDERS);

        return ['from' => $from, 'to' => $to, 'rows' => array_map(fn ($r) => $r + ['diff_pct' => self::diff((int) $r['purchases'], (int) $r['orders'])], $rows),
            'total' => $totals];
    }

    /** The page's own formula (pancake-subscription-checker.blade.php). */
    public static function diff(int $purchases, int $orders): float
    {
        if ($orders > 0) return abs($purchases - $orders) / $orders * 100;
        if ($purchases > 0) return abs($purchases - $orders) / $purchases * 100;

        return 0.0;
    }
}

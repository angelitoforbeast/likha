<?php

namespace App\Services\SiteReads\Pages\Reports;

use App\Models\AdsManagerReport;
use App\Models\MacroOutput;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\TeamFilter;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * /ads_manager/pancake-subscription-checker's table (PancakeSubscriptionCheckerController), moved here in spec 393 so the
 * page and the bot's page read (PurchasesRead) use one set of queries: per page the ads' purchases and the orders.
 *
 * The page finds the orders by `TIMESTAMP LIKE '% d-m-Y'` per day, which reads the whole of macro_output. The page read
 * ($bounded) adds the indexed ts_date range (the trigger fills it from the same TIMESTAMP), so it reads only the range,
 * and caps the order rows ($cap, more: too_large). The page itself is unchanged.
 */
final class PurchasesReport
{
    /**
     * @param  list<string>|null  $teamPages  spec 389 team scope (page read only); null = every page
     * @return array{rows: list<array{page: string, purchases: int, orders: int}>, totals: array{purchases: int, orders: int}}
     */
    public static function build(string $from, string $to, bool $bounded = false, ?array $teamPages = null, ?int $cap = null): array
    {
        // Build list of days in 'd-m-Y' for macro_output TIMESTAMP LIKE filters
        $period   = CarbonPeriod::create(Carbon::parse($from), Carbon::parse($to));
        $datesDMY = [];
        foreach ($period as $d) {
            $datesDMY[] = $d->format('d-m-Y');
        }

        $normalize = fn($v) => strtolower(str_replace(' ', '', (string) $v));

        /**
         * 1) ADS SIDE (ads_manager_report)
         * Required fields: day (Y-m-d), page_name, purchases
         * Sum purchases per page within [from, to]
         */
        // Spec 368b: the signed-in user's company's pages only (ads and orders).
        $adsQuery = \App\Support\Company::scope(AdsManagerReport::query(), 'page_name')
            ->select(['day', 'page_name', 'purchases'])
            ->whereBetween('day', [$from, $to]);
        TeamFilter::sql($adsQuery, 'page_name', $teamPages);
        $adsRows = $adsQuery->get();

        $adsByPage = [];
        foreach ($adsRows as $r) {
            $key = $normalize($r->page_name);
            if (!isset($adsByPage[$key])) {
                $adsByPage[$key] = ['page' => (string) $r->page_name, 'purchases' => 0];
            }
            $adsByPage[$key]['purchases'] += (int) ($r->purchases ?? 0);
        }

        /**
         * 2) ORDERS SIDE (macro_output)
         * TIMESTAMP format: "H:i d-m-Y"
         * OR-like per day sa period
         */
        $ordersQuery = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')
            ->select(['TIMESTAMP', 'PAGE'])
            ->when(count($datesDMY) > 0, function ($q) use ($datesDMY) {
                $q->where(function ($qq) use ($datesDMY) {
                    foreach ($datesDMY as $dmy) {
                        $qq->orWhere('TIMESTAMP', 'like', '% ' . $dmy);
                    }
                });
            });
        if ($bounded) TsDateIndex::force($ordersQuery->whereBetween('ts_date', [$from, $to]));
        TeamFilter::sql($ordersQuery, 'PAGE', $teamPages);
        if ($cap !== null) $ordersQuery->limit($cap + 1);
        $ordersRows = $ordersQuery->toBase()->get();
        if ($cap !== null && $ordersRows->count() > $cap) throw new PageReadRefused('too_large');

        $ordersByPage = [];
        foreach ($ordersRows as $r) {
            $key = $normalize($r->PAGE);
            if (!isset($ordersByPage[$key])) {
                $ordersByPage[$key] = ['page' => (string) $r->PAGE, 'orders' => 0];
            }
            $ordersByPage[$key]['orders']++;
        }

        /**
         * 3) Merge pages + totals
         */
        $allKeys = collect(array_unique(array_merge(array_keys($adsByPage), array_keys($ordersByPage))))->values();

        $rows = [];
        $totalPurchases = 0;
        $totalOrders    = 0;

        foreach ($allKeys as $k) {
            $pageName  = $adsByPage[$k]['page'] ?? ($ordersByPage[$k]['page'] ?? $k);
            $purchases = $adsByPage[$k]['purchases'] ?? 0;
            $orders    = $ordersByPage[$k]['orders'] ?? 0;

            $rows[] = ['page' => $pageName, 'purchases' => $purchases, 'orders' => $orders];

            $totalPurchases += $purchases;
            $totalOrders    += $orders;
        }

        usort($rows, fn($a, $b) => strcasecmp($a['page'], $b['page']));

        return ['rows' => $rows, 'totals' => ['purchases' => $totalPurchases, 'orders' => $totalOrders]];
    }
}

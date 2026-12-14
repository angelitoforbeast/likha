<?php

namespace App\Support;

use App\Services\MetaAds\AdPages;
use App\Services\OrderEncode\OrderPages;

/**
 * Spec 368i (I1, I2), 368k: what one viewer sees, decided once per request and used by every part of /owner/private and
 * the campaign screens (orders, the day parts, the Delivered / RTS% expand, ad spend, the roster): the viewer's own
 * company. Everyone, the owner included, sees one company (spec 368k: no all-companies view; the owner, a CEO of the
 * server's company, sees the server's company). With one company on the server it is that company, and every helper here
 * sends exactly the SQL of before (no clause) and keeps the cache keys of before (cacheSuffix() is '').
 *
 * This class is the one place that decides what a viewer sees; a later narrowing (by role or team) belongs in of() and
 * the scope helpers here, not in the screens.
 */
final class CompanyView
{
    /** The view of $viewer: the viewer's own company (one company on the server: the current company, as before). */
    public static function of(mixed $viewer): string
    {
        return Company::single() ? Company::current() : Company::ofUser($viewer);
    }

    /** A cache key part per view: Company::cacheSuffix() ('' for the server's own company). */
    public static function cacheSuffix(string $view): string
    {
        return Company::cacheSuffix($view);
    }

    /** Orders (macro_output) of $view by order id (OrderPages::scope). */
    public static function orders($query, string $pageColumn, string $view)
    {
        return OrderPages::scope($query, $pageColumn, $view);
    }

    /** OrderPages::whereSql() for $view. */
    public static function ordersSql(string $alias, string $pageColumn, string $view): array
    {
        return OrderPages::whereSql($alias, $pageColumn, $view);
    }

    /**
     * Ad rows (ads_manager_reports) of $view (I2): by the row's company (host_scope, as AdPages::host() writes it; NULL =
     * the server's own company) once the column is there, else by page name (Company::scope, as before 368c-2). One
     * company on the server: $query as it is. $prefix: the table's alias with its dot ("a."), '' for none. $table: the ad
     * table read (spec 368j: ad_campaign_creatives too), whose host_scope column is checked.
     */
    public static function ads($query, string $view, string $prefix = '', string $table = 'ads_manager_reports')
    {
        if (Company::single()) return $query;

        return AdPages::has($table, 'host_scope')
            ? Company::scopeHost($query, $prefix . 'host_scope', $view)
            : Company::scope($query, $prefix . 'page_name', $view);
    }

    /**
     * Spec 380: the page names of $view's ad rows, trimmed, distinct and sorted (the page filter of /owner/private and
     * /item; the same list as SELECT DISTINCT TRIM(page_name) … ORDER BY page_name). The inner DISTINCT names only index
     * columns, (host_scope, page_name) when the rows carry their company, so MySQL reads it with a loose index scan of the
     * (host_scope, page_name) index (the page_name index with one company) instead of every row; TRIM runs on its few
     * hundred rows.
     *
     * @return array<int, string>
     */
    public static function adPageNames(string $view): array
    {
        $trim = \Illuminate\Support\Facades\DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';
        $cols = !Company::single() && AdPages::has('ads_manager_reports', 'host_scope') ? ['host_scope', 'page_name'] : ['page_name'];
        $inner = self::ads(\Illuminate\Support\Facades\DB::table('ads_manager_reports'), $view)
            ->whereNotNull('page_name')->select($cols)->distinct();

        return \Illuminate\Support\Facades\DB::query()->fromSub($inner, 'p')
            ->selectRaw("$trim(page_name) AS page_name")->distinct()->orderBy('page_name')
            ->pluck('page_name')->toArray();
    }
}

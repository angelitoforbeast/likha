<?php

namespace App\Support;

use App\Services\MetaAds\AdPages;
use App\Services\OrderEncode\OrderPages;

/**
 * Spec 368i (I1, I2): what one viewer of /owner/private sees, decided once per request and used by every part of the
 * screen (orders, the day parts, the Delivered / RTS% expand, ad spend): ALL (every company: the owner, while two or
 * more companies are on the server), or one company (anyone else: another company's CEO, the staff of a company). With
 * one company on the server it is that company, and every helper here sends exactly the SQL of before (no clause) and
 * keeps the cache keys of before (cacheSuffix() is '').
 */
final class CompanyView
{
    /** Every company (the owner). Never a company slug. */
    public const ALL = '*';

    /** The view of $viewer: ALL for the owner with two or more companies (ViewerRows::companyOf null), else the company. */
    public static function of(mixed $viewer): string
    {
        $co = ViewerRows::companyOf($viewer);
        if ($co !== null) return $co;

        return Company::single() ? Company::current() : self::ALL;
    }

    /** A cache key part per view: Company::cacheSuffix() for a company ('' for the server's own), ':*' for ALL. */
    public static function cacheSuffix(string $view): string
    {
        return $view === self::ALL ? ':' . self::ALL : Company::cacheSuffix($view);
    }

    /** The company of $view, or null for ALL (no clause). */
    public static function company(string $view): ?string
    {
        return $view === self::ALL ? null : $view;
    }

    /** Orders (macro_output) of $view by order id (OrderPages::scope); ALL: $query as it is. */
    public static function orders($query, string $pageColumn, string $view)
    {
        return $view === self::ALL ? $query : OrderPages::scope($query, $pageColumn, $view);
    }

    /** OrderPages::whereSql() for $view: ['', []] for ALL (no clause). */
    public static function ordersSql(string $alias, string $pageColumn, string $view): array
    {
        return $view === self::ALL ? ['', []] : OrderPages::whereSql($alias, $pageColumn, $view);
    }

    /**
     * Ad rows (ads_manager_reports) of $view (I2): by the row's company (host_scope, as AdPages::host() writes it; NULL =
     * the server's own company) once the column is there, else by page name (Company::scope, as before 368c-2). ALL, or
     * one company on the server: $query as it is. $prefix: the table's alias with its dot ("a."), '' for none. $table: the
     * ad table read (spec 368j: ad_campaign_creatives too), whose host_scope column is checked.
     */
    public static function ads($query, string $view, string $prefix = '', string $table = 'ads_manager_reports')
    {
        if ($view === self::ALL || Company::single()) return $query;

        return AdPages::has($table, 'host_scope')
            ? Company::scopeHost($query, $prefix . 'host_scope', $view)
            : Company::scope($query, $prefix . 'page_name', $view);
    }
}

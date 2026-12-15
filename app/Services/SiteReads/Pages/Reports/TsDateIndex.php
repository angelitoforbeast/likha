<?php

namespace App\Services\SiteReads\Pages\Reports;

use Illuminate\Support\Facades\DB;

/**
 * Spec 393: on MySQL/MariaDB a page read's macro_output statement is told to use the ts_date index. The read always has a
 * ts_date range, but for a range over about a fifth of the table MySQL's own choice is a full scan (measured on 2 M
 * made-up orders: pending rate 31 days 7.0 s scanning, 1.8 s on the index). The site pages' own statements are unchanged.
 */
final class TsDateIndex
{
    public const NAME = 'macro_output_ts_date_index';

    /** @template Q of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder @param Q $query @return Q */
    public static function force($query)
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $query->forceIndex(self::NAME);

        return $query;
    }
}

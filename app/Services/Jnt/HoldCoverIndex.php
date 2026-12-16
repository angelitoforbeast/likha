<?php

namespace App\Services\Jnt;

use App\Support\IndexHint;

/**
 * Spec 410: /jnt/hold reads the orders of its range from idx_macro_output_hold_cover (ts_date, PAGE, ITEM_NAME, waybill,
 * TIMESTAMP; the later/ migration 2026_12_17_410000), which holds every column the hold statements read, so no order row
 * is looked up. MySQL's own choice for the range is the narrower macro_output_ts_date_index plus a lookup of every order
 * row (seen on the local copy: it does not weigh the wide rows), so the statement names the index, on MySQL/MariaDB only
 * and only once the index is there (IndexHint). Before the migration runs the statement is as before.
 */
final class HoldCoverIndex
{
    public const TABLE = 'macro_output';
    public const NAME = 'idx_macro_output_hold_cover';

    /** @template Q of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder @param Q $query @return Q */
    public static function force($query)
    {
        return IndexHint::force($query, self::TABLE, self::NAME);
    }
}

<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Raw supply_orders reads outside /finance/supply (the /item stock and supplier reads) leave hidden (soft-deleted)
 * orders out, as they left out deleted orders before delete became reversible (spec 364). Does nothing while the
 * deleted_at column does not exist yet.
 */
class LiveSupplyOrders
{
    public static function only(Builder $query, string $alias = 'o'): Builder
    {
        if (Schema::hasColumn('supply_orders', 'deleted_at')) {
            $query->whereNull($alias . '.deleted_at');
        }

        return $query;
    }
}

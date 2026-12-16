<?php

namespace App\Models\Concerns;

use App\Support\Company;
use App\Support\HostColumn;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 415: BelongsToCompany (spec 368: reads see the current company's rows, a new row gets the current company) for a
 * table that receives host_scope in a later migration: until the column is there (code released before its migration),
 * reads and writes are as before. Background work that reads by an id it already checked uses
 * withoutGlobalScope('company').
 */
trait BelongsToCompanyWhenMigrated
{
    public static function bootBelongsToCompanyWhenMigrated(): void
    {
        static::addGlobalScope('company', function (Builder $q) {
            if (HostColumn::has($q->getModel()->getTable())) Company::scopeHost($q, $q->getModel()->qualifyColumn('host_scope'));
        });
        static::creating(function ($model) {
            if ($model->getAttribute('host_scope') === null && ($v = Company::hostValue()) !== null && HostColumn::has($model->getTable())) {
                $model->setAttribute('host_scope', $v);
            }
        });
    }
}

<?php

namespace App\Models\Concerns;

use App\Support\Company;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 368 (S-368.E): a row of a company table (host_scope NULL = the server's default company).
 * Reads see the current company's rows; a new row gets the current company. With one company on the server nothing
 * changes: no clause is added and new rows keep host_scope NULL.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $q) {
            Company::scopeHost($q, $q->getModel()->qualifyColumn('host_scope'));
        });
        static::creating(function ($model) {
            if ($model->getAttribute('host_scope') === null && ($v = Company::hostValue()) !== null) $model->setAttribute('host_scope', $v);
        });
    }
}

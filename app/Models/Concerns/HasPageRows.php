<?php

namespace App\Models\Concerns;

use App\Support\Company;
use App\Support\PageRows;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 368m: a model of a page-level table with a host_scope column (PageRows). Reads see the current company's rows;
 * a new row gets the current company's host_scope. One company: no clause and no column, the SQL of before. Before the
 * migration: the page-name scope of 368b (as BelongsToCompanyPage).
 */
trait HasPageRows
{
    public static function bootHasPageRows(): void
    {
        static::addGlobalScope('company', function (Builder $q) {
            $model = $q->getModel();
            PageRows::scope($q, $model->getTable(), null, $model->qualifyColumn('host_scope'), $model->qualifyColumn($model->companyPageColumn ?? 'page_name'));
        });
        static::creating(function ($model) {
            foreach (PageRows::hostColumns($model->getTable()) as $k => $v) {
                if ($model->getAttribute($k) === null) $model->setAttribute($k, $v);
            }
        });
    }

    /** May the current company write a row of $page? Its own page or a shared channel; no page: the server's company. */
    public static function ownsPage(?string $page): bool
    {
        $page = trim((string) $page);

        return $page === '' ? Company::isDefault() : Company::ownsPageRows($page);
    }
}

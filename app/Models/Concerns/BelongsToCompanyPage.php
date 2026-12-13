<?php

namespace App\Models\Concerns;

use App\Support\Company;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 368d slice D: a row of a table whose company is the company of its page (a `page_name` column, no host_scope).
 * Reads see the rows of the current company's pages only (Company::scope: the server's company also keeps the rows with
 * no page). With one company on the server no clause is added, so the SQL stays as today. The column can be changed
 * with a `companyPageColumn` property.
 */
trait BelongsToCompanyPage
{
    public static function bootBelongsToCompanyPage(): void
    {
        static::addGlobalScope('company', function (Builder $q) {
            $model = $q->getModel();
            Company::scope($q, $model->qualifyColumn($model->companyPageColumn ?? 'page_name'));
        });
    }

    /**
     * May the current company write a row of $page? Its own page, or (the server's company only) no page, as the read
     * scope keeps them. An import skips the other rows, so it never changes or adds rows of another company's page. With
     * one company this is always true and reads nothing.
     */
    public static function ownsPage(?string $page): bool
    {
        $page = trim((string) $page);

        return $page === '' ? Company::isDefault() : Company::ownsPage($page); // spec 368m: a shared channel too
    }
}

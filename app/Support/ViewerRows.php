<?php

namespace App\Support;

/**
 * Spec 368e slice E2 (D12): rows kept by the company of the people on them (a task's owner and creator, a checklist task's
 * creator and assignees, a playbook problem's creator), seen by a viewer: a row when one of its people is a user of the
 * viewer's company (spec 368l, "sariling company lang": the owner too, who sees the server's company). A row with no person at all is the
 * server's own company's (as UserCompanies counts a row without a user). With one company on the server
 * (Company::single()) nothing is read and no clause is added, as UserCompanies::forViewer.
 */
final class ViewerRows
{
    /**
     * Null when $viewer sees every row (one company on the server: nothing read, no clause); else the viewer's company
     * (spec 368l: the owner too). The one place these screens decide what a viewer sees: a later narrowing (by role or
     * team) belongs here.
     */
    public static function companyOf(mixed $viewer): ?string
    {
        if (Company::single()) return null;

        return Company::ofUser($viewer);
    }

    /**
     * Keeps the rows of $query that $viewer sees: a user id in one of $columns, or (Eloquent) a user of $relation (a
     * relation to users), is a user of the viewer's company. One company: $query as it is.
     *
     * @param array<int, string> $columns columns holding a user id
     */
    public static function scope($query, array $columns, mixed $viewer, ?string $relation = null)
    {
        return self::scopeCompany($query, $columns, self::companyOf($viewer), $relation);
    }

    /**
     * Spec 368e merge: scope() for a company rather than a viewer (background work with no signed-in person, such as the
     * AI follow-up run): the rows of $co's people. Null $co: $query as it is. self::forCurrent() gives the current company,
     * or null with one company.
     *
     * @param array<int, string> $columns columns holding a user id
     */
    public static function scopeCompany($query, array $columns, ?string $co, ?string $relation = null)
    {
        if ($co === null) return $query;
        $key = fn ($r) => $r->getModel()->getQualifiedKeyName();
        if (Company::isDefault($co)) {
            // The server's own company: every user without another company's row, and the rows with no person.
            $foreign = Company::otherUsers($co);
            if ($foreign === []) return $query;

            return $query->where(function ($w) use ($columns, $relation, $foreign, $key) {
                foreach ($columns as $c) $w->orWhere(fn ($x) => $x->whereNotNull($c)->whereNotIn($c, $foreign));
                if ($relation !== null) $w->orWhereHas($relation, fn ($r) => $r->whereNotIn($key($r), $foreign));
                $w->orWhere(function ($x) use ($columns, $relation) {
                    foreach ($columns as $c) $x->whereNull($c);
                    if ($relation !== null) $x->whereDoesntHave($relation);
                });
            });
        }
        $own = Company::users($co);
        if ($own === []) return $query->whereRaw('1 = 0');

        return $query->where(function ($w) use ($columns, $relation, $own, $key) {
            foreach ($columns as $c) $w->orWhereIn($c, $own);
            if ($relation !== null) $w->orWhereHas($relation, fn ($r) => $r->whereIn($key($r), $own));
        });
    }

    /** The current company for scopeCompany(), or null with one company on the server (nothing read, no clause). */
    public static function forCurrent(): ?string
    {
        return Company::single() ? null : Company::current();
    }

    /**
     * True when $viewer sees a row whose people are $userIds (a list, or a callable returning it, called only when a check
     * is needed: one company reads nothing). Same rule as scope().
     *
     * @param iterable<mixed>|callable $userIds
     */
    public static function sees(iterable|callable $userIds, mixed $viewer): bool
    {
        $co = self::companyOf($viewer);
        if ($co === null) return true;
        $ids = [];
        foreach (is_callable($userIds) ? $userIds() : $userIds as $id) {
            if ((int) $id > 0) $ids[(int) $id] = true;
        }
        if ($ids === []) return Company::isDefault($co);
        foreach (array_keys($ids) as $id) {
            if (Company::ofUser($id) === $co) return true;
        }

        return false;
    }

    /**
     * Spec 368e E2.4: a screen of server-wide settings (allowed IPs, roles). With two or more active companies only the
     * owner may open it; anyone else gets 404. One active company: nothing is checked.
     */
    public static function ownerOnlyWhenShared(mixed $viewer): void
    {
        if (Company::hidesUnowned() && !CompanyNoOwner::isOwner($viewer)) abort(404);
    }
}

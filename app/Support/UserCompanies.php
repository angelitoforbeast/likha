<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c (slice 4): rows kept by the company of the user who made them (an upload run, an employee profile), without
 * reading every user id. Only the users with a company row (app_settings `company.user.<id>`) are read; a user without
 * one belongs to the server's default company, so:
 * - the default company keeps every row except those of the other companies' users (whereNotIn, plus the rows without
 *   a user);
 * - another company keeps the rows of its own users (whereIn of its tagged users only).
 * With one company on the server (Company::single()) nothing is read and no clause is added.
 */
final class UserCompanies
{
    /** @return array<int, int> the ids of the users of $co that have a company row */
    public static function idsOf(string $co): array
    {
        return array_keys(array_filter(self::tagged(), fn (string $c) => $c === $co));
    }

    /** @return array<int, int> the ids of the users of every other company than $co */
    public static function foreignIds(string $co): array
    {
        return array_keys(array_filter(self::tagged(), fn (string $c) => $c !== $co));
    }

    /**
     * Keeps the rows of $query made by users of $co (default: the current company); $column holds the user id. A row
     * without a user is the default company's.
     */
    public static function scope($query, string $column, ?string $co = null)
    {
        if (Company::single()) return $query;
        $co ??= Company::current();
        if (Company::isDefault($co)) {
            $foreign = self::foreignIds($co);

            return $foreign === [] ? $query : $query->where(fn ($w) => $w->whereNotIn($column, $foreign)->orWhereNull($column));
        }
        $own = self::idsOf($co);

        return $own === [] ? $query->whereRaw('1 = 0') : $query->whereIn($column, $own);
    }

    /**
     * Spec 368d (D12, reviewer's ruling on slice A's open point 2): a list of people seen by $viewer. The owner
     * (CompanyNoOwner::isOwner) sees every company's people; anyone else only their own company's ($column holds the user
     * id). One company: nothing is read and no clause is added.
     */
    public static function forViewer($query, string $column, mixed $viewer)
    {
        if (Company::single() || CompanyNoOwner::isOwner($viewer)) return $query;

        return self::scope($query, $column, Company::ofUser($viewer));
    }

    /**
     * Spec 381 L39: the ids of $ids that are users of $viewer's company (in their order), for the people pickers' POSTs
     * (tasks, everyday tasks, checklist assignment, chat). No owner exception: these are not owner screens, and the default
     * company's CEO picks only its own people too. One company: $ids as they are.
     * TODO(379): an owner screen that picks people may let the single platform owner of spec 379 pick every company's.
     */
    public static function ownIds(array $ids, mixed $viewer): array
    {
        if ($ids === [] || Company::single()) return $ids;
        $co = Company::ofUser($viewer);

        return array_values(array_filter($ids, fn ($id) => Company::ofUser((int) $id) === $co));
    }

    /** ownIds(), refused (a validation error on $field: 422 for JSON) when any id is another company's user. */
    public static function ownIdsOrRefuse(array $ids, mixed $viewer, string $field): array
    {
        $own = self::ownIds($ids, $viewer);
        if (count($own) !== count($ids)) {
            throw \Illuminate\Validation\ValidationException::withMessages([$field => "A person of another company can't be picked."]);
        }

        return $own;
    }

    /**
     * Spec 381 (review): the ids picked for a record that already holds $existing. An id already on the record is never
     * refused (it may be another company's from before spec 381); a new id of another company is (422 on $field).
     */
    public static function pickedOrRefuse(array $picked, array $existing, mixed $viewer, string $field): array
    {
        $existing = array_map('intval', $existing);
        self::ownIdsOrRefuse(array_values(array_filter($picked, fn ($id) => !in_array((int) $id, $existing, true))), $viewer, $field);

        return $picked;
    }

    /**
     * Spec 381 (review): the ids of $existing that are not users of $viewer's company. A list the viewer replaces keeps
     * them: the viewer's screen does not show them, so the viewer can neither keep nor drop them. One company: none.
     */
    public static function othersOf(array $existing, mixed $viewer): array
    {
        $existing = array_values(array_unique(array_map('intval', $existing)));

        return array_values(array_diff($existing, self::ownIds($existing, $viewer)));
    }

    /** @return array<int, string> user id => company, of the users with a company row (Company::ofUser decides) */
    private static function tagged(): array
    {
        if (!Schema::hasTable('app_settings')) return [];
        $out = [];
        foreach (DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->pluck('key') as $key) {
            $id = (int) substr((string) $key, strlen(Company::USER_PREFIX));
            if ($id > 0) $out[$id] = Company::ofUser($id);
        }

        return $out;
    }
}

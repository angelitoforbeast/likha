<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\SiteReads\Pages\Reports\AddressSearch;

/**
 * Spec 393: /jnt/address's search for the bot (key address-search): `q` (every word must match; fewer than 3 characters
 * finds nothing) and `limit` (1 to 200, default 50; the page asks for 80). The J&T address list is the same for every
 * company and has no page, so the team scope doesn't apply. No database.
 */
final class AddressSearchRead implements PageRead, PageReadLimits
{
    public function key(): string
    {
        return 'address-search';
    }

    public function navPath(): string
    {
        return '/jnt/address';
    }

    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'string', 'max:200'],
            'limit' => ['sometimes', 'integer', 'between:1,200'],
        ];
    }

    public function maxRows(): int
    {
        return 200;
    }

    public function limitMs(): int
    {
        return 4000;
    }

    public function read(array $params, User $siteUser): array
    {
        $q = (string) ($params['q'] ?? '');

        return ['q' => $q, 'results' => AddressSearch::search($q, (int) ($params['limit'] ?? 50))];
    }
}

<?php

namespace App\Services\SiteIdentity;

use App\Support\AccountRoles;
use App\Support\Company;

/**
 * Spec 379: the site user acting on a signed call, re-read from the database on every call. The bot's word is never
 * trusted for permission: an unknown, deactivated or inactive-company actor is refused (403 forbidden), and the role and
 * company used for every check are the site's.
 */
final class Actor
{
    private function __construct(public readonly int $id, public readonly ?string $role, public readonly string $company) {}

    public static function of(int $id): self
    {
        if ($id <= 0) throw new IdentityError('forbidden');
        $found = People::rowsOf([$id]);
        $row = $found[$id] ?? null;
        if ($row === null || People::inactive($row['profile']?->status) || !Company::isActive(Company::ofUser($id))) {
            throw new IdentityError('forbidden');
        }
        $raw = $row['profile']?->role;

        return new self($id, AccountRoles::canonical($raw) ?? $raw, Company::ofUser($id));
    }

    public function is(string $role): bool
    {
        return AccountRoles::canonical($this->role) === $role;
    }
}

<?php

namespace App\Support;

/**
 * The roles an account can be created with (spec 298), highest first, in their canonical spelling. The new-account
 * page builds its dropdown from here and the server checks every post against the same list, so the two never drift.
 *
 * Roles are compared trimmed, with inner spaces collapsed and case-insensitively, as the other role checks do.
 *
 * Spec 379: Admin is a sixth role, per company, right below CEO. It manages its own company's people and org chart and
 * gets no other new access. The CEO is the top account; only a CEO acts on a CEO account.
 */
class AccountRoles
{
    public const CEO = 'CEO';
    public const ADMIN = 'Admin';
    public const MARKETING_OIC = 'Marketing - OIC';
    public const DATA_ENCODER_OIC = 'Data Encoder - OIC';
    public const MARKETING = 'Marketing';
    public const DATA_ENCODER = 'Data Encoder';

    /** Highest first. Data Encoder is last, below Marketing, as every nav seed lists it after Marketing. */
    public const ALL = [self::CEO, self::ADMIN, self::MARKETING_OIC, self::DATA_ENCODER_OIC, self::MARKETING, self::DATA_ENCODER];

    /** Spec 379: the role list in the order of the bot's API contract (GET roles). */
    public const CONTRACT_ORDER = [self::CEO, self::ADMIN, self::MARKETING_OIC, self::MARKETING, self::DATA_ENCODER_OIC, self::DATA_ENCODER];

    /** The accounts a Marketing - OIC may reset, edit or deactivate: never a CEO, an Admin or a peer OIC. */
    public const MARKETING_OIC_TARGETS = [self::MARKETING, self::DATA_ENCODER_OIC, self::DATA_ENCODER];

    /** The answers of mayActOn(). */
    public const CEO_PROTECTED = 'ceo_protected';
    public const FORBIDDEN = 'forbidden';

    /** The canonical spelling of a role in the list, or null when it is not one of them. */
    public static function canonical(?string $role): ?string
    {
        $key = self::key($role);
        foreach (self::ALL as $name) {
            if (self::key($name) === $key) {
                return $name;
            }
        }

        return null;
    }

    /** Only the roles with a creatable list create accounts. */
    public static function mayCreateAccounts(?string $actorRole): bool
    {
        return self::creatableBy($actorRole) !== [];
    }

    /**
     * The roles the actor may give a new account, highest first: a CEO any of them, an Admin every one but CEO, a
     * Marketing - OIC every one but CEO and Admin (only a CEO makes another CEO), anyone else none.
     *
     * @return string[]
     */
    public static function creatableBy(?string $actorRole): array
    {
        $list = match (self::canonical($actorRole)) {
            self::CEO => self::ALL,
            self::ADMIN => array_values(array_diff(self::ALL, [self::CEO])),
            self::MARKETING_OIC => array_values(array_diff(self::ALL, [self::CEO, self::ADMIN])),
            default => [],
        };
        // Switch off: the lists of before 379 (no Admin offered; an Admin left from an earlier "on" makes nothing). The
        // switch is read only for a list that holds Admin or an Admin actor.
        if (in_array(self::ADMIN, $list, true) && !self::adminLive()) {
            return self::canonical($actorRole) === self::ADMIN ? [] : array_values(array_diff($list, [self::ADMIN]));
        }

        return $list;
    }

    /**
     * Spec 379: the Admin role works only while the identity switch is on (site_identity.enabled). Off, the site is as
     * before 379: Admin is offered nowhere and an Admin account opens none of the CEO-and-Admin pages.
     */
    public static function adminLive(): bool
    {
        return \App\Services\SiteIdentity\IdentitySwitch::enabled();
    }

    /** Spec 379: who edits the org chart of their company: CEO and Admin. */
    public static function managesChart(?string $role): bool
    {
        $role = self::canonical($role);

        return $role === self::CEO || ($role === self::ADMIN && self::adminLive());
    }

    /** Spec 379: who opens /owner/users for their own company: CEO and Admin. */
    public static function managesUsersList(?string $role): bool
    {
        return self::managesChart($role);
    }

    /**
     * May the actor reset, edit, deactivate or reactivate an existing account with this role? Null when
     * yes, else why not: `ceo_protected` (the account is a CEO's and the actor isn't a CEO) or `forbidden`.
     * - CEO: anyone of the company.
     * - Admin: anyone but a CEO.
     * - Marketing - OIC: only Marketing, Data Encoder - OIC and Data Encoder.
     * - Anyone else: no one.
     * A target role outside the list (an old spelling) counts as neither CEO nor Admin.
     */
    public static function mayActOn(?string $actorRole, ?string $targetRole): ?string
    {
        $actor = self::canonical($actorRole);
        $target = self::canonical($targetRole);
        if ($actor === self::CEO) return null;
        if ($actor === self::ADMIN && !self::adminLive()) return self::FORBIDDEN;
        if (!in_array($actor, [self::ADMIN, self::MARKETING_OIC], true)) return self::FORBIDDEN;
        if ($target === self::CEO) return self::CEO_PROTECTED;
        if ($actor === self::ADMIN) return null;

        return in_array($target, self::MARKETING_OIC_TARGETS, true) ? null : self::FORBIDDEN;
    }

    private static function key(?string $role): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $role)));
    }
}

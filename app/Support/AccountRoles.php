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
 *
 * Spec 385: Owner is a seventh role, above CEO, at most one active per company (CompanyOwners). An Owner can do everything
 * a CEO can, everywhere: every check that lets a CEO through asks isCeoOrOwner() (this class is the one place that names
 * the CEO role for access; CeoComparisonGrepTest keeps it so). On top of that, only an Owner gives or takes away the
 * Owner role, within its own company, and only an Owner acts on an Owner's account.
 */
class AccountRoles
{
    public const OWNER = 'Owner';
    public const CEO = 'CEO';
    public const ADMIN = 'Admin';
    public const MARKETING_OIC = 'Marketing - OIC';
    public const DATA_ENCODER_OIC = 'Data Encoder - OIC';
    /** Spec 419 amendment 2: the role once called "Marketing" (MARKETING_BEFORE_419), renamed by migration 419200. */
    public const MARKETING = 'Marketing Staff 1';
    public const DATA_ENCODER = 'Data Encoder';

    /** Spec 419 amendment 2: the old spelling of MARKETING. canonical() reads it as MARKETING, so a stale value still works. */
    public const MARKETING_BEFORE_419 = 'Marketing';

    // Spec 419 amendment 2: the role list (marketing ladder, marketing assistants = encoding, data encoders, QA).
    public const MARKETING_MANAGER = 'Marketing Manager';
    public const SENIOR_MARKETING = 'Senior Marketing';
    public const MARKETING_STAFF_2 = 'Marketing Staff 2';
    public const MARKETING_STAFF_3 = 'Marketing Staff 3';
    public const MARKETING_ASSISTANT_OIC = 'Marketing Assistant - OIC';
    public const MARKETING_ASSISTANT_1 = 'Marketing Assistant 1';
    public const MARKETING_ASSISTANT_2 = 'Marketing Assistant 2';
    public const MARKETING_ASSISTANT_3 = 'Marketing Assistant 3';
    public const SENIOR_DATA_ENCODER = 'Senior Data Encoder';
    public const DATA_ENCODER_2 = 'Data Encoder 2';
    public const QA_OIC = 'QA - OIC';
    public const SENIOR_QA = 'Senior QA';
    public const QA = 'QA';

    /** Spec 385: the roles that pass every CEO check. */
    public const TOP = [self::OWNER, self::CEO];

    /**
     * Highest first within each department. Spec 419 amendment 2: the marketing ladder (Manager, OIC, Senior, Staff 1-3),
     * the marketing assistants (encoding), the data encoders, then QA.
     */
    public const ALL = [
        self::OWNER, self::CEO, self::ADMIN,
        self::MARKETING_MANAGER, self::MARKETING_OIC, self::SENIOR_MARKETING, self::MARKETING, self::MARKETING_STAFF_2, self::MARKETING_STAFF_3,
        self::MARKETING_ASSISTANT_OIC, self::MARKETING_ASSISTANT_1, self::MARKETING_ASSISTANT_2, self::MARKETING_ASSISTANT_3,
        self::DATA_ENCODER_OIC, self::SENIOR_DATA_ENCODER, self::DATA_ENCODER_2, self::DATA_ENCODER,
        self::QA_OIC, self::SENIOR_QA, self::QA,
    ];

    /** Spec 379: the role list in the order of the bot's API contract (GET roles). Spec 385: Owner first. Spec 419: = ALL. */
    public const CONTRACT_ORDER = self::ALL;

    /**
     * The accounts a Marketing - OIC may reset, edit or deactivate: never an Owner, a CEO, an Admin, a peer OIC or the
     * Marketing Manager above it. Spec 419 amendment 2: the marketing staff below it (Senior, Staff 1-3), the marketing
     * assistants and the data encoders (as Marketing, Data Encoder - OIC and Data Encoder before); not QA.
     */
    public const MARKETING_OIC_TARGETS = [
        self::SENIOR_MARKETING, self::MARKETING, self::MARKETING_STAFF_2, self::MARKETING_STAFF_3,
        self::MARKETING_ASSISTANT_OIC, self::MARKETING_ASSISTANT_1, self::MARKETING_ASSISTANT_2, self::MARKETING_ASSISTANT_3,
        self::DATA_ENCODER_OIC, self::SENIOR_DATA_ENCODER, self::DATA_ENCODER_2, self::DATA_ENCODER,
    ];

    /** Spec 419 amendment 2: the roles a Marketing - OIC may not give (on top of Owner, CEO and Admin). */
    public const MARKETING_OIC_NOT_CREATABLE = [self::MARKETING_MANAGER, self::QA_OIC, self::SENIOR_QA, self::QA];

    /** The answers of mayActOn(). */
    public const CEO_PROTECTED = 'ceo_protected';
    public const OWNER_PROTECTED = 'owner_protected';
    public const FORBIDDEN = 'forbidden';

    /** The texts of the refusals, for the pages (the identity API has its own, IdentityError::MESSAGES). */
    public const MESSAGES = [
        self::CEO_PROTECTED => "Only a CEO can change a CEO's account.",
        self::OWNER_PROTECTED => "Only the Owner can change the Owner's account or give the Owner role.",
        self::FORBIDDEN => "You can't do this.",
    ];

    /**
     * The canonical spelling of a role in the list, or null when it is not one of them. Spec 419 amendment 2: the old
     * spelling "Marketing" reads as "Marketing Staff 1".
     */
    public static function canonical(?string $role): ?string
    {
        $key = self::key($role);
        if ($key === self::key(self::MARKETING_BEFORE_419)) return self::MARKETING;
        foreach (self::ALL as $name) {
            if (self::key($name) === $key) {
                return $name;
            }
        }

        return null;
    }

    /** Spec 419 amendment 2: "Marketing Staff 1", or its old spelling "Marketing" (any case and spacing). */
    public static function isMarketingStaff1(?string $role): bool
    {
        return self::canonical($role) === self::MARKETING;
    }

    /**
     * Spec 419 amendment 2: the spellings under which rows of this role may be stored (nav visibility): "Marketing Staff 1"
     * and its old "Marketing" for either of them, else the role as given. Migration 419200 renamed every stored row; the
     * old spelling is read too so a row or a profile left with it (or written before the migration ran) still works.
     *
     * @return list<string>
     */
    public static function rowSpellings(string $role): array
    {
        return self::isMarketingStaff1($role) ? [self::MARKETING, self::MARKETING_BEFORE_419] : [$role];
    }

    /**
     * Spec 385: the one access check for "a CEO may": true for a CEO and for an Owner. Trimmed, inner spaces collapsed,
     * any case, as canonical(). Use it wherever a role was compared to CEO to let someone in.
     */
    public static function isCeoOrOwner(?string $role): bool
    {
        return in_array(self::canonical($role), self::TOP, true);
    }

    /** Spec 385: the Owner role only (the rules above CEO: giving the role, acting on the Owner's account). */
    public static function isOwner(?string $role): bool
    {
        return self::canonical($role) === self::OWNER;
    }

    /** Spec 385: the CEO role only, for the rules about the CEO role itself (who may give it), never for access. */
    public static function isCeo(?string $role): bool
    {
        return self::canonical($role) === self::CEO;
    }

    /**
     * Spec 385: the role whose per-role rows apply (nav visibility, the column settings of /owner/private, the "view as"
     * menu): an Owner reads the CEO's, so it always sees what a CEO sees; any other role is returned as given.
     */
    public static function rowRole(?string $role): ?string
    {
        return self::isOwner($role) ? self::CEO : $role;
    }

    /** Only the roles with a creatable list create accounts. */
    public static function mayCreateAccounts(?string $actorRole): bool
    {
        return self::creatableBy($actorRole) !== [];
    }

    /**
     * The roles the actor may give a new account, highest first: an Owner any of them, a CEO every one but Owner, an
     * Admin every one but Owner and CEO, a Marketing - OIC every one but Owner, CEO and Admin (only a CEO makes another
     * CEO, only an Owner makes an Owner) and, since spec 419 amendment 2, but Marketing Manager and the QA roles; anyone
     * else none.
     *
     * @return string[]
     */
    public static function creatableBy(?string $actorRole): array
    {
        $list = match (self::canonical($actorRole)) {
            self::OWNER => self::ALL,
            self::CEO => array_values(array_diff(self::ALL, [self::OWNER])),
            self::ADMIN => array_values(array_diff(self::ALL, [self::OWNER, self::CEO])),
            self::MARKETING_OIC => array_values(array_diff(self::ALL, [self::OWNER, self::CEO, self::ADMIN, ...self::MARKETING_OIC_NOT_CREATABLE])),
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

    /** Spec 379: who edits the org chart of their company: CEO and Admin (spec 385: and the Owner). */
    public static function managesChart(?string $role): bool
    {
        $role = self::canonical($role);

        return self::isCeoOrOwner($role) || ($role === self::ADMIN && self::adminLive());
    }

    /** Spec 379: who opens /owner/users for their own company: CEO and Admin (spec 385: and the Owner). */
    public static function managesUsersList(?string $role): bool
    {
        return self::managesChart($role);
    }

    /**
     * May the actor reset, edit, deactivate or reactivate an existing account with this role? Null when
     * yes, else why not: `owner_protected` (the account is the Owner's and the actor isn't an Owner), `ceo_protected`
     * (the account is a CEO's and the actor isn't a CEO or Owner) or `forbidden`.
     * - Owner: anyone of the company.
     * - CEO: anyone of the company but the Owner.
     * - Admin: anyone but the Owner and a CEO.
     * - Marketing - OIC: only MARKETING_OIC_TARGETS (the marketing staff below it, the marketing assistants and the
     *   data encoders; before spec 419: Marketing, Data Encoder - OIC and Data Encoder).
     * - Anyone else: no one.
     * A target role outside the list (an old spelling) counts as neither Owner, CEO nor Admin.
     */
    public static function mayActOn(?string $actorRole, ?string $targetRole): ?string
    {
        $actor = self::canonical($actorRole);
        $target = self::canonical($targetRole);
        if ($actor === self::OWNER) return null;
        if ($actor === self::CEO) return $target === self::OWNER ? self::OWNER_PROTECTED : null;
        if ($actor === self::ADMIN && !self::adminLive()) return self::FORBIDDEN;
        if (!in_array($actor, [self::ADMIN, self::MARKETING_OIC], true)) return self::FORBIDDEN;
        if ($target === self::OWNER) return self::OWNER_PROTECTED;
        if ($target === self::CEO) return self::CEO_PROTECTED;
        if ($actor === self::ADMIN) return null;

        return in_array($target, self::MARKETING_OIC_TARGETS, true) ? null : self::FORBIDDEN;
    }

    /**
     * Spec 385: the refusal for giving $role (on create or a role change), or null when the actor may give it:
     * `owner_protected` for Owner by a non-Owner, `ceo_protected` for CEO by a non-CEO, else `forbidden`.
     */
    public static function giveRefusal(?string $actorRole, ?string $role): ?string
    {
        $role = self::canonical($role);
        if ($role !== null && in_array($role, self::creatableBy($actorRole), true)) return null;

        return match ($role) {
            self::OWNER => self::OWNER_PROTECTED,
            self::CEO => self::CEO_PROTECTED,
            default => self::FORBIDDEN,
        };
    }

    private static function key(?string $role): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $role)));
    }
}

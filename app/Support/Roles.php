<?php

namespace App\Support;

use App\Support\OrgChart\RoleList;
use Illuminate\Support\Facades\DB;

/**
 * Spec 419-5: the one place that says which roles count as marketing and which as encoding, for the screens that were
 * opened to a fixed list ("Marketing - OIC", "Marketing", "Data Encoder", ...). Every role gets the access of one of the
 * four roles of before 419 (accessAs), or none:
 *
 * - Marketing - OIC: "Marketing - OIC" (any dash, case, spacing), the Marketing Manager, and any other "<name> - OIC"
 *   role of the Marketing department.
 * - Marketing Staff 1: "Marketing Staff 1" and its old spelling "Marketing", and every other role of the Marketing
 *   department (Marketing Staff 2, Marketing Staff 3, Senior Marketing, ...).
 * - Data Encoder - OIC: "Data Encoder - OIC", "Marketing Assistant - OIC", and any other "<name> - OIC" role of the
 *   Data Encoder or Marketing Assistant department.
 * - Data Encoder: "Data Encoder" and every other role of those two departments (Marketing Assistant 1-3, Data Encoder 2,
 *   Senior Data Encoder, ...).
 *
 * A role's department: the four roles of before 419 are fixed here; a role of the code's list (AccountRoles::ALL) has
 * RoleList::LADDER's; any other name is looked up in the roles table's `department` column (spec 419 amendment 3), read
 * once per process and only when such a name is asked, so the roles of the code's list add no query to any screen.
 */
final class Roles
{
    /** The departments whose roles get the access of the marketing roles (RoleList::LADDER, roles.department). */
    public const MARKETING_DEPARTMENTS = ['Marketing'];

    /** The departments whose roles get the access of the data encoder roles (encoding). */
    public const ENCODING_DEPARTMENTS = ['Marketing Assistant', 'Data Encoder'];

    /** The roles of before 419, by compare key, with the access they keep exactly. */
    private const FIXED = [
        'marketing - oic' => AccountRoles::MARKETING_OIC,
        'marketing' => AccountRoles::MARKETING,
        'marketing staff 1' => AccountRoles::MARKETING,
        'data encoder - oic' => AccountRoles::DATA_ENCODER_OIC,
        'data encoder' => AccountRoles::DATA_ENCODER,
    ];

    /** @var array<string, string>|null the roles table's department per compare key (names outside the code's list) */
    private static ?array $tableDepartments = null;

    /**
     * The role of before 419 whose access $role gets on the fixed-list screens: AccountRoles::MARKETING_OIC,
     * AccountRoles::MARKETING, AccountRoles::DATA_ENCODER_OIC or AccountRoles::DATA_ENCODER; null for any other role
     * (Owner, CEO, Admin, QA, an empty role, a role with no such department).
     */
    public static function accessAs(?string $role): ?string
    {
        $key = self::key($role);
        if ($key === '') return null;
        if (isset(self::FIXED[$key])) return self::FIXED[$key];

        $department = self::department($key);
        if ($department === null) return null;
        $oic = str_ends_with($key, ' - oic');
        if (self::in($department, self::MARKETING_DEPARTMENTS)) {
            return $oic || $key === self::key(AccountRoles::MARKETING_MANAGER) ? AccountRoles::MARKETING_OIC : AccountRoles::MARKETING;
        }
        if (self::in($department, self::ENCODING_DEPARTMENTS)) {
            return $oic ? AccountRoles::DATA_ENCODER_OIC : AccountRoles::DATA_ENCODER;
        }

        return null;
    }

    /** A role of the Marketing department, its OICs and the Manager included (the lists "Marketing - OIC, Marketing"). */
    public static function isMarketing(?string $role): bool
    {
        return in_array(self::accessAs($role), [AccountRoles::MARKETING_OIC, AccountRoles::MARKETING], true);
    }

    /** The checks that were "Marketing - OIC" only: Marketing - OIC, Marketing Manager, any "- OIC" role of Marketing. */
    public static function isMarketingOic(?string $role): bool
    {
        return self::accessAs($role) === AccountRoles::MARKETING_OIC;
    }

    /** A role of the encoding departments (Data Encoder, Marketing Assistant), their OICs included. */
    public static function isEncoding(?string $role): bool
    {
        return in_array(self::accessAs($role), [AccountRoles::DATA_ENCODER_OIC, AccountRoles::DATA_ENCODER], true);
    }

    /** The checks that were "Data Encoder - OIC" only: Data Encoder - OIC, Marketing Assistant - OIC, any such "- OIC". */
    public static function isEncodingOic(?string $role): bool
    {
        return self::accessAs($role) === AccountRoles::DATA_ENCODER_OIC;
    }

    /** The checks that were "Data Encoder" only (not its OIC): every encoding role but the OICs. */
    public static function isEncodingStaff(?string $role): bool
    {
        return self::accessAs($role) === AccountRoles::DATA_ENCODER;
    }

    /**
     * The department of a role (as RoleList::LADDER or the roles table names it, e.g. "Marketing", "Marketing Assistant",
     * "Data Encoder", "QA"), or null when it has none. The old spelling "Marketing" is "Marketing Staff 1"'s.
     */
    public static function departmentOf(?string $role): ?string
    {
        $key = self::key($role);
        if ($key === '') return null;
        if ($key === self::key(AccountRoles::MARKETING_BEFORE_419)) $key = self::key(AccountRoles::MARKETING);

        return self::department($key);
    }

    /** Forgets the roles table's departments read (tests; a process that must see a role added since). */
    public static function forget(): void
    {
        self::$tableDepartments = null;
    }

    /** The department of a role by compare key: the code's list first (no query), else the roles table. */
    private static function department(string $key): ?string
    {
        foreach (RoleList::LADDER as $name => [$department]) {
            if (self::key($name) === $key) return $department;
        }
        foreach (AccountRoles::ALL as $name) {
            if (self::key($name) === $key) return null;
        }
        self::$tableDepartments ??= self::readTable();

        return self::$tableDepartments[$key] ?? null;
    }

    /** @return array<string, string> the roles table's (guard web) department per compare key; [] when unreadable */
    private static function readTable(): array
    {
        try {
            $rows = DB::table('roles')->where('guard_name', 'web')->whereNotNull('department')->orderBy('id')->limit(1000)->get(['name', 'department']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $department = trim((string) $r->department);
            $key = self::key($r->name);
            if ($key !== '' && $department !== '') $out[$key] ??= $department;
        }

        return $out;
    }

    /** @param list<string> $departments */
    private static function in(string $department, array $departments): bool
    {
        $d = mb_strtolower(trim($department));
        foreach ($departments as $name) {
            if (mb_strtolower($name) === $d) return true;
        }

        return false;
    }

    /** Trimmed, inner spaces collapsed, any case, and any dash (with or without spaces) read as " - ". */
    private static function key(?string $role): string
    {
        $s = preg_replace('/\s+/u', ' ', trim((string) $role)) ?? '';
        $s = preg_replace('/\s*[-–—]\s*/u', ' - ', $s) ?? $s;

        return mb_strtolower($s);
    }
}

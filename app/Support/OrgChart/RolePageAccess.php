<?php

namespace App\Support\OrgChart;

use App\Support\AccountRoles;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 419: each role's "Sees all pages" setting, per company. It decides only which Facebook Pages' data a person sees
 * while the company's "Page access follows the org chart" switch is on (TeamPages::resolve); it never opens a route or a
 * nav item (amendment 419-1: what a role can open stays with Nav Settings and the role checks).
 *
 * Stored in one app_settings row per company (no new table): `company.<co>.org_chart.roles_see_all`, a JSON object
 * {"<role name>": true|false}. A role the row doesn't name (or a company with no row yet) takes its default: off for
 * the marketing roles (DEFAULT_OFF), on for every other role. The Owner and the CEO always see every page (fixed).
 */
final class RolePageAccess
{
    public const KEY = 'org_chart.roles_see_all';

    /**
     * The marketing roles: "Sees all pages" off by default (they see their team's pages). Used only for a role the
     * company's row doesn't name; the row decides once written.
     */
    public const DEFAULT_OFF = ['Marketing - OIC', 'Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Senior Marketing', 'Marketing Manager'];

    public const UNKNOWN_ROLE = 'Choose roles from the role list.';

    public static function rowKey(string $co): string
    {
        return CompanySetting::companyKey(self::KEY, $co);
    }

    /** A role compared as the other role checks: trimmed, inner spaces collapsed, any case. */
    public static function key(?string $role): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $role)) ?? '');
    }

    /** True for a role that always sees every page (Owner, CEO). */
    public static function fixed(?string $role): bool
    {
        return AccountRoles::isCeoOrOwner($role);
    }

    public static function defaultFor(?string $role): bool
    {
        if (self::fixed($role)) return true;
        $key = self::key($role);
        foreach (self::DEFAULT_OFF as $name) {
            if (self::key($name) === $key) return false;
        }

        return true;
    }

    /**
     * Every role of the site, in order: the code's roles (AccountRoles::ALL) then the roles table's other names.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        $out = [];
        foreach (AccountRoles::ALL as $r) $out[self::key($r)] = $r;
        try {
            if (Schema::hasTable('roles')) {
                foreach (DB::table('roles')->where('guard_name', 'web')->orderBy('id')->pluck('name') as $name) {
                    $name = trim((string) $name);
                    if ($name !== '') $out[self::key($name)] ??= $name;
                }
            }
        } catch (\Throwable) {
        }
        if (!AccountRoles::adminLive()) unset($out[self::key(AccountRoles::ADMIN)]);

        return array_values($out);
    }

    /** @return array<string, bool> role key => stored value (only what the company's row names) */
    public static function stored(string $co): array
    {
        try {
            $raw = DB::table('app_settings')->where('key', self::rowKey($co))->value('value');
        } catch (\Throwable) {
            return [];
        }
        $map = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($map)) return [];
        $out = [];
        foreach ($map as $role => $on) {
            if (is_bool($on)) $out[self::key((string) $role)] = $on;
        }

        return $out;
    }

    /** Whether a person of this role sees every page of the company (with the switch on). */
    public static function seesAll(string $co, ?string $role): bool
    {
        if (self::fixed($role)) return true;
        if (self::key($role) === '') return false;

        return self::stored($co)[self::key($role)] ?? self::defaultFor($role);
    }

    /**
     * The setting for every role, for the screens and the bot: [{role, sees_all, fixed}].
     *
     * @return list<array{role: string, sees_all: bool, fixed: bool}>
     */
    public static function view(string $co): array
    {
        $stored = self::stored($co);
        $out = [];
        foreach (self::roles() as $role) {
            $fixed = self::fixed($role);
            $out[] = ['role' => $role, 'sees_all' => $fixed || ($stored[self::key($role)] ?? self::defaultFor($role)), 'fixed' => $fixed];
        }

        return $out;
    }

    /**
     * Sets some roles' "Sees all pages" (role name => bool). An unknown role or a value that isn't true/false is refused
     * (ChartRefused); the Owner and the CEO stay on whatever is sent. The row is written whole (every role's current
     * value), so later defaults never change a company that was set.
     *
     * @param  array<mixed, mixed>  $changes
     */
    public static function set(string $co, mixed $changes): void
    {
        if (!is_array($changes) || ($changes !== [] && array_is_list($changes))) throw new ChartRefused(self::UNKNOWN_ROLE);
        $known = [];
        foreach (self::roles() as $r) $known[self::key($r)] = $r;
        $current = [];
        foreach (self::view($co) as $row) $current[$row['role']] = $row['sees_all'];
        foreach (self::stored($co) as $key => $on) {
            if (!isset($known[$key])) continue;
            $current[$known[$key]] = self::fixed($known[$key]) ? true : $on;
        }
        foreach ($changes as $role => $on) {
            $key = self::key((string) $role);
            if (!isset($known[$key]) || !is_bool($on)) throw new ChartRefused(self::UNKNOWN_ROLE);
            if (self::fixed($known[$key])) continue;
            // Spec 419 amendment 3: each change in the history.
            if (($current[$known[$key]] ?? null) !== $on) {
                ChartLog::write($co, ChartLog::KIND_ACCESS, 'sees_all_changed', $known[$key], ($current[$known[$key]] ?? false) ? 'On' : 'Off', $on ? 'On' : 'Off');
            }
            $current[$known[$key]] = $on;
        }
        self::write($co, $current);
    }

    /**
     * Spec 419 amendment 2: the role-seeding path. For each company, roles not yet named in its row get the given value
     * (a role already set keeps what the company chose). Idempotent.
     *
     * @param  array<string, bool>  $roles  role name => sees all pages
     * @param  list<string>  $companies
     */
    public static function seed(array $roles, array $companies): void
    {
        foreach ($companies as $co) {
            $stored = self::stored($co);
            $current = [];
            foreach (self::view($co) as $row) $current[$row['role']] = $row['sees_all'];
            $changed = !DB::table('app_settings')->where('key', self::rowKey($co))->exists();
            foreach ($roles as $role => $on) {
                if (array_key_exists(self::key($role), $stored)) continue;
                // A role the row doesn't name yet is written (even at its default), so the row records the seeded list.
                $changed = true;
                $current[$role] = self::fixed($role) ? true : $on;
            }
            if ($changed) self::write($co, $current);
        }
    }

    /** @param array<string, bool> $map */
    private static function write(string $co, array $map): void
    {
        $key = self::rowKey($co);
        $value = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = now();
        if (DB::table('app_settings')->where('key', $key)->exists()) {
            DB::table('app_settings')->where('key', $key)->update(['value' => $value, 'updated_at' => $now]);
        } else {
            DB::table('app_settings')->insert(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}

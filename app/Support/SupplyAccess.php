<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who may do what in /finance/supply (spec 364). The CEO role is always Full and the only one who manages access.
 * Anyone else needs a grant: one app_settings row per user, key `supply.access.user.<id>`, value view|encode|full
 * (any other value is no grant).
 *
 *   view   sees suppliers, orders, payments, receipts and delivery reports; changes nothing
 *   encode view + add a supplier (no opening balance), add and edit orders, mark delivered, count, add report files
 *   full   encode + edit a supplier and its opening balance, payments, delete, restore, unlink a file, read the log
 *   ceo    full + the Access panel
 *
 * Every controller action calls authorize() first; the views only hide what it refuses.
 */
class SupplyAccess
{
    public const KEY_PREFIX = 'supply.access.user.';
    public const LEVELS = ['view', 'encode', 'full'];

    private const RANK = ['view' => 1, 'encode' => 2, 'full' => 3, 'ceo' => 4];

    /** The role as the controller has always read it: trimmed, spaces collapsed, CEO in any case. */
    public static function role(?User $user): ?string
    {
        $raw = $user?->employeeProfile?->role;
        if ($raw === null) return null;
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));

        return \App\Support\AccountRoles::isCeoOrOwner($norm) ? AccountRoles::canonical($norm) : $norm;
    }

    public static function isCeo(?User $user): bool
    {
        return \App\Support\AccountRoles::isCeoOrOwner(self::role($user));
    }

    /** The grant row of a user (view|encode|full), or null. */
    public static function grantOf(int $userId): ?string
    {
        if (!Schema::hasTable('app_settings')) return null;
        $value = DB::table('app_settings')->where('key', self::KEY_PREFIX . $userId)->pluck('value')->first();
        $value = strtolower(trim((string) $value));

        return in_array($value, self::LEVELS, true) ? $value : null;
    }

    /** 'ceo', 'full', 'encode', 'view' or null (no access). */
    public static function level(?User $user): ?string
    {
        if (!$user) return null;
        if (self::isCeo($user)) return 'ceo';

        return self::grantOf((int) $user->id);
    }

    /** Whether $user reaches $need (view|encode|full|ceo). */
    public static function allows(?User $user, string $need): bool
    {
        $level = self::level($user);

        return $level !== null && self::RANK[$level] >= self::RANK[$need];
    }

    /**
     * Stops the request unless the signed-in user reaches $need. No access at all answers 404 on a page and 403 on a
     * write, as the page did before grants; a lower level answers 403.
     */
    public static function authorize(string $need, bool $page = false): void
    {
        $level = self::level(Auth::user());
        if ($level === null) abort($page ? 404 : 403);
        if (self::RANK[$level] < self::RANK[$need]) abort(403);
    }

    /** What the views may show: ['view' => bool, 'encode' => bool, 'full' => bool, 'manage' => bool, 'level' => ?string]. */
    public static function abilities(?User $user): array
    {
        $level = self::level($user);
        $rank = $level === null ? 0 : self::RANK[$level];

        return [
            'level'  => $level,
            'view'   => $rank >= 1,
            'encode' => $rank >= 2,
            'full'   => $rank >= 3,
            'manage' => $rank >= 4,
        ];
    }

    /** Every grant row with a valid level: [user_id => level]. */
    public static function grants(): Collection
    {
        if (!Schema::hasTable('app_settings')) return collect();

        return DB::table('app_settings')->where('key', 'like', self::KEY_PREFIX . '%')->orderBy('key')->get(['key', 'value'])
            ->mapWithKeys(function ($row) {
                $id = substr($row->key, strlen(self::KEY_PREFIX));
                $level = strtolower(trim((string) $row->value));
                if (!ctype_digit($id) || !in_array($level, self::LEVELS, true)) return [];

                return [(int) $id => $level];
            });
    }

    public static function grant(int $userId, string $level): void
    {
        $now = now();
        $key = self::KEY_PREFIX . $userId;
        if (DB::table('app_settings')->where('key', $key)->exists()) {
            DB::table('app_settings')->where('key', $key)->update(['value' => $level, 'updated_at' => $now]);
        } else {
            DB::table('app_settings')->insert(['key' => $key, 'value' => $level, 'created_at' => $now, 'updated_at' => $now]);
        }
        // The page-access rule keeps the granted users in its 60-second cache.
        AccessRule::forget();
    }

    public static function revoke(int $userId): void
    {
        DB::table('app_settings')->where('key', self::KEY_PREFIX . $userId)->delete();
        AccessRule::forget();
    }

    /** Whether $path is a /finance/supply page (the paths a grant opens). */
    public static function covers(string $path): bool
    {
        $path = trim($path, '/');

        return $path === 'finance/supply' || str_starts_with($path, 'finance/supply/');
    }
}

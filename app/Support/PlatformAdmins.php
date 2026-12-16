<?php

namespace App\Support;

use App\Services\SiteIdentity\People;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 414: the platform admins, a platform-level list (not a company role): app_settings `platform.admin_user_ids`, a
 * JSON list of user ids. They approve or reject the company sign-ups at /platform/companies and keep this list. A listed
 * person counts only while their account exists, is active and their company is active on this server. The list never
 * loses its last admin.
 */
final class PlatformAdmins
{
    public const KEY = 'platform.admin_user_ids';
    public const LAST = 'The platform must keep at least one platform admin.';
    public const UNKNOWN = 'No active account has this email.';

    /** @return list<int> the listed ids, in the order they were added */
    public static function ids(): array
    {
        try {
            $raw = DB::table('app_settings')->where('key', self::KEY)->value('value');
        } catch (\Throwable) {
            return [];
        }

        return self::parse($raw);
    }

    /** Whether $user (a User or an id) is a platform admin now. */
    public static function is(mixed $user): bool
    {
        $id = is_object($user) ? (int) ($user->id ?? 0) : (int) $user;
        if ($id <= 0 || !in_array($id, self::ids(), true)) return false;

        return self::usable($id);
    }

    /** Adds the active account $id. Returns the refusal, or null when done (also when already listed). */
    public static function add(int $id, int $by): ?string
    {
        if ($id <= 0 || !self::usable($id)) return self::UNKNOWN;

        return DB::transaction(function () use ($id, $by) {
            $ids = self::locked();
            if (in_array($id, $ids, true)) return null;
            $ids[] = $id;
            self::write($ids);
            Log::notice('PLATFORM_ADMIN_ADDED', ['user' => $id, 'by' => $by]);

            return null;
        });
    }

    /** Removes $id; refused when it would leave no usable admin. */
    public static function remove(int $id, int $by): ?string
    {
        return DB::transaction(function () use ($id, $by) {
            $ids = self::locked();
            if (!in_array($id, $ids, true)) return null;
            $left = array_values(array_filter($ids, fn (int $x) => $x !== $id));
            if (array_filter($left, fn (int $x) => self::usable($x)) === []) return self::LAST;
            self::write($left);
            Log::notice('PLATFORM_ADMIN_REMOVED', ['user' => $id, 'by' => $by]);

            return null;
        });
    }

    /** @return list<array{id: int, name: string, email: string}> the listed accounts that still exist */
    public static function people(): array
    {
        $ids = self::ids();
        if ($ids === []) return [];
        $rows = DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'email'])->keyBy('id');
        $out = [];
        foreach ($ids as $id) {
            $u = $rows[$id] ?? null;
            if ($u !== null) $out[] = ['id' => (int) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email];
        }

        return $out;
    }

    private static function usable(int $id): bool
    {
        if (!DB::table('users')->where('id', $id)->exists()) return false;
        $status = DB::table('employee_profiles')->where('user_id', $id)->orderBy('id')->value('status');
        if (People::inactive($status)) return false;

        return Company::isActive(Company::ofUser($id));
    }

    /** The list, read with a lock inside the caller's transaction (the row is made when missing). */
    private static function locked(): array
    {
        if (!DB::table('app_settings')->where('key', self::KEY)->exists()) {
            DB::table('app_settings')->insertOrIgnore(['key' => self::KEY, 'value' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        }

        return self::parse(DB::table('app_settings')->where('key', self::KEY)->lockForUpdate()->value('value'));
    }

    private static function write(array $ids): void
    {
        DB::table('app_settings')->where('key', self::KEY)->update(['value' => json_encode(array_values($ids)), 'updated_at' => now()]);
    }

    private static function parse(mixed $raw): array
    {
        $list = json_decode((string) $raw, true);
        if (!is_array($list)) return [];
        $out = [];
        foreach ($list as $v) {
            $v = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($v !== false && !in_array($v, $out, true)) $out[] = $v;
        }

        return $out;
    }
}

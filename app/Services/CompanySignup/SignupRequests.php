<?php

namespace App\Services\CompanySignup;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Spec 414: the company sign-up requests, one app_settings row each (no new table, as the company rows of 368-1):
 * key `signup.request.<sha1 of the Gmail>.<n>` (n = the Gmail's request number, 1, 2, ...), value JSON. The row's id is
 * the request id. The unique key makes two requests of one Gmail sent at once collide, so a Gmail never has two pending
 * requests. Bounded: a Gmail's requests by key prefix; the list for the platform screen at most LIST rows, newest first.
 */
final class SignupRequests
{
    public const PREFIX = 'signup.request.';
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const LIST = 300;

    public static function gmailPrefix(string $gmail): string
    {
        return self::PREFIX . sha1(mb_strtolower(trim($gmail))) . '.';
    }

    /** The newest request of $gmail, or null. */
    public static function latestFor(string $gmail): ?array
    {
        $row = DB::table('app_settings')->where('key', 'like', self::gmailPrefix($gmail) . '%')->orderByDesc('id')->first(['id', 'key', 'value']);

        return $row ? self::decode($row) : null;
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = DB::table('app_settings')->where('id', $id)->where('key', 'like', self::PREFIX . '%')->first(['id', 'key', 'value']);

        return $row ? self::decode($row) : null;
    }

    /** @return list<array> the newest requests, at most LIST */
    public static function all(): array
    {
        return DB::table('app_settings')->where('key', 'like', self::PREFIX . '%')->orderByDesc('id')->limit(self::LIST)
            ->get(['id', 'key', 'value'])->map(fn ($r) => self::decode($r))->filter()->values()->all();
    }

    /**
     * Stores a new pending request of $data['gmail']. Refused (SignupRefused) while the Gmail's newest request is pending
     * or approved.
     */
    public static function create(array $data): array
    {
        $gmail = (string) $data['gmail'];
        $latest = self::latestFor($gmail);
        if ($latest !== null && $latest['status'] === self::PENDING) throw new SignupRefused('request_pending');
        if ($latest !== null && $latest['status'] === self::APPROVED) throw new SignupRefused('account_exists');
        $n = $latest === null ? 1 : ((int) substr((string) strrchr($latest['key'], '.'), 1)) + 1;
        $value = ['gmail' => $gmail, 'status' => self::PENDING, 'reason' => null, 'created_at' => now()->toIso8601String(),
            'decided_at' => null, 'decided_by' => null, 'company' => null, 'user_id' => null, 'notified_at' => null] + $data;
        try {
            $id = DB::table('app_settings')->insertGetId(['key' => self::gmailPrefix($gmail) . $n,
                'value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => now(), 'updated_at' => now()]);
        } catch (QueryException) {
            throw new SignupRefused('request_pending'); // another request of this Gmail was stored at the same moment
        }

        return self::find((int) $id);
    }

    /**
     * Changes request $id inside the caller's transaction, with the row locked: $change gets the request and returns the
     * fields to set. Refused when it is not in $from.
     *
     * @param list<string> $from
     */
    public static function change(int $id, array $from, callable $change): array
    {
        $row = DB::table('app_settings')->where('id', $id)->where('key', 'like', self::PREFIX . '%')->lockForUpdate()->first(['id', 'key', 'value']);
        $req = $row ? self::decode($row) : null;
        if ($req === null) throw new SignupRefused('not_found');
        if (!in_array($req['status'], $from, true)) throw new SignupRefused('not_pending');
        $fields = $change($req);
        $value = array_diff_key(array_merge($req, $fields), ['id' => 1, 'key' => 1]);
        DB::table('app_settings')->where('id', $id)->update(['value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);

        return self::find($id);
    }

    private static function decode(object $row): ?array
    {
        $v = json_decode((string) $row->value, true);
        if (!is_array($v) || !is_string($v['gmail'] ?? null)) return null;

        return ['id' => (int) $row->id, 'key' => (string) $row->key] + $v;
    }
}

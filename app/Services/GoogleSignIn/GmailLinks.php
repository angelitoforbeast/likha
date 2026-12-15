<?php

namespace App\Services\GoogleSignIn;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Spec 391: each account's Gmail. Three columns of `users`:
 * - `google_subject` (spec 379, unique): the Google account linked; it is what signs in;
 * - `google_email`: that Google account's verified Gmail, for showing (masked);
 * - `google_pending_email` (unique): a Gmail the Owner, a CEO or an Admin set; it becomes the link on the person's first
 *   Google sign-in with that address.
 * One Google account links to at most one account (the unique subject); a Gmail waits for at most one account, and is
 * never set while another account uses it (linked, pending or as its email).
 *
 * Every change writes one log line GMAIL_LINK_CHANGE: who (user id, null for the bot or the sign-in itself), whose, what,
 * the old and new Gmail masked, and when. No address is logged in full.
 */
final class GmailLinks
{
    public const LINKED = 'linked';
    public const PENDING = 'pending';
    public const NONE = 'none';

    /** The 391 columns exist (the 379 tests run without the 391 migration: then everything is as in 379). */
    public static function ready(): bool
    {
        return array_diff(['google_email', 'google_pending_email'], Schema::getColumnListing('users')) === [];
    }

    /** A Gmail as stored and compared: trimmed, lower case, a valid address of at most 255 characters; else null. */
    public static function normalize(mixed $address): ?string
    {
        if (!is_string($address)) return null;
        $address = mb_strtolower(trim($address));
        if ($address === '' || strlen($address) > 255 || preg_match('/[\x00-\x20\x7F]/', $address)) return null;

        return Validator::make(['e' => $address], ['e' => 'email:rfc'])->fails() ? null : $address;
    }

    /** "ma•••@gmail.com": the first two characters of the name (one for a short name), then the domain. */
    public static function mask(?string $address): ?string
    {
        $address = trim((string) $address);
        if ($address === '') return null;
        $at = strrpos($address, '@');
        if ($at === false) return '•••';
        $local = substr($address, 0, $at);
        $keep = mb_strlen($local) > 3 ? 2 : 1;

        return mb_substr($local, 0, $keep) . '•••' . substr($address, $at);
    }

    /** @return array{state: string, address: ?string} from a users row (google_subject, google_email, google_pending_email) */
    public static function stateOfRow(object $row): array
    {
        $subject = trim((string) ($row->google_subject ?? ''));
        if ($subject !== '') return ['state' => self::LINKED, 'address' => self::mask($row->google_email ?? null)];
        $pending = trim((string) ($row->google_pending_email ?? ''));
        if ($pending !== '') return ['state' => self::PENDING, 'address' => self::mask($pending)];

        return ['state' => self::NONE, 'address' => null];
    }

    /**
     * The Gmail state of each id (a bounded list).
     *
     * @param  list<int>  $ids
     * @return array<int, array{state: string, address: ?string}>
     */
    public static function statesOf(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) return [];
        // One read of the table's columns (the 379 tests run without the 391 migration, some without 379's).
        $cols = array_values(array_intersect(['id', 'google_subject', 'google_email', 'google_pending_email'], Schema::getColumnListing('users')));
        $out = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get($cols) as $row) $out[(int) $row->id] = self::stateOfRow($row);

        return $out;
    }

    /** @return array{state: string, address: ?string} */
    public static function stateOf(int $id): array
    {
        return self::statesOf([$id])[$id] ?? ['state' => self::NONE, 'address' => null];
    }

    /**
     * Links a Google account (subject, verified Gmail) to $uid and clears a pending Gmail. Refused when the subject is
     * another account's (also when the unique index catches a race).
     *
     * @throws GmailRefused
     */
    public static function link(int $uid, string $subject, ?string $gmail, ?int $actorId, string $action): void
    {
        $gmail = self::normalize($gmail);
        DB::transaction(function () use ($uid, $subject, $gmail, $actorId, $action) {
            $other = DB::table('users')->where('google_subject', $subject)->where('id', '<>', $uid)->exists();
            if ($other) throw new GmailRefused(GmailRefused::TAKEN, 'google_taken');
            $before = self::row($uid);
            $update = ['google_subject' => $subject, 'updated_at' => now()];
            if (self::ready()) $update += ['google_email' => $gmail, 'google_pending_email' => null];
            try {
                DB::table('users')->where('id', $uid)->update($update);
            } catch (QueryException) {
                throw new GmailRefused(GmailRefused::TAKEN, 'google_taken');
            }
            self::log($actorId, $uid, $action, self::shown($before), 'linked ' . (self::mask($gmail) ?? '(no address)'));
        });
    }

    /** Removes the link of $uid (subject and its Gmail); $withPending also removes a pending Gmail. */
    public static function unlink(int $uid, ?int $actorId, string $action, bool $withPending = false): void
    {
        $before = self::row($uid);
        $update = ['google_subject' => null, 'updated_at' => now()];
        if (self::ready()) {
            $update['google_email'] = null;
            if ($withPending) $update['google_pending_email'] = null;
        }
        DB::table('users')->where('id', $uid)->update($update);
        self::log($actorId, $uid, $action, self::shown($before), $withPending || !self::ready() ? null : self::stored($before?->google_pending_email ?? null));
    }

    /**
     * A manager sets ($gmail) or clears (null) the Gmail of $uid. Setting stores a pending Gmail and removes a current
     * link to another Gmail (the new one links at the person's next Google sign-in); setting the Gmail already linked
     * changes nothing. Clearing removes the link and the pending Gmail. A Gmail another account uses (linked, pending or
     * as its email) is refused.
     *
     * @throws GmailRefused
     */
    public static function setByManager(int $uid, mixed $gmail, int $actorId): void
    {
        if (!self::ready()) throw new GmailRefused(GmailRefused::FAILED, 'unavailable');
        if ($gmail === null || (is_string($gmail) && trim($gmail) === '')) {
            self::unlink($uid, $actorId, 'manager_clear', withPending: true);

            return;
        }
        $address = self::normalize($gmail) ?? throw new GmailRefused(GmailRefused::BAD_GMAIL, 'invalid');
        DB::transaction(function () use ($uid, $address, $actorId) {
            $used = DB::table('users')->where('id', '<>', $uid)
                ->where(fn ($q) => $q->where('google_pending_email', $address)->orWhere('google_email', $address)->orWhereRaw('LOWER(email) = ?', [$address]))
                ->exists();
            if ($used) throw new GmailRefused(GmailRefused::GMAIL_TAKEN, 'gmail_taken');
            $before = self::row($uid);
            if (trim((string) ($before?->google_subject ?? '')) !== '' && ($before->google_email ?? null) === $address) return;
            try {
                DB::table('users')->where('id', $uid)->update(['google_subject' => null, 'google_email' => null,
                    'google_pending_email' => $address, 'updated_at' => now()]);
            } catch (QueryException) {
                throw new GmailRefused(GmailRefused::GMAIL_TAKEN, 'gmail_taken');
            }
            self::log($actorId, $uid, 'manager_set', self::shown($before), 'pending ' . self::mask($address));
        });
    }

    private static function row(int $uid): ?object
    {
        $cols = ['id', 'google_subject'];
        if (self::ready()) array_push($cols, 'google_email', 'google_pending_email');

        return DB::table('users')->where('id', $uid)->first($cols);
    }

    /** What a row had, for the log: "linked a•••@x", "pending a•••@x" or none. */
    private static function shown(?object $row): ?string
    {
        if ($row === null) return null;
        $s = self::stateOfRow($row);

        return $s['state'] === self::NONE ? null : $s['state'] . ' ' . ($s['address'] ?? '(no address)');
    }

    private static function stored(?string $pending): ?string
    {
        return $pending === null || trim($pending) === '' ? null : 'pending ' . self::mask($pending);
    }

    private static function log(?int $actorId, int $uid, string $action, ?string $old, ?string $new): void
    {
        Log::info('GMAIL_LINK_CHANGE', ['actor' => $actorId, 'user' => $uid, 'action' => $action, 'old' => $old, 'new' => $new,
            'at' => now()->toIso8601String()]);
    }
}

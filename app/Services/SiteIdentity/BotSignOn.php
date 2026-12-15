<?php

namespace App\Services\SiteIdentity;

use App\Support\Company;
use App\Support\UserCompanies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 392: signing in once from incepxionbot. The bot asks (signed, server to server) for a one-time ticket for one
 * site user; the person's browser brings it to GET /auth/bot-sign-on, which signs them in as /login does.
 *
 * - Switch: the app_settings row `bot_sign_on.enabled` = 1, and only while the identity API is on too.
 * - A ticket is 32 random bytes (64 hex characters). Only its sha256 is a cache key; the row holds the user, the company
 *   and when it was issued, never the ticket. It lives TTL seconds and is used once: Cache::add of a "used" marker is
 *   the one atomic step (the 379 nonce does the same), so two browsers racing with one ticket get one sign-in.
 * - The ticket is never logged: the log lines carry the user id and the company only.
 *
 * Why a GET: the browser follows a redirect from the bot, so the ticket is in a URL. It is accepted only because it is
 * single use and short lived; by the time a URL reaches an access log or the browser history it is used or expired.
 */
final class BotSignOn
{
    public const KEY = 'bot_sign_on.enabled';
    public const TTL = 60;
    public const SOURCE = 'incepxionbot';

    /** sign-on/match lookups per signing company per minute (the bot asks once per person, site and 5 minutes). */
    public const MATCH_PER_MINUTE = 30;

    private const MATCH_LIMIT_KEY = 'bot-sign-on-match:';
    private const PREFIX = 'bot-sign-on:v1:';
    private const TICKET = '/^[0-9a-f]{64}$/D';
    private const MAX_PATH = 2000;

    public static function enabled(): bool
    {
        if (!IdentitySwitch::enabled()) return false;
        try {
            return trim((string) DB::table('app_settings')->where('key', self::KEY)->value('value')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** POST sign-on: a ticket for the actor (an account the identity API serves: Actor::of checked it). */
    public static function issue(Actor $actor): array
    {
        $ticket = bin2hex(random_bytes(32));
        // Kept a second past TTL: the issued time decides (60 s pass, 61 s do not), not the store's own expiry.
        Cache::put(self::key($ticket), ['user' => $actor->id, 'company' => $actor->company, 'issued_at' => now()->getTimestamp()], self::TTL + 1);
        Log::info('bot sign-on ticket issued', ['user_id' => $actor->id, 'company' => $actor->company]);

        return ['ticket' => $ticket, 'expires_in' => self::TTL];
    }

    /**
     * The ticket's {user, company} once, or null: not a ticket, unknown, used or expired. Using it, even a wrong one,
     * marks it used.
     *
     * @return array{user: int, company: string}|null
     */
    public static function consume(mixed $ticket): ?array
    {
        if (!is_string($ticket) || !preg_match(self::TICKET, $ticket)) return null;
        $key = self::key($ticket);
        if (!Cache::add($key . ':used', 1, self::TTL * 2)) return null;
        $row = Cache::get($key);
        Cache::forget($key);
        if (!is_array($row) || !is_int($row['user'] ?? null) || !is_string($row['company'] ?? null) || !is_int($row['issued_at'] ?? null)) return null;
        if (now()->getTimestamp() - $row['issued_at'] > self::TTL) return null;

        return ['user' => $row['user'], 'company' => $row['company']];
    }

    /**
     * POST sign-on/match (actor 0): the one account of the signing company with this email (trimmed, any case, as
     * /login matches it) that the identity API may serve. None, several, inactive: no_account.
     *
     * @return array{user_id: int}
     */
    public static function match(array $body, ?string $signer): array
    {
        $email = $body['email'] ?? null;
        if (!is_string($email)) throw IdentityError::invalid('Send email.');
        $email = mb_strtolower(trim($email));
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw IdentityError::invalid('Send a valid email.');

        $co = $signer ?? Company::default();
        // Actor 0 has no actor bucket in SiteIdentityGuard: this lookup has its own, per signing company.
        if (!RateLimiter::attempt(self::MATCH_LIMIT_KEY . $co, self::MATCH_PER_MINUTE, fn () => true, 60)) throw new IdentityError('too_many_attempts');
        $ids = UserCompanies::scope(DB::table('users'), 'users.id', $co)->whereRaw('LOWER(users.email) = ?', [$email])
            ->orderBy('users.id')->limit(2)->pluck('users.id')->all();
        if (count($ids) !== 1) throw new IdentityError('no_account');
        try {
            $actor = Actor::of((int) $ids[0]);
        } catch (IdentityError) {
            throw new IdentityError('no_account');
        }
        if ($actor->company !== $co) throw new IdentityError('no_account');

        return ['user_id' => $actor->id];
    }

    /** `to` when it is a path on this host: starts with "/", not "//", no backslash, space or control character. Else "/". */
    public static function safePath(mixed $to): string
    {
        if (!is_string($to) || $to === '' || strlen($to) > self::MAX_PATH) return '/';
        if ($to[0] !== '/' || str_starts_with($to, '//')) return '/';
        if (preg_match('/[\\\\\x00-\x20\x7f]/', $to)) return '/';
        if (!mb_check_encoding($to, 'UTF-8')) return '/';

        return $to;
    }

    private static function key(string $ticket): string
    {
        return self::PREFIX . hash('sha256', $ticket);
    }
}

<?php

namespace App\Services\SiteIdentity;

use App\Models\AllowedIp;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 379 S-379.A and E.3: the bot's sign-in checks, the site's own rules applied to a person signing in on the bot.
 * - Wrong password, unknown email and a deactivated person get the same 401 `invalid_credentials`; an unknown email
 *   still runs one hash check, so the answer takes as long.
 * - Failures are counted per email (10 in 15 minutes) and per client IP (30 in 15 minutes); past either, every try is
 *   429 until the window ends, the right password too. The count is checked before any hash.
 * - Right password: the company must be active on this server (403 `company_inactive`, the /login message), and the
 *   person's IP (signed `client_ip`) must be on their company's allowed list unless they are a CEO, as the
 *   allowed_ip middleware does (403 `ip_not_allowed`, its message).
 * Nothing here logs an email, a password or a hash. No Login event and no session: the bot keeps its own.
 */
final class SignInCheck
{
    public const EMAIL_FAILURES = 10;
    public const IP_FAILURES = 30;
    public const WINDOW = 900;

    /**
     * Fixed bcrypt hashes of a throwaway value, one per cost, for an unknown email: Hash::check against the one at the
     * configured cost (hashing.bcrypt.rounds) costs what a real account's check costs, and nothing is hashed on the
     * first call, so every attempt is one bcrypt, known email or not. A cost not listed uses the nearest one below.
     */
    public const DUMMY_HASHES = [
        4 => '$2y$04$vKQfD9TLuERdkXAMVE.a7O8DYCkXwHSfUWupRCTCpW0jqDCLVqhqK',
        10 => '$2y$10$tStLHd/J8hwB15lpoYt3Y.2rJLqOtbs9KMzTKD9dVmfdI.5uozupK',
        11 => '$2y$11$U2deJLa9CeMEDh.EfuVSAuxo0ATeXr4IK0y8g/Kpj84yVrSopjDIC',
        12 => '$2y$12$4RYlLIqk8aHShGvvdrYwbuLrcJRV/21jggmB10SmldaV9U7IgDko2',
        13 => '$2y$13$a62LgSTi5HSW3EGTv7H/ie3srYQmCy1hBrCAQK9faJpc8GCrRsKA6',
        14 => '$2y$14$1Un.CgsG9MyeXjKALRmSU.nKgOxnPOEvpEgEUnIQC2DhqLRbSBXUm',
    ];

    /** POST sign-in. */
    public static function password(array $body): array
    {
        $email = $body['email'] ?? null;
        $password = $body['password'] ?? null;
        if (!is_string($email) || !is_string($password)) throw IdentityError::invalid('Send email, password and client_ip.');
        $ip = self::ip($body['client_ip'] ?? null);
        // As /login: the email trimmed (the TrimStrings middleware), matched in any case (the MySQL collation).
        $emailKey = mb_strtolower(trim($email));
        $keys = ['site-identity:fail:email:' . sha1($emailKey), 'site-identity:fail:ip:' . sha1($ip)];
        if (RateLimiter::tooManyAttempts($keys[0], self::EMAIL_FAILURES) || RateLimiter::tooManyAttempts($keys[1], self::IP_FAILURES)) {
            throw new IdentityError('too_many_attempts');
        }

        $user = ($emailKey === '' || strlen($emailKey) > 255) ? null
            : DB::table('users')->whereRaw('LOWER(email) = ?', [$emailKey])->orderBy('id')->first(['id', 'password']);
        $ok = Hash::check($password, $user?->password ?? self::dummyHash());
        if ($user === null || !$ok) self::fail($keys);

        $row = self::admit((int) $user->id, $ip, $keys);
        RateLimiter::clear($keys[0]);

        return $row;
    }

    /** POST sign-in-google: the linked person only, with the same checks after the password (no email fallback). */
    public static function google(array $body): array
    {
        $subject = $body['google_subject'] ?? null;
        if (!is_string($subject) || $subject === '' || strlen($subject) > 255) throw IdentityError::invalid('Send google_subject and client_ip.');
        $ip = self::ip($body['client_ip'] ?? null);
        $keys = ['site-identity:fail:google:' . sha1($subject), 'site-identity:fail:ip:' . sha1($ip)];
        if (RateLimiter::tooManyAttempts($keys[0], self::EMAIL_FAILURES) || RateLimiter::tooManyAttempts($keys[1], self::IP_FAILURES)) {
            throw new IdentityError('too_many_attempts');
        }
        $user = People::ofGoogle($subject);
        if ($user === null) {
            foreach ($keys as $k) RateLimiter::hit($k, self::WINDOW);
            throw new IdentityError('not_linked');
        }

        return self::admit((int) $user->id, $ip, $keys);
    }

    /** The checks after the password: active person, active company, allowed IP. */
    private static function admit(int $id, string $ip, array $keys): array
    {
        $row = People::rowsOf([$id])[$id] ?? null;
        if ($row === null || People::inactive($row['profile']?->status)) self::fail($keys);
        if (config('company.rows') && !Company::canSignIn($id)) {
            throw new IdentityError('company_inactive', Company::INACTIVE_SIGN_IN);
        }
        if (!self::ipAllowed($id, $row['profile']?->role ?? null, $ip)) {
            throw new IdentityError('ip_not_allowed', "Access denied. Your IP is not allowed: {$ip}");
        }

        return People::shape($row);
    }

    /** AllowedIpMiddleware's rule for a person and an IP (the one the bot sends, or the browser's at the spec 392 sign-on): CEO and Owner exempt. */
    public static function ipAllowed(int $id, ?string $role, string $ip): bool
    {
        if (\App\Support\AccountRoles::isCeoOrOwner($role)) return true;
        if (app()->environment('local')) return true;
        if (in_array($ip, ['127.0.0.1', '::1'], true)) return false;

        return Company::as(Company::ofUser($id), fn () => AllowedIp::allows($ip));
    }

    private static function ip(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if ($v === '' || filter_var($v, FILTER_VALIDATE_IP) === false) throw IdentityError::invalid('client_ip must be the person\'s IP address.');

        return $v;
    }

    /** @return never */
    private static function fail(array $keys): void
    {
        foreach ($keys as $k) RateLimiter::hit($k, self::WINDOW);

        throw new IdentityError('invalid_credentials');
    }

    /** The fixed hash at the configured cost (see DUMMY_HASHES). */
    public static function dummyHash(): string
    {
        $cost = (int) config('hashing.bcrypt.rounds', 12);
        $best = self::DUMMY_HASHES[4];
        foreach (self::DUMMY_HASHES as $c => $hash) if ($c <= $cost) $best = $hash;

        return $best;
    }
}

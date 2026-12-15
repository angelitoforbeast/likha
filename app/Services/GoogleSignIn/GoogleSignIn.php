<?php

namespace App\Services\GoogleSignIn;

use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 391: "Sign in with Google" on the site, through Laravel's HTTP client only (no package). OpenID Connect
 * authorization code flow with `state`, `nonce` and PKCE (S256).
 *
 * - Off unless both services.google_signin.client_id and .client_secret are set (GOOGLE_SIGNIN_CLIENT_ID,
 *   GOOGLE_SIGNIN_CLIENT_SECRET): every /auth/google/* route is 404 and no button is drawn.
 * - The redirect URI is https://<request host>/auth/google/callback, built only for one of the app's own hosts (the
 *   companies' addresses and APP_URL, with or without www.); for any other Host header there is no round trip.
 * - One round trip per session at a time, used once, at most 10 minutes old, on the host it started on.
 * - The code is exchanged at Google's token endpoint with the client secret and the PKCE verifier. The ID token is then
 *   checked by Google's tokeninfo endpoint (which verifies its signature) and here: iss, aud = our client id, exp in the
 *   future, our nonce, a printable subject, email_verified true and a valid email.
 * Everything from the browser and from Google is untrusted. No token, code or address is logged.
 */
final class GoogleSignIn
{
    public const AUTHORISE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';
    public const CALLBACK_PATH = '/auth/google/callback';
    public const SESSION_KEY = 'google_signin_391';
    public const MODE_LOGIN = 'login';
    public const MODE_LINK = 'link';
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];
    private const MAX_AGE = 600;
    private const STATE_LENGTH = 40;
    private const SUBJECT = '/\A[\x21-\x7E]{1,255}\z/';

    public static function configured(): bool
    {
        return trim((string) config('services.google_signin.client_id')) !== ''
            && trim((string) config('services.google_signin.client_secret')) !== '';
    }

    /** The request's host when it is one of the app's own, lower case; else null. */
    public static function ownHost(Request $request): ?string
    {
        $host = mb_strtolower(trim((string) $request->getHost()));
        if ($host === '') return null;
        $bare = self::bare($host);
        $hosts = [self::bare((string) parse_url((string) config('app.url'), PHP_URL_HOST))];
        try {
            foreach (Company::siteHosts() as $h) $hosts[] = self::bare($h);
            foreach (Company::active() as $co) $hosts[] = self::bare((string) parse_url(Company::url($co), PHP_URL_HOST));
        } catch (Throwable) {
            // no company rows on this database: APP_URL's host only
        }

        return in_array($bare, array_filter($hosts), true) ? $host : null;
    }

    /**
     * The companies whose sign-ins this host takes: the active companies whose address is the request's host, else (no
     * address matches, or one company) the server's own company. The host only narrows: it never lets anyone in.
     *
     * @return list<string>
     */
    public static function hostCompanies(Request $request): array
    {
        $host = self::bare((string) $request->getHost());
        $found = [];
        foreach (Company::active() as $co) {
            if ($host !== '' && self::bare((string) parse_url(Company::url($co), PHP_URL_HOST)) === $host) $found[] = $co;
        }

        return $found !== [] ? $found : [Company::default()];
    }

    public static function redirectUri(string $host): string
    {
        return 'https://' . $host . self::CALLBACK_PATH;
    }

    /** Starts a round trip for this session and returns Google's address to send the browser to. */
    public static function start(Request $request, string $host, string $mode, ?int $userId = null): string
    {
        $state = Str::random(self::STATE_LENGTH);
        $nonce = Str::random(self::STATE_LENGTH);
        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'host' => $host,
            'mode' => $mode, 'user_id' => $userId, 'at' => now()->getTimestamp()]);

        return self::AUTHORISE_URL . '?' . http_build_query([
            'client_id' => trim((string) config('services.google_signin.client_id')),
            'redirect_uri' => self::redirectUri($host),
            'response_type' => 'code',
            'scope' => 'openid email',
            'prompt' => 'select_account',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * The round trip this callback belongs to, or null. The stored one is removed on every read (a wrong guess too).
     *
     * @return array{nonce: string, verifier: string, mode: string, user_id: ?int}|null
     */
    public static function take(Request $request, string $host): ?array
    {
        $stored = $request->session()->pull(self::SESSION_KEY);
        $given = $request->query('state');
        if (!is_array($stored) || !is_string($given) || strlen($given) !== self::STATE_LENGTH) return null;
        $ok = is_string($stored['state'] ?? null) && hash_equals($stored['state'], $given)
            && is_string($stored['nonce'] ?? null) && is_string($stored['verifier'] ?? null)
            && ($stored['host'] ?? null) === $host
            && in_array($stored['mode'] ?? null, [self::MODE_LOGIN, self::MODE_LINK], true)
            && is_int($stored['at'] ?? null) && now()->getTimestamp() - $stored['at'] <= self::MAX_AGE && now()->getTimestamp() >= $stored['at'];

        return $ok ? ['nonce' => $stored['nonce'], 'verifier' => $stored['verifier'], 'mode' => $stored['mode'],
            'user_id' => is_int($stored['user_id'] ?? null) ? $stored['user_id'] : null] : null;
    }

    /**
     * Exchanges the callback's code and verifies the ID token. Returns the subject and the verified Gmail.
     *
     * @return array{subject: string, email: string}
     * @throws GmailRefused
     */
    public static function identity(#[\SensitiveParameter] mixed $code, string $host, array $trip): array
    {
        if (!is_string($code) || $code === '' || strlen($code) > 2048) throw new GmailRefused(GmailRefused::FAILED, 'bad_code');
        $clientId = trim((string) config('services.google_signin.client_id'));
        try {
            $token = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15)->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => self::redirectUri($host),
                'client_id' => $clientId,
                'client_secret' => trim((string) config('services.google_signin.client_secret')),
                'code_verifier' => $trip['verifier'],
            ]);
            $idToken = $token->status() === 200 ? ($token->json('id_token')) : null;
            if (!is_string($idToken) || $idToken === '' || strlen($idToken) > 8192) throw new GmailRefused(GmailRefused::FAILED, 'token_refused');
            $info = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15)->get(self::TOKENINFO_URL, ['id_token' => $idToken]);
            $claims = $info->status() === 200 ? $info->json() : null;
        } catch (GmailRefused $e) {
            self::note($e->reason);
            throw $e;
        } catch (Throwable) {
            self::note('unreachable');
            throw new GmailRefused(GmailRefused::FAILED, 'unreachable');
        }

        return self::claims(is_array($claims) ? $claims : [], $clientId, $trip['nonce']);
    }

    /**
     * @return array{subject: string, email: string}
     * @throws GmailRefused
     */
    public static function claims(array $c, string $clientId, string $nonce): array
    {
        $exp = $c['exp'] ?? null;
        $exp = is_int($exp) || (is_string($exp) && ctype_digit($exp)) ? (int) $exp : 0;
        $sub = $c['sub'] ?? null;
        $valid = in_array($c['iss'] ?? null, self::ISSUERS, true)
            && is_string($c['aud'] ?? null) && $clientId !== '' && hash_equals($clientId, $c['aud'])
            && $exp > now()->getTimestamp()
            && is_string($c['nonce'] ?? null) && hash_equals($nonce, $c['nonce'])
            && is_string($sub) && preg_match(self::SUBJECT, $sub) === 1;
        if (!$valid) {
            self::note('bad_token');
            throw new GmailRefused(GmailRefused::FAILED, 'bad_token');
        }
        $verified = ($c['email_verified'] ?? null) === true || ($c['email_verified'] ?? null) === 'true';
        $email = GmailLinks::normalize($c['email'] ?? null);
        if (!$verified || $email === null) throw new GmailRefused(GmailRefused::UNVERIFIED, 'unverified');

        return ['subject' => $sub, 'email' => $email];
    }

    private static function note(string $reason): void
    {
        Log::warning('GOOGLE_SIGNIN_FAILED', ['reason' => $reason]);
    }

    private static function bare(string $host): string
    {
        $host = mb_strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}

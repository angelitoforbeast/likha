<?php

namespace App\Http\Middleware;

use App\Services\SiteIdentity\IdentityResponse;
use App\Services\SiteIdentity\IdentitySigning;
use App\Services\SiteIdentity\IdentitySwitch;
use App\Services\SiteIdentity\SignupCompanySigner;
use App\Services\SiteRead\SiteReadSigning;
use App\Support\Company;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 379: every check of a signed identity call, before the controller runs. The read API's guard (SiteReadGuard) with
 * these differences:
 * - its own key (IdentitySigning), so read and identity signatures never cross;
 * - bodies are allowed (JSON, at most MAX_BODY bytes) and signed by sha256 of their exact bytes; a GET has none;
 * - the actor is a site user id, 0 for the sign-in calls;
 * - the host never chooses the company: every active company's secrets are tried, and exactly one must match. With an
 *   actor (not 0) the matching company must be the actor's own company, or the answer is the same 401 as a bad signature.
 *
 * Off (`site_identity.enabled` unset): 404 for every route, before anything else is read. Every 401 is the same answer.
 * Nothing is written before the signature passes except the refused-call counter of the address. The body is never logged.
 */
class SiteIdentityGuard
{
    public const ACTOR_PER_MINUTE = 120;
    public const SKEW = 60;
    public const NONCE_SECONDS = 180;
    public const MAX_BODY = 262144;
    /** Amendment 421-4: the page settings actions that carry more (Replace's picture, a large Save); nothing else. */
    public const PAGE_SETTINGS_BODY = ['upload' => 16777216, 'save' => 2097152];
    public const HEADERS = ['x-site-read-version', 'x-site-read-timestamp', 'x-site-read-nonce', 'x-site-read-actor', 'x-site-read-signature'];
    /**
     * Spec 448: the bookings Preview JSON carries the pasted text (BookingJsonPreview::MAX_BYTES, 1 MiB) inside its JSON
     * body: room for that text JSON-encoded, so a text just over 1 MiB still gets the screen's "too big" answer.
     */
    public const BOOKINGS_PREVIEW_BODY = 4194304;
    /**
     * Amendment 462-3: the company profile POST may carry the logo as base64 in its JSON body: the logo limit
     * (CompanyLogo::MAX_BYTES, the sign-up's 1,048,576) as base64 plus 64 KB for the other fields = 1,463,638 bytes.
     */
    public static function companyProfileBody(): int
    {
        return (int) ceil(\App\Support\CompanyLogo::MAX_BYTES * 4 / 3) + 65536;
    }

    /** The largest body of this call: MAX_BODY, or more for a POST of page settings upload or save (421-4), of the bookings Preview JSON (448) or of the company profile (462-3). */
    public static function maxBody(Request $request, string $route): int
    {
        $action = $request->route('action');
        if ($route === 'site-identity.bookings.raw-preview' && $request->getRealMethod() === 'POST') return self::BOOKINGS_PREVIEW_BODY;
        if ($route === 'site-identity.company-settings.profile' && $request->getRealMethod() === 'POST') return self::companyProfileBody();

        return $route === 'site-identity.page-settings' && $request->getRealMethod() === 'POST' && is_string($action) && isset(self::PAGE_SETTINGS_BODY[$action])
            ? self::PAGE_SETTINGS_BODY[$action] : self::MAX_BODY;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $route = (string) $request->route()?->getName();
        try {
            if (!IdentitySwitch::enabled()) return IdentityResponse::error('not_found');

            // REMOTE_ADDR: the bot's server (the app trusts every proxy, so X-Forwarded-For is the caller's choice). Refused
            // calls from one address are capped low (site_identity.unsigned_per_minute), signed calls high
            // (site_identity.signed_per_minute), so the bot's normal load is never throttled.
            $addr = sha1((string) $request->server('REMOTE_ADDR'));
            if (RateLimiter::tooManyAttempts('site-identity:addr:refused:' . $addr, (int) config('site_identity.unsigned_per_minute', 300))) {
                return $this->refuse('slow_down', $route);
            }

            if ($request->headers->has('transfer-encoding')) return $this->refused($addr, $route);
            $max = self::maxBody($request, $route);
            $length = $request->headers->get('content-length');
            if ($length !== null && (!ctype_digit($length) || (int) $length > $max)) return $this->refuse('too_large', $route);
            $body = (string) $request->getContent();
            if (strlen($body) > $max) return $this->refuse('too_large', $route);
            if ($request->getRealMethod() === 'GET' && $body !== '') return $this->refused($addr, $route);

            $signed = $this->signed($request, $body);
            if ($signed === null) return $this->refused($addr, $route);
            [$gateway, $actor, $nonce, $signer] = $signed;
            // Signer binding: one company's secret never acts as another company's person. Spec 425: except the server's
            // own company's secret for a person of an approved company made by sign-up with no secret of its own.
            if ($actor !== '0' && $signer !== null && ($co = Company::ofUser((int) $actor)) !== $signer
                && !SignupCompanySigner::covers($signer, $co)) {
                return $this->refused($addr, $route);
            }

            if (!Cache::add('site-identity:nonce:v1:' . ($signer ?? Company::default()) . ':' . $gateway . ':' . $nonce, 1, self::NONCE_SECONDS)) {
                return $this->refused($addr, $route);
            }

            if (RateLimiter::increment('site-identity:addr:signed:' . $addr, 60) > (int) config('site_identity.signed_per_minute', 6000)) {
                return $this->refuse('slow_down', $route);
            }
            // Actor 0 (sign-in) has no actor bucket: the per-email and per-client_ip limits of SignInCheck cover it.
            if ($actor !== '0' && RateLimiter::increment('site-identity:actor:' . $gateway . ':' . $actor, 60) > self::ACTOR_PER_MINUTE) {
                return $this->refuse('slow_down', $route);
            }
        } catch (Throwable $e) {
            self::logException('site identity guard failed', $e, $route);

            return IdentityResponse::error('unavailable');
        }

        $request->attributes->set('site_identity', ['gateway' => $gateway, 'actor' => (int) $actor, 'signer' => $signer, 'body' => $body]);
        $response = $next($request);
        Log::info('site identity', ['route' => $route, 'gateway' => $gateway, 'actor' => (int) $actor, 'status' => $response->getStatusCode(),
            'ms' => (int) round((hrtime(true) - $started) / 1e6)]);

        return $response;
    }

    /**
     * Headers, time and signature. Null = refused (401).
     *
     * @return array{0: string, 1: string, 2: string, 3: ?string}|null gateway, actor, nonce, signing company (null: one company)
     */
    private function signed(Request $request, string $body): ?array
    {
        $h = [];
        foreach (self::HEADERS as $name) {
            $values = $request->headers->all($name);
            if (count($values) !== 1 || !is_string($values[0])) return null;
            $h[$name] = $values[0];
        }
        if ($h['x-site-read-version'] !== IdentitySigning::VERSION) return null;
        $ts = $h['x-site-read-timestamp'];
        $nonce = $h['x-site-read-nonce'];
        $actor = $h['x-site-read-actor'];
        if (!preg_match('/^[0-9]{1,12}$/D', $ts) || !preg_match('/^[0-9a-f]{32}$/D', $nonce) || !preg_match(IdentitySigning::ACTOR, $actor)
            || !preg_match('/^v1=([0-9a-f]{64})$/D', $h['x-site-read-signature'], $m)) {
            return null;
        }
        if (abs(now()->getTimestamp() - (int) $ts) > self::SKEW) return null;

        // The raw request URI, exactly as sent. Only plain path characters: no escapes the two sides could read apart.
        $parts = explode('?', $request->getRequestUri(), 2);
        $path = $parts[0];
        if (!str_starts_with($path, IdentitySigning::PREFIX) || !preg_match('#^[A-Za-z0-9/_-]+$#D', $path)) return null;
        $canonical = SiteReadSigning::canonical($parts[1] ?? '');
        if ($canonical === null) return null;

        $text = IdentitySigning::text($request->getRealMethod(), $path, $canonical[0], $ts, $nonce, $actor, $body);
        $cos = Company::several() ? Company::active() : [null];
        $matches = [];
        // Every linked gateway of every company is tried (no early exit); exactly one must match.
        foreach ($cos as $co) {
            $roots = $co === null ? SiteReadGuard::roots() : Company::as($co, fn () => SiteReadGuard::roots());
            foreach ($roots as $gateway => $root) {
                if ($root === '') continue;
                if (hash_equals(IdentitySigning::sign(IdentitySigning::key($root), $text), $m[1])) $matches[] = [$gateway, $co];
            }
        }
        if (count($matches) !== 1) return null;

        return [$matches[0][0], $actor, $nonce, $matches[0][1]];
    }

    /** A 401, counted against the calling address's refused-call limit. */
    private function refused(string $addr, string $route): Response
    {
        RateLimiter::hit('site-identity:addr:refused:' . $addr, 60);

        return $this->refuse('unauthorized', $route);
    }

    private function refuse(string $code, string $route): Response
    {
        try {
            if (RateLimiter::increment('site-identity:refusal-log', 60) <= 60) Log::warning('site identity refused', ['route' => $route, 'reason' => $code]);
        } catch (Throwable) {
        }

        return IdentityResponse::error($code);
    }

    /** Only the class and the SQL error code: an exception message can carry bindings (an email, a hash). */
    public static function logException(string $message, Throwable $e, string $route): void
    {
        $code = $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? null) : null;
        Log::warning($message, ['route' => $route, 'exception' => $e::class, 'sql_code' => is_scalar($code) ? $code : null]);
    }
}

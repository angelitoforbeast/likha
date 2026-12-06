<?php

namespace App\Http\Middleware;

use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\Gateways;
use App\Services\SiteRead\SiteIdentity;
use App\Services\SiteRead\SiteReadActors;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteRead\SiteReadSigning;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 357 sections 1 to 3: every check of a signed read, in the spec's order, before the controller runs. Its own
 * middleware on the three read routes only, so the page-transfer signing (GatewaySiteController) is never touched and
 * never accepts a read signature, and this never accepts theirs.
 *
 * Nothing is written before the signature passes except the two rate-limit counters: the actors row is read without a
 * cache, and the nonce is stored only after the signature. Every 401 is the same answer, so a caller can't learn which
 * check failed. The body is judged by its headers only; this code never reads it.
 */
class SiteReadGuard
{
    public const IP_PER_MINUTE = 60;
    public const ACTOR_PER_MINUTE = 30;
    public const SKEW = 60;
    public const NONCE_SECONDS = 180;
    /** Refusals are logged only while the caller's IP count for the minute is at most this, so a flood can't fill the log. */
    public const LOG_REFUSALS_PER_IP = 10;
    public const LOG_REFUSALS_SITE = 60;
    public const HEADERS = ['x-site-read-version', 'x-site-read-timestamp', 'x-site-read-nonce', 'x-site-read-actor', 'x-site-read-signature'];

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $route = self::routeOf($request);
        // 1. Method: HEAD and the rest never reach a read. getRealMethod ignores method-override headers and fields.
        if ($request->getRealMethod() !== 'GET') return SiteReadResponse::error('method');

        $ipHits = 0;
        try {
            // 2. Per connection address. hit-then-compare: the increment is atomic, so two requests at once can't both pass at
            // the limit. REMOTE_ADDR, not $request->ip(): the app trusts every proxy, so X-Forwarded-For is chosen by the caller.
            // Behind a proxy on the same path every caller shares the proxy's address, which only makes the limit stricter.
            $ipHits = RateLimiter::increment('site-read:ip:' . sha1((string) $request->server('REMOTE_ADDR')), 60);
            if ($ipHits > self::IP_PER_MINUTE) return $this->refuse('slow_down', $route, $ipHits === self::IP_PER_MINUTE + 1);

            // 3. Feature on, and this site known.
            [$state, $pairs] = SiteReadActors::read();
            if ($state === SiteReadActors::OFF) return $this->refuse('not_enabled', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            if ($state === SiteReadActors::MALFORMED) return $this->refuse('unavailable', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            $site = SiteIdentity::current();
            if ($site === null) return $this->refuse('unavailable', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);

            // 4. Empty body, from the headers alone.
            $length = $request->headers->get('content-length');
            if ($request->headers->has('transfer-encoding') || ($length !== null && $length !== '0')) {
                return $this->refuse('body', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            }

            // 5 and 6. Headers, time, signature.
            $signed = $this->signed($request, $route);
            if ($signed === null) return $this->refuse('refused', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            [$gateway, $k, $actor, $nonce, $params] = $signed;

            // 7. One-time nonce, in the cache shared by the site's web servers. A cache failure reads nothing.
            if (!Cache::add('site-read:nonce:v1:' . $site . ':' . $gateway . ':' . $nonce, 1, self::NONCE_SECONDS)) {
                return $this->refuse('refused', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            }

            // 8. The account Forbeast reports must be listed for the gateway that signed.
            if (!isset($pairs[$gateway . ':' . $actor])) return $this->refuse('actor', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);

            // 9. Per gateway and actor.
            $actorHits = RateLimiter::increment('site-read:actor:' . $gateway . ':' . $actor, 60);
            if ($actorHits > self::ACTOR_PER_MINUTE) return $this->refuse('slow_down', $route, $actorHits === self::ACTOR_PER_MINUTE + 1 || $ipHits <= self::LOG_REFUSALS_PER_IP);
        } catch (Throwable $e) {
            self::logException('site read guard failed', $e, $route);

            return SiteReadResponse::error('unavailable');
        }

        $request->attributes->add(['site_read' => ['site' => $site, 'gateway' => $gateway, 'actor' => $actor, 'key' => $k, 'params' => $params]]);
        $response = $next($request);
        Log::info('site read', ['site' => $site, 'gateway' => $gateway, 'actor' => $actor, 'route' => $route, 'status' => $response->getStatusCode(),
            'ms' => (int) round((hrtime(true) - $started) / 1e6)]);

        return $response;
    }

    /**
     * Steps 5 and 6. Null = refused (401).
     * @return array{0: string, 1: string, 2: string, 3: string, 4: array<string, string>}|null gateway, K, actor, nonce, params
     */
    private function signed(Request $request, string $route): ?array
    {
        $h = [];
        foreach (self::HEADERS as $name) {
            $values = $request->headers->all($name);
            if (count($values) !== 1 || !is_string($values[0])) return null;
            $h[$name] = $values[0];
        }
        if ($h['x-site-read-version'] !== SiteReadSigning::VERSION) return null;
        $ts = $h['x-site-read-timestamp'];
        $nonce = $h['x-site-read-nonce'];
        $actor = $h['x-site-read-actor'];
        if (!preg_match('/^[0-9]{1,12}$/D', $ts) || !preg_match('/^[0-9a-f]{32}$/D', $nonce) || !SiteReadActors::validActor($actor)
            || !preg_match('/^v1=([0-9a-f]{64})$/D', $h['x-site-read-signature'], $m)) {
            return null;
        }
        if (abs(now()->getTimestamp() - (int) $ts) > self::SKEW) return null;

        // The raw request URI, exactly as sent: Laravel's parsed query would turn "+" into a space and "a[]" into arrays.
        $parts = explode('?', $request->getRequestUri(), 2);
        $path = $parts[0];
        if (!isset(SiteReadSigning::PATHS[$route]) || $path !== SiteReadSigning::PATHS[$route]) return null;
        $canonical = SiteReadSigning::canonical($parts[1] ?? '');
        if ($canonical === null) return null;

        $text = SiteReadSigning::text('GET', $path, $canonical[0], $ts, $nonce, $actor, hash('sha256', ''));
        $matches = [];
        // Every linked gateway is tried (no early exit); exactly one must match, and it names the gateway.
        foreach (Gateways::ALL as $gateway) {
            $root = ForbeastSite::secret($gateway);
            if ($root === '') continue;
            $k = SiteReadSigning::key($root);
            if (hash_equals(SiteReadSigning::sign($k, $text), $m[1])) $matches[] = [$gateway, $k];
        }
        if (count($matches) !== 1) return null;

        return [$matches[0][0], $matches[0][1], $actor, $nonce, $canonical[1]];
    }

    private function refuse(string $code, string $route, bool $log): Response
    {
        // Also at most LOG_REFUSALS_SITE lines a minute for the whole site: callers on many addresses could otherwise fill
        // the log, since the per-address cap counts each address apart. A rate-limit
        // counter, the only kind of write allowed before the signature passes.
        try {
            if ($log && RateLimiter::increment('site-read:refusal-log', 60) <= self::LOG_REFUSALS_SITE) {
                Log::warning('site read refused', ['route' => $route, 'reason' => $code]);
            }
        } catch (Throwable) {
        }

        return SiteReadResponse::error($code);
    }

    /** replies | results | nav, from the matched route's name. */
    public static function routeOf(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return str_starts_with($name, 'site-read.') ? substr($name, strlen('site-read.')) : '';
    }

    /** Only the class and the SQL error code: an exception message can carry SQL bindings or other request data. */
    public static function logException(string $message, Throwable $e, string $route): void
    {
        $code = $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? null) : null;
        Log::warning($message, ['route' => $route, 'exception' => $e::class, 'sql_code' => is_scalar($code) ? $code : null]);
    }
}

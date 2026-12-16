<?php

namespace App\Http\Middleware;

use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\Gateways;
use App\Services\SiteRead\PageList;
use App\Services\SiteRead\SiteIdentity;
use App\Services\SiteRead\SiteReadActors;
use App\Services\SiteRead\SiteReadResponse;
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
 * Spec 357 sections 1 to 3: every check of a signed read, in the spec's order, before the controller runs. Its own
 * middleware on the three read routes only, so the page-transfer signing (GatewaySiteController) is never touched and
 * never accepts a read signature, and this never accepts theirs.
 *
 * Nothing is written before the signature passes except the two rate-limit counters: the actors row is read without a
 * cache, and the nonce is stored only after the signature. Every 401 is the same answer, so a caller can't learn which
 * check failed. The body is judged by its headers only; this code never reads it.
 *
 * Spec 378: with two or more active companies the signature is checked with the secrets of the company whose address is
 * the request host, else with those of every active company (exactly one must match). The read is that company's: the
 * 368d B7 rules (companyOf) run with it as the site, and a read that resolves to any other company is 404 `company`.
 */
class SiteReadGuard
{
    public const IP_PER_MINUTE = 60;
    public const ACTOR_PER_MINUTE = 30;
    /**
     * Spec 393: every bot user's read comes from the bot's one address and is signed as its one reader, so a read that names
     * the person it is for (`site_user`, spec 389) is counted per person: SITE_USER_PER_MINUTE per gateway, actor and site
     * user, within ACTOR_WIDE_PER_MINUTE for the gateway and actor across all its people. Before the signature such a call
     * counts in its own address bucket of IP_SITE_USER_PER_MINUTE. A call without `site_user` keeps the limits above.
     */
    public const SITE_USER_PER_MINUTE = 60;
    public const ACTOR_WIDE_PER_MINUTE = 1200;
    public const IP_SITE_USER_PER_MINUTE = 1200;
    public const SKEW = 60;
    public const NONCE_SECONDS = 180;
    /** Refusals are logged only while the caller's IP count for the minute is at most this, so a flood can't fill the log. */
    public const LOG_REFUSALS_PER_IP = 10;
    public const LOG_REFUSALS_SITE = 60;
    /** Spec 360: an exact pair reads the whole site (a Page list is optional); a "*" actor reads only with a Page list. */
    public const SCOPE_SITE = 'site';
    public const SCOPE_PAGES = 'pages';
    public const HEADERS = ['x-site-read-version', 'x-site-read-timestamp', 'x-site-read-nonce', 'x-site-read-actor', 'x-site-read-signature'];

    /** Spec 393 review fix: the bucket that counts this call's refusals before the signature passes (calls naming site_user). */
    private ?string $refusedKey = null;

    public function handle(Request $request, Closure $next): Response
    {
        $this->refusedKey = null;
        $started = hrtime(true);
        $route = self::routeOf($request);
        // 1. Method: HEAD and the rest never reach a read. getRealMethod ignores method-override headers and fields.
        if ($request->getRealMethod() !== 'GET') return SiteReadResponse::error('method');

        $ipHits = 0;
        try {
            // 2. Per connection address. hit-then-compare: the increment is atomic, so two requests at once can't both pass at
            // the limit. REMOTE_ADDR, not $request->ip(): the app trusts every proxy, so X-Forwarded-For is chosen by the caller.
            // Behind a proxy on the same path every caller shares the proxy's address, which only makes the limit stricter.
            // Spec 393: a call whose query names `site_user` counts in its own bucket (the signature, checked next, proves it).
            // Review fix: naming `site_user` buys no extra tries without a valid signature. Such a call's refusals before the
            // read (step 9) count in its address's own bucket of IP_PER_MINUTE, and once that is spent every call naming
            // `site_user` from the address is refused here, as today's address limit does.
            $named = self::namesSiteUser($request);
            $ip = sha1((string) $request->server('REMOTE_ADDR'));
            $this->refusedKey = $named ? 'site-read:ip:site-user-refused:' . $ip : null;
            if ($named && RateLimiter::attempts($this->refusedKey) >= self::IP_PER_MINUTE) {
                $this->refusedKey = null;

                return $this->refuse('slow_down', $route, false);
            }
            $ipLimit = $named ? self::IP_SITE_USER_PER_MINUTE : self::IP_PER_MINUTE;
            $ipHits = RateLimiter::increment('site-read:ip:' . ($named ? 'site-user:' : '') . $ip, 60);
            if ($ipHits > $ipLimit) return $this->refuse('slow_down', $route, $ipHits === $ipLimit + 1);

            // 3. Feature on, and this site known. Spec 378 review fix 4: with two or more companies the actors row is the
            // signing company's, so it is read after the signature (step 6); one company reads it here, as before.
            $several = Company::several();
            $pairs = [];
            if (!$several) {
                [$state, $pairs] = SiteReadActors::read();
                if ($state === SiteReadActors::OFF) return $this->refuse('not_enabled', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
                if ($state === SiteReadActors::MALFORMED) return $this->refuse('unavailable', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            }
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
            [$gateway, $k, $actor, $nonce, $params, $signer] = $signed;
            // Spec 378: with two or more companies the read is the signing company's: its site in the nonce key below.
            if ($signer !== null) $site = $signer;
            // Spec 378 review fix 4: the signing company's own actors row (step 3 for it), read as that company.
            if ($several) {
                [$state, $pairs] = SiteReadActors::read((string) $signer);
                if ($state === SiteReadActors::OFF) return $this->refuse('not_enabled', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
                if ($state === SiteReadActors::MALFORMED) return $this->refuse('unavailable', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            }

            // 7. One-time nonce, in the cache shared by the site's web servers. A cache failure reads nothing.
            if (!Cache::add('site-read:nonce:v1:' . $site . ':' . $gateway . ':' . $nonce, 1, self::NONCE_SECONDS)) {
                return $this->refuse('refused', $route, $ipHits <= self::LOG_REFUSALS_PER_IP);
            }

            // Signed and fresh: later refusals are the signer's own, not tries at the signature.
            $this->refusedKey = null;

            // Spec 360: from here the parameters are signed, so the logs may say how many Pages were asked (never which).
            $pageCount = PageList::count($params['pages'] ?? null);

            // 8. The account Forbeast reports must be listed for the gateway that signed: as an exact pair (whole-site
            // reads, as in 357), or through that gateway's "*" (spec 360: any actor, but only with a Page list).
            if (isset($pairs[$gateway . ':' . $actor])) {
                $scope = self::SCOPE_SITE;
            } elseif (isset($pairs[$gateway . ':*'])) {
                $scope = self::SCOPE_PAGES;
            } else {
                return $this->refuse('actor', $route, $ipHits <= self::LOG_REFUSALS_PER_IP, $pageCount);
            }

            // 9. Per gateway and actor; spec 393: per site user when the signed read names one, within the actor's wide cap.
            $siteUser = $params['site_user'] ?? null;
            if (is_string($siteUser) && preg_match('/^[1-9][0-9]{0,18}$/D', $siteUser)) {
                $userHits = RateLimiter::increment('site-read:actor:user:' . $gateway . ':' . $actor . ':' . $siteUser, 60);
                if ($userHits > self::SITE_USER_PER_MINUTE) return $this->refuse('slow_down', $route, $userHits === self::SITE_USER_PER_MINUTE + 1, $pageCount);
                $wideHits = RateLimiter::increment('site-read:actor:wide:' . $gateway . ':' . $actor, 60);
                if ($wideHits > self::ACTOR_WIDE_PER_MINUTE) return $this->refuse('slow_down', $route, $wideHits === self::ACTOR_WIDE_PER_MINUTE + 1, $pageCount);
            } else {
                $actorHits = RateLimiter::increment('site-read:actor:' . $gateway . ':' . $actor, 60);
                if ($actorHits > self::ACTOR_PER_MINUTE) return $this->refuse('slow_down', $route, $actorHits === self::ACTOR_PER_MINUTE + 1 || $ipHits <= self::LOG_REFUSALS_PER_IP, $pageCount);
            }
        } catch (Throwable $e) {
            self::logException('site read guard failed', $e, $route);

            return SiteReadResponse::error('unavailable');
        }

        // Spec 368d B7 (#26): a read names its company: the signed `company` parameter, else the company of its Page list,
        // else the site's company (SiteIdentity). It runs as that company when the company is active on this site, else
        // 404 `company`. With one company on the server (single()) and no `company` parameter nothing changes: the read
        // runs as the server's own company, as before.
        [$co, $params] = self::companyOf($site, $params);
        // Spec 378: one company's signature never reads another company's data.
        if ($signer !== null && $co !== $signer) $co = null;
        if ($co === null) return $this->refuse('company', $route, $ipHits <= self::LOG_REFUSALS_PER_IP, $pageCount);
        $one = Company::single();
        if (!$one) $site = $co;
        $request->attributes->add(['site_read' => ['site' => $site, 'gateway' => $gateway, 'actor' => $actor, 'key' => $k, 'params' => $params, 'scope' => $scope]]);
        $response = !$one ? Company::runAs($co, fn () => $next($request)) : $next($request);
        Log::info('site read', ['site' => $site, 'gateway' => $gateway, 'actor' => $actor, 'route' => $route, 'status' => $response->getStatusCode(),
            'ms' => (int) round((hrtime(true) - $started) / 1e6), 'pages' => $pageCount]);

        return $response;
    }

    /**
     * Spec 368d B7: the company a signed read runs as, and the parameters without `company` (the reads never see it).
     * - `company` (signed): that company, when it is active on this site; else null (404).
     * - One company on the server: the site's company, as before (no query).
     * - A Page list: the one active company of every page id of the list; ids of two companies, or of no company (D9), null.
     * - Neither: the site's company when it is active, else null.
     *
     * @param array<string, string> $params
     * @return array{0: ?string, 1: array<string, string>}
     */
    public static function companyOf(string $site, array $params): array
    {
        if (array_key_exists('company', $params)) {
            $named = mb_strtolower(trim((string) $params['company']));
            unset($params['company']);

            return [$named !== '' && Company::valid($named) && Company::isActive($named) ? $named : null, $params];
        }
        if (Company::single()) return [$site, $params];
        if (array_key_exists('pages', $params)) {
            $ids = PageList::parse($params['pages']);
            if ($ids === null) return [$site, $params]; // malformed: the read answers 422 before anything is read
            $cos = array_values(array_unique(array_map(fn (string $id) => (string) Company::ofPageId($id), $ids)));

            return [count($cos) === 1 && $cos[0] !== '' && Company::isActive($cos[0]) ? $cos[0] : null, $params];
        }

        return [Company::valid($site) && Company::isActive($site) ? $site : null, $params];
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
        // Spec 393: a page read signs its own path, the prefix and the route's key (spec 397's exports the same way).
        $expected = match ($route) {
            'page' => SiteReadSigning::pagePath((string) $request->route('key')),
            'export' => SiteReadSigning::exportPath((string) $request->route('key')),
            default => SiteReadSigning::PATHS[$route] ?? null,
        };
        if ($expected === null || $path !== $expected) return null;
        $canonical = SiteReadSigning::canonical($parts[1] ?? '');
        if ($canonical === null) return null;

        $text = SiteReadSigning::text('GET', $path, $canonical[0], $ts, $nonce, $actor, hash('sha256', ''));
        // Spec 378: two or more companies: the secrets of the company whose address is the request host, else of every
        // active company. One company: [null] = today's secrets, read as the current company.
        $cos = Company::several() ? (($host = Company::ofRequestHost($request)) !== null ? [$host] : Company::active()) : [null];
        $matches = [];
        // Every linked gateway is tried (no early exit); exactly one must match, and it names the gateway (and the company).
        foreach ($cos as $co) {
            $roots = $co === null ? self::roots() : Company::as($co, fn () => self::roots());
            foreach ($roots as $gateway => $root) {
                if ($root === '') continue;
                $k = SiteReadSigning::key($root);
                if (hash_equals(SiteReadSigning::sign($k, $text), $m[1])) $matches[] = [$gateway, $k, $co];
            }
        }
        if (count($matches) !== 1) return null;

        return [$matches[0][0], $matches[0][1], $actor, $nonce, $canonical[1], $matches[0][2]];
    }

    /** @return array<string, string> gateway => site secret of the current company ('' = not linked) */
    public static function roots(): array
    {
        $out = [];
        foreach (Gateways::ALL as $gateway) $out[$gateway] = ForbeastSite::secret($gateway);

        return $out;
    }

    /** $pages: how many Pages the request asked for (spec 360), given only once its parameters are signed. */
    private function refuse(string $code, string $route, bool $log, ?int $pages = null): Response
    {
        // Also at most LOG_REFUSALS_SITE lines a minute for the whole site: callers on many addresses could otherwise fill
        // the log, since the per-address cap counts each address apart. A rate-limit
        // counter, the only kind of write allowed before the signature passes.
        try {
            if ($this->refusedKey !== null && $code !== 'slow_down') RateLimiter::increment($this->refusedKey, 60);
            if ($log && RateLimiter::increment('site-read:refusal-log', 60) <= self::LOG_REFUSALS_SITE) {
                Log::warning('site read refused', ['route' => $route, 'reason' => $code] + ($pages !== null ? ['pages' => $pages] : []));
            }
        } catch (Throwable) {
        }

        return SiteReadResponse::error($code);
    }

    /**
     * Spec 393: whether the raw query names `site_user` (before the signature: it only picks the address bucket). A query
     * the canonical form refuses doesn't.
     */
    private static function namesSiteUser(Request $request): bool
    {
        $parts = explode('?', $request->getRequestUri(), 2);
        $canonical = isset($parts[1]) ? SiteReadSigning::canonical($parts[1]) : null;

        return $canonical !== null && array_key_exists('site_user', $canonical[1]);
    }

    /** replies | results | nav | cpp | page, from the matched route's name. */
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

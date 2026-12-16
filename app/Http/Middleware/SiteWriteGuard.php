<?php

namespace App\Http\Middleware;

use App\Services\SiteReads\Pages\SiteUser;
use App\Services\SiteWrite\SiteWriteResponse;
use App\Services\SiteWrite\SiteWriteSigning;
use App\Services\SiteWrite\SiteWriteSwitch;
use App\Support\Company;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 394: every check of a signed write (POST /api/gateway/site/writes/{action}), before the controller runs. In order:
 * - the switch (app_settings site_writes.enabled = 1) and a write key: else 404 `not_enabled` for every call;
 * - the calling address's refused-call limit (REMOTE_ADDR: the app trusts every proxy);
 * - POST only (the real method), a JSON body of at most MAX_BODY bytes;
 * - the six headers, the 60 s clock window, the signature with the write key (its own key: SiteWriteSigning) over the
 *   path, time, nonce, actor, Idempotency-Key and the body's sha256;
 * - the nonce, once (180 s); the actor: an active person of an active company; with two or more companies the request's
 *   host, when it is one company's address, must be the actor's company;
 * - the writes-per-person limit.
 * Every signature failure is the same 401. Nothing is written before the signature passes but the refused-call counter.
 * The body is never logged. The controller runs as the actor in their company.
 */
class SiteWriteGuard
{
    public const SKEW = 60;
    public const NONCE_SECONDS = 180;
    public const MAX_BODY = 262144;
    public const HEADERS = ['x-site-write-version', 'x-site-write-timestamp', 'x-site-write-nonce', 'x-site-write-actor', 'x-site-write-signature', 'idempotency-key'];

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $action = (string) $request->route('action');
        try {
            if (!SiteWriteSwitch::enabled()) return SiteWriteResponse::error('not_enabled');
            $k = SiteWriteSigning::key(config('site_writes.key'));
            if ($k === null) return SiteWriteResponse::error('not_enabled');

            $addr = sha1((string) $request->server('REMOTE_ADDR'));
            if (RateLimiter::tooManyAttempts('site-write:addr:refused:' . $addr, (int) config('site_writes.unsigned_per_minute', 60))) {
                return $this->refuse('slow_down', $action);
            }
            if ($request->getRealMethod() !== 'POST') return $this->refuse('method', $action);

            if ($request->headers->has('transfer-encoding')) return $this->refused($addr, $action);
            $length = $request->headers->get('content-length');
            if ($length !== null && (!ctype_digit($length) || (int) $length > self::MAX_BODY)) return $this->refuse('too_large', $action);
            $body = (string) $request->getContent();
            if (strlen($body) > self::MAX_BODY) return $this->refuse('too_large', $action);

            $signed = $this->signed($request, $body, $k);
            if ($signed === null) return $this->refused($addr, $action);
            [$actor, $nonce, $idem] = $signed;

            if (!Cache::add('site-write:nonce:v1:' . $nonce, 1, self::NONCE_SECONDS)) return $this->refused($addr, $action);

            // The acting person: active, of an active company; the host never picks another company for them.
            $co = Company::ofUser((int) $actor);
            if (!Company::isActive($co)) return $this->refused($addr, $action);
            $host = Company::ofRequestHost($request);
            if ($host !== null && $host !== $co) return $this->refused($addr, $action);
            $user = SiteUser::find($co, $actor);
            if ($user === null) return $this->refuse('actor', $action);

            if (RateLimiter::increment('site-write:actor:' . $actor, 60) > (int) config('site_writes.per_user_per_minute', 60)) {
                return $this->refuse('slow_down', $action);
            }

            $input = json_decode($body, true, 16);
            if (!is_array($input) || ($input !== [] && array_is_list($input))) return $this->refuse('invalid', $action);
        } catch (Throwable $e) {
            self::logException('site write guard failed', $e, $action);

            return SiteWriteResponse::error('unavailable');
        }

        $request->attributes->set('site_write', ['actor' => (int) $actor, 'user' => $user, 'company' => $co, 'idempotency_key' => $idem,
            'body' => $body, 'input' => $input]);
        $response = $next($request);
        Log::info('site write', ['action' => $action, 'actor' => (int) $actor, 'company' => $co, 'status' => $response->getStatusCode(),
            'ms' => (int) round((hrtime(true) - $started) / 1e6)]);

        return $response;
    }

    /**
     * Headers, time and signature. Null = refused (401).
     *
     * @return array{0: string, 1: string, 2: string}|null actor, nonce, Idempotency-Key
     */
    private function signed(Request $request, string $body, #[\SensitiveParameter] string $k): ?array
    {
        $h = [];
        foreach (self::HEADERS as $name) {
            $values = $request->headers->all($name);
            if (count($values) !== 1 || !is_string($values[0])) return null;
            $h[$name] = $values[0];
        }
        if ($h['x-site-write-version'] !== SiteWriteSigning::VERSION) return null;
        $ts = $h['x-site-write-timestamp'];
        $nonce = $h['x-site-write-nonce'];
        $actor = $h['x-site-write-actor'];
        $idem = $h['idempotency-key'];
        if (!preg_match('/^[0-9]{1,12}$/D', $ts) || !preg_match(SiteWriteSigning::NONCE, $nonce) || !preg_match(SiteWriteSigning::ACTOR, $actor)
            || !preg_match(SiteWriteSigning::IDEMPOTENCY_KEY, $idem) || !preg_match('/^v1=([0-9a-f]{64})$/D', $h['x-site-write-signature'], $m)) {
            return null;
        }
        if (abs(now()->getTimestamp() - (int) $ts) > self::SKEW) return null;
        $type = strtolower(trim((string) $request->headers->get('content-type')));
        if ($type !== 'application/json' && $type !== 'application/json; charset=utf-8') return null;

        // The raw request URI exactly as sent: the action path, no query.
        $uri = $request->getRequestUri();
        $action = substr($uri, strlen(SiteWriteSigning::PREFIX));
        if (!str_starts_with($uri, SiteWriteSigning::PREFIX) || !preg_match(SiteWriteSigning::ACTION, $action)) return null;

        $text = SiteWriteSigning::text($uri, $ts, $nonce, $actor, $idem, $body);
        if (!hash_equals(SiteWriteSigning::sign($k, $text), $m[1])) return null;

        return [$actor, $nonce, $idem];
    }

    /** A 401, counted against the calling address's refused-call limit. */
    private function refused(string $addr, string $action): Response
    {
        RateLimiter::hit('site-write:addr:refused:' . $addr, 60);

        return $this->refuse('refused', $action);
    }

    private function refuse(string $code, string $action): Response
    {
        try {
            if (RateLimiter::increment('site-write:refusal-log', 60) <= 60) {
                Log::warning('site write refused', ['action' => preg_match(SiteWriteSigning::ACTION, $action) ? $action : '?', 'reason' => $code]);
            }
        } catch (Throwable) {
        }

        return SiteWriteResponse::error($code);
    }

    /** Only the class and the SQL error code: an exception message can carry bindings (the body's values). */
    public static function logException(string $message, Throwable $e, string $action): void
    {
        $code = $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? null) : null;
        Log::warning($message, ['action' => preg_match(SiteWriteSigning::ACTION, $action) ? $action : '?', 'exception' => $e::class,
            'sql_code' => is_scalar($code) ? $code : null]);
    }
}

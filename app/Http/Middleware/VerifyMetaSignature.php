<?php

namespace App\Http\Middleware;

use App\Services\Meta\MetaApp;
use App\Services\Meta\WebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Spec 454 S-03 (ported from the bot): a webhook POST goes through only when X-Hub-Signature-256 is the HMAC-SHA256 of
 * the RAW body with the server's Meta app secret. No app configured, a missing or wrong signature: 403 (fail closed).
 * A body over the limit: 413. Only failed checks count toward the per-IP limit (429), so forged floods from other IPs
 * never push Meta's own deliveries into 429.
 */
class VerifyMetaSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $limiterKey = 'meta-webhook-failed:' . $request->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, (int) config('services.meta_app.failed_verifications_per_minute', 60))) {
            return response('', 429);
        }

        $max = (int) config('services.meta_app.max_body_bytes', 5 * 1024 * 1024);
        if ((int) $request->server('CONTENT_LENGTH') > $max || strlen($body = (string) $request->getContent()) > $max) {
            return response('', 413);
        }

        $app = MetaApp::current();
        $secret = $app->configured() ? $app->secret : null;
        // The cache gate keeps a server with no app from logging every request.
        if ($secret === null && Cache::add('meta-webhook-secret-missing-logged', true, 3600)) {
            Log::warning('Meta webhook: refused, the server has no Meta app');
        }

        if (!WebhookSignature::isValid($body, $request->header('X-Hub-Signature-256'), $secret)) {
            RateLimiter::hit($limiterKey, 60);

            return response('', 403);
        }

        return $next($request);
    }
}

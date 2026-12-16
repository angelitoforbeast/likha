<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteWriteGuard;
use App\Models\User;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\PageWrite;
use App\Services\SiteReads\Pages\SiteUser;
use App\Services\SiteWrite\SiteWriteResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 394: POST /api/gateway/site/writes/{action}. SiteWriteGuard has checked the switch, signature, nonce and the
 * acting person. Here, in order: the action (config/site_page_writes.php; unknown 404 `unknown_action`), the
 * Idempotency-Key (per person, 24 h in the cache: the same key with the same action and body answers the stored answer
 * again with no second effect; with another body 422 `idempotency_mismatch`; while the first is running 409
 * `in_progress`), the site menu for the person's role (403 `actor`), their team (none 403 `actor`), the action's rules
 * (422 `invalid` with the field messages), then write() as that person in their company.
 *
 * An answer of the action (2xx, 4xx) is kept for the key; a failure (5xx) and a row that was busy (409 `in_progress`,
 * nothing written) are not, so the same key may be tried again.
 */
class SiteWriteController extends Controller
{
    public const IDEMPOTENCY_SECONDS = 86400;
    /** How long a running write holds its key (a write that dies leaves it free again after this). */
    public const RUNNING_SECONDS = 120;
    public const REPLAY_HEADER = 'Idempotent-Replayed';

    public function handle(Request $request, string $action): Response
    {
        $ctx = $request->attributes->get('site_write');
        $writer = self::writer($action);
        if ($writer === null) return SiteWriteResponse::error('unknown_action');

        $user = $ctx['user'];
        $co = $ctx['company'];
        $key = 'site-write:idem:v1:' . $co . ':' . $ctx['actor'] . ':' . hash('sha256', $ctx['idempotency_key']);
        $fingerprint = hash('sha256', $action . "\n" . $ctx['body']);

        try {
            if (!Cache::add($key, ['state' => 'running', 'fp' => $fingerprint], self::RUNNING_SECONDS)) {
                return self::stored(Cache::get($key), $fingerprint);
            }
        } catch (Throwable $e) {
            SiteWriteGuard::logException('site write idempotency failed', $e, $action);

            return SiteWriteResponse::error('unavailable');
        }

        try {
            $response = $this->run($writer, $ctx['input'], $user, $co);
        } catch (Throwable $e) {
            SiteWriteGuard::logException('site write failed', $e, $action);
            $response = SiteWriteResponse::error('unavailable');
        }

        try {
            if ($response->getStatusCode() >= 500 || self::busy($response)) {
                Cache::forget($key);
            } else {
                Cache::put($key, ['state' => 'done', 'fp' => $fingerprint, 'status' => $response->getStatusCode(), 'body' => (string) $response->getContent()],
                    self::IDEMPOTENCY_SECONDS);
            }
        } catch (Throwable $e) {
            SiteWriteGuard::logException('site write idempotency failed', $e, $action);
        }

        return $response;
    }

    /** A row lock that was not free: nothing was written, so the same change may be sent again with its key. */
    private static function busy(Response $response): bool
    {
        return $response->getStatusCode() === 409 && (json_decode((string) $response->getContent(), true)['error'] ?? null) === 'in_progress';
    }

    /** The registered action, or null. */
    public static function writer(string $action): ?PageWrite
    {
        $class = ((array) config('site_page_writes', []))[$action] ?? null;
        if (!is_string($class) || !class_exists($class)) return null;
        $writer = app($class);

        return $writer instanceof PageWrite && $writer->action() === $action ? $writer : null;
    }

    private function run(PageWrite $writer, array $input, User $user, string $co): Response
    {
        if (!SiteUser::mayOpen($user, $writer->navPath()) || SiteUser::teamPages($user, $co) === []) {
            return SiteWriteResponse::error('actor');
        }
        $validator = Validator::make($input, $writer->rules());
        if ($validator->fails()) {
            return SiteWriteResponse::error('invalid', 'Check the values and try again.',
                ['errors' => array_map(fn ($messages) => (string) ($messages[0] ?? ''), $validator->errors()->toArray())]);
        }

        try {
            $data = SiteUser::runAs($user, $co, fn () => $writer->write($validator->validated(), $user));
        } catch (PageRefused $e) {
            return SiteWriteResponse::error(isset(SiteWriteResponse::STATUS[$e->reason]) ? $e->reason : 'unavailable', $e->text, $e->extra);
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            // The web services' own refusals (another company's row, OrderPages::ensure): not found.
            return SiteWriteResponse::error('not_found');
        }

        return SiteWriteResponse::ok($writer->action(), $data);
    }

    /** The answer for a key already used: the stored answer again, or why not. */
    private static function stored(mixed $stored, string $fingerprint): Response
    {
        if (!is_array($stored)) return SiteWriteResponse::error('in_progress');
        if (($stored['fp'] ?? null) !== $fingerprint) return SiteWriteResponse::error('idempotency_mismatch');
        if (($stored['state'] ?? null) !== 'done') return SiteWriteResponse::error('in_progress');

        return SiteWriteResponse::raw((string) $stored['body'], (int) $stored['status'], [self::REPLAY_HEADER => 'true']);
    }
}

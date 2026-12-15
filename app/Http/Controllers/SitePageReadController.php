<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Shared contract (specs 393/394): GET /api/gateway/site/reads/page/{key}. SiteReadGuard has checked the signature,
 * nonce, actor and company. Here, in order: the key (config/site_page_reads.php; unknown 404 `not_found`), the signed
 * `site_user` (required: digits, else 422 `filters`; an active person of the read's company, else 403 `actor`), the
 * site menu (NavAccess for their role and the read's navPath, else 403 `actor`), their team (spec 389; none 403
 * `actor`), the read's rules (anything else 422 `filters`), then read() as that person. The answer:
 * {"key", "built_at", "data", "meta": {"rows", "capped"}}, at most 1 MiB (else 503 `too_large`), never cached.
 */
class SitePageReadController extends Controller
{
    public function show(Request $request, string $key): Response
    {
        $ctx = $request->attributes->get('site_read');
        $p = $ctx['params'];

        $reader = self::reader($key);
        if ($reader === null) return SiteReadResponse::error('not_found');

        $raw = $p['site_user'] ?? null;
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw)) return SiteReadResponse::error('filters');
        unset($p['site_user']);

        try {
            $co = Company::current();
            $user = SiteUser::find($co, $raw);
            if ($user === null || !SiteUser::mayOpen($user, $reader->navPath()) || SiteUser::teamPages($user, $co) === []) {
                return SiteReadResponse::error('actor');
            }
        } catch (Throwable $e) {
            SiteReadGuard::logException('site page read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }

        $rules = $reader->rules();
        if (array_diff(array_keys($p), array_keys($rules)) !== []) return SiteReadResponse::error('filters');
        $validator = Validator::make($p, $rules);
        if ($validator->fails()) return SiteReadResponse::error('filters');

        try {
            $data = SiteUser::runAs($user, $co, fn () => $reader->read($validator->validated(), $user));
        } catch (PageRefused $e) {
            return SiteReadResponse::error(isset(SiteReadResponse::STATUS[$e->reason]) ? $e->reason : 'unavailable');
        } catch (Throwable $e) {
            SiteReadGuard::logException('site page read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }

        return self::answer($key, $data);
    }

    /** The registered read of $key, or null. */
    public static function reader(string $key): ?PageRead
    {
        $class = (array) config('site_page_reads', []);
        $class = $class[$key] ?? null;
        if (!is_string($class) || !class_exists($class)) return null;
        $reader = app($class);

        return $reader instanceof PageRead && $reader->key() === $key ? $reader : null;
    }

    private static function answer(string $key, array $data): Response
    {
        $rows = $data['rows'] ?? null;
        try {
            $json = json_encode([
                'key' => $key,
                'built_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'),
                'data' => $data,
                'meta' => ['rows' => is_array($rows) ? count($rows) : 0, 'capped' => (bool) ($data['capped'] ?? false)],
            ], SiteReadResponse::FLAGS);
        } catch (\JsonException) {
            return SiteReadResponse::error('unavailable');
        }
        if (strlen($json) > SiteReadResponse::MAX_BYTES) return SiteReadResponse::error('too_large');

        return new Response($json, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}

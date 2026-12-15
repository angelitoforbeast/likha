<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Services\Pancake\Retrieve2Report;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\QueryBudget;
use App\Services\SiteReads\Pages\RetrieveExportRead;
use App\Support\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 396 S-396.2: GET /api/gateway/site/exports/{token}, the one-time download a `retrieve_export` page read made.
 * The token is the only key: unknown, expired or already used → 404, the same answer each time. Once: the first
 * request marks it used before anything is read. The person is checked again (still active, the menu still shows
 * Retrieve), then the site export's own JSON (Retrieve2Report::export) is answered for the stored company and filters,
 * within LIMIT_MS for every statement and at most MAX_ROWS rows (more: 503 too_large, nothing partial). CORS is the
 * API's own (any origin, never credentials): the token is the only key, so the bot's browser can fetch it; nothing may
 * be cached.
 */
class SiteExportController extends Controller
{
    public const LIMIT_MS = 20000;

    public const MAX_ROWS = 50000;

    public function show(string $token, Retrieve2Report $report): JsonResponse
    {
        $key = RetrieveExportRead::CACHE_PREFIX . $token;
        try {
            $rec = Cache::get($key);
            if (!is_array($rec) || !Cache::add($key . ':used', 1, RetrieveExportRead::TTL * 5)) return self::answer(['error' => 'not_found'], 404);
            Cache::forget($key);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site export failed', $e, 'export');

            return self::answer(['error' => 'unavailable'], 503);
        }

        $run = function () use ($rec, $report) {
            if (SiteReadController::pagePerson((string) $rec['user'], (string) $rec['nav']) === null) return self::answer(['error' => 'actor'], 403);
            $f = $rec['filters'];
            $all = QueryBudget::run(self::LIMIT_MS, fn () => $report->query($f['from'], $f['to'], $f['page'], $f['name'])->limit(self::MAX_ROWS + 1)->get());
            if ($all->count() > self::MAX_ROWS) return self::answer(['error' => 'too_large'], 503);
            Log::info('site export', ['company' => $rec['company'], 'user' => $rec['user'], 'rows' => $all->count()]);

            return self::answer($report->export($f['from'], $f['to'], $f['page'], $f['name'], $all), 200);
        };

        try {
            // As SiteReadGuard: the record's company whenever the server has more than one.
            return Company::single() ? $run() : Company::runAs((string) $rec['company'], $run);
        } catch (PageReadRefused $e) {
            return self::answer(['error' => $e->reason], 503);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site export failed', $e, 'export');

            return self::answer(['error' => 'unavailable'], 503);
        }
    }

    private static function answer(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}

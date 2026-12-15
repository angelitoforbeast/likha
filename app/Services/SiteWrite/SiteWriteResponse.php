<?php

namespace App\Services\SiteWrite;

use Illuminate\Http\Response;

/**
 * Spec 394: the write gateway's answers. Every answer is JSON no cache may keep. Errors: {"v":1,"error":code} plus,
 * for some, a fixed sentence (`message`) and fixed-shape details (`errors` for invalid input: field => first message;
 * `ids` for the rows that moved). Success: {"v":1,"action","done_at","data"}.
 */
final class SiteWriteResponse
{
    public const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    public const STATUS = [
        'refused' => 401, 'actor' => 403, 'not_enabled' => 404, 'unknown_action' => 404, 'not_found' => 404, 'method' => 405,
        'conflict' => 409, 'in_progress' => 409, 'too_large' => 413, 'invalid' => 422, 'idempotency_mismatch' => 422,
        'slow_down' => 429, 'unavailable' => 503, 'too_slow' => 503,
    ];

    public static function error(string $code, ?string $message = null, array $extra = []): Response
    {
        $body = ['v' => 1, 'error' => $code] + ($message !== null ? ['message' => $message] : []) + $extra;

        return self::raw(json_encode($body, self::FLAGS), self::STATUS[$code] ?? 503);
    }

    public static function ok(string $action, array $data): Response
    {
        try {
            $json = json_encode(['v' => 1, 'action' => $action, 'done_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'), 'data' => $data], self::FLAGS);
        } catch (\JsonException) {
            return self::error('unavailable');
        }

        return self::raw($json, 200);
    }

    public static function raw(string $json, int $status, array $headers = []): Response
    {
        return new Response($json, $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'] + $headers);
    }
}

<?php

namespace App\Services\SiteRead;

use Illuminate\Http\Response;

/**
 * Spec 357 section 2: the two envelopes. Every answer, errors included, is JSON that no cache may keep, and the size
 * limit is checked on the final bytes so nothing partial is ever sent.
 */
final class SiteReadResponse
{
    public const MAX_BYTES = 1048576;
    public const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    public const STATUS = [
        'refused' => 401, 'actor' => 403, 'not_enabled' => 404, 'company' => 404, 'method' => 405, 'body' => 413, 'filters' => 422,
        'slow_down' => 429, 'unavailable' => 503, 'too_slow' => 503, 'too_large' => 503,
        // The shared contract's page reads: an unknown key; spec 397's exports: nothing matches the filters.
        'not_found' => 404, 'empty' => 409,
    ];

    public static function error(string $code): Response
    {
        return self::raw(json_encode(['v' => 1, 'error' => $code], self::FLAGS), self::STATUS[$code]);
    }

    /** The success envelope; over 1 MiB → 503 too_large. */
    public static function ok(string $site, array $data, int $status = 200): Response
    {
        try {
            $json = json_encode(['v' => 1, 'site' => $site, 'generated_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'), 'data' => $data], self::FLAGS);
        } catch (\JsonException) {
            // A stored value that isn't valid UTF-8 (e.g. a page name): no partial or framework answer, only ours.
            return self::error('unavailable');
        }
        if (strlen($json) > self::MAX_BYTES) return self::error('too_large');

        return self::raw($json, $status);
    }

    private static function raw(string $json, int $status): Response
    {
        return new Response($json, $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}

<?php

namespace App\Services\SiteIdentity;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Spec 379: every identity answer: JSON, never cached by anything in between. */
final class IdentityResponse
{
    public static function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store, private'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function error(string $code, ?string $message = null): JsonResponse
    {
        return (new IdentityError($code, $message))->render();
    }

    /** A cacheable read (users, chart): an ETag of the body, and 304 with no body when If-None-Match has it. */
    public static function tagged(Request $request, array $data): Response
    {
        $response = self::json($data);
        $etag = '"' . sha1((string) $response->getContent()) . '"';
        $response->headers->set('ETag', $etag);
        $asked = array_map('trim', explode(',', (string) $request->headers->get('If-None-Match', '')));
        if (in_array($etag, $asked, true)) {
            $response->setNotModified();
        }

        return $response;
    }
}

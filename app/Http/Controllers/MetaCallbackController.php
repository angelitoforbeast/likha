<?php

namespace App\Http\Controllers;

use App\Services\Meta\MetaApp;
use App\Services\Meta\MetaConnect;
use App\Services\Meta\SignedRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 454 S-11/S-12: Meta's callbacks for the server's Meta app (no session or CSRF). Both carry a signed_request,
 * read only with the app's secret (SignedRequest); a missing or bad one is 403, and no Meta app is 403.
 *
 * - /api/meta/deauthorize: a Facebook user removed the app: the page tokens that user gave are removed and the pages
 *   are marked reconnect_needed (MetaConnect::forget). 200, no body. No Meta call.
 * - /api/meta/data-deletion: the same, then {url, confirmation_code}, Meta's format. The code is made from the user id
 *   and the app secret, so the same request twice gets the same code; one app_settings row per code keeps when it was
 *   done (no table), and /meta/data-deletion/{code} shows it.
 */
class MetaCallbackController extends Controller
{
    public const DELETION_PREFIX = 'meta_app.deletion.';

    public function deauthorize(Request $request): Response
    {
        $user = $this->user($request);
        if ($user === null) return response('', 403);
        $pages = app(MetaConnect::class)->forget($user);
        Log::info('Meta deauthorize', ['pages' => count($pages)]);

        return response('', 200);
    }

    public function deletion(Request $request): JsonResponse|Response
    {
        $user = $this->user($request);
        if ($user === null) return response('', 403);
        $pages = app(MetaConnect::class)->forget($user);
        $code = self::code($user);
        DB::table('app_settings')->updateOrInsert(['key' => self::DELETION_PREFIX . $code],
            ['value' => json_encode(['at' => now()->toIso8601String(), 'pages' => count($pages)]), 'updated_at' => now(), 'created_at' => now()]);
        Log::info('Meta data deletion', ['code' => $code, 'pages' => count($pages)]);

        return response()->json(['url' => url('/meta/data-deletion/' . $code), 'confirmation_code' => $code]);
    }

    public static function code(string $fbUserId): string
    {
        return substr(hash_hmac('sha256', 'deletion:' . $fbUserId, MetaApp::current()->secret), 0, 20);
    }

    /**
     * The status page of a deletion request (public: the code is all it shows); an unknown or malformed code is 404, and
     * so is every code on a server without a Meta app (amendment 454-1, as the other legal pages).
     */
    public function status(string $code)
    {
        abort_unless(MetaApp::on(), 404);
        $row = preg_match('/\A[a-f0-9]{20}\z/', $code) === 1 ? DB::table('app_settings')->where('key', self::DELETION_PREFIX . $code)->value('value') : null;
        $at = is_string($row) ? (json_decode($row, true)['at'] ?? null) : null;
        if (!is_string($at) || $at === '') abort(404); // an unknown or malformed code

        return view('meta.legal', ['kind' => 'status', 'code' => $code, 'done' => $at]);
    }

    private function user(Request $request): ?string
    {
        $app = MetaApp::current();
        if (! $app->configured()) return null;

        return SignedRequest::userId($request->input('signed_request'), $app->secret);
    }
}

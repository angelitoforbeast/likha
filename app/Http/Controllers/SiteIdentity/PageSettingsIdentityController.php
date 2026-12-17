<?php

namespace App\Http\Controllers\SiteIdentity;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SiteIdentityGuard;
use App\Models\User;
use App\Services\Chatbot\PageSettingsApi;
use App\Services\SiteIdentity\Actor;
use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\IdentityResponse;
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 421 (bot spec 109): the page settings screens of the bot read and write through the site, as the signed-in site
 * user (the identity call's actor, re-read on every call). The action runs as that person in their company, so the
 * screen's rights (NavAccess /chatblast, the set-up roles) and their pages (company, and team with the org chart switch
 * on) are the site's own, exactly as on the site's /chatbot/pages-api/{action}.
 *
 * The answer is always 200 {status, body} with the action's own status and JSON (the bot shows the same messages as the
 * site); the identity API's own refusals (signature, actor, switch off, rate) stay {error, message} as on every route.
 */
class PageSettingsIdentityController extends Controller
{
    public function __construct(private PageSettingsApi $api)
    {
    }

    public function handle(Request $request, string $action): Response
    {
        try {
            $ctx = (array) $request->attributes->get('site_identity', []);
            $actor = Actor::of((int) ($ctx['actor'] ?? 0));
            $user = User::find($actor->id);
            if ($user === null) throw new IdentityError('forbidden');
            $params = $request->isMethod('GET') ? $request->query() : self::body((string) ($ctx['body'] ?? ''));

            return Company::as($actor->company, function () use ($user, $action, $request, $params) {
                $guard = Auth::guard();
                $before = $guard->user();
                $guard->setUser($user);
                try {
                    [$status, $body] = $this->api->dispatch($action, $request->method(), $params);
                } finally {
                    if ($before !== null) $guard->setUser($before); else $guard->forgetUser();
                }

                return IdentityResponse::json(['status' => $status, 'body' => $body]);
            });
        } catch (IdentityError $e) {
            return $e->render();
        } catch (Throwable $e) {
            SiteIdentityGuard::logException('site identity page settings call failed', $e, (string) $request->route()?->getName());

            return IdentityResponse::error('unavailable');
        }
    }

    private static function body(string $raw): array
    {
        if (trim($raw) === '') return [];
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw IdentityError::invalid('The body must be a JSON object.');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) throw IdentityError::invalid('The body must be a JSON object.');

        return $data;
    }
}

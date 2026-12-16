<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Listeners\RefuseRememberedLoginUnlessCeo;
use App\Listeners\StaffLoginActivity;
use App\Models\User;
use App\Services\SiteIdentity\BotSignOn;
use App\Services\SiteIdentity\People;
use App\Services\SiteIdentity\SignInCheck;
use App\Support\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 392: GET /auth/bot-sign-on?ticket=…&to=…, the browser's half of signing in once from incepxionbot. The ticket
 * (BotSignOn) is used once, then the person is checked and signed in as /login does it:
 * - the host, when it names a company (Company::ofRequestHost), must be the ticket's company, and the ticket's company
 *   must still be the person's;
 * - the company active on this server (/login's message), a deactivated person ("Invalid credentials.", as /login), and
 *   the allow-list rule of AllowedIpMiddleware for this browser's IP (its message), CEO and Owner exempt;
 * - LoginController::finish, as the password and Google sign-ins: the CEO's 30-day remember and a new session id (no
 *   fixation). Another person's sign-in in this browser (a session, or a remember cookie) is ended first, with their
 *   remember cookies dropped;
 * - the login row of staff_events marked `incepxionbot`.
 * Then the browser goes to `to` when it is a path on this host (BotSignOn::safePath), else to "/". Every refusal goes to
 * /login with one plain message; a bad, used, expired or other-company ticket all read the same.
 */
class BotSignOnController extends Controller
{
    public const BAD_TICKET = 'This sign-in link has expired or was already used. Open the page again from incepxionbot.';

    public function __invoke(Request $request): Response
    {
        if (!BotSignOn::enabled()) abort(404);

        $to = BotSignOn::safePath($request->query('to'));
        $ticket = $request->query('ticket');
        // The session stores the current URL as "previous" after this request: without the query, so not the ticket.
        $request->server->set('QUERY_STRING', '');

        try {
            $found = BotSignOn::consume($ticket);
            $user = $found === null ? null : User::find($found['user']);
            if ($found === null || $user === null || !self::rightCompany($request, $found['company'], (int) $user->id)) {
                return self::refuse(self::BAD_TICKET);
            }
            if (config('company.rows') && !Company::canSignIn($user)) return self::refuse(Company::INACTIVE_SIGN_IN);
            $profile = $user->employeeProfile;
            if (People::inactive($profile?->status)) return self::refuse('Invalid credentials.');
            $ip = (string) $request->ip();
            if (!SignInCheck::ipAllowed((int) $user->id, $profile?->role ?? $user->role ?? null, $ip)) {
                return self::refuse("Access denied. Your IP is not allowed: {$ip}");
            }
        } catch (Throwable $e) {
            Log::warning('bot sign-on failed', ['exception' => $e::class]);

            return self::refuse(self::BAD_TICKET);
        }

        self::endOtherSignIn($request, (int) $user->id);
        $request->attributes->set(StaffLoginActivity::SOURCE, BotSignOn::SOURCE);
        Auth::login($user);
        Log::info('bot sign-on', ['user_id' => (int) $user->id, 'company' => $found['company']]);

        // From here exactly as the password and Google sign-ins: the CEO remember, a new session id, then the safe path.
        return self::noStore(LoginController::finish($request, $to));
    }

    /** The ticket's company is the person's, and the host (when it names one) is that company's. */
    private static function rightCompany(Request $request, string $company, int $userId): bool
    {
        if (Company::ofUser($userId) !== $company) return false;
        $host = Company::ofRequestHost($request);

        return $host === null || $host === $company;
    }

    /**
     * Another person signed in to this browser (a live session, or a remembered CEO with none) is ended: their session
     * data dropped and their remember and since cookies forgotten, so this browser never falls back to them. The same
     * person keeps their session.
     */
    private static function endOtherSignIn(Request $request, int $userId): void
    {
        $guard = Auth::guard();
        // A person already in hand (read earlier in this request) or the session's own id; never the remember cookie, which
        // would sign them back in (a Login event and a login row) only to sign them out.
        $current = $guard->hasUser() ? $guard->id() : $request->session()->get($guard->getName());
        $remembered = $request->cookies->has($guard->getRecallerName());

        if (($current === null || (int) $current === $userId) && ! $remembered) {
            return;
        }

        if ($current !== null && (int) $current !== $userId) {
            $request->session()->invalidate();
        }

        if ($remembered) {
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
            Cookie::queue(Cookie::forget(RefuseRememberedLoginUnlessCeo::SINCE_COOKIE));
        }
    }

    private static function refuse(string $message): RedirectResponse
    {
        return self::noStore(redirect('/login')->withErrors(['email' => $message]));
    }

    private static function noStore(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}

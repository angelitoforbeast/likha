<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CompanySignup\CompanySignup;
use App\Services\GoogleSignIn\GmailLinks;
use App\Services\GoogleSignIn\GmailRefused;
use App\Services\GoogleSignIn\GoogleAccounts;
use App\Services\GoogleSignIn\GoogleSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 391: "Sign in with Google" on /login, and linking one's own Gmail from /profile. Routes /auth/google/*, all 404
 * while Google sign-in is not set up (GoogleSignInOn).
 *
 * - GET redirect: a guest starts a sign-in round trip (a signed-in person goes home).
 * - POST link / unlink (signed in, allowed_ip as /profile): the person links their own Gmail through Google, or unlinks.
 * - GET callback: the round trip comes back. A sign-in signs in exactly as a password sign-in does from there
 *   (LoginController::finish). A link links only for the person who started it, still signed in.
 * A refusal goes back to /login (or /profile) with its message; nothing sends the browser to Google again by itself,
 * so a refusal can't loop. After sign-in the browser goes to the page it asked for on this site, never to an address
 * from the request.
 */
class GoogleSignInController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        if (Auth::check()) return redirect('/');
        $host = GoogleSignIn::ownHost($request) ?? abort(404);

        return redirect()->away(GoogleSignIn::start($request, $host, GoogleSignIn::MODE_LOGIN));
    }

    public function link(Request $request): RedirectResponse
    {
        if (!Auth::check()) return redirect('/login');
        $host = GoogleSignIn::ownHost($request) ?? abort(404);

        return redirect()->away(GoogleSignIn::start($request, $host, GoogleSignIn::MODE_LINK, (int) Auth::id()));
    }

    public function unlink(Request $request): RedirectResponse
    {
        if (!Auth::check()) return redirect('/login');
        GmailLinks::unlink((int) Auth::id(), (int) Auth::id(), 'own_unlink');

        return redirect('/profile')->with('status', 'Your Gmail is unlinked.');
    }

    public function callback(Request $request): RedirectResponse
    {
        $host = GoogleSignIn::ownHost($request) ?? abort(404);
        $trip = GoogleSignIn::take($request, $host);
        $linking = ($trip['mode'] ?? null) === GoogleSignIn::MODE_LINK;
        try {
            if ($trip === null) throw new GmailRefused(GmailRefused::FAILED, 'state');
            if ($request->query('error') !== null) throw new GmailRefused(GmailRefused::CANCELLED, 'cancelled');
            $google = GoogleSignIn::identity($request->query('code'), $host, $trip);

            if ($linking) {
                if (!Auth::check() || (int) Auth::id() !== $trip['user_id']) throw new GmailRefused(GmailRefused::WRONG_PERSON, 'wrong_person');
                GmailLinks::link((int) Auth::id(), $google['subject'], $google['email'], (int) Auth::id(), 'own_link');

                return redirect('/profile')->with('status', 'Your Gmail is linked. You can sign in with Google now.');
            }

            if (Auth::check()) return redirect('/');
            // Spec 414: a Google account that no account has (subject, email, linked or pending Gmail, any company) may
            // ask for a company; every known one signs in exactly as before.
            if (!CompanySignup::known($google['subject'], $google['email'])) return CompanySignup::begin($request, $google, $host);
            $id = GoogleAccounts::forSignIn($google, GoogleSignIn::hostCompanies($request));
            $user = User::find($id) ?? throw new GmailRefused(GmailRefused::NOT_LINKED, 'gone');
            Auth::login($user);
            $notice = CompanySignup::noticeFor($id);
            $response = LoginController::finish($request);

            return $notice !== null ? $response->with('success', $notice) : $response;
        } catch (GmailRefused $e) {
            if (Auth::check()) return redirect('/profile')->withErrors(['gmail' => $e->getMessage()]);

            return redirect('/login')->withErrors(['email' => $e->getMessage()]);
        }
    }
}

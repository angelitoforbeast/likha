<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Listeners\RefuseRememberedLoginUnlessCeo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class LoginController extends Controller
{
    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->only('email', 'password');

        // Spec 368c D6: a user of a company that is not active on this server does not sign in. Checked before the
        // login (no Login event, no session) and only after the password is accepted.
        if (config('company.rows') && Auth::validate($credentials) && !\App\Support\Company::canSignIn(Auth::getLastAttempted())) {
            return back()->withErrors(['email' => \App\Support\Company::INACTIVE_SIGN_IN]);
        }

        // Spec 379: while the identity API is on, a deactivated person (employee_profiles.status Inactive) gets
        // the same answer as a wrong password, before the login (no Login event, no session). Off: as before.
        if (\App\Services\SiteIdentity\IdentitySwitch::enabled() && Auth::validate($credentials)
            && \App\Services\SiteIdentity\People::inactive(Auth::getLastAttempted()?->employeeProfile?->status)) {
            return back()->withErrors(['email' => 'Invalid credentials.']);
        }

        if (Auth::attempt($credentials)) {
            return self::finish($request);
        }

        return back()->withErrors([
            'email' => 'Invalid credentials.',
        ]);
    }

    /**
     * After a sign-in is accepted (the password here, or a Google sign-in, spec 391): the CEO and Owner remember, a new
     * session id and the page asked for before (same site only). Both ways sign in exactly alike from here.
     */
    public static function finish(Request $request)
    {
        // CEO lang ang may "remembered" login na 30 araw. Ang role ay binabasa lang
        // PAGKATAPOS tanggapin ang password (kaya pareho ang bigong login may account man o wala), at
        // galing sa account sa database, hindi sa form: walang binabasang `remember` na request parameter.
        if (RefuseRememberedLoginUnlessCeo::isCeo(Auth::user())) {
            Auth::guard()->setRememberDuration(RefuseRememberedLoginUnlessCeo::REMEMBER_MINUTES); // 30 araw mula sa login
            Auth::login(Auth::user(), true); // ito ang naglalabas ng remember cookie

            // Pangalawang cookie na may user id at oras ng login na ito, naka-encrypt
            // ng framework. Ito ang binabasa ng server para sa 30 araw; hindi umaasa sa expiry ng browser.
            Cookie::queue(
                RefuseRememberedLoginUnlessCeo::SINCE_COOKIE,
                RefuseRememberedLoginUnlessCeo::sinceCookieValue(Auth::id()),
                RefuseRememberedLoginUnlessCeo::REMEMBER_MINUTES
            );
        }

        $request->session()->regenerate();
        return redirect()->intended('/');
    }

    public function logout(Request $request)
    {
        $user = Auth::user(); // kinukuha bago mag-logout, para sa sign-out sa lahat ng device sa ibaba
        // Binabasa ang role BAGO ang logout (query ito sa profile): kapag pumalya, walang nagagalaw, sa halip
        // na matapos ang session na ito habang buhay pa ang iba pang session ng CEO.
        $isCeo = RefuseRememberedLoginUnlessCeo::isCeo($user);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Ang Logout ng CEO ay sign-out sa lahat ng device: tinatapos din ang iba pang
        // session ng account na iyon. Sadyang nandito at hindi sa Logout event, dahil ang event na iyon ay
        // tumatakbo rin kapag tinanggihan ang isang cookie sign-in. Sa ibang role, walang binubura.
        if ($isCeo) {
            RefuseRememberedLoginUnlessCeo::endSessionsOf($user->getAuthIdentifier());
        }

        return redirect('/login');
    }
}
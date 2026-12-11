<?php

namespace App\Http\Middleware;

use App\Support\Company;
use App\Support\CompanyConfig;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 368 (amendment 368-1): a signed-in user's request runs with the user's company's config values (its keys,
 * sender, mail-from). Off (APP_COMPANY_ROWS=false): nothing is read, every request runs with today's env values.
 *
 * Spec 368c D6: a signed-in user (a session or a remembered login) whose company is not active on this server is signed
 * out and sent to the login page with the reason.
 */
class ApplyCompanyConfig
{
    public function handle(Request $request, Closure $next)
    {
        if (config('company.rows')) {
            $user = Auth::user();
            if ($user !== null && !Company::canSignIn($user)) {
                Auth::logout();
                if ($request->hasSession()) {
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }
                if ($request->expectsJson()) return response()->json(['error' => Company::INACTIVE_SIGN_IN], 403);

                return redirect('/login')->withErrors(['email' => Company::INACTIVE_SIGN_IN]);
            }
            CompanyConfig::apply(Company::current());
        }

        return $next($request);
    }
}

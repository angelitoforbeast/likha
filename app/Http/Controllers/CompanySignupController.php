<?php

namespace App\Http\Controllers;

use App\Services\CompanySignup\CompanySignup;
use App\Services\CompanySignup\SignupLogo;
use App\Services\CompanySignup\SignupRefused;
use App\Services\CompanySignup\SignupRequests;
use App\Support\CompanyProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 414: the sign-up pages of a Google account that has no account here (all 404 while Google sign-in is off, as
 * /auth/google/*). Every page needs this session's verified Google identity (CompanySignup::identity, filled only by the
 * Google callback); without it the person goes to /login. A signed-in person goes home. The person has no account, so
 * no other page of the site opens for them.
 */
class CompanySignupController extends Controller
{
    public function form(Request $request)
    {
        if (Auth::check()) return redirect('/');
        $who = CompanySignup::identity($request) ?? null;
        if ($who === null) return redirect('/login');
        $latest = SignupRequests::latestFor($who['gmail']);
        if ($latest !== null && in_array($latest['status'], [SignupRequests::PENDING, SignupRequests::APPROVED], true)) return redirect('/signup/status');

        return view('signup.form', ['gmail' => $who['gmail'], 'industries' => CompanyProfile::INDUSTRIES, 'types' => CompanyProfile::TYPES,
            'appointmentIndustries' => CompanyProfile::APPOINTMENT_INDUSTRIES]);
    }

    public function store(Request $request)
    {
        if (Auth::check()) return redirect('/');
        $who = CompanySignup::identity($request);
        if ($who === null) return redirect('/login');
        $latest = SignupRequests::latestFor($who['gmail']);
        if ($latest !== null && $latest['status'] === SignupRequests::PENDING) return redirect('/signup/status');
        $logo = $request->file('logo');
        if (is_array($logo)) return back()->withErrors(['logo' => SignupLogo::REFUSED])->withInput();
        try {
            CompanySignup::submit($who, $request->only(['name', 'industry', 'industry_other', 'business_type', 'profile']), $logo, 'web');
        } catch (SignupRefused $e) {
            if ($e->errorCode === 'request_pending') return redirect('/signup/status');

            return back()->withErrors($e->errors ?: ['name' => $e->getMessage()])->withInput($request->except('logo'));
        }

        return redirect('/signup/status');
    }

    public function status(Request $request)
    {
        if (Auth::check()) return redirect('/');
        $who = CompanySignup::identity($request);
        if ($who === null) return redirect('/login');
        $req = SignupRequests::latestFor($who['gmail']);
        if ($req === null || $req['status'] === SignupRequests::CANCELLED) return redirect('/signup/company');

        return view('signup.status', ['req' => $req, 'types' => CompanyProfile::TYPES,
            'industry' => CompanyProfile::industryLabel($req['industry'] ?? null, $req['industry_other'] ?? null)]);
    }

    public function cancel(Request $request)
    {
        $who = CompanySignup::identity($request);
        if ($who === null) return redirect('/login');
        $req = SignupRequests::latestFor($who['gmail']);
        if ($req !== null && $req['status'] === SignupRequests::PENDING) {
            try {
                CompanySignup::cancel($req['id']);
            } catch (SignupRefused) {
                // decided meanwhile: the status page says how
                return redirect('/signup/status');
            }
        }
        $request->session()->forget(CompanySignup::SESSION);

        return redirect('/login')->with('success', 'Your request is cancelled.');
    }

    /** The logo of this session's own newest request. */
    public function logo(Request $request)
    {
        $who = CompanySignup::identity($request);
        if ($who === null) abort(404);

        return SignupLogo::response(SignupRequests::latestFor($who['gmail'])['logo'] ?? null);
    }
}

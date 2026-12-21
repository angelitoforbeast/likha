<?php

namespace App\Http\Controllers;

use App\Services\CompanySignup\CompanySignup;
use App\Services\CompanySignup\SignupLogo;
use App\Services\CompanySignup\SignupRefused;
use App\Services\CompanySignup\SignupRequests;
use App\Support\BusinessType;
use App\Support\CompanyProfile;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 414: /platform/companies, for the platform admins only (404 for everyone else, before anything is read): the
 * pending company requests with Approve / Reject (reason), the companies of this server, and the platform admin list.
 * Spec 436: the one screen where a company's business type is changed after sign-up.
 */
class PlatformCompaniesController extends Controller
{
    private function admin(): int
    {
        $user = Auth::user();
        if ($user === null || !PlatformAdmins::is($user)) abort(404);

        return (int) $user->id;
    }

    public function index()
    {
        $this->admin();
        $requests = SignupRequests::all();

        return view('platform.companies', [
            'pending' => array_values(array_filter($requests, fn ($r) => $r['status'] === SignupRequests::PENDING)),
            'decided' => array_slice(array_values(array_filter($requests, fn ($r) => $r['status'] !== SignupRequests::PENDING)), 0, 50),
            'companies' => CompanySignup::companies(),
            'admins' => PlatformAdmins::people(),
            'types' => CompanyProfile::TYPES,
            'me' => (int) Auth::id(),
        ]);
    }

    /** Amendment 414-2: "New company" without a request; the Owner's first password is typed here, kept hashed only. */
    public function store(Request $request)
    {
        $admin = $this->admin();
        try {
            $made = CompanySignup::createDirect($request->only(['name', 'business_type', 'email']), $admin,
                $request->input('password'), $request->input('password_confirmation'));
        } catch (SignupRefused $e) {
            return back()->withErrors($e->errors ?: ['new' => $e->getMessage()], 'new')->withInput($request->only(['name', 'business_type', 'email']));
        }

        return redirect('/platform/companies')->with('success', 'Company made: ' . $made['name'] . '. Its Owner signs in at /login with the email and the password you typed.');
    }

    public function approve(Request $request, int $id)
    {
        $admin = $this->admin();
        [$password, $error] = CompanySignup::checkPassword($request->input('password'), $request->input('password_confirmation'), false);
        if ($error !== null) return back()->withErrors(['request' => $error]);
        try {
            $out = CompanySignup::approve($id, $admin, $password);
        } catch (SignupRefused $e) {
            if ($e->errorCode === 'not_found') abort(404);

            return back()->withErrors(['request' => $e->getMessage()]);
        }

        return redirect('/platform/companies')->with('success', 'Approved: ' . $out['request']['name'] . '.'
            . ($password !== null ? ' Its Owner can also sign in at /login with the Gmail and the password you typed.' : ''));
    }

    public function reject(Request $request, int $id)
    {
        $admin = $this->admin();
        try {
            $req = CompanySignup::reject($id, $admin, $request->input('reason'));
        } catch (SignupRefused $e) {
            if ($e->errorCode === 'not_found') abort(404);

            return back()->withErrors($e->errors ?: ['request' => $e->getMessage()]);
        }

        return redirect('/platform/companies')->with('success', 'Rejected: ' . $req['name'] . '.');
    }

    /** Spec 436: a platform admin changes the business type of a company of this server ({business_type}). */
    public function businessType(Request $request, string $slug)
    {
        $admin = $this->admin();
        $company = CompanySignup::company($slug);
        if ($company === null) abort(404);
        if ($e = BusinessType::set($slug, $request->input('business_type'))) return back()->withErrors(['business_type' => $e]);
        Log::notice('COMPANY_BUSINESS_TYPE_CHANGED', ['company' => $slug, 'type' => BusinessType::of($slug), 'by' => $admin]);

        return redirect('/platform/companies')->with('success', 'Business type of ' . $company['name'] . ': ' . BusinessType::label($slug) . '.');
    }

    /**
     * Spec 456 (amendments 456-1..3): a platform admin sets where Generate may first show the shipping fee for a company
     * of this server: the Main Flow only, or any step (Main Flow, Loop 1, Loop 2, Loop 3).
     */
    public function shippingDisplay(Request $request, string $slug)
    {
        $admin = $this->admin();
        $company = CompanySignup::company($slug);
        if ($company === null) abort(404);
        if ($e = \App\Services\Chatbot\GenerateOffer::setDisplay($slug, $request->input('shipping_display'))) return back()->withErrors(['shipping_display' => $e]);
        Log::notice('COMPANY_GENERATE_SHIPPING_DISPLAY_CHANGED', ['company' => $slug, 'value' => \App\Services\Chatbot\GenerateOffer::display($slug), 'by' => $admin]);

        return redirect('/platform/companies')->with('success', 'Shipping fee in Generate of ' . $company['name'] . ': '
            . \App\Services\Chatbot\GenerateOffer::DISPLAYS[\App\Services\Chatbot\GenerateOffer::display($slug)] . '.');
    }

    public function logo(int $id)
    {
        $this->admin();

        return SignupLogo::response(SignupRequests::find($id)['logo'] ?? null);
    }

    public function addAdmin(Request $request)
    {
        $admin = $this->admin();
        $email = mb_strtolower(trim((string) $request->input('email')));
        $id = $email === '' ? null : DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->orderBy('id')->value('id');
        $refused = PlatformAdmins::add((int) $id, $admin);
        if ($refused !== null) return back()->withErrors(['email' => $refused]);

        return redirect('/platform/companies')->with('success', 'Platform admin added.');
    }

    public function removeAdmin(int $id)
    {
        $admin = $this->admin();
        $refused = PlatformAdmins::remove($id, $admin);
        if ($refused !== null) return back()->withErrors(['admin' => $refused]);

        return redirect('/platform/companies')->with('success', 'Platform admin removed.');
    }
}

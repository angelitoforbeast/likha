<?php

namespace App\Http\Controllers;

use App\Services\CompanySignup\CompanySignup;
use App\Services\CompanySignup\SignupLogo;
use App\Services\CompanySignup\SignupRefused;
use App\Services\CompanySignup\SignupRequests;
use App\Support\CompanyProfile;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Spec 414: /platform/companies, for the platform admins only (404 for everyone else, before anything is read): the
 * pending company requests with Approve / Reject (reason), the companies of this server, and the platform admin list.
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

    public function approve(int $id)
    {
        $admin = $this->admin();
        try {
            $out = CompanySignup::approve($id, $admin);
        } catch (SignupRefused $e) {
            if ($e->errorCode === 'not_found') abort(404);

            return back()->withErrors(['request' => $e->getMessage()]);
        }

        return redirect('/platform/companies')->with('success', 'Approved: ' . $out['request']['name'] . '.');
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

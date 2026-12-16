<?php

namespace App\Http\Controllers;

use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Amendment 414-1: the company's own profile settings, edited by its Owner or CEO (403 for anyone else): Industry (with
 * the "Other" text), Business type (suggested by the Industry, still changeable) and the short profile. Always the
 * signed-in person's own company; nothing in the request picks a company.
 */
class CompanyProfileController extends Controller
{
    private function company(): string
    {
        $user = Auth::user();
        if (!AccountRoles::isCeoOrOwner($user?->employeeProfile?->role)) abort(403);

        return Company::ofUser($user);
    }

    public function edit()
    {
        $co = $this->company();

        return view('company.profile', ['name' => Company::name($co), 'industry' => CompanyProfile::industry($co),
            'industryOther' => CompanyProfile::industryOther($co), 'businessType' => CompanyProfile::businessType($co),
            'profile' => CompanyProfile::profile($co), 'industries' => CompanyProfile::INDUSTRIES, 'types' => CompanyProfile::TYPES,
            'appointmentIndustries' => CompanyProfile::APPOINTMENT_INDUSTRIES]);
    }

    public function update(Request $request)
    {
        $co = $this->company();
        [$clean, $errors] = CompanyProfile::check($request->only(['industry', 'industry_other', 'business_type', 'profile']));
        if ($errors !== []) return back()->withErrors($errors)->withInput();
        CompanyProfile::save($co, $clean);

        return redirect('/company/profile')->with('success', 'Company profile saved.');
    }
}

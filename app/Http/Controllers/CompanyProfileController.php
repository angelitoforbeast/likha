<?php

namespace App\Http\Controllers;

use App\Support\AccountRoles;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\CompanyProfile;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Amendment 414-1: the company's own profile settings, edited by its Owner or CEO (403 for anyone else): Industry (with
 * the "Other" text) and the short profile. Spec 436: the Business type is shown only; a platform admin may still change
 * it here. Always the signed-in person's own company; nothing in the request picks a company.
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
            'appointmentIndustries' => CompanyProfile::APPOINTMENT_INDUSTRIES, 'canChangeType' => PlatformAdmins::is(Auth::user())]);
    }

    /**
     * Spec 436: the business type is kept as it is unless a platform admin sends another one; a different one from anyone
     * else is refused (403) and nothing is saved. With no type sent the Industry's suggestion no longer changes it.
     */
    public function update(Request $request)
    {
        $co = $this->company();
        $current = CompanyProfile::businessType($co);
        $sent = $request->input('business_type');
        $change = is_string($sent) && trim($sent) !== '' && mb_strtolower(trim($sent)) !== $current;
        if ($change && !PlatformAdmins::is(Auth::user())) abort(403, BusinessType::ONLY_PLATFORM);
        [$clean, $errors] = CompanyProfile::check(['business_type' => $change ? $sent : $current] + $request->only(['industry', 'industry_other', 'profile']));
        if ($errors !== []) return back()->withErrors($errors)->withInput();
        if (!$change) unset($clean['business_type']);
        CompanyProfile::save($co, $clean);
        if ($change) BusinessType::syncNav();

        return redirect('/company/profile')->with('success', 'Company profile saved.');
    }
}

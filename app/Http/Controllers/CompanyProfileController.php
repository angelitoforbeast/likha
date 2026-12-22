<?php

namespace App\Http\Controllers;

use App\Support\AccountRoles;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\CompanyProfileForm;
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

    /** Spec 462: the form lives on /company/settings now (403 for anyone else, as before). */
    public function edit()
    {
        $this->company();

        return redirect('/company/settings');
    }

    /**
     * Spec 436: the business type is kept as it is unless a platform admin sends another one; a different one from anyone
     * else is refused (403) and nothing is saved. With no type sent the Industry's suggestion no longer changes it.
     * Spec 462: the rules are CompanyProfileForm's (the bot's identity API saves with the same); back to /company/settings.
     */
    public function update(Request $request)
    {
        $co = $this->company();
        // Amendment 462-2: the company name, a new logo or its removal, in the same save.
        $logo = $request->file('logo');
        [$result, $errors] = CompanyProfileForm::submit($co, $request->only(['name', 'industry', 'industry_other', 'profile', 'business_type']), PlatformAdmins::is(Auth::user()),
            $logo instanceof \Illuminate\Http\UploadedFile ? $logo : null, $request->boolean('remove_logo'));
        if ($result === CompanyProfileForm::FORBIDDEN) abort(403, BusinessType::ONLY_PLATFORM);
        if ($result === CompanyProfileForm::INVALID) return redirect('/company/settings')->withErrors($errors)->withInput($request->except(['logo', '_token']));

        return redirect('/company/settings')->with('success', 'Saved.');
    }
}

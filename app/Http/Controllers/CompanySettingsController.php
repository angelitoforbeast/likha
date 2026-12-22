<?php

namespace App\Http\Controllers;

use App\Services\CompanySignup\SignupLogo;
use App\Support\AccountRoles;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\CompanyProfile;
use App\Support\CompanySettingsHub;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Spec 462: /company/settings, the company's values in one place for its Owner or CEO (403 for anyone else): the
 * company card with the Company profile form (saved by POST /company/profile, CompanyProfileController) and the cards of
 * the screens that hold the rest (CompanySettingsHub). Always the signed-in person's own company.
 */
class CompanySettingsController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        if (!AccountRoles::isCeoOrOwner($user?->employeeProfile?->role)) abort(403);
        $co = Company::ofUser($user);
        $name = Company::name($co);

        return view('company.settings', ['name' => $name, 'initials' => CompanySettingsHub::initials($name), 'logo' => CompanySettingsHub::logoUrl($co),
            'industry' => CompanyProfile::industry($co), 'industryOther' => CompanyProfile::industryOther($co),
            'industryLabel' => CompanyProfile::industryLabel(CompanyProfile::industry($co), CompanyProfile::industryOther($co)),
            'businessType' => CompanyProfile::businessType($co), 'profile' => CompanyProfile::profile($co),
            'industries' => CompanyProfile::INDUSTRIES, 'types' => CompanyProfile::TYPES, 'appointmentIndustries' => CompanyProfile::APPOINTMENT_INDUSTRIES,
            'canChangeType' => PlatformAdmins::is($user), 'onlyPlatform' => BusinessType::ONLY_PLATFORM,
            'sections' => CompanySettingsHub::sections($user, $request)]);
    }

    /** The company's stored logo, by a signed link only (CompanySettingsHub::logoUrl): the page and the bot show it. */
    public function logo(string $company): Response
    {
        if (!in_array($company, array_keys(Company::companies()), true)) abort(404);

        return SignupLogo::response(CompanyProfile::logo($company));
    }
}

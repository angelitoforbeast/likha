<?php

namespace App\Services\SiteIdentity;

use App\Http\Middleware\SiteReadGuard;
use App\Services\CompanySignup\SignupRequests;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 425: the one exception to the identity guard's signer binding (spec 379: one company's secret never acts as
 * another company's person). The server's own company's secret may act for a person of a company made by sign-up, so
 * the bot can work for that company's people with the secret it already holds. Only when all of these hold:
 *
 * - the call is signed with the secret of the server's own company (APP_COMPANY), not any other;
 * - the person's company is another, active company with no signing secret of its own (a company with its own secret,
 *   such as Likha, is never covered: its own secret signs for it);
 * - that company was made by sign-up: its `company.<key>.signup_request` row names a request that is approved for this
 *   company (pending, rejected and cancelled requests, and companies a platform admin made without a request, are not).
 *
 * Everything else is refused as before (the guard's same 401).
 */
final class SignupCompanySigner
{
    /** Whether $signer's secret may act for a person of company $co. */
    public static function covers(?string $signer, string $co): bool
    {
        if (!config('company.rows') || $signer === null || $signer !== Company::default() || $co === $signer) return false;
        if (!Company::valid($co) || !Company::isActive($co)) return false;
        if (!self::approvedSignup($co)) return false;

        return !self::hasOwnSecret($co);
    }

    /** A company other than the server's own, made by sign-up (its request approved for it). */
    public static function madeBySignup(string $co): bool
    {
        return config('company.rows') && $co !== '' && $co !== Company::default() && Company::valid($co) && self::approvedSignup($co);
    }

    /** The company's sign-up request is approved and made this company. */
    private static function approvedSignup(string $co): bool
    {
        $id = (string) (DB::table('app_settings')->where('key', 'company.' . $co . '.signup_request')->value('value') ?? '');
        if (!ctype_digit($id) || (int) $id <= 0) return false;
        $req = SignupRequests::find((int) $id);

        return $req !== null && $req['status'] === SignupRequests::APPROVED && ($req['company'] ?? null) === $co;
    }

    /** Any linked gateway of the company has a secret of its own. */
    private static function hasOwnSecret(string $co): bool
    {
        foreach (Company::as($co, fn () => SiteReadGuard::roots()) as $root) {
            if ($root !== '') return true;
        }

        return false;
    }
}

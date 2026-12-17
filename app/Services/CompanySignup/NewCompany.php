<?php

namespace App\Services\CompanySignup;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\GoogleSignIn\GmailLinks;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyProfile;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Spec 414: makes the company of an approved sign-up, as a real company of the spec 368 model (rows only, no code names
 * it): `company.<slug>.name`, `.url` (the server's own address, so the company's key is its slug, spec 378), `.ref_prefix`,
 * `.settings.own_only` (spec 372 Q2: it never reads the server company's plain settings), its profile (CompanyProfile),
 * then `.active` = 1. Then its Owner: the Gmail as email, the Google account linked, a random password nobody knows (they
 * sign in with Google), role Owner, the company row. One transaction (the caller's).
 *
 * Amendment 414-2: the platform admin may type the Owner's first password (Approve, or "New company" without a request):
 * it is stored hashed only, never logged or returned. "New company" refuses a name another company of the site already has
 * (nameTaken; Approve keeps spec 414's rule: same name allowed, own key such as likha-2). The Bookings menu link follows
 * the new company's business type (BusinessType::syncNav).
 *
 * Refused (SignupRefused cannot_approve) on a server where the company could not be served apart:
 * - APP_COMPANY_ROWS off: only the server's own company is ever active there;
 * - only one company active: a second active company turns on D9 (spec 368c, the untagged pages of the server's company
 *   would belong to no company); company:activate checks every page, user and order before that, which is too heavy for a
 *   web click. Such a server activates its second company with company:activate first.
 */
final class NewCompany
{
    public const SLUG_MAX = 16;
    public const RESERVED = ['user', 'users', 'default', 'all', 'platform', 'config', 'settings', 'signup'];

    public const ROWS_OFF = 'This server serves one company (APP_COMPANY_ROWS is off). Turn it on before approving a company.';
    public const ONE_ACTIVE = 'This server serves one company. Activate a second company with company:activate first (it checks every page, user and order), then approve.';

    /** @return array{slug: string, user_id: int} */
    public static function create(array $req, int $by, #[\SensitiveParameter] ?string $password = null): array
    {
        if (!config('company.rows')) throw new SignupRefused('cannot_approve', self::ROWS_OFF);
        if (!Company::hidesUnowned()) throw new SignupRefused('cannot_approve', self::ONE_ACTIVE);
        if (CompanySignup::known((string) ($req['subject'] ?? ''), (string) $req['gmail'])) throw new SignupRefused('account_exists');

        $slug = self::slug((string) $req['name']);
        $rows = [
            'name' => (string) $req['name'],
            'url' => Company::url(Company::default()),
            'ref_prefix' => mb_substr(strtoupper(str_replace(['-', '_'], '', $slug)), 0, 10),
            'signup_request' => (string) ($req['id'] ?? ''),
        ];
        if ($rows['signup_request'] === '') unset($rows['signup_request']); // made by a platform admin, no request
        foreach ($rows as $field => $value) self::put("company.{$slug}.{$field}", $value);
        self::put(CompanySetting::ownOnlyKey($slug), '1');
        CompanyProfile::save($slug, ['industry' => $req['industry'] ?? null, 'industry_other' => $req['industry_other'] ?? null,
            'business_type' => $req['business_type'] ?? CompanyProfile::ORDERS, 'profile' => $req['profile'] ?? null]);
        if (!empty($req['logo'])) CompanyProfile::saveLogo($slug, (string) $req['logo']);
        self::put(Company::activeKey($slug), '1');
        Company::flush();

        $gmail = (string) $req['gmail'];
        $name = mb_substr(Str::before($gmail, '@'), 0, 80);
        $user = User::create(['name' => $name, 'email' => $gmail, 'password' => Hash::make($password ?? Str::random(64))]);
        $profile = ['role' => AccountRoles::OWNER, 'name' => $name, 'status' => 'Active', 'updated_at' => now()];
        DB::table('employee_profiles')->where('user_id', $user->id)->update($profile);
        if (Schema::hasColumn('users', 'created_by')) DB::table('users')->where('id', $user->id)->update(['created_by' => $by]);
        AppSetting::set(Company::USER_PREFIX . $user->id, $slug);
        Company::flush();
        if (!empty($req['subject'])) GmailLinks::link((int) $user->id, (string) $req['subject'], $gmail, $by, 'signup_approved');
        \App\Support\BusinessType::syncNav();

        return ['slug' => $slug, 'user_id' => (int) $user->id];
    }

    /** A new slug from the company name: a-z, 0-9 and '-', at most SLUG_MAX (+ "-n"), not used by any company row. */
    public static function slug(string $name): string
    {
        $base = trim(substr(Str::slug(Str::ascii($name)), 0, self::SLUG_MAX), '-');
        if ($base === '' || !preg_match('/^[a-z]/', $base) || in_array($base, self::RESERVED, true)) $base = $base === '' ? 'company' : 'co-' . substr($base, 0, self::SLUG_MAX - 3);
        $base = trim($base, '-');
        for ($n = 1; $n < 1000; $n++) {
            $slug = $n === 1 ? $base : $base . '-' . $n;
            if (!self::taken($slug)) return $slug;
        }

        throw new SignupRefused('cannot_approve', 'No free company key for this name.');
    }

    /** Another company of the site has this name (case and spaces ignored). */
    public static function nameTaken(string $name): bool
    {
        $want = mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)));
        foreach (Company::companies() as $co => $n) if (mb_strtolower(preg_replace('/\s+/u', ' ', trim(Company::name((string) $co)))) === $want) return true;

        return false;
    }

    private static function taken(string $slug): bool
    {
        if ($slug === Company::default() || isset(Company::companies()[$slug]) || in_array($slug, self::RESERVED, true)) return true;

        return DB::table('app_settings')->where('key', 'like', 'company.' . $slug . '.%')->exists();
    }

    private static function put(string $key, string $value): void
    {
        $exists = DB::table('app_settings')->where('key', $key)->exists();
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now()] + ($exists ? [] : ['created_at' => now()]));
    }
}

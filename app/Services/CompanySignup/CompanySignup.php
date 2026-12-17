<?php

namespace App\Services\CompanySignup;

use App\Services\GoogleSignIn\GmailLinks;
use App\Support\Company;
use App\Support\CompanyOwners;
use App\Support\CompanyProfile;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 414: "Sign up with Gmail, create a company, platform approval".
 *
 * - A verified Google account that matches no account at all (known()) may ask for a company: name, logo, profile,
 *   Industry (amendment 414-1), Business type. The Gmail and the Google subject come only from Google (the session the
 *   callback filled, or the bot's signed call), never from the form.
 * - The request waits (pending) until a platform admin (PlatformAdmins) approves it (NewCompany makes the company and its
 *   Owner) or rejects it with a reason. The person may cancel while it waits, and send a new request after a rejection.
 *   One request waits per Gmail; one Gmail gets one company.
 * - Logged: COMPANY_SIGNUP_{REQUESTED,CANCELLED,APPROVED,REJECTED} with the request id and the actor; never a Gmail.
 */
final class CompanySignup
{
    public const SESSION = 'company_signup_414';
    public const SESSION_SECONDS = 3600;
    public const PER_GMAIL_PER_DAY = 5;
    public const REASON_MAX = 500;

    /** Whether any account has this Google subject or this address (email, linked Gmail or pending Gmail), any company. */
    public static function known(string $subject, string $gmail): bool
    {
        $gmail = mb_strtolower(trim($gmail));
        $q = DB::table('users')->where(function ($w) use ($subject, $gmail) {
            if ($subject !== '' && \Illuminate\Support\Facades\Schema::hasColumn('users', 'google_subject')) $w->orWhere('google_subject', $subject);
            $w->orWhereRaw('LOWER(email) = ?', [$gmail]);
            if (GmailLinks::ready()) $w->orWhere('google_email', $gmail)->orWhere('google_pending_email', $gmail);
        });

        return $q->exists();
    }

    /** The Google callback of an unknown account: keep who it is for the sign-up pages, and send them on. */
    public static function begin(Request $request, array $google, string $host): \Illuminate\Http\RedirectResponse
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION, ['subject' => $google['subject'], 'gmail' => $google['email'], 'host' => $host,
            'at' => now()->getTimestamp()]);
        $latest = SignupRequests::latestFor($google['email']);

        return redirect($latest !== null && $latest['status'] !== SignupRequests::CANCELLED ? '/signup/status' : '/signup/company');
    }

    /** The sign-up identity of this session, or null (none, or older than SESSION_SECONDS: then forgotten). */
    public static function identity(Request $request): ?array
    {
        $s = $request->session()->get(self::SESSION);
        $ok = is_array($s) && is_string($s['subject'] ?? null) && is_string($s['gmail'] ?? null) && is_int($s['at'] ?? null)
            && now()->getTimestamp() - $s['at'] <= self::SESSION_SECONDS && now()->getTimestamp() >= $s['at'];
        if (!$ok) {
            $request->session()->forget(self::SESSION);

            return null;
        }

        return $s;
    }

    /**
     * Stores a pending request for the verified Google account $who (subject, gmail, host?). $in: the typed fields; $logo:
     * an upload, or base64 from the bot (logo_base64). Returns the request. @throws SignupRefused
     */
    public static function submit(array $who, array $in, UploadedFile|string|null $logo, string $via): array
    {
        $gmail = GmailLinks::normalize($who['gmail'] ?? null);
        $subject = $who['subject'] ?? null;
        if ($gmail === null || !is_string($subject) || !preg_match('/\A[\x21-\x7E]{1,255}\z/', $subject)) {
            throw new SignupRefused('invalid', 'Send the verified Gmail and its Google subject.', ['gmail' => 'Send the verified Gmail and its Google subject.']);
        }
        if (self::known($subject, $gmail)) throw new SignupRefused('account_exists');
        $latest = SignupRequests::latestFor($gmail);
        if ($latest !== null && $latest['status'] === SignupRequests::PENDING) throw new SignupRefused('request_pending');

        [$name, $nameError] = CompanyProfile::checkName($in['name'] ?? null);
        [$clean, $errors] = CompanyProfile::check($in);
        if ($nameError !== null) $errors = ['name' => $nameError] + $errors;
        if ($errors !== []) throw new SignupRefused('invalid', reset($errors), $errors);

        $key = 'company-signup:gmail:' . sha1($gmail);
        if (RateLimiter::tooManyAttempts($key, self::PER_GMAIL_PER_DAY)) throw new SignupRefused('invalid', 'Too many requests for this Gmail today. Try again tomorrow.', ['name' => 'Too many requests for this Gmail today. Try again tomorrow.']);

        $path = null;
        if ($logo instanceof UploadedFile) $path = SignupLogo::fromUpload($logo);
        elseif (is_string($logo) && $logo !== '') $path = SignupLogo::fromBase64($logo);

        RateLimiter::hit($key, 86400);
        $req = SignupRequests::create(['gmail' => $gmail, 'subject' => $subject, 'name' => $name, 'logo' => $path, 'host' => $who['host'] ?? null,
            'via' => $via] + $clean);
        Log::info('COMPANY_SIGNUP_REQUESTED', ['request' => $req['id'], 'via' => $via]);

        return $req;
    }

    public static function cancel(int $id): array
    {
        $req = DB::transaction(fn () => SignupRequests::change($id, [SignupRequests::PENDING], fn () => [
            'status' => SignupRequests::CANCELLED, 'decided_at' => now()->toIso8601String()]));
        Log::info('COMPANY_SIGNUP_CANCELLED', ['request' => $id]);

        return $req;
    }

    /** @return array{request: array, slug: string} */
    public static function approve(int $id, int $adminId): array
    {
        $out = DB::transaction(function () use ($id, $adminId) {
            $made = null;
            $req = SignupRequests::change($id, [SignupRequests::PENDING], function (array $req) use ($adminId, &$made) {
                $made = NewCompany::create($req, $adminId);

                return ['status' => SignupRequests::APPROVED, 'decided_at' => now()->toIso8601String(), 'decided_by' => $adminId,
                    'company' => $made['slug'], 'user_id' => $made['user_id']];
            });

            return ['request' => $req, 'slug' => $made['slug']];
        });
        Company::flush();
        Log::notice('COMPANY_SIGNUP_APPROVED', ['request' => $id, 'company' => $out['slug'], 'by' => $adminId]);

        return $out;
    }

    public static function reject(int $id, int $adminId, mixed $reason): array
    {
        $reason = is_string($reason) ? trim(preg_replace('/[^\P{C}\n]/u', '', $reason) ?? '') : '';
        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
            $m = 'Write the reason (up to ' . self::REASON_MAX . ' characters); the person sees it.';
            throw new SignupRefused('invalid', $m, ['reason' => $m]);
        }
        $req = DB::transaction(fn () => SignupRequests::change($id, [SignupRequests::PENDING], fn () => [
            'status' => SignupRequests::REJECTED, 'reason' => $reason, 'decided_at' => now()->toIso8601String(), 'decided_by' => $adminId]));
        Log::notice('COMPANY_SIGNUP_REJECTED', ['request' => $id, 'by' => $adminId]);

        return $req;
    }

    /** The one-time "approved" message for $userId's first sign-in after the approval, or null. */
    public static function noticeFor(int $userId): ?string
    {
        $co = Company::ofUser($userId);
        $id = (int) (DB::table('app_settings')->where('key', 'company.' . $co . '.signup_request')->value('value') ?? 0);
        $req = $id > 0 ? SignupRequests::find($id) : null;
        if ($req === null || (int) ($req['user_id'] ?? 0) !== $userId || !empty($req['notified_at'])) return null;
        DB::transaction(fn () => SignupRequests::change($id, [SignupRequests::APPROVED], fn () => ['notified_at' => now()->toIso8601String()]));

        return 'Your company ' . Company::name($co) . ' is approved. Welcome!';
    }

    /** The request as the identity API answers it. */
    public static function shape(array $req): array
    {
        return [
            'id' => (int) $req['id'],
            'status' => (string) $req['status'],
            'company_name' => (string) ($req['name'] ?? ''),
            'gmail' => (string) $req['gmail'],
            'business_type' => (string) ($req['business_type'] ?? CompanyProfile::ORDERS),
            'industry' => $req['industry'] ?? null,
            'industry_other' => $req['industry_other'] ?? null,
            'profile' => $req['profile'] ?? null,
            'has_logo' => !empty($req['logo']),
            'created_at' => $req['created_at'] ?? null,
            'decided_at' => $req['decided_at'] ?? null,
            'reason' => $req['reason'] ?? null,
            'company' => $req['company'] ?? null,
        ];
    }

    /** @return list<array{slug: string, name: string, active: bool, business_type: string, industry: ?string, owner_user_id: ?int}> */
    public static function companies(): array
    {
        $all = Company::companies();
        $slugs = array_values(array_unique([Company::default(), ...array_keys($all)]));
        $out = [];
        foreach ($slugs as $slug) {
            $owner = CompanyOwners::activeIds($slug)[0] ?? null;
            $out[] = ['slug' => $slug, 'name' => Company::name($slug), 'active' => Company::isActive($slug),
                'business_type' => CompanyProfile::businessType($slug), 'industry' => CompanyProfile::industry($slug), 'owner_user_id' => $owner];
        }

        return $out;
    }
}

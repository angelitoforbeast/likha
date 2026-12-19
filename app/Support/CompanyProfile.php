<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Spec 414 and amendment 414-1: a company's profile settings: Industry (and its "Other" text), Business type, the short
 * profile and the logo. Kept where spec 412 keeps the business type: app_settings rows `company.<co>.<key>`; the server's
 * own company keeps the plain `<key>` while it is the only company (CompanySetting::writeKey's rule). No column per value.
 *
 * Read without borrowing: a company other than the server's own reads only its own row (never the server company's plain
 * key), so one company's Industry never shows as another's. Existing companies have no Industry until it is set; the
 * Business type is Orders until set (spec 412's default).
 */
final class CompanyProfile
{
    public const INDUSTRY = 'industry';
    public const INDUSTRY_OTHER = 'industry_other';
    /** Spec 412's key (BusinessType::KEY), written here in the same row. */
    public const BUSINESS_TYPE = 'business_type';
    public const PROFILE = 'company_profile';
    public const LOGO = 'company_logo';

    /** value => label, in the order of the pick list. */
    public const INDUSTRIES = [
        'online_store' => 'Online store',
        'dental_clinic' => 'Dental clinic',
        'medical_clinic' => 'Medical clinic',
        'salon_spa' => 'Salon / Spa',
        'restaurant' => 'Restaurant',
        'services' => 'Services',
        'other' => 'Other',
    ];
    /** The industries whose suggested Business type is Appointments; every other one suggests Orders. */
    public const APPOINTMENT_INDUSTRIES = ['dental_clinic', 'medical_clinic', 'salon_spa'];

    public const ORDERS = 'orders';
    public const APPOINTMENTS = 'appointments';
    /** value => label (spec 412's BusinessType::TYPES). */
    public const TYPES = [self::ORDERS => 'Orders', self::APPOINTMENTS => 'Appointments'];

    public const NAME_MAX = 80;
    public const PROFILE_MAX = 500;
    public const OTHER_MAX = 60;

    public static function suggestType(?string $industry): string
    {
        return in_array($industry, self::APPOINTMENT_INDUSTRIES, true) ? self::APPOINTMENTS : self::ORDERS;
    }

    public static function industry(string $co): ?string
    {
        $v = self::read(self::INDUSTRY, $co);

        return isset(self::INDUSTRIES[$v]) ? $v : null;
    }

    public static function industryOther(string $co): ?string
    {
        return self::industry($co) === 'other' ? (self::read(self::INDUSTRY_OTHER, $co) ?: null) : null;
    }

    /** "Dental clinic", "Other: Pet grooming", or '' when not set. */
    public static function industryLabel(?string $industry, ?string $other = null): string
    {
        if ($industry === null || !isset(self::INDUSTRIES[$industry])) return '';
        if ($industry === 'other' && trim((string) $other) !== '') return 'Other: ' . trim((string) $other);

        return self::INDUSTRIES[$industry];
    }

    public static function businessType(string $co): string
    {
        $v = mb_strtolower((string) self::read(self::BUSINESS_TYPE, $co));

        return isset(self::TYPES[$v]) ? $v : self::ORDERS;
    }

    public static function profile(string $co): ?string
    {
        return self::read(self::PROFILE, $co) ?: null;
    }

    public static function logo(string $co): ?string
    {
        return self::read(self::LOGO, $co) ?: null;
    }

    /**
     * Checks the typed fields. Returns [clean values, errors by field]. A missing Business type is the Industry's
     * suggestion. Everything typed is untrusted: control characters removed, lengths capped, lists checked.
     *
     * @return array{0: array{industry: ?string, industry_other: ?string, business_type: string, profile: ?string}, 1: array<string, string>}
     */
    public static function check(array $in): array
    {
        $errors = [];
        $industry = self::text($in['industry'] ?? null);
        if ($industry === '') $industry = null;
        if ($industry !== null && !isset(self::INDUSTRIES[$industry])) $errors['industry'] = 'Pick an industry from the list.';
        $other = null;
        if ($industry === 'other') {
            $other = self::text($in['industry_other'] ?? null);
            if ($other === '') $errors['industry_other'] = 'Type your industry (up to ' . self::OTHER_MAX . ' characters).';
            elseif (mb_strlen($other) > self::OTHER_MAX) $errors['industry_other'] = 'Industry: up to ' . self::OTHER_MAX . ' characters.';
        }
        $type = self::text($in['business_type'] ?? null);
        if ($type === '') $type = self::suggestType($industry);
        $type = mb_strtolower($type);
        if (!isset(self::TYPES[$type])) $errors['business_type'] = 'Business type: Orders or Appointments.';
        $profile = self::text($in['profile'] ?? null, true);
        if (mb_strlen($profile) > self::PROFILE_MAX) $errors['profile'] = 'Profile: up to ' . self::PROFILE_MAX . ' characters.';

        return [['industry' => $industry, 'industry_other' => $other, 'business_type' => $type, 'profile' => $profile === '' ? null : $profile], $errors];
    }

    /** The company name typed: trimmed, one line, 2 to NAME_MAX characters. Returns [name, error]. */
    public static function checkName(mixed $name): array
    {
        $name = preg_replace('/\s+/u', ' ', self::text($name));
        if (mb_strlen($name) < 2) return [$name, 'Type the company name.'];
        if (mb_strlen($name) > self::NAME_MAX) return [$name, 'Company name: up to ' . self::NAME_MAX . ' characters.'];

        return [$name, null];
    }

    /** Saves the checked values (from check()) for $co. */
    public static function save(string $co, array $clean): void
    {
        self::write(self::INDUSTRY, $co, $clean['industry'] ?? '');
        self::write(self::INDUSTRY_OTHER, $co, $clean['industry_other'] ?? '');
        // Spec 436: written only when given (a sign-up, a platform admin); a profile save without it keeps the type.
        if (array_key_exists('business_type', $clean)) self::write(self::BUSINESS_TYPE, $co, $clean['business_type'] ?? self::ORDERS);
        if (array_key_exists('profile', $clean)) self::write(self::PROFILE, $co, $clean['profile'] ?? '');
    }

    public static function saveLogo(string $co, string $path): void
    {
        self::write(self::LOGO, $co, $path);
    }

    /** The row of $key for $co: the company's own row; the server's company keeps the plain key while it is alone. */
    public static function keyFor(string $key, string $co): string
    {
        $own = 'company.' . $co . '.' . $key;
        if ($co !== Company::default()) return $own;
        if (Company::single()) return $key;

        return DB::table('app_settings')->where('key', $own)->exists() ? $own : $key;
    }

    private static function read(string $key, string $co): ?string
    {
        try {
            if ($co !== Company::default()) {
                $v = DB::table('app_settings')->where('key', 'company.' . $co . '.' . $key)->value('value');
            } else {
                $rows = DB::table('app_settings')->whereIn('key', ['company.' . $co . '.' . $key, $key])->pluck('value', 'key');
                $v = $rows['company.' . $co . '.' . $key] ?? ($rows[$key] ?? null);
            }
        } catch (\Throwable) {
            return null;
        }

        return $v === null ? null : (string) $v;
    }

    private static function write(string $key, string $co, string $value): void
    {
        $row = self::keyFor($key, $co);
        $exists = DB::table('app_settings')->where('key', $row)->exists();
        DB::table('app_settings')->updateOrInsert(['key' => $row], ['value' => $value, 'updated_at' => now()] + ($exists ? [] : ['created_at' => now()]));
    }

    /** A typed value as text: trimmed, control characters removed (new lines kept in $multiline). */
    private static function text(mixed $v, bool $multiline = false): string
    {
        if (!is_string($v) && !is_int($v)) return '';
        $v = (string) $v;
        if (!mb_check_encoding($v, 'UTF-8')) return '';
        $v = $multiline ? preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $v)) : preg_replace('/\p{C}/u', '', $v);

        return trim((string) $v);
    }
}

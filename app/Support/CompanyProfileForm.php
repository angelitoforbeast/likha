<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Spec 462: one save of the Company profile form, the same rules on the site's page (POST /company/profile) and on the
 * bot's identity API (company-settings/profile). Spec 436: the business type is kept as it is unless a platform admin
 * sends another one; a different one from anyone else is refused and nothing is saved. With no type sent the Industry's
 * suggestion no longer changes it.
 * Amendment 462-2: the company name (when sent: trimmed, 2 to 80 characters, its `name` row only) and the logo (an upload
 * replaces it, `remove` drops it). Everything is checked first; with any error nothing is saved and no file is kept.
 * Amendment 462-3: the bot sends the logo in the same call, `logo_base64` (as the sign-up does) or `remove_logo: true`.
 */
final class CompanyProfileForm
{
    public const SAVED = 'saved';
    public const FORBIDDEN = 'forbidden';
    public const INVALID = 'invalid';

    /**
     * Checks and saves $input (name?, industry, industry_other, profile, business_type?, logo_base64?, remove_logo?) for $co,
     * with an optional new logo file (the page) or its removal.
     *
     * @return array{0: string, 1: array<string, string>} SAVED, FORBIDDEN or INVALID, and the errors by field
     */
    public static function submit(string $co, array $input, bool $canChangeType, ?UploadedFile $logo = null, bool $removeLogo = false): array
    {
        $current = CompanyProfile::businessType($co);
        $sent = $input['business_type'] ?? null;
        $change = is_string($sent) && trim($sent) !== '' && mb_strtolower(trim($sent)) !== $current;
        if ($change && !$canChangeType) return [self::FORBIDDEN, []];

        $errors = [];
        $name = null;
        if (array_key_exists('name', $input)) {
            [$name, $nameError] = CompanyProfile::checkName($input['name']);
            if ($nameError !== null) $errors['name'] = $nameError;
        }
        $fields = array_intersect_key($input, array_flip(['industry', 'industry_other', 'profile']));
        [$clean, $fieldErrors] = CompanyProfile::check(['business_type' => $change ? $sent : $current] + $fields);
        $errors += $fieldErrors;
        $path = null;
        if ($logo !== null || array_key_exists('logo_base64', $input)) {
            $path = $logo !== null ? CompanyLogo::fromUpload($logo) : CompanyLogo::fromBase64($input['logo_base64']);
            if ($path === null) $errors['logo'] = CompanyLogo::REFUSED;
        }
        $removeLogo = $removeLogo || in_array($input['remove_logo'] ?? null, [true, 1, '1', 'true'], true);
        if ($errors !== []) {
            CompanyLogo::discard($path);

            return [self::INVALID, $errors];
        }

        if (!$change) unset($clean['business_type']);
        CompanyProfile::save($co, $clean);
        if ($change) BusinessType::syncNav();
        if ($name !== null && $name !== Company::name($co)) Company::setName($co, $name);
        if ($path !== null) CompanyLogo::replace($co, $path);
        elseif ($removeLogo) CompanyLogo::remove($co);

        return [self::SAVED, []];
    }
}

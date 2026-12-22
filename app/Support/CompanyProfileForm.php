<?php

namespace App\Support;

/**
 * Spec 462: one save of the Company profile form, the same rules on the site's page (POST /company/profile) and on the
 * bot's identity API (company-settings/profile). Spec 436: the business type is kept as it is unless a platform admin
 * sends another one; a different one from anyone else is refused and nothing is saved. With no type sent the Industry's
 * suggestion no longer changes it.
 */
final class CompanyProfileForm
{
    public const SAVED = 'saved';
    public const FORBIDDEN = 'forbidden';
    public const INVALID = 'invalid';

    /**
     * Checks and saves $input (industry, industry_other, profile, business_type?) for $co.
     *
     * @return array{0: string, 1: array<string, string>} SAVED, FORBIDDEN or INVALID, and the errors by field
     */
    public static function submit(string $co, array $input, bool $canChangeType): array
    {
        $current = CompanyProfile::businessType($co);
        $sent = $input['business_type'] ?? null;
        $change = is_string($sent) && trim($sent) !== '' && mb_strtolower(trim($sent)) !== $current;
        if ($change && !$canChangeType) return [self::FORBIDDEN, []];
        $fields = array_intersect_key($input, array_flip(['industry', 'industry_other', 'profile']));
        [$clean, $errors] = CompanyProfile::check(['business_type' => $change ? $sent : $current] + $fields);
        if ($errors !== []) return [self::INVALID, $errors];
        if (!$change) unset($clean['business_type']);
        CompanyProfile::save($co, $clean);
        if ($change) BusinessType::syncNav();

        return [self::SAVED, []];
    }
}

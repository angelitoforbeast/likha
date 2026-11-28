<?php

namespace App\Services;

use App\Services\OrderEncode\Checker;

/**
 * Ang Address Line 1 bilang code ng checker (spec 322): 16 na kaso ng province, city, barangay at address line. Ang pitong
 * code ng lugar ay gaya ng dati; kapag walang buong address line, ang "Address Line" ay idinudugtong sa dulo ("Barangay and
 * Address Line"), o ito lang kapag tama ang lugar. Ang token ay ang eksaktong "Address Line": walang bumabasa ng salitang
 * "address" lang, dahil nasa "Full Address" iyon. Pure: walang database.
 */
final class AddressLineCode
{
    public const TOKEN = 'Address Line';

    /** Ang pitong code ng lugar (Checker::computeW, MacroChecker::computeStatusCode), sa ayos ng spec. */
    public const PLACES = ['Barangay', 'City', 'Province', 'City and Barangay', 'Province and City', 'Province and Barangay', 'Full Address'];

    /** Ang walong bagong code, sa ayos ng spec. */
    public const CODES = ['Address Line', 'Province and Address Line', 'City and Address Line', 'Barangay and Address Line', 'Province and City and Address Line',
        'Province and Barangay and Address Line', 'City and Barangay and Address Line', 'Full Address and Address Line'];

    /** Ang dugtong ng code ng lugar. */
    private const JOIN = ' and ' . self::TOKEN;

    /**
     * Ang code kapag $missing (walang buong address line): ang code ng lugar + " and Address Line", o "Address Line" lang kapag
     * tama ang lugar o ang dahilan ay hindi lugar (TO FIX ng phone, pangalan, doble: ang address line ang naitatanong ng bot).
     * Kapag hindi $missing: ang $place mismo, walang binabago.
     */
    public static function with(string $place, bool $missing): string
    {
        $place = trim($place);
        if (!$missing || self::has($place)) return $place;

        return in_array($place, self::PLACES, true) ? $place . self::JOIN : self::TOKEN;
    }

    /** Ang code ng apat na hatol (province, city, barangay, address line). */
    public static function of(bool $province, bool $city, bool $barangay, bool $line): string
    {
        return self::with(Checker::computeW($province, $city, $barangay), !$line);
    }

    /** May "Address Line" ba ang code (isa sa walong bagong code). */
    public static function has(?string $code): bool
    {
        return in_array(trim((string) $code), self::CODES, true);
    }

    /** Ang code ay eksaktong "Address Line": ang address line lang ang mali. */
    public static function only(?string $code): bool
    {
        return trim((string) $code) === self::TOKEN;
    }

    /** Ang bahaging lugar ng code: "Barangay and Address Line" → "Barangay", "Address Line" → "✅"; ang ibang code ay gaya ng dati. */
    public static function place(?string $code): string
    {
        $code = trim((string) $code);
        if (!self::has($code)) return $code;

        return $code === self::TOKEN ? '✅' : substr($code, 0, -strlen(self::JOIN));
    }

    /**
     * Ang salita ng lugar ng encode na may hold ng panuntunan (gaya ng OrderMissing): R2 = ang province na isinulat ng customer,
     * R4 at R6 = ang barangay (hindi J&T na kombinasyon, o may ibang barangay sa chat); ang iba ay ang final ng checker.
     */
    public static function forHold(?string $rule, string $final): string
    {
        return match ($rule) {
            'R2' => 'Province',
            'R4', 'R6' => 'Barangay',
            default => trim($final),
        };
    }

    /** Ang mga cell na pula sa Checker 1 para sa code (ang ADDRESS ay sa bagong code lang; ang "Full Address" ay ang tatlong lugar). */
    public static function red(?string $code): array
    {
        $code = trim((string) $code);
        $place = mb_strtolower(self::place($code));
        $cells = str_contains($place, 'full address') ? ['PROVINCE', 'CITY', 'BARANGAY']
            : array_values(array_filter(['PROVINCE', 'CITY', 'BARANGAY'], fn ($f) => str_contains($place, mb_strtolower($f))));

        return self::has($code) ? array_merge($cells, ['ADDRESS']) : $cells;
    }
}

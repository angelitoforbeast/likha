<?php

namespace App\Services\OrderEncode;

use App\Services\AddressLine;

/**
 * Ang order_missing (spec 315): ang eksaktong kulang sa address ng row na hold dahil sa address, para maitanong ng flow
 * ("Anong barangay po?"). Walang AI: ang mga check ng encoder lang, sa ayos na ito:
 *  1. walang province, city at barangay → full_address;
 *  2. ang PROVINCE ay wala sa J&T list (blangko man) → province kapag ang city at barangay ng row ay nasa J&T list ng ibang
 *     province, kung hindi → full_address (dalawa o higit pa ang kulang, kasama ang province);
 *  3. ang CITY ay wala sa list ng province (Text::cityInList, gaya ng checker) → city (ang barangay ay hindi pa mahuhusgahan);
 *  4. ang BARANGAY ay wala sa list ng city (Text::brgyInList) → barangay;
 *  5. tama ang kombinasyon: ang hatol. Kapag tumakbo si Astra, ang final code niya; kung hindi, ang hold ng encode (R2 →
 *     province; R4, R6 → barangay) o ang final na salita ng checker (Barangay, City, …);
 *  6. ang ADDRESS ay hindi tunay na address line (AddressLine::isReal, spec 312) → address_line;
 *  7. wala sa mga ito → blangko: buo ang address ayon sa mga check, kaya ang hold ay tungkol sa iba (hal. TO FIX ni Astra).
 */
final class OrderMissing
{
    public const VALUES = ['barangay', 'city', 'province', 'address_line', 'full_address'];

    /** Ang salita ng checker (Checker::computeW) at ni Astra (MacroChecker::computeStatusCode) → ang kulang. */
    private const WORDS = [
        'barangay' => 'barangay', 'city' => 'city', 'city and barangay' => 'city', 'province' => 'province',
        'province and city' => 'full_address', 'province and barangay' => 'full_address', 'full address' => 'full_address',
    ];

    /**
     * @param array<string, string> $row PROVINCE, CITY, BARANGAY, ADDRESS ng row ngayon
     * @param array<string, mixed> $outputs ang outputs ng encode (hold, final), o ang hold at checker ng row na walang encode
     * @param array<string, mixed>|null $astra ang resulta ni Astra (status, final_code), kapag tumakbo
     */
    public static function of(array $row, array $outputs, ?array $astra, ?Locations $loc): string
    {
        [$p, $c, $b, $a] = array_map(fn ($k) => Text::jsTrim((string) ($row[$k] ?? '')), ['PROVINCE', 'CITY', 'BARANGAY', 'ADDRESS']);
        if ($p === '' && $c === '' && $b === '') return 'full_address';

        if ($loc && !$loc->isEmpty()) {
            $prov = $loc->provinceOf($p);
            if ($prov === null) return self::elsewhere($loc, $c, $b) ? 'province' : 'full_address';
            if (!Text::cityInList($c, $loc->cityList($prov))) return 'city';
            if (!Text::brgyInList($b, $loc->barangayList($c, $prov))) return 'barangay';
        } else {
            // Walang address file (hindi dapat mangyari sa live): ang blangko lang ang nahuhusgahan.
            if ($p === '') return $c !== '' && $b !== '' ? 'province' : 'full_address';
            if ($c === '') return 'city';
            if ($b === '') return 'barangay';
        }

        $astraRan = $astra !== null && in_array($astra['status'] ?? '', ['fixed', 'partial'], true);
        $word = $astraRan ? self::word((string) ($astra['final_code'] ?? '')) : match ($outputs['hold']['rule'] ?? null) {
            'R2' => 'province',
            'R4', 'R6' => 'barangay',
            default => self::word((string) ($outputs['final'] ?? '')),
        };
        if ($word !== null) return $word;

        return AddressLine::isReal($a, $b, $c, $p) ? '' : 'address_line';
    }

    /** Ang city at barangay ng row ay magkasama sa J&T list ng isang province (kaya ang province lang ang kulang). */
    private static function elsewhere(Locations $loc, string $city, string $barangay): bool
    {
        if ($city === '' || $barangay === '') return false;
        foreach (explode(',', $loc->provListCsv) as $prov) {
            $prov = Text::jsTrim($prov);
            if ($prov !== '' && Text::cityInList($city, $loc->cityList($prov)) && Text::brgyInList($barangay, $loc->barangayList($city, $prov))) return true;
        }

        return false;
    }

    private static function word(string $code): ?string
    {
        return self::WORDS[mb_strtolower(Text::jsTrim($code))] ?? null;
    }
}

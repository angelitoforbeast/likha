<?php

namespace App\Services;

use App\Models\AppSetting;
use Throwable;

/**
 * Ang iisang positibong panuntunan ng ADDRESS (spec 312, amendments 1 at 2): tunay na address line lang ang may PROCEED.
 *
 * classify() (pure) ang uri ng ADDRESS, kasama ang sariling barangay, city at province ng row:
 *  - empty                blangko
 *  - label                label ng field lang, o label + filler/bantas ("Address:", "address line 1: -", "Street")
 *  - filler               filler lang, may lugar man ("n/a", "wala", "none", "[n/a]", "same", "B, wala", "B na B")
 *  - punctuation          bantas, simbolo o emoji lang ("-", "?", "*", "#", "😊")
 *  - fragment             1–2 letrang piraso, may lugar man ("s B", "B-s", "s&s")
 *  - label_plus_location  label + numero o lugar lang ("address line 1: 9, B", "Address: B")
 *  - location_only        ang barangay/city/province lang ng row, may "Brgy"/"City" man ("B", "B C", "Brgy B", "C, P")
 *  - real                 may numero, salitang pang-address (purok, sitio, zone, blk, lot, near…) o salitang 3+ letra na
 *                         hindi filler at hindi lugar ng row ("9", "Purok 3", "Rizal St", "near chapel")
 * Ang label sa unahan na may kasunod na tunay na text ay tinatanggal at ang natira ang hinuhusgahan ("address line 1:
 * Rizal St", "no address line, near chapel" = real).
 *
 * isReal(): real, at location_only kapag "allow" ang setting ng site (SETTING_LOCATION_ONLY, default allow = gaya ng dati;
 * "fix" = hindi address). Ang iba ay laging hindi address: kukunin sa chat, kung wala ay walang PROCEED.
 */
final class AddressLine
{
    /** app_settings: ang ADDRESS na lugar lang ng row — allow (default, gaya ng dati) o fix (hindi address). */
    public const SETTING_LOCATION_ONLY = 'address_location_only';
    public const LOCATION_ONLY_MODES = ['allow', 'fix'];

    public const CLASSES = ['empty', 'label', 'filler', 'punctuation', 'fragment', 'label_plus_location', 'location_only', 'real'];

    /** Mga salitang pang-address na sapat na ang isa ("Rizal St" sa barangay Rizal, "Purok Lahug" sa Lahug). */
    private const ADDRESS_WORDS = [
        'purok', 'prk', 'sitio', 'zone', 'blk', 'block', 'lot', 'phase', 'street', 'road', 'avenue', 'ave', 'village', 'vill',
        'subd', 'subdivision', 'compound', 'cmpd', 'near', 'tapat', 'likod', 'harap', 'beside', 'malapit', 'katabi', 'tabi',
        'landmark', 'building', 'bldg', 'unit', 'apartment', 'apt', 'highway', 'hwy',
    ];

    /** Label ng field at filler: hindi address kahit 3+ letra. */
    private const FILLERS = [
        'address', 'addr', 'line', 'house', 'number', 'num', 'no', 'na', 'none', 'wala', 'walang', 'wla', 'null', 'nil', 'nan',
        'test', 'testing', 'same', 'ok', 'okay', 'oks', 'yes', 'unknown', 'not', 'provided', 'given', 'mentioned', 'specified',
        'available', 'missing', 'nabanggit', 'mention', 'po', 'pong', 'lang', 'please', 'pls', 'thanks', 'thank', 'you',
        'salamat', 'here', 'dito', 'there', 'doon', 'sa', 'ng', 'the', 'and', 'at', 'n', 'a',
    ];

    /** Pangkalahatang salita ng lugar: bahagi ng lugar ng row ("Brgy B", "City of C"). */
    private const PLACE_WORDS = ['brgy', 'bgy', 'barangay', 'city', 'municipality', 'mun', 'province', 'prov', 'pob', 'poblacion', 'town', 'of'];

    /** Label sa unahan: ang label ng field na may ":" / "-" / "=" / "," / dulo, o ang tala ng AI na "no address line,". */
    private const LABEL_PREFIX = '/^(?:(?:no|none|walang?)\s+(?:complete\s+|full\s+)?addr(?:ess)?(?:\s+line)?(?:\s*(?:1|one))?(?:\s+(?:provided|found|given))?\s*(?:[:\-=,;]|$)'
        . '|(?:(?:complete|full|exact|home|delivery|shipping)\s+)?(?:addr(?:ess)?(?:\s+line)?(?:\s*(?:1|one))?|street(?:\s+name)?|purok(?:\s*\/\s*sitio)?|sitio|house(?:\s*\/\s*lot)?(?:\s*(?:number|num|no|#))?|landmark)\.?\s*(?:[:\-=,;]|$))\s*/u';

    public static function isReal(?string $address, ?string $barangay = '', ?string $city = '', ?string $province = '', ?string $locationOnly = null): bool
    {
        $class = self::classify($address, $barangay, $city, $province);

        return $class === 'real' || ($class === 'location_only' && ($locationOnly ?? self::locationOnlyMode()) === 'allow');
    }

    /** Ang setting ng site para sa location_only: allow (default) o fix. */
    public static function locationOnlyMode(): string
    {
        try {
            $v = strtolower(trim((string) AppSetting::get(self::SETTING_LOCATION_ONLY, 'allow')));
        } catch (Throwable) {
            return 'allow';
        }

        return in_array($v, self::LOCATION_ONLY_MODES, true) ? $v : 'allow';
    }

    public static function classify(?string $address, ?string $barangay = '', ?string $city = '', ?string $province = ''): string
    {
        $raw = trim((string) $address);
        if ($raw === '') return 'empty';
        $text = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw));
        $label = $part = false;
        // Ang label sa unahan (paulit-ulit: "Address: Address Line 1:") ay tinatanggal; ang natira ang hinuhusgahan.
        while ($text !== '' && preg_match(self::LABEL_PREFIX, $text, $m) && $m[0] !== '') {
            $label = true;
            // Ang label ng bahagi ng address (Purok, Sitio, Street, House No.) na may kasunod ay ang bahaging iyon: "Purok: 3" = "Purok 3".
            $part = $part || preg_match('/^(?:street|purok|sitio|house)\b/u', $m[0]) === 1;
            $text = trim(mb_substr($text, mb_strlen($m[0])));
        }
        if ($text === '' || AddressLandmark::isPlaceholderAddress($text)) {
            if ($label) return 'label';
            return self::flat($text) === '' ? 'punctuation' : 'filler';
        }
        if ($part && self::flat($text) !== '') return 'real';

        $flat = ' ' . self::flat($text) . ' ';
        if (trim($flat) === '') return $label ? 'label' : 'punctuation';
        // "Address Line 1" sa gitna ay label: ang "1" nito ay hindi numero ng bahay.
        $flat = preg_replace('/ addr(?:ess)?(?: line)? (?:1|one) /u', ' ', $flat) ?? $flat;
        $location = false;
        foreach (self::places((string) $barangay, (string) $city, (string) $province) as $place) {
            // Inuulit: ang magkatabing "b b" ay iisang espasyo ang pagitan.
            do {
                $before = $flat;
                $flat = str_replace(' ' . $place . ' ', ' ', $flat);
                if ($flat !== $before) $location = true;
            } while ($flat !== $before);
        }
        $digit = $fragment = $filler = false;
        foreach (preg_split('/\s+/u', trim($flat), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (preg_match('/\d/u', $word)) { $digit = true; continue; }
            if (in_array($word, self::ADDRESS_WORDS, true)) return 'real';
            if (in_array($word, self::PLACE_WORDS, true)) { $location = true; continue; }
            if (in_array($word, self::FILLERS, true)) { $filler = true; continue; }
            if (mb_strlen($word) >= 3) return 'real';
            $fragment = true;
        }

        return match (true) {
            $label && ($digit || $location) => 'label_plus_location',
            $label => 'label',
            $digit => 'real',
            $fragment => 'fragment',
            $filler => 'filler',
            $location => 'location_only',
            default => 'punctuation',
        };
    }

    /**
     * Ang anyo ng ADDRESS para sa bilang sa server (walang text ng customer): B/C/P = barangay/city/province ng row, L = label,
     * 9 = numero, g = Brgy/City/Province, s = 1–2 letra, w = salitang 3+ letra; ang bantas ay nananatili
     * ("address line 1: 9, B" → "L 9, B").
     */
    public static function shape(?string $address, ?string $barangay = '', ?string $city = '', ?string $province = ''): string
    {
        $text = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $address) ?? ''));
        $out = '';
        while ($text !== '' && preg_match(self::LABEL_PREFIX, $text, $m) && $m[0] !== '') {
            $out .= 'L ';
            $text = trim(mb_substr($text, mb_strlen($m[0])));
        }
        // Ang marka ng lugar ay private-use character habang pinapalitan ang mga salita, saka B/C/P.
        $marks = [];
        foreach (["\u{E000}" => $barangay, "\u{E001}" => $city, "\u{E002}" => $province] as $mark => $name) {
            foreach (self::places((string) $name) as $place) $marks[$place] = $mark;
        }
        uksort($marks, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        $text = str_replace('ñ', 'n', $text);
        foreach ($marks as $place => $mark) {
            $re = '/(?<![\p{L}\p{N}])' . str_replace(' ', '[^\p{L}\p{N}]+', preg_quote((string) $place, '/')) . '(?![\p{L}\p{N}])/u';
            $text = preg_replace($re, $mark, $text) ?? $text;
        }
        $text = preg_replace_callback('/[\p{L}\p{N}]+/u', function ($w) {
            $w = $w[0];
            if (preg_match('/\d/u', $w)) return '9';
            if (in_array($w, self::PLACE_WORDS, true)) return 'g';

            return mb_strlen($w) >= 3 ? 'w' : 's';
        }, $text) ?? $text;
        $text = str_replace(["\u{E000}", "\u{E001}", "\u{E002}"], ['B', 'C', 'P'], $text);

        return mb_substr(trim($out . $text), 0, 60);
    }

    /** Lowercase, ñ = n, ang bawat hindi letra o numero (bantas, simbolo, emoji) ay espasyo. */
    private static function flat(string $s): string
    {
        $s = mb_strtolower($s);
        $s = str_replace('ñ', 'n', $s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /**
     * Ang barangay, city at province ng row bilang mga phrase na tatanggalin, pinakamahaba muna: ang buo ("lahug pob",
     * "quezon city", "metro manila") at ang anyo na walang "city", "city of", "(pob.)" o "province" ("lahug", "quezon").
     * @return array<int, string>
     */
    private static function places(string ...$names): array
    {
        $out = [];
        foreach ($names as $name) {
            $flat = self::flat($name);
            if ($flat === '') continue;
            $out[] = $flat;
            $short = preg_replace('/^(?:city of|municipality of|province of|brgy|barangay|bgy) /u', '', $flat) ?? $flat;
            $short = preg_replace('/ (?:city|pob|poblacion|province)$/u', '', $short) ?? $short;
            if ($short !== '' && $short !== $flat) $out[] = $short;
        }
        usort($out, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return array_values(array_unique($out));
    }
}

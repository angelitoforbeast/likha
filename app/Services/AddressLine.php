<?php

namespace App\Services;

use App\Models\AppSetting;
use Throwable;

/**
 * Ang iisang panuntunan ng ADDRESS (spec 312, amendments 1–4): tunay na address line lang ang may PROCEED. Code lang
 * (keyword, prefix, label, bantas, piraso, lugar), walang AI.
 *
 * classify() (pure) ang uri ng ADDRESS, kasama ang sariling barangay, city at province ng row:
 *  - empty                blangko
 *  - label                label ng field lang, o label + filler/bantas ("Address:", "address line 1: -", "Street")
 *  - filler               filler lang, may lugar man ("n/a", "wala", "none", "[n/a]", "same", "B, wala", "B na B",
 *                         "not found inc details", "no address line 1 or landmark provided")
 *  - punctuation          bantas, simbolo o emoji lang ("-", "?", "*", "#", "😊")
 *  - fragment             1–2 letrang piraso, may lugar man ("s B", "B-s", "s&s")
 *  - label_plus_location  label + numero o lugar lang ("address line 1: 9, B", "Address: B")
 *  - location_only        ang barangay/city/province lang ng row, may "Brgy"/"City" man ("B", "B C", "Brgy B", "C, P")
 *  - real                 ang hindi tumama sa alinman sa itaas: may numero, salitang pang-address (purok, sitio, zone,
 *                         blk, lot, near, St kasama ng pangalan…) o salitang 3+ letra na hindi filler at hindi lugar ng
 *                         row ("9", "Purok 3", "Rizal St", "Mabini")
 * Ang label sa unahan na may kasunod na tunay na text ay tinatanggal at ang natira ang hinuhusgahan ("address line 1:
 * Rizal St", "no address line, near chapel" = real).
 *
 * Ang mga listahan ng junk (label, filler, bantas, prefix) ay data: SETTING_JUNK sa app_settings (JSON, bawat key ay
 * pumapalit sa DEFAULT_JUNK), at DEFAULT_JUNK kapag wala. isReal(): real; location_only kapag "allow" ang setting
 * ng site (SETTING_LOCATION_ONLY, default "fix" = hindi address). Ang iba ay laging hindi address: kukunin sa chat, kung
 * wala ay walang PROCEED (R7 → Astra).
 */
final class AddressLine
{
    /** app_settings: ang ADDRESS na lugar lang ng row — fix (default: hindi address) o allow (gaya ng dati). */
    public const SETTING_LOCATION_ONLY = 'address_location_only';
    public const LOCATION_ONLY_MODES = ['allow', 'fix'];
    public const LOCATION_ONLY_DEFAULT = 'fix';
    /** app_settings: JSON na {"label": [...], "filler": [...], "punctuation": [...], "prefix": [...]}; ang wala ay DEFAULT_JUNK. */
    public const SETTING_JUNK = 'address_junk_values';

    public const CLASSES = ['empty', 'label', 'filler', 'punctuation', 'fragment', 'label_plus_location', 'location_only', 'real'];

    /**
     * Ang mga value na nakita sa live na data mula nang magsimula ang auto-encode (normalised: lowercase, isang espasyo).
     * label/filler/punctuation: buong value; prefix: ang value na nagsisimula rito (filler).
     */
    public const DEFAULT_JUNK = [
        'label' => ['address:', 'address line 1:', 'landmark:', 'address: landmark', 'house number, purok/sitio, landmark',
            'house number: purok/sitio: address: landmark:', 'house number', 'landmark'],
        'filler' => ['n/a', '[n/a]', 'na', 'none', 'wala', 'wala po', '(wala po)', 'not provided', '[not provided]', '(not provided)', '[missing]',
            '[kulang]', '[please provide]', 'hindi pa ibinigay', '[hindi pa ibinigay]', '[hindi ibinigay]', '[walang ibinigay]', '[walang nakalagay]',
            '(walang nakalagay)', '[walang na-mention]', '[walang namention]', '(walang namention)', 'wala pong namention', '(wala pong namention)',
            'wala pong nabanggit', '(walang nabanggit)', '[walang nabanggit]', 'not found inc details', 'cannot proceed'],
        'punctuation' => ['-', '---', '.', '?', '*', '#'],
        'prefix' => ['not found ', 'no address line', 'no address provided', 'no address line 1'],
    ];

    /** Mga salitang pang-address na sapat na ang isa ("Purok Lahug" sa Lahug, "near" + anuman). */
    private const ADDRESS_WORDS = [
        'purok', 'prk', 'sitio', 'zone', 'blk', 'block', 'lot', 'phase', 'street', 'road', 'avenue', 'ave', 'village', 'vill',
        'subd', 'subdivision', 'compound', 'cmpd', 'near', 'tapat', 'likod', 'harap', 'beside', 'malapit', 'katabi', 'tabi',
        'landmark', 'building', 'bldg', 'unit', 'apartment', 'apt', 'highway', 'hwy', 'drive', 'extension', 'ext',
    ];

    /** Mga 2-letrang daglat ng kalye: tunay kasama ng pangalan ("Rizal St"), piraso kapag mag-isa o lugar lang ang kasama. */
    private const ADDRESS_ABBR = ['st', 'rd', 'dr', 'ph'];

    /** Label ng field at filler: hindi address kahit 3+ letra. */
    private const FILLERS = [
        'address', 'addr', 'line', 'house', 'number', 'num', 'no', 'na', 'none', 'wala', 'walang', 'wla', 'null', 'nil', 'nan',
        'test', 'testing', 'same', 'ok', 'okay', 'oks', 'yes', 'unknown', 'not', 'provided', 'given', 'mentioned', 'specified',
        'available', 'missing', 'nabanggit', 'namention', 'mention', 'po', 'pong', 'lang', 'please', 'pls', 'provide', 'thanks',
        'thank', 'you', 'salamat', 'here', 'dito', 'there', 'doon', 'sa', 'ng', 'the', 'and', 'at', 'n', 'a', 'kulang', 'hindi',
        'pa', 'ibinigay', 'binigay', 'ibigay', 'nakalagay', 'found', 'inc', 'details', 'cannot', 'proceed',
    ];

    /** Pangkalahatang salita ng lugar: bahagi ng lugar ng row ("Brgy B", "City of C"). */
    private const PLACE_WORDS = ['brgy', 'bgy', 'barangay', 'city', 'municipality', 'mun', 'province', 'prov', 'pob', 'poblacion', 'town', 'of'];

    /** Label sa unahan: ang label ng field na may ":" / "-" / "=" / "," / dulo, o ang tala ng AI na "no address line,". */
    private const LABEL_PREFIX = '/^(?:(?:no|none|walang?)\s+(?:complete\s+|full\s+)?addr(?:ess)?(?:\s+line)?(?:\s*(?:1|one))?(?:\s+(?:provided|found|given))?\s*(?:[:\-=,;]|$)'
        . '|(?:(?:complete|full|exact|home|delivery|shipping)\s+)?(?:addr(?:ess)?(?:\s+line)?(?:\s*(?:1|one))?|street(?:\s+name)?|purok(?:\s*\/\s*sitio)?|sitio|house(?:\s*\/\s*lot)?(?:\s*(?:number|num|no|#))?|landmark)\.?\s*(?:[:\-=,;]|$))\s*/u';

    /**
     * Tunay na address line ba (real; location_only kapag "allow"). $locationOnly / $junk: ang setting na nabasa na (para sa
     * maraming row); null = basahin sa app_settings.
     */
    public static function isReal(?string $address, ?string $barangay = '', ?string $city = '', ?string $province = '', ?string $locationOnly = null, ?array $junk = null): bool
    {
        $class = self::classify($address, $barangay, $city, $province, $junk ?? self::junk());

        return $class === 'real' || ($class === 'location_only' && ($locationOnly ?? self::locationOnlyMode()) === 'allow');
    }

    /** Ang setting ng site para sa location_only: fix (default) o allow. */
    public static function locationOnlyMode(): string
    {
        try {
            $v = strtolower(trim((string) AppSetting::get(self::SETTING_LOCATION_ONLY, self::LOCATION_ONLY_DEFAULT)));
        } catch (Throwable) {
            return self::LOCATION_ONLY_DEFAULT;
        }

        return in_array($v, self::LOCATION_ONLY_MODES, true) ? $v : self::LOCATION_ONLY_DEFAULT;
    }

    /**
     * Ang mga listahan ng junk ng site: ang JSON ng SETTING_JUNK (bawat key na listahan ay pumapalit sa default nito), o
     * DEFAULT_JUNK kapag wala, sira o hindi mabasa.
     * @return array{label: array<int, string>, filler: array<int, string>, punctuation: array<int, string>, prefix: array<int, string>}
     */
    public static function junk(): array
    {
        $out = self::DEFAULT_JUNK;
        try {
            $raw = AppSetting::get(self::SETTING_JUNK);
        } catch (Throwable) {
            return $out;
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) return $out;
        foreach (array_keys($out) as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $out[$key] = array_values(array_filter(array_map(fn ($v) => self::norm((string) $v, $key === 'prefix'), $data[$key]), fn ($v) => $v !== ''));
            }
        }

        return $out;
    }

    /** @param array<string, array<int, string>>|null $junk ang listahan ng junk; null = DEFAULT_JUNK (pure) */
    public static function classify(?string $address, ?string $barangay = '', ?string $city = '', ?string $province = '', ?array $junk = null): string
    {
        $raw = trim((string) $address);
        if ($raw === '') return 'empty';
        $junk ??= self::DEFAULT_JUNK;
        $n = self::norm($raw);
        foreach ([$n, rtrim($n, '. ')] as $v) {
            foreach (['label', 'filler', 'punctuation'] as $class) {
                if (in_array($v, (array) ($junk[$class] ?? []), true)) return $class;
            }
        }
        $text = $n;
        $label = $part = false;
        // Ang label sa unahan (paulit-ulit: "Address: Address Line 1:") ay tinatanggal; ang natira ang hinuhusgahan.
        while ($text !== '' && preg_match(self::LABEL_PREFIX, $text, $m) && $m[0] !== '') {
            $label = true;
            // Ang label ng bahagi ng address (Purok, Sitio, Street, House No.) na may kasunod ay ang bahaging iyon: "Purok: 3" = "Purok 3".
            $part = $part || preg_match('/^(?:street|purok|sitio|house)\b/u', $m[0]) === 1;
            $text = trim(mb_substr($text, mb_strlen($m[0])));
        }
        // Ang tala na nagsisimula sa prefix ng listahan ("not found …", "no address line 1 or landmark provided") ay filler,
        // maliban kung label lang iyon na may kasunod na text (natanggal na sa itaas: "no address line, near chapel").
        if (!$label) {
            foreach ((array) ($junk['prefix'] ?? []) as $prefix) {
                if ($prefix !== '' && str_starts_with($n, $prefix)) return 'filler';
            }
        }
        if ($text === '' || AddressLandmark::isPlaceholderAddress($text)) {
            if ($label) return 'label';
            return self::flat($text) === '' ? 'punctuation' : 'filler';
        }
        if ($part && self::flat($text) !== '') return 'real';
        $bracketed = preg_match('/^[\[\(].*[\]\)]$/su', $text) === 1;

        $flat = ' ' . self::flat($text) . ' ';
        if (trim($flat) === '') return $label ? 'label' : 'punctuation';
        // "Address Line 1" sa gitna ay label: ang "1" nito ay hindi numero ng bahay.
        $flat = preg_replace('/ addr(?:ess)?(?: line)? (?:1|one) /u', ' ', $flat) ?? $flat;
        [$flat, $location] = self::withoutPlaces($flat, (string) $barangay, (string) $city, (string) $province);
        $digit = $fragment = $filler = $abbr = $word = false;
        foreach (preg_split('/\s+/u', trim($flat), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (preg_match('/\d/u', $w)) { $digit = true; continue; }
            if (in_array($w, self::ADDRESS_WORDS, true)) return 'real';
            if (in_array($w, self::PLACE_WORDS, true)) { $location = true; continue; }
            if (in_array($w, self::FILLERS, true)) { $filler = true; continue; }
            if (in_array($w, self::ADDRESS_ABBR, true)) { $abbr = true; continue; }
            if (mb_strlen($w) >= 3) { $word = true; continue; }
            $fragment = true;
        }
        if ($word) {
            // Ang tala sa ( ) o [ ] na walang numero o salitang pang-address ay filler ("[kulang na detalye]").
            return $bracketed && !$digit && !$abbr ? 'filler' : 'real';
        }

        return match (true) {
            $label && ($digit || $location) => 'label_plus_location',
            $label => 'label',
            $digit => 'real',
            $fragment || $abbr => 'fragment',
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

    /** Lowercase at isang espasyo; ang prefix ay nananatili ang espasyo sa dulo ("not found "). */
    private static function norm(string $s, bool $prefix = false): string
    {
        $v = mb_strtolower(preg_replace('/\s+/u', ' ', $s) ?? $s);

        return $prefix ? ltrim($v) : trim($v);
    }

    /**
     * Ang $flat (may espasyo sa magkabilang dulo) na walang barangay, city at province ng row, at kung may natanggal.
     * @return array{0: string, 1: bool}
     */
    private static function withoutPlaces(string $flat, string $barangay, string $city, string $province): array
    {
        $location = false;
        foreach (self::places($barangay, $city, $province) as $place) {
            // Inuulit: ang magkatabing "b b" ay iisang espasyo ang pagitan.
            do {
                $before = $flat;
                $flat = str_replace(' ' . $place . ' ', ' ', $flat);
                if ($flat !== $before) $location = true;
            } while ($flat !== $before);
        }

        return [$flat, $location];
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

<?php

namespace App\Services\OrderEncode;

use App\Services\AddressLandmark;

/**
 * Ang address ng order form sa extracted details (spec 311). Tatlong anyo:
 * - parts: may linyang "House Number:" o "Purok/Sitio:" (gaya ng block ni Astra). Ang ADDRESS ay binubuo dito sa code mula
 *   sa House Number, Purok/Sitio at Address, gaya ng Astra (AddressLandmark::compose), dahil tinatanggal ng AI ang purok.
 * - one_line: "Address:" lang (ang lumang form): ang AI pa rin ang kumukuha ng address line, gaya ng dati.
 * - none: walang address sa form: ang AI, gaya ng dati.
 * Ang placeholder (N/A, "-", "(Wala pong na-mention)"…) ay walang laman. Ang barangay, city at province ng form ay
 * tinatanggal sa dulo ng bawat bahagi, dahil hiwalay na column ang mga iyon.
 */
final class FormAddress
{
    private const LABELS = [
        'house_number' => '(house\s*(number|num|no\.?|#)|house\s*\/\s*lot(\s*(number|no\.?))?)',
        'purok_sitio' => '(purok\s*\/\s*sitio|purok\s+or\s+sitio|purok|sitio)',
        'address' => '((complete|full)\s+)?address(\s+line\s*1)?',
        'brgy' => '(brgy\.?|barangay)',
        'city' => '(city\s*\/\s*municipality|city|municipality)',
        'province' => 'province',
    ];

    /** Mga salitang hindi pangalan ng purok o sitio ("Purok No. 5", "Sitio St."). */
    private const NOT_A_NAME = '(?!(?:no|num|number|st|street|blk|block|lot|zone|sitio|purok|prk|pk)\b)';

    /** Ang salitang purok/sitio/zone lang, walang numero o pangalan ("Sitio", "Purok No."). */
    private const KEYWORD_ONLY = '/^(purok|prk|pk|sitio|so|zone)\.?(\s*(no\.?|#))?$/iu';

    /**
     * Ang simula ng purok/sitio/zone sa text (spec 313): Purok/Prk/Pk, Sitio, "So." (may tuldok lang, para hindi ang "so" ng
     * usapan), Zone, at ang "P" na may numero ("P5", "P-5"; sa form lang, dahil sa chat ay presyo ang "P500").
     */
    private const PUROK_KEY = '/(?<![\p{L}\p{N}])(?:(purok|prk|pk)\.?|(sitio)|(so)\.|(zone)|(p)(?=-?\d{1,2}(?![\p{L}\p{N}])))/iu';

    /** Ang mga salitang tumatapos sa pangalan ng purok/sitio, o hindi ito pangalan ("purok 3 lang po kami", "Purok: wala"). */
    private const NAME_STOP = ['po', 'pong', 'poh', 'lang', 'lng', 'kami', 'kmi', 'namin', 'amin', 'natin', 'tayo', 'ako', 'ko', 'mo', 'sa', 'ng', 'na',
        'nga', 'at', 'ay', 'and', 'the', 'or', 'of', 'near', 'malapit', 'tapat', 'likod', 'katabi', 'beside', 'harap', 'tabi', 'brgy', 'bgy', 'barangay',
        'city', 'municipality', 'province', 'street', 'st', 'road', 'rd', 'blk', 'block', 'lot', 'zone', 'purok', 'prk', 'pk', 'sitio', 'phase', 'no',
        'num', 'number', 'wala', 'walang', 'wla', 'none', 'na', 'yung', 'ang', 'kasi', 'dito', 'diyan', 'dyan', 'doon', 'dun', 'pala', 'din', 'rin', 'ba',
        'house', 'address', 'landmark', 'is', 'unknown', 'null', 'not', 'provided', 'nabanggit', 'namention', 'tbd', 'tba', 'same', 'ok', 'okay'];

    /** Ang mga salita ng landmark sa chat (spec 313, PK-4), at ang kasunod ay ang lugar. */
    private const LANDMARK_KEY = '/(?<![\p{L}\p{N}])(?:near|malapit\s+sa|tapat\s+ng|likod\s+ng|katabi\s+ng|beside|in\s+front\s+of)\s+([^,.;!?\r\n]+)/iu';

    /** Hindi lugar kapag ito lang ang sinabi pagkatapos ng salita ng landmark ("malapit sa amin", "near here"). */
    private const NOT_A_PLACE = ['amin', 'atin', 'inyo', 'kanila', 'bahay', 'bahay namin', 'here', 'there', 'us', 'me', 'you', 'it', 'dito', 'diyan', 'doon',
        'dun', 'jan', 'lang', 'po', 'kami', 'location', 'lugar', 'address', 'area', 'pasko', 'christmas', 'bagong taon', 'new year', 'sahod',
        'payday', 'katapusan', 'kinsenas', 'birthday', 'future', 'akin', 'kanya', 'inyo po', 'amin po'];

    /** Ang tumatapos sa lugar ng landmark sa chat ("tapat ng Mercury Drug po", "malapit sa school lang"). */
    private const PLACE_STOP = ['po', 'pong', 'poh', 'lang', 'lng', 'kami', 'kmi', 'namin', 'tayo', 'kayo', 'please', 'pls', 'thanks', 'thank', 'salamat',
        'and', 'tapos', 'then', 'kasi', 'din', 'rin', 'ba', 'naman', 'yan', 'yun', 'ito'];

    /**
     * Ang huling linya ng bawat label (gaya ng Parse), hilaw, at ang anyo ng form.
     * @return array{shape: string, house_number: string, purok_sitio: string, address: string, brgy: string, city: string, province: string}
     */
    public static function read(string $cxd): array
    {
        $form = array_fill_keys(array_keys(self::LABELS), '');
        $seen = [];
        foreach (preg_split('/\r\n|\n|\r/', $cxd) as $line) {
            $line = Text::jsTrim($line);
            foreach (self::LABELS as $key => $re) {
                if (preg_match('/^-?\s*' . $re . '\s*:(.*)$/iu', $line, $m)) {
                    $form[$key] = Text::jsTrim(end($m));
                    $seen[$key] = true;
                    break;
                }
            }
        }
        $shape = isset($seen['house_number']) || isset($seen['purok_sitio']) ? 'parts' : (isset($seen['address']) ? 'one_line' : 'none');

        return ['shape' => $shape] + $form + ['lines' => array_keys($seen)];
    }

    /**
     * Ang mga tunay na bahagi ng address (walang placeholder, walang barangay/city/province sa dulo, walang ulit na purok).
     * @return array<int, string>
     */
    public static function parts(array $form): array
    {
        return array_values(self::explain($form)['parts']);
    }

    /**
     * Ang mga bahagi ng form at kung bakit natanggal ang iba (spec 313, walang text ng customer): read = ang mga linyang
     * nabasa, dropped = bahagi => placeholder / place (lugar lang ng row) / duplicate (nasa ibang bahagi na), trimmed = ang
     * bahaging tinanggalan ng lugar sa dulo.
     * @return array{parts: array<string, string>, read: array<int, string>, dropped: array<string, string>, trimmed: array<int, string>}
     */
    public static function explain(array $form): array
    {
        $places = self::places($form);
        $parts = $dropped = [];
        $trimmed = [];
        foreach (['house_number', 'purok_sitio', 'address'] as $key) {
            $raw = Text::jsTrim(Text::collapse((string) ($form[$key] ?? '')));
            if ($raw === '') {
                if (in_array($key, $form['lines'] ?? [], true)) $dropped[$key] = 'placeholder';
                continue;
            }
            if (AddressLandmark::isPlaceholderAddress($raw)) { $dropped[$key] = 'placeholder'; continue; }
            $v = self::value($raw, $places);
            if ($v === '') { $dropped[$key] = 'place'; continue; }
            if ($v !== $raw) $trimmed[] = $key;
            $parts[$key] = $v;
        }
        // Ang purok na nasa ibang bahagi na ("Prk. 5, Rizal St" at "Purok 5") ay isang beses lang.
        if (isset($parts['purok_sitio'])) {
            $others = implode(', ', array_diff_key($parts, ['purok_sitio' => 1]));
            if ($others !== '' && self::hasPurok($others, $parts['purok_sitio'])) {
                unset($parts['purok_sitio']);
                $dropped['purok_sitio'] = 'duplicate';
            }
        }

        return ['parts' => $parts, 'read' => array_values(array_intersect(['house_number', 'purok_sitio', 'address', 'brgy', 'city', 'province'], $form['lines'] ?? [])),
            'dropped' => $dropped, 'trimmed' => $trimmed];
    }

    /** Ang ADDRESS mula sa mga bahagi ng form at ang landmark (ang paraan ni Astra); '' kapag walang tunay na bahagi. */
    public static function compose(array $form, ?string $landmark = null): string
    {
        return self::composeExplained($form, $landmark)['address'];
    }

    /**
     * Ang compose na may talaan para sa step log (spec 313): result = added / kept / none / no_room ng landmark, at ang
     * dropped ng explain() kasama ang tinanggal ng AddressLandmark (duplicate, inside_landmark, cap) at landmark => no_room.
     * @return array{address: string, result: string, read: array<int, string>, dropped: array<string, string>, trimmed: array<int, string>}
     */
    public static function composeExplained(array $form, ?string $landmark = null): array
    {
        $e = self::explain($form);
        $out = ['address' => '', 'result' => 'none', 'read' => $e['read'], 'dropped' => $e['dropped'], 'trimmed' => $e['trimmed']];
        if ($e['parts'] === []) return $out;
        $keys = array_keys($e['parts']);
        $r = AddressLandmark::composeResult(array_values($e['parts']), $landmark);
        foreach ($r['dropped'] as $i => $why) $out['dropped'][$keys[$i]] = $why;
        if ($r['result'] === 'no_room') $out['dropped']['landmark'] = 'no_room';

        return ['address' => $r['address'], 'result' => $r['result']] + $out;
    }

    /** Ang tunay na Purok/Sitio ng form, o '' kapag wala o placeholder. */
    public static function purok(array $form): string
    {
        return self::value((string) ($form['purok_sitio'] ?? ''), self::places($form));
    }

    /**
     * Ang address line ng AI na may purok ng form: idinudugtong sa unahan kapag wala pa ito sa line.
     * @return array{address: string, result: string} result: added, kept (nasa line na), none (walang purok o walang line)
     */
    public static function keepPurok(string $line, string $purok): array
    {
        $line = Text::jsTrim($line);
        // Ang label lang ("Sitio:", "Purok -", "Sitio: NA") ay hindi purok (spec 313, ayos pagkatapos ng release).
        if (!self::isPurokValue($purok) || $line === '') return ['address' => $line, 'result' => 'none'];
        if (self::hasPurok($line, $purok)) return ['address' => $line, 'result' => 'kept'];

        return ['address' => AddressLandmark::compose([$purok, rtrim($line, ' ,')], null), 'result' => 'added'];
    }

    /**
     * Tunay na purok ba ang value (spec 313, ayos pagkatapos ng release): hindi placeholder, at kapag nagsisimula sa salitang
     * purok/sitio/zone ay may numero o pangalan pagkatapos nito. Ang label lang ("Sitio:", "Purok/Sitio:", "Purok No.:",
     * "Purok -", "Sitio: NA") ay hindi.
     */
    public static function isPurokValue(string $value): bool
    {
        $v = Text::jsTrim(Text::collapse($value));
        if ($v === '' || AddressLandmark::isPlaceholderAddress($v)) return false;
        if (!preg_match('/^\W*(?:purok|prk|pk|sitio|so|zone|p)\.?(?:\s*\/\s*(?:purok|sitio|zone))*\s*(?:(?:no|num|number)\.?|#)?\s*[:\-=]?\s*(.*)$/iu', $v, $m)) return true;
        $rest = Text::jsTrim($m[1]);

        return $rest !== '' && preg_match('/[\p{L}\p{N}]/u', $rest) === 1 && !AddressLandmark::isPlaceholderAddress($rest);
    }

    /**
     * Ang purok/sitio/zone ng customer para sa address line (spec 313, PK-1), mula sa unang pinagmulang mayroon:
     * - form_purok: ang tunay na Purok/Sitio ng form (spec 311);
     * - details: ang ibang linya ng extracted details (hindi Name, Phone, Brgy, City, Province, Landmark), kasama ang
     *   one-line na "Address:", ang naunang "Purok/Sitio:" at ang linyang walang label;
     * - chat: ang sariling mga mensahe ng customer.
     * Hindi kinukuha ang placeholder ("Purok: wala"), ang lugar ng row ("Zone 1" sa barangay Zone 1), ang purok pagkatapos
     * ng salita ng landmark ("malapit sa Purok 5 chapel": ibang purok iyon), at ang dalawang magkaibang purok (o sitio, o
     * zone) sa iisang pinagmulan (conflict). dropped: dahilan => ilan, walang text ng customer.
     * @param array<int, string> $rowPlaces ang barangay, city at province ng row (J&T)
     * @return array{purok: array<int, string>, source: string, dropped: array<string, int>}
     */
    public static function findPurok(array $form, string $cxd, string $chat, array $rowPlaces = []): array
    {
        $own = self::purok($form);
        if ($own !== '' && self::isPurokValue($own)) return ['purok' => [$own], 'source' => 'form_purok', 'dropped' => []];
        $places = self::rowPlaces($form, $rowPlaces);
        // Ang mga linya ng form na may kilalang label (House Number, Purok/Sitio, Address) ay ang value lang ang binabasa, hindi
        // ang label (ang "Sitio" ng "Purok/Sitio:" ay hindi purok); ang huling Purok/Sitio ay ang sariling value ng form, na
        // tinanggal na ng explain() (lugar o placeholder), kaya hindi na binabasa (spec 313, ayos pagkatapos ng release).
        $lines = preg_split('/\r\n|\n|\r/', $cxd);
        $label = fn (string $key) => '/^-?\s*' . self::LABELS[$key] . '\s*:(.*)$/iu';
        $lastPurok = null;
        foreach ($lines as $i => $line) if (preg_match($label('purok_sitio'), Text::jsTrim($line))) $lastPurok = $i;
        $details = [];
        foreach ($lines as $i => $line) {
            $line = Text::jsTrim($line);
            if (preg_match('/^-?\s*(name|phone(\s*number)?|brgy\.?|barangay|city(\s*\/\s*municipality)?|municipality|province|landmark)\s*:/iu', $line)) continue;
            if ($i === $lastPurok) continue;
            foreach (['house_number', 'purok_sitio', 'address'] as $key) {
                if (preg_match($label($key), $line, $m)) { $line = Text::jsTrim(end($m)); break; }
            }
            $details[] = $line;
        }
        $dropped = [];
        foreach (['details' => [implode("\n", $details), true], 'chat' => [$chat, false]] as $source => [$text, $isForm]) {
            $r = self::puroksIn($text, $isForm, $places);
            foreach ($r['dropped'] as $why => $n) $dropped[$why] = ($dropped[$why] ?? 0) + $n;
            if ($r['purok'] !== [] || isset($r['dropped']['conflict'])) return ['purok' => $r['purok'], 'source' => $source, 'dropped' => $dropped];
        }

        return ['purok' => [], 'source' => '', 'dropped' => $dropped];
    }

    /**
     * Ang iisang landmark na sinabi ng customer sa chat (spec 313, PK-4): near / malapit sa / tapat ng / likod ng / katabi ng
     * / beside / in front of + ang lugar. Walang landmark kapag wala, kapag walang lugar ("malapit lang po", "malapit sa
     * amin"), kapag lugar ng row ("malapit sa Bungad"), o kapag dalawa o higit pang magkaibang lugar (conflict): mas mabuting
     * walang landmark kaysa maling landmark. dropped: ang dahilan kapag may nakita pero hindi kinuha.
     * @param array<int, string> $rowPlaces
     * @return array{landmark: string, dropped: ?string}
     */
    public static function chatLandmark(array $form, string $chat, array $rowPlaces = []): array
    {
        $places = self::rowPlaces($form, $rowPlaces);
        $found = [];
        $why = null;
        preg_match_all(self::LANDMARK_KEY, $chat, $m);
        foreach ($m[1] as $raw) {
            $words = preg_split('/\s+/u', Text::jsTrim($raw)) ?: [];
            // Ang "po", "the", "yung", "may"… sa unahan ay hindi bahagi ng lugar.
            while ($words !== [] && in_array(Text::lower($words[0]), ['po', 'lang', 'lng', 'the', 'ang', 'yung', 'may', 'mga', 'sa', 'ng'], true)) array_shift($words);
            $place = [];
            foreach ($words as $w) {
                if (in_array(Text::lower(trim($w, "'\"")), self::PLACE_STOP, true)) break;
                $place[] = $w;
            }
            $place = Text::jsTrim(implode(' ', $place));
            $flat = self::flat($place);
            if ($flat === '' || !preg_match('/\p{L}{3}/u', $flat) || in_array($flat, self::NOT_A_PLACE, true) || AddressLandmark::clean($place) === '') {
                $why ??= 'no_place';
                continue;
            }
            // Mahabang sugnay: hindi malinaw kung saan nagtatapos ang lugar.
            if (count(explode(' ', $flat)) > 6) { $why ??= 'too_long'; continue; }
            if (self::isPlace($flat, $places)) { $why = 'place'; continue; }
            $found[$flat] ??= $place;
        }
        if (count($found) > 1) return ['landmark' => '', 'dropped' => 'conflict'];

        return $found === [] ? ['landmark' => '', 'dropped' => $why] : ['landmark' => reset($found), 'dropped' => null];
    }

    /**
     * Ang mga purok/sitio/zone sa text, isa kada uri; ang dalawang magkaiba sa iisang uri ay conflict (walang kinukuha sa
     * uring iyon). $isForm: ang "So." at ang "P5" ay sa form lang binabasa.
     * @return array{purok: array<int, string>, dropped: array<string, int>}
     */
    private static function puroksIn(string $text, bool $isForm, array $places): array
    {
        $byKind = [];
        $dropped = [];
        if (!preg_match_all(self::PUROK_KEY, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return ['purok' => [], 'dropped' => []];
        foreach ($m as $hit) {
            [$key, $at] = $hit[0];
            $kind = ($hit[2][0] ?? '') !== '' || ($hit[3][0] ?? '') !== '' ? 'sitio' : (($hit[4][0] ?? '') !== '' ? 'zone' : 'purok');
            $isP = ($hit[5][0] ?? '') !== '';
            if (!$isForm && ($isP || ($hit[3][0] ?? '') !== '')) continue;
            $rest = substr($text, $at + strlen($key));
            // "Purok No. 5", "Purok #5", "Purok: 5", "P-5"
            // Sa iisang linya lang: ang "Purok" sa dulo ng isang linya ay hindi purok ng kasunod na linya.
            $lead = preg_match('/^[ \t]*(?:(?:no|num|number)\.?[ \t]*|#[ \t]*)?[:\-]?[ \t]*/iu', $rest, $lm) ? $lm[0] : '';
            $after = substr($rest, strlen($lead));
            $id = '';
            if (preg_match('/^(\d{1,3}[a-z]?|[ivx]{1,5})(?![\p{L}\p{N}])/iu', $after, $nm)) {
                $id = $nm[1];
            } elseif (!$isP && $kind !== 'zone' && ($isForm || !preg_match('/^(prk|pk)/i', $key)) && preg_match('/^[\p{L}][\p{L}\'\-]*(?:[ \t]+[\p{L}][\p{L}\'\-]*){0,2}/u', $after, $nm)) {
                $name = [];
                foreach (preg_split('/[ \t]+/u', $nm[0]) as $w) {
                    if (in_array(Text::lower($w), self::NAME_STOP, true)) break;
                    $name[] = $w;
                }
                $id = implode(' ', $name);
                if (mb_strlen($id) < 2) $id = '';
            }
            if ($id === '') continue; // walang numero o pangalan: placeholder o salita lang ("Purok/Sitio: N/A")
            // Pagkatapos ng salita ng landmark sa iisang sugnay: ibang lugar iyon, hindi ang purok ng customer.
            $clause = preg_split('/[,;.!?\r\n]/u', substr($text, 0, $at)) ?: [''];
            if (preg_match('/(?<![\p{L}])(near|malapit|tapat|likod|katabi|beside|in\s+front|harap|tabi)(?![\p{L}])/iu', (string) end($clause))) {
                $dropped['landmark'] = ($dropped['landmark'] ?? 0) + 1;
                continue;
            }
            // "Purok: 5", "Sitio: San Jose" (label na hindi kilala ng read): ang value ang sa customer, kaya ang lugar o placeholder
            // ay hindi purok, at ang ":" ay hindi isinusulat.
            if (preg_match('/[:=]/', $lead) && (AddressLandmark::isPlaceholderAddress($id) || self::isPlace(self::flat($id), $places))) {
                $dropped['place'] = ($dropped['place'] ?? 0) + 1;
                continue;
            }
            if (AddressLandmark::isPlaceholderAddress($id)) continue;
            $phrase = Text::jsTrim(Text::collapse($key . ' ' . ($isP ? $lead : preg_replace('/[:=\-]/', ' ', $lead)) . $id));
            if ($isP) $phrase = str_replace(' ', '', $phrase);
            $phrase = Text::jsTrim(rtrim(self::stripPlaces($phrase, $places), ' ,;-'));
            if (!self::isPurokValue($phrase) || self::isPlace(self::flat($phrase), $places)) {
                $dropped['place'] = ($dropped['place'] ?? 0) + 1;
                continue;
            }
            $norm = $kind === 'purok' ? (self::purokIds(self::flat($phrase))[0] ?? self::flat($id)) : self::num(self::flat($id));
            $byKind[$kind][$norm] ??= mb_strtoupper(mb_substr($phrase, 0, 1)) . mb_substr($phrase, 1);
        }
        $out = [];
        foreach ($byKind as $list) {
            if (count($list) > 1) { $dropped['conflict'] = ($dropped['conflict'] ?? 0) + 1; continue; }
            $out[] = reset($list);
        }

        return ['purok' => $out, 'dropped' => $dropped];
    }

    /**
     * Ang mga lugar ng form at ng row (J&T: "QUEZON-CITY") para sa stripPlaces at isPlace.
     * @param array<int, string> $rowPlaces
     * @return array{strong: array<int, string>, weak: array<int, string>}
     */
    private static function rowPlaces(array $form, array $rowPlaces): array
    {
        $own = self::places($form);
        $row = self::places(['brgy' => $rowPlaces[0] ?? '', 'city' => $rowPlaces[1] ?? '', 'province' => $rowPlaces[2] ?? '']);
        $out = [];
        foreach (['strong', 'weak'] as $k) {
            $out[$k] = array_values(array_unique([...$own[$k], ...$row[$k]]));
            usort($out[$k], fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        }

        return $out;
    }

    /** Ang flat na text ay ang barangay, city o province mismo ("zone 1" = "zone i"; "brgy"/"city" ay hindi binibilang). */
    private static function isPlace(string $flat, array $places): bool
    {
        $n = fn (string $s) => implode(' ', array_map(fn ($w) => self::num($w), explode(' ', Text::jsTrim(preg_replace('/^(brgy|barangay|city of|municipality of|province of)\s+|\s+(city|province)$/u', '', $s) ?? $s))));
        $f = $n($flat);
        foreach ([...$places['strong'], ...$places['weak']] as $p) {
            if ($f !== '' && $f === $n($p)) return true;
        }

        return false;
    }

    /**
     * Nasa $text na ba ang purok/sitio ng $value. Ang bawat purok at sitio ng value ay hinahanap sa text sa anumang anyo:
     * Purok/Prk/Pk/P + numero ("Purok 5" = "Prk. 5" = "Pk 5" = "P-5" = "P5" = "Purok No. 5" = "Purok 05" = "Purok V"), at ang
     * pangalan bilang buong salita ("Purok Sampaguita" = "Prk. Sampaguita", "Sitio Malipayon" = "So. Malipayon").
     * Kapag walang purok o sitio sa value, ang buong value (lowercase, walang bantas) ang hinahanap bilang buong salita.
     */
    public static function hasPurok(string $text, string $value): bool
    {
        $t = self::flat($text);
        $v = self::flat($value);
        if ($v === '') return true;
        $have = self::purokIds($t);
        $found = false;
        foreach (self::purokIds($v) as $id) {
            $found = true;
            if (!in_array($id, $have, true)) return false;
        }
        if (preg_match_all('/\b(?:sitio|so)\s+(' . self::NOT_A_NAME . '[a-z0-9]+(?:\s+' . self::NOT_A_NAME . '[a-z0-9]+)?)/u', $v, $m)) {
            foreach ($m[1] as $name) {
                $found = true;
                if (!preg_match('/\b' . preg_quote($name, '/') . '\b/u', $t)) return false;
            }
        }

        return $found || preg_match('/\b' . preg_quote($v, '/') . '\b/u', $t) === 1;
    }

    /**
     * Ang mga purok sa text (flat): numero ("5", "5a"; ang roman ay ginagawang numero) o pangalan ("sampaguita").
     * Ang "P" lang ay may numero lagi ("P7", "P-7"), para hindi mabasang purok ang ibang salitang nagsisimula sa P.
     * @return array<int, string>
     */
    private static function purokIds(string $flat): array
    {
        $re = '/\b(?:(?:purok|prk|pk)\s*(?:(?:no|num|number)\s*)?([0-9]+[a-z]?\b|[ivx]+\b|' . self::NOT_A_NAME . '[a-z]+)|p\s?([0-9]+[a-z]?)\b)/u';
        preg_match_all($re, $flat, $m, PREG_SET_ORDER);
        $ids = [];
        foreach ($m as $hit) {
            $id = ($hit[1] ?? '') !== '' ? $hit[1] : ($hit[2] ?? '');
            if ($id !== '') $ids[] = self::num($id);
        }

        return $ids;
    }

    /** Ang numero ng purok: "05" = "5", "v" = "5"; ang pangalan ay gaya ng dati. */
    private static function num(string $id): string
    {
        $roman = ['i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8, 'ix' => 9, 'x' => 10,
            'xi' => 11, 'xii' => 12, 'xiii' => 13, 'xiv' => 14, 'xv' => 15, 'xvi' => 16, 'xvii' => 17, 'xviii' => 18, 'xix' => 19, 'xx' => 20];
        if (isset($roman[$id])) return (string) $roman[$id];
        if (preg_match('/^0+(?=\d)/', $id)) return preg_replace('/^0+(?=\d)/', '', $id);

        return $id;
    }

    /** lowercase, ñ = n, ang bantas ay espasyo, isang espasyo lang. */
    private static function flat(string $s): string
    {
        $s = str_replace('ñ', 'n', Text::lower($s));
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;

        return Text::jsTrim($s);
    }

    /** Ang bahagi ng form na walang placeholder at walang barangay/city/province sa dulo; '' kapag walang natira. */
    private static function value(string $raw, array $places): string
    {
        $v = Text::jsTrim(Text::collapse($raw));
        if (AddressLandmark::isPlaceholderAddress($v)) return '';
        $v = self::stripPlaces($v, $places);

        return AddressLandmark::isPlaceholderAddress($v) ? '' : $v;
    }

    /**
     * Ang barangay, city at province ng form, flat at walang "Brgy."/"City" na salita, mahaba muna. weak = numero o maikli
     * ("Barangay 5"): tinatanggal lang kapag may "Brgy."/"Barangay" sa unahan, para hindi mawala ang "Purok 5".
     * @return array{strong: array<int, string>, weak: array<int, string>}
     */
    private static function places(array $form): array
    {
        $out = ['strong' => [], 'weak' => []];
        foreach (['brgy', 'city', 'province'] as $key) {
            $v = (string) ($form[$key] ?? '');
            if (AddressLandmark::isPlaceholderAddress($v)) continue;
            $v = self::flat($v);
            $v = Text::jsTrim(preg_replace('/^(brgy|barangay|city of|municipality of|province of)\s+|\s+(city|province)$/u', '', $v) ?? $v);
            if ($v === '') continue;
            $out[preg_match('/^[0-9ivx\s]+$/u', $v) || mb_strlen($v) < 3 ? 'weak' : 'strong'][] = $v;
        }
        foreach ($out as &$list) usort($list, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $out;
    }

    /**
     * Tinatanggal sa dulo ng bahagi ang barangay/city/province ng form ("Rizal St, Lahug, Cebu City" → "Rizal St"), pati ang
     * "Brgy."/"City" na kasama nito. Sa dulo lang, at buong salita lang: ang "Rizal St" sa Rizal ay hindi ginagalaw.
     */
    private static function stripPlaces(string $part, array $places): string
    {
        $alts = [];
        // Ang flat na lugar ay n ang baybay; ang bahagi ay maaaring may ñ.
        $q = fn (array $list) => implode('|', array_map(fn ($p) => str_replace([' ', 'n'], ['[\W_]+', '[nñ]'], preg_quote($p, '/')), $list));
        if ($places['strong'] !== []) $alts[] = '(?:(?:brgy|barangay|city of|municipality of|province of)\b[\W_]*)?(?:' . $q($places['strong']) . ')';
        if ($places['weak'] !== []) $alts[] = '(?:brgy|barangay)\b[\W_]*(?:' . $q($places['weak']) . ')';
        if ($alts === []) return $part;
        $re = '/(?:^|[\s,;\-]+)(?:' . implode('|', $alts) . ')(?:[\W_]+(?:city|province))?[\W_]*$/iu';
        do {
            $before = $part;
            $part = Text::jsTrim(rtrim(preg_replace($re, '', $part) ?? $part, ' ,;-'));
            // Spec 313: ang purok/sitio/zone na kapangalan ng lugar ("Sitio San Jose" sa barangay San Jose) ay buo: tunay na
            // bahagi ito ng address, hindi ang lugar. Ang value na lugar lang ("San Jose") ay tinatanggal pa rin.
            if ($part !== $before && preg_match(self::KEYWORD_ONLY, $part)) return $before;
        } while ($part !== $before && $part !== '');

        return $part;
    }
}

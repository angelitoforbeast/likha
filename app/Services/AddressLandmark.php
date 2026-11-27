<?php

namespace App\Services;

/**
 * Ang iisang panuntunan ng landmark sa address ng order (Astra at ang encode order): ang landmark ng customer, walang
 * "near / malapit sa / tapat ng…", ay idinudugtong bilang "near <landmark>" kapag wala pa ito sa address. Ang placeholder
 * (N/A, none, wala pong nabanggit, [Not provided], "-"…) ay walang landmark. Ang address ay hanggang MAX character lang.
 */
final class AddressLandmark
{
    /** Ang cap ng Astra; ang J&T payload ay walang sariling cap at TEXT ang ADDRESS column, kaya ito ang mas maliit. */
    public const MAX = 250;

    private const PREFIX = '/^(near|malapit sa|malapit|sa may|sa tabi ng|tabi mismo ng|tabi mismo|tabi ng|tapat ng|tapat|harap ng|likod ng|beside|in front of|katabi ng|next to)\s+/iu';

    private const PLACEHOLDERS = [
        // Puro bantas: "-", "--", ".", "/"
        '/^[\s\-\.,_\/]*$/u',
        // Nasa loob ng [ ] o ( ): tala ng bot o ng staff, hindi landmark ("[Not provided]", "(Wala pong na-mention)")
        '/^[\[\(].*[\]\)]$/su',
        '/^(n\s?[\.\/]?\s?a|none|nothing|null|nil|no|unknown|no landmark|(none|not|nothing|no landmark)(\s+(explicitly|yet|specifically))?\s+(provided|mentioned|specified|given|applicable|available|stated|indicated))(\s+po)?$/u',
        '/^(wala|walang|wla)(\s+(po|pong|pa|pang|naman|talaga))*(\s+(landmark|nabanggit|binanggit|na-?banggit|na-?mention|mention|mentioned|nakalagay|nilagay|inilagay|binigay|ibinigay|naibigay|nabigay|sinabi|nasabi|info|impormasyon|provided|specified|given|stated))?(\s+po)?$/u',
        '/^(hindi|di)(\s+(pa|po|naman))*\s+(na-?banggit|nabanggit|binanggit|naibigay|ibinigay|binigay|nabigay|sinabi|nasabi|na-?mention|nakalagay|nilagay|inilagay)\b/u',
    ];

    /** Ang landmark na walang "near / malapit sa…", o '' kapag wala o placeholder. */
    public static function clean(?string $landmark): string
    {
        $lm = trim((string) $landmark);
        $lm = trim(preg_replace(self::PREFIX, '', $lm) ?? $lm);
        $check = rtrim(self::norm($lm), '.! ');
        foreach (self::PLACEHOLDERS as $re) {
            if (preg_match($re, $check)) return '';
        }

        return $lm;
    }

    /**
     * Ang mga placeholder ng address (spec 311), dagdag sa PLACEHOLDERS ng landmark: ang tala ng AI o ng bot na walang
     * address ("no address line 1 or landmark provided.", "no address line found", "address not provided", "missing").
     */
    private const ADDRESS_PLACEHOLDERS = [
        '/^(no|none|without|walang?|wla)(\s+(po|pong))?\s+(complete\s+|exact\s+|specific\s+|full\s+)?(address|addr|street|house\s*(number|no)?|purok|sitio)(\s+(line|details|info|information))?(\s*(1|one))?((\s+(or|and|&)\s+|\s*\/\s*)(landmark|street|purok|sitio|house\s*number|address))*(\s+(was|is|po|pong))?(\s+(explicitly|yet|specifically))?(\s+(provided|found|mentioned|specified|given|available|stated|indicated|detected|extracted|nabanggit|na-?mention|binigay|ibinigay|nakalagay))?(\s+po)?$/u',
        '/^(address|addr|address\s+line(\s*1)?|street|purok|purok\s*\/\s*sitio)\s*:?\s*((is|was)\s+)?(not\s+)?(provided|found|mentioned|specified|given|available|stated|indicated|missing|unknown|none|n\s?\/?\s?a)$/u',
        '/^(missing|not\s+found|not\s+available|not\s+applicable|to\s+follow|tbd|tba)(\s+po)?$/u',
    ];

    /** Ang salitang nagsasabing walang laman ang nasa loob ng ( ) o [ ] ("[customer did not give one]", "(Wala pong namention)"). */
    private const EMPTY_WORD = '/\b(not|no(?![\.\s]*\d)|none|wala|walang|wla|hindi|missing|unknown|n\/a|didn\'t|wasn\'t|isn\'t)\b/u';

    /**
     * Ang label ng field ng address na walang laman (spec 312): "Address:", "Address Line 1:", "Addr:", "Street:", "Purok:",
     * "House No.:", "Sitio", "Landmark:"… Ang "1" ay sa "Address (Line) 1" lang, para ang "Zone 1" at "Lot 1" ay address pa rin.
     */
    private const FIELD_LABEL = '(?:(?:complete|full|exact|home|delivery|shipping)\s+)?(?:addr(?:ess)?(?:\s+line)?(?:\s*(?:1|one))?|street(?:\s+name)?|st|purok(?:\s*\/\s*sitio)?|sitio|house(?:\s*\/\s*lot)?(?:\s*(?:number|num|no|#))?|lot|blk|block|zone|landmark|subdivision|subd|village)\.?';

    /** Ang dahilan sa log kapag walang PROCEED dahil walang tunay na address line (spec 312). */
    public const NO_ADDRESS_LINE = 'no address line';

    /**
     * Ang iisang panuntunan ng placeholder sa ADDRESS ng encode: blangko, ang mga placeholder ng landmark at ang
     * ADDRESS_PLACEHOLDERS. Ang buong value sa ( ) o [ ] ay placeholder lang kapag ang laman nito ay placeholder o nagsasabing
     * wala ("(Purok 7)" at "(P7) Pido St." ay tunay na address). Ang label ng field ("Address:", "Street") ay placeholder, at
     * ang label na may ":" ay placeholder kapag ang kasunod ay wala o placeholder ("Address: N/A"); "Address: Purok 3" ay
     * address, at ang label na may kasunod na walang ":" ("Purok 3", "Lot 5") ay address din.
     */
    public static function isPlaceholderAddress(?string $address): bool
    {
        $check = rtrim(self::norm((string) $address), '.! ');
        if (preg_match('/^[\[\(](.*)[\]\)]$/su', $check, $m)) {
            $inner = rtrim(trim($m[1]), '.! ');

            return preg_match(self::EMPTY_WORD, $inner) === 1 || self::isPlaceholderAddress($inner);
        }
        if (preg_match('/^' . self::FIELD_LABEL . '\s*(?:[:\-=]\s*(.*))?$/su', $check, $m)) {
            return !isset($m[1]) || self::isPlaceholderAddress($m[1]);
        }
        foreach (self::PLACEHOLDERS as $re) {
            if (preg_match($re, $check)) return true;
        }
        foreach (self::ADDRESS_PLACEHOLDERS as $re) {
            if (preg_match($re, $check)) return true;
        }

        return false;
    }

    /**
     * Ang address mula sa mga bahagi (Astra: house number, purok/sitio, address) at ang landmark: ang bahaging nasa loob na
     * ng iba ay tinatanggal, saka "near <landmark>" kapag wala pa ang landmark sa alinmang bahagi.
     * @param array<int, mixed> $parts
     */
    public static function compose(array $parts, ?string $landmark, int $max = self::MAX): string
    {
        return self::composeResult($parts, $landmark, $max)['address'];
    }

    /**
     * Ang compose na may talaan (spec 313). result: added, kept (nasa bahagi na ang landmark), none (walang landmark), no_room
     * (gaya ng apply: ang mga bahagi ay halos nasa limit na, o walang salita ng landmark na kasya; ang line ay buo at walang
     * landmark). dropped: index ng bahagi => duplicate (nasa loob ng ibang bahagi), inside_landmark (nasa loob ng landmark),
     * cap (wala na sa line dahil sa limit), cut (naputol ng limit).
     * @param array<int, mixed> $parts
     * @return array{address: string, result: string, dropped: array<int, string>}
     */
    public static function composeResult(array $parts, ?string $landmark, int $max = self::MAX): array
    {
        $lm = self::clean($landmark);
        $line = self::join($parts, '', $max);
        $plain = ['address' => $line['address'], 'dropped' => $line['dropped']];
        if ($lm === '') return $plain + ['result' => 'none'];
        $with = self::join($parts, $lm, $max);
        if ($with['landmark'] === 'kept') return $plain + ['result' => 'kept'];
        // Gaya ng apply: kapag halos nasa limit na ang mga bahagi, o kinain ng limit ang buong landmark, ang line ay buo at
        // walang landmark (hindi pinuputol ang line para magkasya ang landmark, at walang "near" na kalahati lang).
        if (mb_strlen($line['raw']) + mb_strlen(', near ') >= $max || !$with['landmark_fits']) return $plain + ['result' => 'no_room'];

        return ['address' => $with['address'], 'dropped' => $with['dropped'], 'result' => 'added'];
    }

    /**
     * Nasa loob ba ng $hay ang $needle bilang buong salita (spec 313): "5" ay wala sa "15 Rizal St", "Rizal St" ay nasa
     * "15 Rizal St". Walang pakialam sa malaki o maliit na titik at sa dami ng espasyo.
     */
    public static function contains(string $hay, string $needle): bool
    {
        $n = self::norm($needle);
        if ($n === '') return true;

        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($n, '/') . '(?![\p{L}\p{N}])/u', self::norm($hay)) === 1;
    }

    /**
     * Ang encode order: ang address line ng AI at ang landmark ng form. result: added (idinugtong), kept (nasa address na;
     * hindi ginalaw), none (walang landmark; hindi ginalaw), no_room (ang address line ay halos nasa limit na: hindi pinuputol).
     * @return array{address: string, result: string}
     */
    public static function apply(string $address, ?string $landmark, int $max = self::MAX): array
    {
        $lm = self::clean($landmark);
        if ($lm === '') return ['address' => $address, 'result' => 'none'];
        if (self::contains($address, $lm)) return ['address' => $address, 'result' => 'kept'];
        // Walang ",," kapag nagtatapos sa kuwit ang address line ("Pk. 17, Zone 7,").
        $line = rtrim($address, ' ,');
        $out = mb_strlen($line) + mb_strlen(', near ') < $max ? self::join([$line], $lm, $max)['address'] : '';
        if ($out === '' || $out === $line) return ['address' => $address, 'result' => 'no_room'];

        return ['address' => $out, 'result' => 'added'];
    }

    /**
     * Ang mga bahagi at ang landmark, pinagdugtong at may cap. Ang "nasa loob" ay buong salita lang (spec 313: ang "5" ay
     * hindi nawawala sa "15 Rizal St"). raw: ang line bago ang cap; landmark: kept / added / none; landmark_fits: may salita
     * pa ng landmark pagkatapos ng cap; dropped: index ng bahagi => duplicate / inside_landmark / cap / cut.
     * @param array<int, mixed> $parts
     * @return array{address: string, raw: string, landmark: string, landmark_fits: bool, dropped: array<int, string>}
     */
    private static function join(array $parts, string $lm, int $max): array
    {
        $raw = [];
        $dropped = [];
        foreach ($parts as $i => $v) {
            $v = trim((string) $v);
            if ($v !== '' && $v !== '-') $raw[$i] = $v;
        }
        // Tanggalin ang bahaging NASA LOOB na ng ibang bahagi ("8543" at "OB Junction" ay nasa "8543 OB Junction")
        $kept = [];
        foreach ($raw as $i => $p) {
            $np = self::norm($p); $drop = false;
            foreach ($raw as $j => $q) {
                if ($i === $j) continue;
                $nq = self::norm($q);
                if ($nq === $np) { if ($j < $i) { $drop = true; break; } continue; }   // eksaktong kapareho → una lang ang iiwan
                if (self::contains($nq, $np)) { $drop = true; break; }                  // nasa loob ng mas mahaba, buong salita
            }
            if ($drop) $dropped[$i] = 'duplicate';
            else $kept[$i] = $p;
        }
        $status = 'none';
        $tail = '';
        if ($lm !== '') {
            $inside = false;
            foreach ($kept as $p) if (self::contains($p, $lm)) { $inside = true; break; }
            $status = $inside ? 'kept' : 'added';
            if (!$inside) {
                // Bahaging nasa loob na ng landmark → alisin (iwas "Naic Public Market, near Jekep's, Naic Public Market"). Ang
                // numero lang ("5", "12-A") ay hindi: nagkataon lang na nasa landmark ang numero ("5" at "Purok 5 court").
                foreach ($kept as $i => $p) {
                    if (preg_match('/\p{L}{3}/u', $p) && self::contains($lm, $p)) { unset($kept[$i]); $dropped[$i] = 'inside_landmark'; }
                }
                $tail = 'near ' . $lm;
            }
        }
        $addr = implode(', ', $tail !== '' ? [...array_values($kept), $tail] : array_values($kept));
        $addr = trim(preg_replace('/\s+/u', ' ', $addr) ?? $addr, ' ,');
        $out = self::cap($addr, $max);
        // Ang bahaging wala na sa line dahil sa cap (cap), o naputol (cut).
        foreach ($kept as $i => $p) {
            if (str_contains(self::norm($out), self::norm($p))) continue;
            $at = mb_strpos(self::norm($addr), self::norm($p));
            $dropped[$i] = $at !== false && $at >= mb_strlen($out) ? 'cap' : 'cut';
        }
        ksort($dropped);
        $tail = trim(preg_replace('/\s+/u', ' ', $tail) ?? $tail);
        $fits = $tail !== '' && mb_strlen($out) > mb_strlen($addr) - mb_strlen($tail) + mb_strlen('near');

        return ['address' => $out, 'raw' => $addr, 'landmark' => $status, 'landmark_fits' => $fits, 'dropped' => $dropped];
    }

    /** Hanggang $max character; kapag tatama sa gitna ng salita, sa huling espasyo o kuwit (kung hindi masyadong maikli). */
    private static function cap(string $s, int $max): string
    {
        if (mb_strlen($s) <= $max) return $s;
        $cut = mb_substr($s, 0, $max);
        if (!preg_match('/^[\s,]$/u', mb_substr($s, $max, 1)) && preg_match('/^(.*)[\s,]/su', $cut, $m) && mb_strlen($m[1]) >= intdiv($max, 2)) {
            $cut = $m[1];
        }

        // Walang "near" na nakabitin kapag walang salita ng landmark na kasya.
        return rtrim(preg_replace('/,?\s*near$/iu', '', rtrim($cut, ' ,')) ?? $cut, ' ,');
    }

    private static function norm(string $x): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $x) ?? $x));
    }
}

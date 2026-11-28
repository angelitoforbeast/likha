<?php

namespace App\Services\OrderEncode;

use App\Services\AddressLandmark;
use App\Services\AddressLine;
use App\Services\AstraEncoder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Ang Address Line 1 ng order mula sa malakas na model (spec 322): ang prompt na sinubukan sa 300 order (ang $SYS, schema,
 * user text at request ng dry run), ang model at key ni Astra, isang ulit kapag pumalya, ang pag-alis ng phone, at ang
 * AddressLine::isReal. Walang fallback: ang walang buong line ay "accepted" = false, at ang tumatawag ang naglalagay ng
 * code na Address Line. Ang mga mensahe ng customer at ang sagot ng model ay data lang (hindi utos); ang sagot ay sinusuri
 * laban sa schema bago gamitin.
 */
class AddressLineWriter
{
    public const URL = 'https://api.openai.com/v1/responses';
    /** Segundo kada tawag; dalawang tawag (kasama ang ulit) ay kasya sa 600 s na timeout ng encode job. */
    public const TIMEOUT = 120;
    /** Ilang tawag ang pinakamarami: ang una at isang ulit. */
    public const ATTEMPTS = 2;

    /** Ang $SYS ng dry run, eksakto (spec 322). */
    public const SYSTEM = "You write Address Line 1 for a Philippine J&T COD parcel, from the customer\x27s own messages. Address Line 1 is everything that helps the rider find the house except barangay, city/municipality, province and zip: house/lot/block/unit number, street, purok/sitio/zone, subdivision/village, building, and landmark (near / malapit sa / tapat ng / likod ng / katabi ng).\nRules:\n1. Every word in address_line1 must appear in the customer's messages or the bot form. Never add a place, word or number they did not write (the only word you may add is \"near\" for a landmark). Never guess. Keep their spelling.\n2. If the customer gave or corrected the address more than once, use the latest.\n3. Leave out name, phone, price, quantity, greetings and rider instructions.\n4. Keep every part, in the customer\x27s order when possible: house/lot/block/unit number, street, purok/sitio/zone, subdivision/village, building, then \"near <landmark>\". Never drop a house, lot, block or unit number. Comma-separated, at most 250 characters; if too long, drop greetings and repeated words first, never a number, purok or landmark.\n5. \"complete\" is true only if the line has at least one of: number, street, purok/sitio/zone, subdivision, building or landmark. A landmark alone is a complete Address Line 1. A place name alone, \"N/A\", \"wala\", \"-\" or a label is not complete.\nExamples:\n- Customer: \"malapit sa plaza\" -> {\"address_line1\":\"near plaza\",\"complete\":true,\"missing\":\"\",\"source\":[\"malapit sa plaza\"]}\n- Customer: \"Prk 5 Rizal St tapat ng chapel\" -> {\"address_line1\":\"Prk 5, Rizal St, near chapel\",\"complete\":true,\"missing\":\"\",\"source\":[\"Prk 5 Rizal St\",\"tapat ng chapel\"]}\n- Customer: \"taga San Jose lang po\" -> {\"address_line1\":\"\",\"complete\":false,\"missing\":\"purok/kalye o landmark\",\"source\":[]}\n- Customer first wrote \"Sitio Ilaya\", later \"ay mali po, Sitio Ibaba malapit sa school\" -> {\"address_line1\":\"Sitio Ibaba, near school\",\"complete\":true,\"missing\":\"\",\"source\":[\"Sitio Ibaba malapit sa school\"]}\n- Customer: \"#45 Blk 3 Lot 12 Mabini St Prk 2 likod ng school\" -> {\"address_line1\":\"#45 Blk 3 Lot 12, Mabini St, Prk 2, near school\",\"complete\":true,\"missing\":\"\",\"source\":[\"#45 Blk 3 Lot 12 Mabini St Prk 2\",\"likod ng school\"]}\nReturn JSON only: {\"address_line1\":\"...\",\"complete\":true|false,\"missing\":\"...\",\"source\":[\"...\"]}";

    public const SCHEMA = ['type' => 'object', 'additionalProperties' => false, 'required' => ['address_line1', 'complete', 'missing', 'source'], 'properties' => [
        'address_line1' => ['type' => 'string'], 'complete' => ['type' => 'boolean'], 'missing' => ['type' => 'string'], 'source' => ['type' => 'array', 'items' => ['type' => 'string']],
    ]];

    private ?string $key;
    private string $model;

    public function __construct(?string $key = null, ?string $model = null)
    {
        $this->key = $key ?? AstraEncoder::resolveApiKey();
        $this->model = $model ?? (string) AstraEncoder::engineSettings()['model'];
    }

    public function model(): string
    {
        return $this->model;
    }

    /** Ang user text ng dry run. $place: "Brgy <barangay>, <city>, <province>" (ang lugar na nasuri na ng encode). */
    public static function input(string $messages, string $form, string $place): string
    {
        return "CUSTOMER MESSAGES (oldest first):\n" . $messages . "\n\nBOT FORM (may be wrong):\n" . $form . "\n\nPLACE ALREADY SET: " . $place;
    }

    /** Ang request: Responses API, strict json_schema, reasoning effort medium, store false. */
    public function request(string $messages, string $form, string $place): array
    {
        return ['model' => $this->model, 'instructions' => self::SYSTEM, 'input' => self::input($messages, $form, $place), 'store' => false,
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'address_line', 'strict' => true, 'schema' => self::SCHEMA]], 'reasoning' => ['effort' => 'medium']];
    }

    /**
     * Ang Address Line 1. $phones: ang phone ng order (aalisin sa line, pati ang ibang mukhang phone).
     * @return array{ok: bool, accepted: bool, line: string, raw: string, complete: bool, missing: string, phone_stripped: bool,
     *   requests: int, error: ?string, model: string, tokens_in: ?int, tokens_out: ?int, ms: int, cost: ?float}
     *   ok = may sagot na pasado sa schema; accepted = buo at tunay na line (ito lang ang isinusulat sa ADDRESS)
     */
    public function write(string $messages, string $form, string $province, string $city, string $barangay, array $phones): array
    {
        $t0 = microtime(true);
        $out = ['ok' => false, 'accepted' => false, 'line' => '', 'raw' => '', 'complete' => false, 'missing' => '', 'phone_stripped' => false,
            'requests' => 0, 'error' => null, 'model' => $this->model, 'tokens_in' => null, 'tokens_out' => null, 'ms' => 0, 'cost' => null];
        if ($this->key === null || trim($this->key) === '') {
            $out['error'] = 'no API key';

            return $out;
        }
        $payload = $this->request($messages, $form, 'Brgy ' . $barangay . ', ' . $city . ', ' . $province);
        $answer = null;
        while ($answer === null && $out['requests'] < self::ATTEMPTS) {
            $out['requests']++;
            try {
                $res = Http::withToken($this->key)->acceptJson()->asJson()->timeout(self::TIMEOUT)->post(self::URL, $payload);
                $answer = $this->answer($res, $out);
            } catch (Throwable $e) {
                $out['error'] = 'connection: ' . mb_substr(preg_replace('/sk-[A-Za-z0-9_\-]{8,}/', '[key]', $e->getMessage()) ?? '', 0, 200);
            }
        }
        $out['ms'] = (int) round((microtime(true) - $t0) * 1000);
        if ($answer === null) return $out;

        $raw = trim($answer['address_line1']);
        $line = $raw;
        $stripped = false;
        foreach (array_values(array_unique(array_filter(array_map('strval', $phones), fn ($p) => trim($p) !== ''))) ?: [''] as $phone) {
            [$line, $s] = self::stripPhone($line, $phone);
            $stripped = $stripped || $s;
        }
        // Ang limit ng address line, gaya ng ibang line ng encode at ni Astra (pinuputol sa espasyo o kuwit).
        $line = AddressLandmark::compose([$line], null);
        $real = $line !== '' && AddressLine::isReal($line, $barangay, $city, $province);
        $complete = $answer['complete'] && !($stripped && !$real);

        return ['ok' => true, 'accepted' => $complete && $real, 'line' => $line, 'raw' => $raw, 'complete' => $complete, 'missing' => $answer['missing'],
            'phone_stripped' => $stripped, 'error' => null] + $out;
    }

    /**
     * Ang sagot na pasado sa schema, o null (at ang dahilan sa $out['error']) kapag hindi 2xx, walang text, sirang JSON o mali
     * ang hugis. Ang gastos ay binibilang sa bawat sagot na may usage.
     * @return array{address_line1: string, complete: bool, missing: string, source: array}|null
     */
    private function answer(Response $res, array &$out): ?array
    {
        $json = $res->json();
        if (is_array($json) && isset($json['usage'])) {
            $in = (int) ($json['usage']['input_tokens'] ?? 0);
            $o = (int) ($json['usage']['output_tokens'] ?? 0);
            $out['tokens_in'] = ($out['tokens_in'] ?? 0) + $in;
            $out['tokens_out'] = ($out['tokens_out'] ?? 0) + $o;
            $out['cost'] = ($out['cost'] ?? 0.0) + self::cost($this->model, $in, $o);
        }
        if (!$res->successful()) {
            $out['error'] = 'http ' . $res->status();

            return null;
        }
        $d = json_decode(Gpt::outputText(is_array($json) ? $json : []), true);
        if (!self::valid($d)) {
            $out['error'] = 'invalid JSON';

            return null;
        }

        return $d;
    }

    /** Ang JSON ng model ay eksaktong ayon sa SCHEMA (ang apat na key, ang mga uri, walang iba). */
    public static function valid(mixed $d): bool
    {
        if (!is_array($d) || array_is_list($d) || array_diff(array_keys($d), self::SCHEMA['required']) !== [] || count($d) !== 4) return false;
        if (!is_string($d['address_line1']) || !is_bool($d['complete']) || !is_string($d['missing']) || !is_array($d['source']) || !array_is_list($d['source'])) return false;

        return array_filter($d['source'], fn ($s) => !is_string($s)) === [];
    }

    /** USD ng isang tawag, sa presyo ng AI checker (kada 1M token); 0 kapag walang presyo ang model. */
    public static function cost(string $model, int $in, int $out): float
    {
        $p = (array) (config('services.openai.ai_checker_prices', [])[$model] ?? [0, 0]);

        return $in / 1e6 * (float) ($p[0] ?? 0) + $out / 1e6 * (float) ($p[1] ?? 0);
    }

    /**
     * Ang $stripPhone ng dry run: inaalis ang phone ng order (sa anumang anyo: 09…, 9…, 639…, may espasyo) at ang anumang
     * mukhang phone (7+ na digit, 09XX XXX XXXX, may label na cp/contact/phone…). Dagdag sa dry run: ang "+" at ang nakabitin na
     * label ng contact na naiwan ng strip ay tinatanggal din. @return array{0: string, 1: bool} ang line, at kung may inalis
     */
    public static function stripPhone(string $line, string $phone): array
    {
        $orig = $line;
        $pd = preg_replace('/\D/', '', $phone);
        $vars = [];
        if (strlen($pd) >= 7) {
            $vars[] = $pd;
            $z = ltrim($pd, '0');
            if (strlen($z) >= 7) {
                $vars[] = $z;
                $vars[] = '63' . $z;
                $vars[] = '0' . $z;
            }
            if (strlen($pd) >= 10) $vars[] = substr($pd, -10);
        }
        $vars = array_values(array_unique($vars));
        usort($vars, fn ($a, $b) => strlen($b) - strlen($a));
        $lab = '(?:\b(?:cp|cel|cell|cellphone|contact|phone|mobile|tel|number|num|no|gcash)\b\.?\s*[:#\-]?\s*)?';
        foreach ($vars as $v) {
            for ($g = 0; $g < 5; $g++) {
                $d = '';
                $map = [];
                $len = strlen($line);
                for ($i = 0; $i < $len; $i++) {
                    if (ctype_digit($line[$i])) {
                        $d .= $line[$i];
                        $map[] = $i;
                    }
                }
                $p = strpos($d, $v);
                if ($p === false) break;
                $s = $map[$p];
                $e = $map[$p + strlen($v) - 1];
                $line = substr($line, 0, $s) . ' ' . substr($line, $e + 1);
            }
        }
        $line = preg_replace('/' . $lab . '\+?\d(?:[\s.\-]?\d){6,}/iu', ' ', $line);
        $line = preg_replace('/' . $lab . '(?<!\d)(?:\+63|63|0)9\d{2}[\s.\-]?\d{3}[\s.\-]?\d{2,4}(?!\d)/iu', ' ', $line);
        $line = preg_replace('/\b(?:cp|cel|cell|cellphone|contact|phone|mobile|tel|gcash)\b\.?\s*[:#\-]?\s*(?=,|$)/iu', ' ', $line);
        $line = preg_replace('/\s+/u', ' ', $line);
        $line = preg_replace('/\s*,\s*/u', ', ', $line);
        $line = preg_replace('/(,\s*){2,}/u', ', ', $line);
        // Ang "+" ng +63 at ang label ng contact na naiwan ng strip ("contact: +", "cp +", "+") ay hindi address line: tinatanggal
        // ang "+" sa dulo, saka ang nakabitin na label (paulit-ulit, dahil ang pagtanggal ng isa ay maaaring maglantad ng isa pa).
        $line = trim($line, " \t,;:-./+");
        for ($g = 0; $g < 3; $g++) {
            $next = trim(preg_replace('/(^|,\s*)\b(?:cp|cel|cell|cellphone|contact|phone|mobile|tel|gcash)\b\.?\s*[:#\-]?\s*$/iu', '', $line) ?? $line, " \t,;:-./+");
            if ($next === $line) break;
            $line = $next;
        }
        $line = preg_replace('/\s+/u', ' ', $line);
        $stripped = mb_strlen($line) < mb_strlen(trim($orig)) && preg_match('/\d/', $orig)
            && (preg_match('/\d(?:[\s.\-]?\d){6}/', $orig) || (strlen($pd) >= 7 && str_contains(preg_replace('/\D/', '', $orig), ltrim($pd, '0'))));
        if (!$stripped) $line = trim($orig);

        return [$line, (bool) $stripped];
    }
}

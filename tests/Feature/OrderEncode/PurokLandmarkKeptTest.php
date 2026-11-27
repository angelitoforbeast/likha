<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Services\AddressLine;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 313: ang purok/sitio/zone at ang landmark ng customer ay nasa ADDRESS anuman ang anyo ng order (form na may mga
 * bahagi, one-line na "Address:", chat lang). Ang buong encode (Runner) na may fake na OpenAI: ang address line ng STEP 3
 * ay ang $line, ang fill_missing ay $fill, at ang finalize ng checker ay ang name_addr.
 */
class PurokLandmarkKeptTest extends LiveRowTestCase
{
    /** @var array<int, string> ang buong request ng bawat chat completion (STEP 3 at fill_missing), ayon sa ayos */
    private array $asked = [];

    private function answers(string $line = 'Blk 5 Lot 3', string $fill = ''): void
    {
        Http::swap(new Factory(app('events')));
        $this->asked = [];
        Http::fake(['api.openai.com/v1/chat/completions' => function (Request $r) use ($line, $fill) {
            $text = json_encode($r->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->asked[] = $text;

            return Http::response(Fixtures::chat(str_contains($text, 'Extract Address Line 1') ? $line : (str_contains($text, 'Extract only the Address Line 1') ? $fill : '')));
        }]);
        $this->fakeGpt(['name_addr' => ['full_name' => 'Ana Cruz', 'address_line1' => '']]);
    }

    /** Ang extracted details (null = walang linya); Bungad, Quezon City maliban kung iba ang $brgy. */
    private static function form(?string $house, ?string $purok, ?string $address, ?string $landmark = null, string $brgy = 'Bungad'): string
    {
        $lines = ['- Name: Ana Cruz', '- Phone Number: 09171234567'];
        if ($house !== null) $lines[] = '- House Number: ' . $house;
        if ($purok !== null) $lines[] = '- Purok/Sitio: ' . $purok;
        if ($address !== null) $lines[] = '- Address: ' . $address;
        array_push($lines, '- Brgy: ' . $brgy, '- City: Quezon City', '- Province: Metro Manila');
        if ($landmark !== null) $lines[] = '- Landmark: ' . $landmark;

        return implode("\n", $lines);
    }

    private function address(): string
    {
        return (string) MacroOutput::sole()->ADDRESS;
    }

    // ── PK-1 ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_313_PK1_H_a_one_line_form_keeps_its_purok_after_the_ai_drops_it(): void
    {
        $this->answers('Rizal St, near chapel');

        $o = $this->liveOrder(self::form(null, null, 'Prk 5 Rizal St tapat ng chapel'));

        $this->assertSame('Prk 5, Rizal St, near chapel', $this->address());
        $this->assertSame(['status' => 'purok_added', 'source' => 'details'], array_intersect_key($this->step($o, 'purok'), ['status' => 1, 'source' => 1]));
        $this->assertSame('one_line', $this->step($o, 'address_line1')['shape'] ?? null);
        $this->assertArrayNotHasKey('dropped', $this->step($o, 'address_line1'), 'the AI makes the line of a one-line form');
        $this->assertSame(['address', 'brgy', 'city', 'province'], $this->step($o, 'address_line1')['read'] ?? null, 'the lines read are named, not their text');
        $this->assertTrue($o->outputs['proceed']);
    }

    public function test_S_313_PK1_H_the_prompt_names_the_parts_to_keep(): void
    {
        $this->answers('Rizal St');

        $this->liveOrder(self::form(null, null, 'Prk 5 Rizal St'));

        $step3 = collect($this->asked)->first(fn ($p) => str_contains($p, 'Extract Address Line 1'));
        $this->assertStringContainsString('Keep every address part the customer gave, as written: purok/sitio/zone, house/lot/block number, street, subdivision/village, building and landmark.', $step3);
    }

    public function test_S_313_PK1_H_fill_missing_names_the_parts_too(): void
    {
        $this->answers('', 'Rizal St');

        $this->liveOrder($this->details());

        $fill = collect($this->asked)->first(fn ($p) => str_contains($p, 'Extract only the Address Line 1'));
        $this->assertStringContainsString('Keep every address part the customer gave: purok/sitio/zone', $fill);
    }

    public function test_S_313_PK1_H_a_purok_said_only_in_the_chat_is_added(): void
    {
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($this->details(), [4 => 'purok 3 lang po kami, malapit sa school']);

        $this->assertSame('Purok 3, Blk 5 Lot 3, near school', $this->address());
        $this->assertSame('chat', $this->step($o, 'purok')['source'] ?? null);
        $this->assertSame('purok_added', $this->step($o, 'purok')['status'] ?? null);
        $this->assertSame(['status' => 'landmark_added', 'source' => 'chat'], array_intersect_key($this->step($o, 'landmark'), ['status' => 1, 'source' => 1]));
    }

    public function test_S_313_PK1_H_a_purok_from_the_chat_goes_into_a_composed_form_line(): void
    {
        $this->answers();

        $o = $this->liveOrder(self::form('12', 'N/A', 'Rizal St'), [4 => 'Purok 7 po']);

        $this->assertSame('12, Purok 7, Rizal St', $this->address());
        $this->assertSame('FORM_PARTS', $this->step($o, 'address_line1')['status'] ?? null);
        $this->assertSame(['purok_sitio' => 'placeholder'], $this->step($o, 'address_line1')['dropped'] ?? null);
    }

    #[DataProvider('samePurok')]
    public function test_S_313_PK1_N_a_purok_already_in_the_ai_line_appears_once(string $cxd, array $chat, string $ai): void
    {
        $this->answers($ai);

        $o = $this->liveOrder($cxd, $chat);

        $this->assertSame($ai, $this->address());
        $this->assertSame('purok_kept', $this->step($o, 'purok')['status'] ?? null);
    }

    public static function samePurok(): array
    {
        return [
            'one-line Prk. 5, AI Purok 5' => [self::form(null, null, 'Prk. 5 Rizal St'), [], 'Purok 5, Rizal St'],
            'chat prk 5, AI Purok 5'       => [self::form(null, null, 'Rizal St'), [4 => 'prk 5 po'], 'Purok 5, Rizal St'],
            'chat Purok V, AI P-5'         => [self::form(null, null, 'Rizal St'), [4 => 'Purok V po kami'], 'P-5 Rizal St'],
        ];
    }

    #[DataProvider('placeholders')]
    public function test_S_313_PK1_N_a_placeholder_is_never_added(string $cxd, array $chat): void
    {
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($cxd, $chat);

        $this->assertSame('Blk 5 Lot 3', $this->address());
        $this->assertNull($this->step($o, 'purok')['status'] ?? null);
    }

    public static function placeholders(): array
    {
        $old = self::form(null, null, 'Blk 5 Lot 3');

        return [
            'chat Purok: N/A'          => [$old, [4 => 'Purok: N/A']],
            'chat purok wala po'       => [$old, [4 => 'purok wala po']],
            'chat Purok -'             => [$old, [4 => 'Purok -']],
            'chat sitio lang'          => [$old, [4 => 'sitio lang po']],
            'one-line Purok/Sitio: -'  => [self::form(null, null, 'Blk 5 Lot 3') . "\nPurok/Sitio: -", []],
            'form Purok/Sitio wala'    => [self::form('-', 'wala', '-'), []],
        ];
    }

    #[DataProvider('noPurok')]
    public function test_S_313_PK1_E_no_purok_anywhere_is_the_same_as_today(string $cxd, array $chat, string $today): void
    {
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($cxd, $chat);

        $this->assertSame($today, $this->address());
        $this->assertNull($this->step($o, 'purok')['status'] ?? null);
    }

    public static function noPurok(): array
    {
        $base = "- Name: Ana Cruz\n- Phone Number: 09171234567\n- Province: Metro Manila\n- City: Quezon City\n- Brgy: Bungad";

        return [
            'one-line Address'                => [$base . "\n- Address: Blk 5 Lot 3", [], 'Blk 5 Lot 3'],
            'one-line Address and a landmark' => [$base . "\n- Address: Blk 5 Lot 3\n- Landmark: malapit sa chapel", [], 'Blk 5 Lot 3, near chapel'],
            'no address line at all'          => [$base, [], 'Blk 5 Lot 3'],
            'a chat without a purok'          => [$base . "\n- Address: Blk 5 Lot 3", [4 => "Hi po order ko 2 pcs\nP500 po ba?"], 'Blk 5 Lot 3'],
            'the 311 parts form'              => [self::form('12', 'Purok 5', 'Rizal St'), [], '12, Purok 5, Rizal St'],
        ];
    }

    public function test_S_313_PK1_risk_a_purok_after_a_landmark_word_or_two_different_puroks_are_not_added(): void
    {
        $this->answers('Blk 5 Lot 3');
        $o = $this->liveOrder($this->details(), [4 => 'tapat ng Purok 5 chapel']);
        $this->assertSame('Blk 5 Lot 3, near Purok 5 chapel', $this->address(), 'the purok is the landmark\'s, not the customer\'s');
        $this->assertSame(['status' => 'purok_none', 'dropped' => ['landmark' => 1]], array_intersect_key($this->step($o, 'purok'), ['status' => 1, 'dropped' => 1]));

        MacroOutput::query()->delete();
        $this->answers('Blk 5 Lot 3');
        $o = $this->liveOrder($this->details(), [4 => "purok 3 po\nay purok 4 pala"], self::PSID + 1);
        $this->assertSame('Blk 5 Lot 3', $this->address());
        $this->assertSame(['conflict' => 1], $this->step($o, 'purok')['dropped'] ?? null);
    }

    public function test_S_313_PK1_risk_a_zone_that_is_the_barangay_is_not_repeated(): void
    {
        $this->writeList([...self::bungadRows(), ['METRO-MANILA', 'QUEZON-CITY', 'ZONE 1']]);
        $this->answers('Rizal St');

        $o = $this->liveOrder(self::form(null, null, 'Rizal St', null, 'Zone 1'), [4 => 'zone 1 po kami']);

        $this->assertSame('Rizal St', $this->address());
        $this->assertSame(['place' => 1], $this->step($o, 'purok')['dropped'] ?? null);
    }

    // ── PK-2 ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_313_PK2_H_a_sitio_named_like_the_barangay_stays_and_proceeds(): void
    {
        $this->writeList([...self::bungadRows(), ['METRO-MANILA', 'QUEZON-CITY', 'SAN JOSE']]);
        $this->answers('Rizal St');

        $o = $this->liveOrder(self::form(null, 'Sitio San Jose', 'Rizal St', null, 'San Jose'));

        $this->assertSame('Sitio San Jose, Rizal St', $this->address());
        // PK-2 E: ang mga check ng spec 312: tunay na address line, walang R7, PROCEED.
        $this->assertTrue(AddressLine::isReal('Sitio San Jose, Rizal St', 'SAN JOSE', 'QUEZON-CITY', 'METRO-MANILA'));
        $this->assertSame('real', AddressLine::classify('Sitio San Jose', 'SAN JOSE', 'QUEZON-CITY', 'METRO-MANILA', AddressLine::DEFAULT_JUNK));
        $this->assertTrue($o->outputs['proceed']);
        $this->assertNull($o->outputs['hold'] ?? null);
    }

    public function test_S_313_PK2_N_a_bare_barangay_in_the_purok_field_is_stripped_and_the_step_says_place(): void
    {
        $this->writeList([...self::bungadRows(), ['METRO-MANILA', 'QUEZON-CITY', 'SAN JOSE']]);
        $this->answers('Rizal St');

        $o = $this->liveOrder(self::form(null, 'San Jose', 'Rizal St', null, 'San Jose'));

        $this->assertSame('Rizal St', $this->address());
        // PK-3 H: ang step ay nagsasabi ng bahagi at "place", walang text ng customer.
        $step = $this->step($o, 'address_line1');
        $this->assertSame('FORM_PARTS', $step['status']);
        $this->assertSame(['purok_sitio' => 'place'], $step['dropped']);
        $this->assertSame(['purok_sitio', 'address', 'brgy', 'city', 'province'], $step['read']);
        $this->assertStringNotContainsString('San Jose', json_encode($step));
    }

    // ── PK-3: the "Purok N" misses ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ang mga anyo na nawawalan ng "Purok N" na nasa Purok/Sitio ng form bago ang spec 313 (ang "before" ay ang isinulat ng
     * b93234ec, sinubok bago ang code). Ang "after" ay ang ADDRESS ngayon.
     */
    #[DataProvider('purokMisses')]
    public function test_S_313_PK3_H_the_shapes_that_lost_a_purok_n_keep_it(string $cxd, ?string $landmarkLine, string $after): void
    {
        $this->answers('Rizal St');

        $this->liveOrder($cxd . ($landmarkLine !== null ? "\n- Landmark: " . $landmarkLine : ''));

        $this->assertSame($after, $this->address());
    }

    public static function purokMisses(): array
    {
        $f = fn (array $lines) => implode("\n", ['- Name: Ana Cruz', '- Phone Number: 09171234567', ...$lines, '- Brgy: Bungad', '- City: Quezon City', '- Province: Metro Manila']);

        return [
            // before: "3, Purok 12 Rizal St" (ang "Purok 1" ay nasa loob ng "Purok 12" sa str_contains)
            'a Purok 1 and an Address with Purok 12' => [$f(['- House Number: 3', '- Purok/Sitio: Purok 1', '- Address: Purok 12 Rizal St']), null, '3, Purok 1, Purok 12 Rizal St'],
            // before: "3, Rizal St, near Purok 12 chapel"
            'b Purok 1 and a landmark with Purok 12' => [$f(['- House Number: 3', '- Purok/Sitio: Purok 1', '- Address: Rizal St']), 'Purok 12 chapel', '3, Purok 1, Rizal St, near Purok 12 chapel'],
            // before: "15 Rizal St"
            'c a bare 5 and 15 Rizal St'             => [$f(['- House Number: 15 Rizal St', '- Purok/Sitio: 5', '- Address: -']), null, '15 Rizal St, 5'],
            // before: "3, Rizal St" (ang huling linya ang nasusunod, at placeholder ito)
            'd two blocks, the last N/A'             => [$f(['- House Number: 3', '- Purok/Sitio: Purok 5', '- Address: Rizal St', '- Purok/Sitio: N/A']), null, '3, Purok 5, Rizal St'],
            // before: "3, Rizal St"
            'e the value on the next line'           => [$f(['- House Number: 3', '- Purok/Sitio:', 'Purok 5', '- Address: Rizal St']), null, '3, Purok 5, Rizal St'],
            'f a Sitio/Purok label'                  => [$f(['- House Number: 3', '- Sitio/Purok: Purok 5', '- Address: Rizal St']), null, '3, Purok 5, Rizal St'],
            'g a Purok/Sitio/Zone label'             => [$f(['- House Number: 3', '- Purok/Sitio/Zone: Purok 5', '- Address: Rizal St']), null, '3, Purok 5, Rizal St'],
            'h a bullet'                             => [$f(['- House Number: 3', '• Purok/Sitio: Purok 5', '- Address: Rizal St']), null, '3, Purok 5, Rizal St'],
            'i bold markdown'                        => [$f(['- House Number: 3', '- **Purok/Sitio:** Purok 5', '- Address: Rizal St']), null, '3, Purok 5, Rizal St'],
            'j a Purok No. label'                    => [$f(['- House Number: 3', '- Purok No.: 5', '- Address: Rizal St']), null, '3, Purok No. 5, Rizal St'],
            // before: "Rizal St, near Purok 5 court" (ang "5" ay nasa loob ng landmark)
            'u house 5 inside the landmark'          => [$f(['- House Number: 5', '- Purok/Sitio: Purok 6', '- Address: Rizal St']), 'Purok 5 court', '5, Purok 6, Rizal St, near Purok 5 court'],
        ];
    }

    // ── PK-4 ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_313_PK4_H_a_landmark_said_only_in_the_chat_is_added(): void
    {
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($this->details(), [4 => "order ko po 2\ntapat ng Mercury Drug po"]);

        $this->assertSame('Blk 5 Lot 3, near Mercury Drug', $this->address());
        $this->assertSame(['status' => 'landmark_added', 'landmark' => 'Mercury Drug', 'source' => 'chat'], array_intersect_key($this->step($o, 'landmark'), ['status' => 1, 'landmark' => 1, 'source' => 1]));
    }

    public function test_S_313_PK4_H_a_placeholder_form_landmark_lets_the_chat_landmark_in(): void
    {
        $this->answers('Blk 5 Lot 3');

        $this->liveOrder($this->details() . "\n- Landmark: N/A", [4 => 'malapit sa Bungad Elementary School']);

        $this->assertSame('Blk 5 Lot 3, near Bungad Elementary School', $this->address());
    }

    public function test_S_313_PK4_H_the_form_landmark_wins_over_the_chat(): void
    {
        $this->answers('Blk 5 Lot 3');

        $this->liveOrder($this->details() . "\n- Landmark: tapat ng plaza", [4 => 'malapit sa school']);

        $this->assertSame('Blk 5 Lot 3, near plaza', $this->address());
    }

    #[DataProvider('noChatLandmark')]
    public function test_S_313_PK4_N_no_clear_chat_landmark_adds_nothing(string $chat, ?string $why): void
    {
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($this->details(), [4 => $chat]);

        $this->assertSame('Blk 5 Lot 3', $this->address());
        $this->assertSame('no_landmark', $this->step($o, 'landmark')['status'] ?? null);
        $this->assertSame($why, $this->step($o, 'landmark')['chat'] ?? null);
    }

    public static function noChatLandmark(): array
    {
        return [
            'malapit lang po'        => ['malapit lang po', null],
            'malapit sa amin'        => ['malapit sa amin po', 'no_place'],
            'two different phrases'  => ["malapit sa school\ntapat ng Mercury Drug", 'conflict'],
            'the barangay itself'    => ['malapit sa Bungad', 'place'],
            'no phrase'              => ['order ko po 2', null],
        ];
    }

    public function test_S_313_PK4_N_the_same_landmark_twice_is_one(): void
    {
        $this->answers('Blk 5 Lot 3');

        $this->liveOrder($this->details(), [4 => "tapat ng Mercury Drug\nnear mercury drug po"]);

        $this->assertSame('Blk 5 Lot 3, near Mercury Drug', $this->address());
    }

    // ── Fix after release: no bare "Sitio:" / "Purok:" label ───────────────────────────────────────────────────────────

    public function test_S_313_FIX_H_a_purok_field_that_is_the_barangay_adds_no_label_on_the_ai_path(): void
    {
        $this->writeList([...self::bungadRows(), ['METRO-MANILA', 'QUEZON-CITY', 'SAN JOSE']]);
        $this->answers('Rizal St');

        $o = $this->liveOrder(self::form('-', 'San Jose', '-', 'malapit sa chapel', 'San Jose'));

        $this->assertSame('Rizal St, near chapel', $this->address());
        $this->assertDoesNotMatchRegularExpression(self::BARE_LABEL, $o->outputs['address_line']);
        $this->assertNotSame('purok_added', $this->step($o, 'purok')['status'] ?? null);
    }

    public function test_S_313_FIX_H_the_parts_path_never_logs_purok_added_for_a_label(): void
    {
        $this->writeList([...self::bungadRows(), ['METRO-MANILA', 'QUEZON-CITY', 'SAN JOSE']]);
        $this->answers('Rizal St');

        $o = $this->liveOrder(self::form('12', 'San Jose', 'Rizal St', null, 'San Jose'));

        $this->assertSame('12, Rizal St', $this->address());
        $this->assertNotSame('purok_added', $this->step($o, 'purok')['status'] ?? null);
    }

    #[DataProvider('placeholderLabels')]
    public function test_S_313_FIX_N_a_placeholder_purok_field_on_the_ai_path_adds_no_label(string $purok): void
    {
        $this->answers('Rizal St');

        $o = $this->liveOrder(self::form('-', $purok, '-'));

        $this->assertSame('Rizal St', $this->address());
        $this->assertNotSame('purok_added', $this->step($o, 'purok')['status'] ?? null);
    }

    public static function placeholderLabels(): array
    {
        $list = ['N/A', 'NA', 'n.a.', 'none', 'wala', '-', '(Wala pong na-mention)', 'Not provided', ''];

        return array_combine(array_map(fn ($p) => $p === '' ? 'empty' : $p, $list), array_map(fn ($p) => [$p], $list));
    }

    public function test_S_313_FIX_N_an_unknown_label_with_a_place_value_adds_nothing(): void
    {
        $this->writeList([...self::bungadRows(), ['METRO-MANILA', 'QUEZON-CITY', 'SAN JOSE']]);
        $this->answers('Rizal St');
        $cxd = implode("\n", ['- Name: Ana Cruz', '- Phone Number: 09171234567', '- Sitio/Purok: San Jose', '- Address: Rizal St', '- Brgy: San Jose', '- City: Quezon City', '- Province: Metro Manila']);

        $this->liveOrder($cxd);

        $this->assertSame('Rizal St', $this->address());
    }

    public function test_S_313_FIX_N_an_empty_purok_label_keeps_the_value_on_the_next_line_not_the_label(): void
    {
        $this->answers('Rizal St');
        $cxd = implode("\n", ['- Name: Ana Cruz', '- Phone Number: 09171234567', '- Purok/Sitio:', 'Purok 5', '- Address: Rizal St', '- Brgy: Bungad', '- City: Quezon City', '- Province: Metro Manila']);

        $o = $this->liveOrder($cxd);

        $this->assertSame('Purok 5, Rizal St', $this->address());
        $this->assertSame(['status' => 'purok_added', 'source' => 'details'], array_intersect_key($this->step($o, 'purok'), ['status' => 1, 'source' => 1]));
    }

    public function test_S_313_FIX_N_the_ai_path_with_the_purok_on_the_next_line(): void
    {
        $this->answers('Rizal St');
        $cxd = implode("\n", ['- Name: Ana Cruz', '- Phone Number: 09171234567', '- House Number: N/A', '- Purok/Sitio:', 'Purok 5', '- Brgy: Bungad', '- City: Quezon City', '- Province: Metro Manila']);

        $this->liveOrder($cxd);

        $this->assertSame('Purok 5, Rizal St', $this->address());
    }

    // ── PK-5 (encode) ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_313_PK5_H_a_form_line_near_the_cap_is_not_cut_and_the_step_says_no_room(): void
    {
        $this->answers();
        $street = trim(str_repeat('Sampaguita ', 21)) . ' Rizal'; // 236
        $o = $this->liveOrder(self::form(null, 'Purok 5', $street, 'malapit sa chapel'));

        $line = 'Purok 5, ' . $street;
        $this->assertSame(245, mb_strlen($line));
        $this->assertSame($line, $this->address());
        $this->assertSame('landmark_no_room', $this->step($o, 'landmark')['status'] ?? null);
    }
}

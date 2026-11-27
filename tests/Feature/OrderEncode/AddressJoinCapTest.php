<?php

namespace Tests\Feature\OrderEncode;

use App\Services\AddressLandmark;
use App\Services\AstraAddressRules;
use App\Services\OrderEncode\FormAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Spec 313 PK-5 (ang dedupe at ang cap ay hindi kumakain ng bahagi), PK-2 at ang mga pure na bahagi ng PK-1, PK-3 at PK-4
 * (FormAddress::findPurok, chatLandmark, explain).
 */
class AddressJoinCapTest extends TestCase
{
    // ── PK-5 ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_313_PK5_H_a_number_inside_a_longer_number_is_kept(): void
    {
        $this->assertSame('5, 15 Rizal St', AddressLandmark::compose(['5', '15 Rizal St'], null));
        $this->assertSame(['address' => '5, 15 Rizal St', 'dropped' => [], 'result' => 'none'], AddressLandmark::composeResult(['5', '15 Rizal St'], null));
        $this->assertSame('3, Purok 1, Purok 12 Rizal St', AddressLandmark::compose(['3', 'Purok 1', 'Purok 12 Rizal St'], null));
        // Ang bahagi sa loob ng landmark: buong salita lang.
        $this->assertSame('5, Rizal St, near Purok 5 court', AddressLandmark::compose(['5', 'Rizal St'], 'Purok 5 court'));
        $this->assertSame('Purok 1, near Purok 12 chapel', AddressLandmark::compose(['Purok 1'], 'Purok 12 chapel'));
    }

    public function test_S_313_PK5_N_a_part_inside_another_as_whole_words_is_dropped_as_a_duplicate(): void
    {
        $this->assertSame(['address' => '15 Rizal St', 'dropped' => [0 => 'duplicate'], 'result' => 'none'], AddressLandmark::composeResult(['Rizal St', '15 Rizal St'], null));
        $this->assertSame('15 rizal st', AddressLandmark::compose(['15 rizal st', 'RIZAL  ST'], null), 'any case and spacing');
        $this->assertSame('8543 OB Junction', AddressLandmark::compose(['8543', '8543 OB Junction'], '-'));
        $r = AddressLandmark::composeResult(['Naic Public Market'], "Naic Public Market, near Jekep's");
        $this->assertSame(["near Naic Public Market, near Jekep's", [0 => 'inside_landmark'], 'added'], [$r['address'], $r['dropped'], $r['result']]);
        $this->assertSame('kept', AddressLandmark::composeResult(['Rizal St near Jollibee'], 'Jollibee')['result']);
    }

    public function test_S_313_PK5_H_an_astra_form_line_of_245_characters_with_a_landmark_is_not_cut_and_says_no_room(): void
    {
        $address = trim(str_repeat('Sampaguita ', 21)) . ' Rizal'; // 236
        $form = ['house_number' => '', 'purok_sitio' => 'Purok 5', 'address' => $address, 'landmark' => 'malapit sa Brgy. Hall ng Bungad'];
        $line = 'Purok 5, ' . $address;
        $this->assertSame(245, mb_strlen($line));

        $r = AstraAddressRules::composeAddressResult($form);
        $this->assertSame(['address' => $line, 'dropped' => [], 'result' => 'no_room'], $r);
        $this->assertSame($line, AstraAddressRules::composeAddress($form));
    }

    public function test_S_313_PK5_the_cap_never_leaves_half_a_landmark_word_or_eats_the_line(): void
    {
        // 230 + ", near " fits, the landmark is cut at a word the way apply cuts it.
        $line = str_repeat('a', 230);
        $this->assertSame(['address' => $line . ', near Brgy. Hall', 'dropped' => [], 'result' => 'added'], AddressLandmark::composeResult([$line], 'Brgy. Hall'));
        $this->assertSame(AddressLandmark::apply($line, 'Brgy. Hall')['address'], AddressLandmark::compose([$line], 'Brgy. Hall'));
        // Ang cap ay kumakain lang ng landmark: no_room, buo ang line.
        $line = str_repeat('b', 238);
        $this->assertSame(['address' => $line, 'dropped' => [], 'result' => 'no_room'], AddressLandmark::composeResult([$line], 'Covered Court ng Brgy'));
        // Mga bahaging lampas na sa cap: pinuputol (cap), at nakatala ang bahaging nawala.
        $r = AddressLandmark::composeResult([str_repeat('Z', 300), 'Rizal St'], null);
        $this->assertSame([str_repeat('Z', 250), [0 => 'cut', 1 => 'cap']], [$r['address'], $r['dropped']]);
    }

    // ── PK-2 ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('sitios')]
    public function test_S_313_PK2_a_purok_word_keeps_a_value_named_like_a_place(string $purok, string $expected, array $dropped): void
    {
        $form = FormAddress::read(self::form(null, $purok, 'Rizal St', 'San Jose', 'Batangas City', 'Batangas'));
        $e = FormAddress::composeExplained($form);

        $this->assertSame($expected, $e['address']);
        $this->assertSame($dropped, $e['dropped']);
    }

    public static function sitios(): array
    {
        return [
            'Sitio San Jose'                  => ['Sitio San Jose', 'Sitio San Jose, Rizal St', []],
            'Purok Batangas (the city)'       => ['Purok Batangas', 'Purok Batangas, Rizal St', []],
            'Zone San Jose'                   => ['Zone San Jose', 'Zone San Jose, Rizal St', []],
            'Sitio San Jose, San Jose, Batangas' => ['Sitio San Jose, San Jose, Batangas', 'Sitio San Jose, Rizal St', []],
            'bare San Jose'                   => ['San Jose', 'Rizal St', ['purok_sitio' => 'place']],
            'bare Brgy. San Jose'             => ['Brgy. San Jose', 'Rizal St', ['purok_sitio' => 'place']],
            'bare Batangas City'              => ['Batangas City', 'Rizal St', ['purok_sitio' => 'place']],
        ];
    }

    // ── PK-3 ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_S_313_PK3_explain_names_every_dropped_part_and_its_reason_without_text(): void
    {
        $e = FormAddress::composeExplained(FormAddress::read(self::form('N/A', 'Prk. 5', 'Prk. 5, Rizal St, Lahug')), 'chapel');

        $this->assertSame('Prk. 5, Rizal St, near chapel', $e['address']);
        $this->assertSame(['house_number' => 'placeholder', 'purok_sitio' => 'duplicate'], $e['dropped']);
        $this->assertSame(['address'], $e['trimmed']);
        $this->assertSame(['house_number', 'purok_sitio', 'address', 'brgy', 'city', 'province'], $e['read']);
        $this->assertSame('added', $e['result']);

        $long = FormAddress::composeExplained(FormAddress::read(self::form(null, 'Purok 5', trim(str_repeat('Sampaguita ', 22)))), 'chapel');
        $this->assertSame(['landmark' => 'no_room'], $long['dropped']);
    }

    // ── PK-1 (pure) ────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('found')]
    public function test_S_313_PK1_find_purok(string $cxd, string $chat, array $purok, string $source, array $dropped = []): void
    {
        $form = FormAddress::read($cxd);

        $this->assertSame(['purok' => $purok, 'source' => $source, 'dropped' => $dropped], FormAddress::findPurok($form, $cxd, $chat, ['LAHUG', 'CEBU-CITY', 'CEBU']));
    }

    public static function found(): array
    {
        $old = "- Name: Ana Cruz\n- Brgy: Lahug\n- City: Cebu City\n- Province: Cebu";

        return [
            'form Purok/Sitio first'         => [self::form('12', 'Purok 5', 'Rizal St'), 'purok 7 po', ['Purok 5'], 'form_purok'],
            'one-line Prk 5'                 => [$old . "\n- Address: Prk 5 Rizal St", '', ['Prk 5'], 'details'],
            'one-line P-5'                   => [$old . "\n- Address: P-5 Rizal St", '', ['P-5'], 'details'],
            'one-line Purok No. 5'           => [$old . "\n- Address: Purok No. 5, Rizal", '', ['Purok No. 5'], 'details'],
            'one-line So. Malipayon'         => [$old . "\n- Address: So. Malipayon, Rizal", '', ['So. Malipayon'], 'details'],
            'one-line purok and zone'        => [$old . "\n- Address: Purok 3 Zone 2 Rizal", '', ['Purok 3', 'Zone 2'], 'details'],
            'one-line named purok'           => [$old . "\n- Address: Purok Mabini St 4", '', ['Purok Mabini'], 'details'],
            'details over the chat'          => [$old . "\n- Address: Prk 5 Rizal St", 'purok 7', ['Prk 5'], 'details'],
            'chat purok 3 lang po kami'      => [$old, 'purok 3 lang po kami, malapit sa school', ['Purok 3'], 'chat'],
            'chat sitio san roque po'        => [$old, 'sitio san roque po kami', ['Sitio san roque'], 'chat'],
            'chat Purok V'                   => [$old, 'Purok V', ['Purok V'], 'chat'],
            'chat same purok twice'          => [$old, "purok 3\nPrk. 3 po", ['Purok 3'], 'chat'],
            'chat P500 is a price'           => [$old, 'P500 po ba? P5 lang', [], ''],
            'chat so. is not sitio'          => [$old, 'so. ayun po', [], ''],
            'chat prk name is not read'      => [$old, 'pk kita', [], ''],
            'chat zone without a number'     => [$old, 'time zone po', [], ''],
            'chat a landmark purok'          => [$old, 'malapit sa purok 5 chapel', [], '', ['landmark' => 1]],
            'chat two puroks'                => [$old, 'purok 3 ay purok 4', [], 'chat', ['conflict' => 1]],
            'chat the barangay as a purok'   => [$old, 'Purok Lahug', ['Purok Lahug'], 'chat'],
            'name and phone lines skipped'   => ["- Name: Purok Juan\n- Phone Number: 09171234567\n- Brgy: Lahug", '', [], ''],
            'landmark line skipped'          => [$old . "\n- Landmark: Purok 5 chapel", '', [], ''],
        ];
    }

    #[DataProvider('labels')]
    public function test_S_313_FIX_find_purok_never_returns_a_bare_label(string $cxd, array $purok): void
    {
        $r = FormAddress::findPurok(FormAddress::read($cxd), $cxd, '', ['SAN JOSE', 'BATANGAS-CITY', 'BATANGAS']);

        $this->assertSame($purok, $r['purok']);
        foreach ($r['purok'] as $p) $this->assertTrue(FormAddress::isPurokValue($p), $p);
    }

    public static function labels(): array
    {
        $f = fn (array $lines) => implode("\n", ['- Name: Ana Cruz', ...$lines, '- Brgy: San Jose', '- City: Batangas City', '- Province: Batangas']);

        return [
            'Purok/Sitio is the barangay'      => [$f(['- Purok/Sitio: San Jose', '- Address: Rizal St']), []],
            'Purok/Sitio NA'                   => [$f(['- Purok/Sitio: NA', '- Address: Rizal St']), []],
            'Purok/Sitio N/A'                  => [$f(['- Purok/Sitio: N/A', '- Address: Rizal St']), []],
            'Purok/Sitio empty'                => [$f(['- Purok/Sitio:', '- Address: Rizal St']), []],
            'House Number label'               => [$f(['- House Number: Purok', '- Address: Rizal St']), []],
            'unknown label, place value'       => [$f(['- Sitio/Purok: San Jose', '- Address: Rizal St']), []],
            'unknown label, NA value'          => [$f(['- Zone: NA', '- Address: Rizal St']), []],
            'unknown label, real value'        => [$f(['- Sitio/Purok: Purok 5', '- Address: Rizal St']), ['Purok 5']],
            'Purok label with a number'        => [$f(['- Purok No.: 5', '- Address: Rizal St']), ['Purok No. 5']],
            'next line value'                  => [$f(['- Purok/Sitio:', 'Purok 5', '- Address: Rizal St']), ['Purok 5']],
            'one-line Address keeps its purok' => [$f(['- Address: Prk 5 Rizal St']), ['Prk 5']],
            'earlier block real, last N/A'     => [$f(['- Purok/Sitio: Purok 5', '- Purok/Sitio: N/A']), ['Purok 5']],
        ];
    }

    #[DataProvider('bareLabels')]
    public function test_S_313_FIX_keep_purok_refuses_a_bare_label(string $label): void
    {
        $this->assertFalse(FormAddress::isPurokValue($label));
        $this->assertSame(['address' => 'Rizal St', 'result' => 'none'], FormAddress::keepPurok('Rizal St', $label));
    }

    public static function bareLabels(): array
    {
        $list = ['Sitio:', 'Purok:', 'Zone:', 'Sitio', 'Purok', 'Purok/Sitio:', 'Purok No.:', 'Sitio: ', 'Purok -', 'Sitio: NA', 'Purok: N/A', 'Prk.', 'Zone: -'];

        return array_combine($list, array_map(fn ($p) => [$p], $list));
    }

    public function test_S_313_PK1_a_zone_equal_to_the_barangay_is_a_place(): void
    {
        $cxd = "- Name: Ana\n- Brgy: Zone 1\n- City: Cebu City\n- Address: Rizal St";

        $this->assertSame(['purok' => [], 'source' => '', 'dropped' => ['place' => 1]],
            FormAddress::findPurok(FormAddress::read($cxd), $cxd, 'zone I po', ['ZONE 1', 'CEBU-CITY', 'CEBU']));
    }

    // ── PK-4 (pure) ────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('landmarks')]
    public function test_S_313_PK4_chat_landmark(string $chat, string $landmark, ?string $why): void
    {
        $form = FormAddress::read(self::form(null, null, 'Rizal St'));

        $this->assertSame(['landmark' => $landmark, 'dropped' => $why], FormAddress::chatLandmark($form, $chat, ['LAHUG', 'CEBU-CITY', 'CEBU']));
    }

    public static function landmarks(): array
    {
        return [
            'tapat ng'          => ['tapat ng Mercury Drug', 'Mercury Drug', null],
            'malapit sa, po'    => ['malapit sa school po', 'school', null],
            'likod ng'          => ['likod ng simbahan', 'simbahan', null],
            'katabi ng'         => ['katabi ng 7-Eleven, salamat', '7-Eleven', null],
            'beside the'        => ['beside the barangay hall', 'barangay hall', null],
            'in front of'       => ['in front of Jollibee', 'Jollibee', null],
            'near po sa may'    => ['near po sa may plaza', 'plaza', null],
            'malapit lang po'   => ['malapit lang po', '', null],
            'malapit sa amin'   => ['malapit sa amin', '', 'no_place'],
            'near here'         => ['near here', '', 'no_place'],
            'two phrases'       => ['malapit sa school, tapat ng Mercury Drug', '', 'conflict'],
            'the barangay'      => ['malapit sa Lahug', '', 'place'],
            'the city'          => ['near Cebu City', '', 'place'],
            'a placeholder'     => ['malapit sa N/A', '', 'no_place'],
            'a long clause'     => ['malapit sa bahay ng tita ko na may tindahan sa kanto', '', 'too_long'],
            'nearby is no key'  => ['nearby lang', '', null],
            'a time, not a place' => ['malapit sa pasko po', '', 'no_place'],
        ];
    }

    private static function form(?string $house, ?string $purok, ?string $address, string $brgy = 'Lahug', string $city = 'Cebu City', string $prov = 'Cebu'): string
    {
        $lines = ['- Name: Ana Cruz', '- Phone Number: 09171234567'];
        if ($house !== null) $lines[] = '- House Number: ' . $house;
        if ($purok !== null) $lines[] = '- Purok/Sitio: ' . $purok;
        if ($address !== null) $lines[] = '- Address: ' . $address;
        array_push($lines, '- Brgy: ' . $brgy, '- City: ' . $city, '- Province: ' . $prov);

        return implode("\n", $lines);
    }
}

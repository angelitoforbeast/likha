<?php

namespace Tests\Feature\NightRun;

use App\Services\AstraAddressRules;
use App\Services\MacroChecker;

/**
 * Spec 347, amendment 2: ang barangay na kinumpirma ng alinman sa dalawang text check, ang salungatan kapag walang tumugmang
 * city, at ang mga hangganan. Pure na pasya; ang list ay ang totoong jnt_address.txt; gawa-gawa ang mga customer.
 */
class AstraOwnCheckReviewTest extends NightAstraTestCase
{
    private const ROW = ['FULL NAME' => 'Juan Dela Cruz', 'PHONE NUMBER' => '9171234567', 'ADDRESS' => '12 Sampaguita St',
        'PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'ALICIA'];

    private static ?array $maps = null;

    private function maps(): array
    {
        return self::$maps ??= MacroChecker::loadAddressMaps();
    }

    /** Ang code sa lumang at bagong rules. @param array $in chat, history, customer_blocks, at row, jnt o confidence */
    private function codes(array $place, array $in): array
    {
        $out = [];
        foreach (['old', 'new'] as $rules) {
            $answer = [
                'form' => ['name' => '', 'phone' => '09171234567', 'house_number' => '', 'purok_sitio' => '', 'address' => '', 'landmark' => '', 'price' => '', 'quantity' => '',
                    'province' => $place[0], 'city' => $place[1], 'brgy' => $place[2]],
                'jnt' => array_combine(['province', 'city', 'barangay'], $in['jnt'] ?? ['', '', '']), 'intent' => 'order', 'issues' => [],
                'needs_human' => true, 'human_reason' => 'hindi makita', 'human_kind' => 'other', 'confidence' => $in['confidence'] ?? 'low', 'evidence' => '',
            ];
            $d = AstraAddressRules::decide(['rules' => $rules, 'answer' => $answer, 'row' => ($in['row'] ?? []) + self::ROW, 'chat' => $in['chat'] ?? 'order po',
                'history' => $in['history'] ?? '', 'customer_blocks' => $in['customer_blocks'] ?? '', 'maps' => $this->maps(), 'list_crc' => 0],
                fn () => ['hard' => [], 'soft' => []], fn () => true);
            // Ang row ay ✅ at buo, at si Astra ay walang buong lugar: ang sangay ng needsHuman, na hindi kailanman PROCEED.
            $this->assertSame(['✅', true, null, false], [$d['status_code'], $d['all_filled'], $d['line'], $d['proceed']], $rules);
            $out[] = $d['code'];
        }

        return $out;
    }

    // ---- Ruling 2 -----------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array, 1: array, 2: string}> ang form, ang text, ang code sa dalawang rules */
    public static function barangays(): array
    {
        $batasan = ['Metro Manila', 'Quezon City', 'Batasan Hills'];
        $guarded = ['METRO-MANILA', 'QUEZON-CITY', 'BATASAN HILLS'];
        $isit = ['Abra', 'Dolores', 'Isit'];

        return [
            'the customer moved from another barangay' => [$batasan, ['chat' => "Brgy Commonwealth, Quezon City\nBrgy Batasan Hills pala"], 'TO FIX'],
            'a street named like another barangay' => [$batasan, ['chat' => '12 Commonwealth Ave, Brgy Batasan Hills, Quezon City'], 'TO FIX'],
            'another barangay in the history' => [$batasan, ['chat' => 'Brgy Batasan Hills, Quezon City', 'history' => 'Brgy Commonwealth'], 'TO FIX'],
            'another barangay in a customer block' => [$batasan, ['chat' => 'Brgy Batasan Hills, Quezon City', 'customer_blocks' => 'Brgy: Commonwealth'], 'TO FIX'],
            'only an old order names it (a limit)' => [$batasan, ['chat' => 'Quezon City', 'history' => 'Brgy Batasan Hills'], 'TO FIX'],
            'a one-character name' => [['Albay', 'Malilipot', 'Barangay 5'], ['chat' => 'Barangay 5, Malilipot, Albay'], 'TO FIX'],
            'a label with a dot' => [['Ilocos Norte', 'Laoag City', 'BGY. NO. 46'], ['chat' => 'BGY. NO. 46, Laoag City, Ilocos Norte'], 'TO FIX'],
            'only mentions(), in the history' => [$batasan, ['chat' => 'Quezon City', 'history' => "Brgy Commonwealth\nBrgy Batasan Hills pala"], 'TO FIX'],
            'only mentions(), in a customer block' => [$batasan, ['chat' => 'Quezon City', 'customer_blocks' => "Brgy Commonwealth\nBrgy Batasan Hills pala"], 'TO FIX'],
            'only the AI gave it' => [$batasan, ['chat' => 'Quezon City, Metro Manila'], 'Barangay'],
            'only the AI gave it, and the guard removed it' => [$batasan, ['chat' => 'Quezon City, Metro Manila', 'jnt' => $guarded, 'confidence' => 'medium'], 'Barangay'],
            'not in the list' => [['Metro Manila', 'Quezon City', 'Testing Uno'], ['chat' => 'Brgy Testing Uno, Quezon City'], 'Barangay'],
            'blank' => [['Metro Manila', 'Quezon City', ''], ['chat' => 'Brgy Batasan Hills, Quezon City'], 'Barangay'],
            // Ang bawat isa ay kumpirmado ng ISANG bahagi lang ng check (may ibang barangay sa text, o mali ang sulat nito).
            'only mentions() of the form wording' => [['Abra', 'Dolores', 'Is-it'], ['chat' => 'dati Brgy Calumbaya, ngayon Brgy Is-it'], 'TO FIX'],
            'only mentions() of the list label' => [['Abra', 'Dolores', 'Is-it'], ['chat' => 'dati Brgy Calumbaya, ngayon Brgy Isit'], 'TO FIX'],
            'only a near match' => [['Metro Manila', 'Quezon City', 'Commonwealth'], ['chat' => 'Brgy Comonwealth, Quezon City'], 'TO FIX'],
            'only a near match of the form wording' => [['Abra', 'Dolores', 'BA YAAN'], ['chat' => 'Brgy baa yaan, Dolores'], 'TO FIX'],
            'the texts are joined with a line break' => [$isit, ['chat' => 'dati Brgy Calumbaya, ngayon Brgy Isit', 'history' => 'po salamat'], 'TO FIX'],
        ];
    }

    /** @dataProvider barangays */
    public function test_S_347_1_3_either_text_check_confirms_the_barangay_in_both_rule_sets(array $place, array $in, string $code): void
    {
        $this->assertSame([$code, $code], $this->codes($place, $in));
    }

    // ---- Ruling 3 -----------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string, 2: array, 3: string}> province, city, ang bahagi ng line, ang code */
    public static function conflicts(): array
    {
        $qc = ['METRO-MANILA', 'QUEZON-CITY'];
        $mm = ['METRO-MANILA', ''];
        $none = ['', ''];
        $cavite = ['CAVITE', ''];

        return [
            // Ang line ay may city, at walang tumugmang city ang form.
            'QC, the line has the city' => ['Metro Manila', 'QC', $qc, 'TO FIX'],
            'QC, no line' => ['Metro Manila', 'QC', $none, 'City and Barangay'],
            'QC, no province, no line' => ['', 'QC', $none, 'Full Address'],
            'Makatti, the line has Quezon City' => ['Metro Manila', 'Makatti', $qc, 'TO FIX'],
            'Makatti, no line' => ['Metro Manila', 'Makatti', $none, 'City and Barangay'],
            'no city, the line has the city' => ['Metro Manila', '', $qc, 'TO FIX'],
            'nothing written, the line has the city' => ['', '', $qc, 'TO FIX'],
            // Ang line ay may province lang.
            'the province of the line is the same' => ['NCR', 'QC', $mm, 'City and Barangay'],
            'no city, the province of the line is the same' => ['Metro Manila', '', $mm, 'City and Barangay'],
            'the province of the form is blank' => ['', 'QC', $mm, 'TO FIX'],
            'nothing written, the line has a province' => ['', '', $mm, 'TO FIX'],
            'the province of the form is misspelled' => ['Metro Manla', 'QC', $mm, 'TO FIX'],
            'the province of the form is another one' => ['Cebu', 'QC', $mm, 'TO FIX'],
            'Dasma, Region IV-A, the line has Cavite' => ['Region IV-A', 'Dasma', $cavite, 'TO FIX'],
            'Dasma, Region IV-A, no line' => ['Region IV-A', 'Dasma', $none, 'Full Address'],
            // Ang mga bahagi ng city na may kuwit.
            'a part is a city of another province' => ['Metro Manila', 'Novaliches, Cebu City', $none, 'TO FIX'],
            'a part is a city the list files under another province' => ['Maguindanao', 'Novaliches, Cotabato City', $none, 'TO FIX'],
            'a part is that city, and the province of the list' => ['Cotabato', 'Novaliches, Cotabato City', $none, 'City and Barangay'],
            'a part is a city of the same province' => ['Cebu', 'Novaliches, Cebu City', $none, 'City and Barangay'],
            'a part is a city, no province' => ['', 'Novaliches, Cebu City', $none, 'Full Address'],
            'a part is a city, the province cannot be read' => ['Atlantis', 'Novaliches, Cebu City', $none, 'Full Address'],
            'a part agrees' => ['Metro Manila', 'Novaliches, Quezon City', $none, 'City and Barangay'],
            'a part is another province' => ['Metro Manila', 'Novaliches, Laguna', $none, 'TO FIX'],
            'a part is another province, written another way' => ['Metro Manila', 'Novaliches, Iloilo Province', $none, 'TO FIX'],
            'a part is the same province' => ['Laguna', 'Novaliches, Laguna', $none, 'City and Barangay'],
            'two parts are two cities' => ['', 'Novaliches, Cebu City, Davao City', $none, 'TO FIX'],
            'two parts are two cities of one province' => ['Metro Manila', 'Novaliches, Quezon City, Pasig', $none, 'TO FIX'],
            'the same city twice' => ['Metro Manila', 'Novaliches, Pasig, Pasig', $none, 'City and Barangay'],
            'two parts are two provinces' => ['', 'Novaliches, Laguna, Cebu', $none, 'TO FIX'],
            'a province, then a city of another one' => ['', 'Novaliches, Laguna, Cebu City', $none, 'TO FIX'],
            'a city, then another province' => ['', 'Novaliches, Davao City, Laguna', $none, 'TO FIX'],
            'a city, then its own province' => ['', 'Novaliches, Cebu City, Cebu', $none, 'Full Address'],
            'a part is in more than one place' => ['', 'Novaliches, San Jose', $none, 'TO FIX'],
            'the first part is another province' => ['Metro Manila', 'Laguna, Novaliches', $none, 'TO FIX'],
            'the first part is the same province' => ['Laguna', 'Laguna, Novaliches', $none, 'City and Barangay'],
            'a province as the city, no comma' => ['Metro Manila', 'Laguna', $none, 'City and Barangay'],
            'the province chooses the city of a part' => ['Antique', 'Novaliches, Pandan', $none, 'City and Barangay'],
            'a part that is a province and a city name is the province' => ['Quezon', 'Novaliches, Quezon', $none, 'City and Barangay'],
            'a part that is a province, and a town name in other provinces' => ['', 'Novaliches, Rizal', $none, 'Full Address'],
            'blank parts' => ['Metro Manila', 'Novaliches, , ', $none, 'City and Barangay'],
            'a part that cannot be read' => ['Metro Manila', 'Novaliches, Bayan', $none, 'City and Barangay'],
            // May tumugmang city: ang dating mga salungatan.
            'the same city name in two provinces' => ['', 'Pandan', $none, 'TO FIX'],
            'the same city name, the province chooses' => ['Antique', 'Pandan', $none, 'Barangay'],
            'the same city name, a wrong province' => ['Cebu', 'Pandan', $none, 'TO FIX'],
            'a city with no province' => ['', 'Davao City', $none, 'Barangay'],
            'a city with a wrong province' => ['Cebu', 'Quezon City', $none, 'TO FIX'],
            'the same city name, another province in the line' => ['Catanduanes', 'Pandan', ['ANTIQUE', 'PANDAN'], 'TO FIX'],
        ];
    }

    /** @dataProvider conflicts */
    public function test_S_347_1_6_a_conflict_stays_to_fix_and_the_rest_follows_the_table(string $province, string $city, array $line, string $code): void
    {
        // Ang row ay may wastong lugar na tugma sa bahagi ng line, kaya ✅ ito pagkatapos ng sulat ni Astra.
        $row = match (implode('|', $line)) {
            'CAVITE|' => ['PROVINCE' => 'CAVITE', 'CITY' => 'DASMARINAS-CITY', 'BARANGAY' => 'BUROL'],
            'ANTIQUE|PANDAN' => ['PROVINCE' => 'ANTIQUE', 'CITY' => 'PANDAN', 'BARANGAY' => 'ARACAY'],
            default => [],
        };

        $this->assertSame([$code, $code], $this->codes([$province, $city, 'Testing Uno'], ['jnt' => [...$line, ''], 'row' => $row]));
    }

    /** Ang lugar na hindi nakita na kasama ang province ay hindi rin nakikita nang wala ito: nagdaragdag o pumipili lang ang province. */
    public function test_S_347_1_6_a_city_not_found_with_the_province_is_not_found_without_it(): void
    {
        $mc = new MacroChecker();
        $ask = fn (string $city, string $province): array => $mc->mapResolvedToList(['province' => $province, 'city' => $city, 'province_aliases' => [], 'confidence' => 'high'], $this->maps());
        $checked = 0;
        foreach (['Novaliches', 'QC', 'Dasma', 'Makatti', 'Manila', 'San Hose', 'Pandann', 'Cebu Cty', 'Naga Camarines', 'Nowhere City'] as $city) {
            foreach (['Metro Manila', 'Cebu', 'Region IV-A', 'Atlantis', 'Antique', 'Camarines Sur'] as $province) {
                $with = $ask($city, $province);
                if ($with['city'] !== null || $with['city_ambiguous']) continue;
                $without = $ask($city, '');
                $this->assertSame([null, false], [$without['city'], $without['city_ambiguous']], "$city, $province");
                $checked++;
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    // ---- Mga hangganan --------------------------------------------------------------------------------------------------

    public function test_S_347_1_2_a_value_of_exactly_120_characters_is_checked_and_121_is_to_fix(): void
    {
        foreach ([120 => ['Barangay', 'City and Barangay', 'Full Address'], 121 => ['TO FIX', 'TO FIX', 'TO FIX']] as $length => $codes) {
            $long = str_repeat('ñ', $length);
            $this->assertSame([$codes[0], $codes[0]], $this->codes(['Metro Manila', 'Quezon City', $long], []), "barangay, $length");
            $this->assertSame([$codes[1], $codes[1]], $this->codes(['Metro Manila', $long, 'X'], []), "city, $length");
            $this->assertSame([$codes[2], $codes[2]], $this->codes([$long, '', 'X'], []), "province, $length");
        }
    }
}

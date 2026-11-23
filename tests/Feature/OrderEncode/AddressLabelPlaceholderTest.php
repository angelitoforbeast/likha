<?php

namespace Tests\Feature\OrderEncode;

use App\Services\AddressLandmark;
use App\Services\AddressLine;
use App\Services\OrderEncode\Checker;
use App\Services\OrderEncode\Steps;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Spec 312 NA-1 at NA-2 (ang checker): ang label lang ng field ("Address:", "Street:", "House No.:"), bantas o filler ay
 * walang address, at ang finalize ng checker ay kumukuha nito sa usapan gaya ng blangkong address. Fake ang OpenAI.
 */
class AddressLabelPlaceholderTest extends TestCase
{
    private Steps $steps;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->steps = new Steps(Fixtures::KEY);
    }

    #[DataProvider('labels')]
    public function test_S_312_NA1_H_a_label_or_filler_is_a_placeholder(string $value): void
    {
        $this->assertTrue(AddressLandmark::isPlaceholderAddress($value), $value);
    }

    public static function labels(): array
    {
        $list = [
            // ang listahan ng spec
            'Address:', 'Address Line 1:', 'Addr:', 'Street:', 'Purok:', 'House No.:', '-', '.', 'none', 'wala', 'N/A',
            // walang colon
            'Address', 'Address Line 1', 'Addr', 'Street', 'Purok', 'House No.',
            // ang nakita sa Incepxion (Why) at mga kahawig
            'n/a', 'address line 1: not provided', 'Address: N/A', 'Address: -', 'Street: none', 'Purok: wala', 'House Number:', 'House #:',
            'Purok/Sitio:', 'Sitio:', 'Complete Address:', 'Full Address:', 'Address Line 1: -', 'Landmark:', 'Address: Address:',
        ];

        return array_combine($list, array_map(fn ($p) => [$p], $list));
    }

    #[DataProvider('labelVariants')]
    public function test_S_312_NA1_E_case_and_spacing_variants_are_placeholders(string $value): void
    {
        $this->assertTrue(AddressLandmark::isPlaceholderAddress($value), $value);
    }

    public static function labelVariants(): array
    {
        $list = ['  ADDRESS : ', 'address line 1 :', 'Address :', 'STREET:', 'purok :', "Address:\n", 'ADDR.:', 'house no :', 'Address  Line  1 :'];

        return array_combine(array_map(fn ($p) => json_encode($p), $list), array_map(fn ($p) => [$p], $list));
    }

    #[DataProvider('realShort')]
    public function test_S_312_NA1_H_a_real_short_address_stays_real(string $value): void
    {
        $this->assertFalse(AddressLandmark::isPlaceholderAddress($value), $value);
    }

    public static function realShort(): array
    {
        $list = [
            // ang listahan ng spec
            'Purok 3', 'Blk 2 Lot 5', 'Zone 1', '123', 'Sitio Ilaya',
            // may label pero may laman, at mga kahawig
            'Address: Purok 3', 'Street: Rizal St', 'Purok: 3', 'House No. 12', 'Lot 5', 'St. Peter St', 'Street 5', 'Landmark: near chapel',
            'Purok Sampaguita', 'Address Line 1: Blk 9', 'Prk. 4', 'Holy Spirit, Quezon City',
        ];

        return array_combine($list, array_map(fn ($p) => [$p], $list));
    }

    /**
     * Amendments 312-1 at 312-2: ang uri ng ADDRESS (AddressLine::classify) sa lugar ng row na Lahug, Cebu City, Cebu (gaya ng
     * J&T label: "LAHUG (POB.)", "CEBU-CITY", "CEBU"). Ang mga anyo ay ang nakita sa 7 araw ng PROCEED (B = barangay, C =
     * city, P = province, s = 1–2 letra): "address line 1:", "B, wala", "B na B", "s B", "B-s", "s&s", "address line 1: 9, B",
     * "B C P".
     */
    #[DataProvider('classes')]
    public function test_S_312_A2_every_shape_gets_its_class(string $address, string $class): void
    {
        $this->assertSame($class, AddressLine::classify($address, 'LAHUG (POB.)', 'CEBU-CITY', 'CEBU'), json_encode($address, JSON_UNESCAPED_UNICODE));
    }

    public static function classes(): array
    {
        $table = [
            'label' => ['Address:', 'address line 1:', 'Address Line 1:', 'address line 1: -', 'Address: .', 'Street', 'Purok', 'House No.:',
                'Address: N/A', '  ADDRESS : ', 'Address: Address:',
                // amendment 312-3: ang listahan ng live na data
                'landmark:', 'address: landmark', 'house number, purok/sitio, landmark', 'house number: purok/sitio: address: landmark:', 'house number',
                'Landmark', 'LANDMARK:', 'No address line found'],
            'filler' => ['n/a', 'N/A', 'wala', 'none', '[n/a]', 'Lahug, wala', 'Lahug na Lahug', 'same', 'test', 'null', 'Wala po', '[not provided]',
                'no address line provided.', 'na',
                // amendment 312-3: ang listahan ng live na data, ang mga prefix at ang tala sa bracket
                '(wala po)', '(not provided)', '[missing]', '[kulang]', '[please provide]', 'hindi pa ibinigay', '[hindi pa ibinigay]', '[hindi ibinigay]',
                '[walang ibinigay]', '[walang nakalagay]', '(walang nakalagay)', '[walang na-mention]', '[walang namention]', '(walang namention)',
                'wala pong namention', '(wala pong namention)', 'wala pong nabanggit', '(walang nabanggit)', '[walang nabanggit]', 'not found inc details',
                'Not found in details', 'not found sa chat', 'no address line 1 or landmark provided.', 'no address provided by customer',
                'cannot proceed', 'CANNOT PROCEED', '[kulang na detalye]', '(customer di nagbigay)'],
            'punctuation' => ['-', '?', '*', '---', '#', '.', '...', '. . .', '😊', '🏠📍', '/', '***'],
            'fragment' => ['ab Lahug', 'Lahug-ab', 'a&b', 'x', 'q Cebu City', 'xy'],
            'label_plus_location' => ['address line 1: 9, Lahug', 'Address: Lahug', 'address line 1: 9', 'Address: Cebu City, Cebu'],
            'location_only' => ['Lahug', 'Lahug Lahug', 'Cebu City', 'Lahug Cebu City', 'Lahug, Cebu City', 'Lahug Cebu City Cebu', 'Brgy Lahug',
                'Brgy. Lahug, Cebu City', 'LAHUG (POB.)', 'Cebu City, Cebu', 'Barangay Lahug'],
            'real' => ['Purok 3', 'Blk 2 Lot 5', 'Zone 1', '123', '9', 'Sitio Ilaya', 'near chapel', 'tapat ng school', 'Rizal St', 'Phase 2', 'Unit 4B',
                'Purok Lahug', 'Rizal St, Lahug', 'Purok: 3', 'address line 1: Rizal St', 'no address line, near chapel', 'Address: Purok 3',
                '(P7) Pido St.', 'Mabini', 'Mabini Mabini', 'Juana Osmeña St', 'Zone 2, Lahug, Cebu City', '#45 Mango St', 'Gorordo Avenue',
                'likod ng simbahan', 'Prk. 4', 'Purok Sampaguita', 'Sitio Malipayon', 'Villa Aurora', 'St. Peter St'],
            'empty' => ['', '   '],
        ];
        $rows = [];
        foreach ($table as $class => $values) {
            foreach ($values as $v) $rows[$class . ' ' . json_encode($v, JSON_UNESCAPED_UNICODE)] = [$v, $class];
        }

        return $rows;
    }

    #[DataProvider('classes')]
    public function test_S_312_A2_is_real_follows_the_class_and_the_location_only_setting(string $address, string $class): void
    {
        $allow = AddressLine::isReal($address, 'LAHUG (POB.)', 'CEBU-CITY', 'CEBU', 'allow');
        $fix = AddressLine::isReal($address, 'LAHUG (POB.)', 'CEBU-CITY', 'CEBU', 'fix');

        $this->assertSame([$class === 'real' || $class === 'location_only', $class === 'real'], [$allow, $fix], json_encode($address, JSON_UNESCAPED_UNICODE));
    }

    public function test_S_312_A2_without_the_row_places_a_place_name_is_a_word(): void
    {
        // Walang lugar ang row (hindi pa alam): ang "Lahug" ay salitang 3+ letra; ang gate ay may lugar.
        $this->assertSame('real', AddressLine::classify('Lahug'));
        $this->assertSame('location_only', AddressLine::classify('Holy Spirit, Quezon City', 'HOLY SPIRIT', 'QUEZON-CITY', 'METRO-MANILA'));
        $this->assertSame('location_only', AddressLine::classify('Quezon, Metro Manila', 'HOLY SPIRIT', 'QUEZON-CITY', 'METRO-MANILA'));
        $this->assertSame('real', AddressLine::classify('Commonwealth Ave, Holy Spirit', 'HOLY SPIRIT', 'QUEZON-CITY', 'METRO-MANILA'));
    }

    #[DataProvider('shapes')]
    public function test_S_312_A2_the_shape_for_the_server_count_has_no_customer_text(string $address, string $shape): void
    {
        $this->assertSame($shape, AddressLine::shape($address, 'LAHUG (POB.)', 'CEBU-CITY', 'CEBU'));
    }

    public static function shapes(): array
    {
        return [
            'label number place' => ['address line 1: 9, Lahug', 'L 9, B'], 'place place' => ['Lahug Cebu City', 'B C'], 'fragment' => ['ab Lahug', 's B'],
            'brgy' => ['Brgy Lahug', 'g B'], 'label' => ['Address:', 'L'], 'real' => ['Purok 3, Rizal St', 'w 9, w s'], 'all three' => ['Lahug, Cebu City, Cebu', 'B, C, P'],
        ];
    }

    /** Isang row na ✅ ang lugar (walang ibang tawag sa GPT); ang K ay ang usapan. */
    private function check(string $address, string $chat, array $answers = []): Checker
    {
        $seq = Http::sequence();
        foreach ($answers as $a) $seq->push(Fixtures::responses(json_encode($a)));
        Http::fake(['api.openai.com/v1/responses' => $seq]);
        $row = ['A' => '10:00 23-10-2026', 'B' => 'Ana Cruz', 'C' => '9171234567', 'D' => $address, 'E' => 'CEBU', 'F' => 'CEBU CITY', 'G' => 'LAHUG',
            'H' => '2 x TEA', 'I' => '499', 'J' => 'Page Uno', 'K' => "FB NAME: Ana Cruz\n" . $chat, 'L' => 'shop',
            'M' => 'Lahug, Cebu City, Cebu', 'N' => '', 'R' => '', 'S' => '', 'T' => '', 'U' => '', 'V' => '', 'W' => ''];
        $c = new Checker($row, Fixtures::locations(), Fixtures::gpt($this->steps), $this->steps);
        $c->run();

        return $c;
    }

    private function nameAddrStatus(): ?string
    {
        return array_column($this->steps->log, 'status', 'step')['name_addr'] ?? null;
    }

    #[DataProvider('labelAddresses')]
    public function test_S_312_NA2_H_a_label_address_is_filled_from_the_chat(string $label): void
    {
        $c = $this->check($label, 'Purok 3, Mabini St, Lahug, Cebu City', [['full_name' => 'Ana Cruz', 'address_line1' => 'Purok 3, Mabini St']]);

        $this->assertSame('Purok 3, Mabini St', $c->cells['D']);
        $this->assertSame('WROTE_NAMEADDR', $this->nameAddrStatus());
        $this->assertSame(1, $this->steps->requests());
    }

    public static function labelAddresses(): array
    {
        $list = ['Address:', 'Address Line 1:', 'address line 1: not provided', 'Street:', '  ADDRESS : '];

        return array_combine(array_map(fn ($p) => json_encode($p), $list), array_map(fn ($p) => [$p], $list));
    }

    public function test_S_312_NA2_N_a_label_with_only_places_in_the_chat_gets_no_address_from_the_checker(): void
    {
        // Ang AI ay walang address line (barangay, city at province lang ang nasa usapan); ang label ay hindi isinusulat bilang sagot.
        $c = $this->check('Address:', 'Lahug, Cebu City, Cebu', [['full_name' => 'Ana Cruz', 'address_line1' => '']]);

        $this->assertSame('NO_CHANGE', $this->nameAddrStatus());
        $this->assertTrue(AddressLandmark::isPlaceholderAddress($c->cells['D']), 'still no address line; the encode clears it (NoProceedWithoutAddressTest)');
    }

    public function test_S_312_NA2_a_label_answer_from_the_ai_is_never_written(): void
    {
        $c = $this->check('', 'Lahug, Cebu City, Cebu', [['full_name' => 'Ana Cruz', 'address_line1' => 'Address:']]);

        $this->assertSame('', $c->cells['D']);
        $this->assertSame('NO_CHANGE', $this->nameAddrStatus());
    }
}

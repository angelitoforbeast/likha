<?php

namespace Tests\Feature\NightRun;

use App\Services\AstraAddressRules;
use App\Services\MacroChecker;

/**
 * Spec 313 PK-5: ang form ni Astra na halos nasa cap na ang address line ay hindi pinuputol para sa landmark, at nakatala
 * sa evidence ang no_room. Pure na pasya (AstraAddressRules::decide), pasado ang ibang gate; gawa-gawa ang customer.
 */
class AstraLandmarkNoRoomTest extends NightAstraTestCase
{
    private const SIX = ['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY'];

    private static ?array $maps = null;

    private function decide(array $form): array
    {
        $answer = [
            'form' => array_replace(['name' => 'Juan Dela Cruz', 'phone' => '09171234567', 'house_number' => '', 'purok_sitio' => '', 'address' => '',
                'brgy' => 'Holy Spirit', 'city' => 'Quezon City', 'province' => 'Metro Manila', 'landmark' => '', 'price' => '', 'quantity' => ''], $form),
            'jnt' => ['province' => 'METRO-MANILA', 'city' => 'QUEZON-CITY', 'barangay' => 'HOLY SPIRIT'],
            'intent' => 'order', 'issues' => [], 'needs_human' => false, 'human_reason' => '', 'human_kind' => '', 'confidence' => 'high', 'evidence' => 'sinabi ng customer',
        ];

        return AstraAddressRules::decide([
            'rules' => 'new', 'answer' => $answer, 'row' => array_fill_keys(self::SIX, ''), 'chat' => 'Juan Dela Cruz 09171234567 Holy Spirit, Quezon City, Metro Manila',
            'history' => '', 'customer_blocks' => '', 'maps' => self::$maps ??= MacroChecker::loadAddressMaps(), 'list_crc' => 0,
        ], fn () => ['hard' => [], 'soft' => []]);
    }

    public function test_S_313_PK5_H_a_245_character_astra_line_with_a_landmark_is_not_cut_and_the_evidence_says_no_room(): void
    {
        $address = trim(str_repeat('Sampaguita ', 21)) . ' Rizal'; // 236
        $d = $this->decide(['purok_sitio' => 'Purok 5', 'address' => $address, 'landmark' => 'malapit sa Brgy. Hall ng Holy Spirit']);

        $this->assertSame('Purok 5, ' . $address, $d['updates']['ADDRESS'] ?? null);
        $this->assertSame(245, mb_strlen($d['updates']['ADDRESS']));
        $this->assertContains('ADDRESS: landmark no_room — buo ang address line, walang landmark', $d['evidence']);
        $this->assertTrue($d['proceed']);
    }

    public function test_S_313_PK5_a_short_astra_line_gets_its_landmark_as_today(): void
    {
        $d = $this->decide(['house_number' => '12', 'purok_sitio' => 'Purok 3', 'address' => 'Sampaguita St', 'landmark' => 'malapit sa chapel']);

        $this->assertSame('12, Purok 3, Sampaguita St, near chapel', $d['updates']['ADDRESS'] ?? null);
        $this->assertEmpty(array_filter($d['evidence'], fn ($e) => str_starts_with($e, 'ADDRESS: landmark')));
    }
}

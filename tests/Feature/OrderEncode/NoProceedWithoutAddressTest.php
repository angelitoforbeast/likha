<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Services\OrderEncode\FlowEncode;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 312: walang PROCEED sa encode kapag walang tunay na address line. Ang buong encode (Runner) na may fake na OpenAI:
 * ang address line ng STEP 3 ay ang $line, ang fill_missing ay $fill, at ang finalize ng checker ay ang name_addr.
 */
class NoProceedWithoutAddressTest extends LiveRowTestCase
{
    /** Ang form ng Bungad, Quezon City na blangko ang "Address:" (ang customer ay walang inilagay). */
    private const BLANK_ADDRESS = "- Name: Ana Cruz\n- Phone Number: 09171234567\n- Province: Metro Manila\n- City: Quezon City\n- Brgy: Bungad\n- Address:";

    private function answers(string $line, string $fill = '', array $nameAddr = ['full_name' => 'Ana Cruz', 'address_line1' => '']): void
    {
        Http::swap(new Factory(app('events')));
        Http::fake(['api.openai.com/v1/chat/completions' => function (Request $r) use ($line, $fill) {
            $text = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return Http::response(Fixtures::chat(str_contains($text, 'Extract Address Line 1') ? $line : (str_contains($text, 'Extract only the Address Line 1') ? $fill : '')));
        }]);
        $this->fakeGpt(['name_addr' => $nameAddr]);
    }

    private function row(): MacroOutput
    {
        return MacroOutput::sole();
    }

    public function test_S_312_NA4_H_a_label_from_the_ai_is_saved_as_an_empty_address(): void
    {
        $this->answers('Address:', 'Address:', ['full_name' => 'Ana Cruz', 'address_line1' => 'Address:']);

        $o = $this->liveOrder(self::BLANK_ADDRESS);

        $this->assertSame('PLACEHOLDER', $this->step($o, 'address_line1')['status'] ?? null);
        $this->assertSame('PLACEHOLDER', $this->step($o, 'fill_address_line_1')['status'] ?? null);
        $this->assertSame('', $o->outputs['address_line']);
        $this->assertSame('', (string) $this->row()->ADDRESS);
    }

    public function test_S_312_NA4_N_a_real_address_from_the_ai_is_saved_unchanged(): void
    {
        $this->answers('Blk 5 Lot 3, Mabini St');

        $o = $this->liveOrder(self::BLANK_ADDRESS);

        $this->assertSame('WROTE_ADDRESS_LINE1', $this->step($o, 'address_line1')['status'] ?? null);
        $this->assertSame('Blk 5 Lot 3, Mabini St', $this->row()->ADDRESS);
        $this->assertSame('PROCEED', $this->row()->STATUS);
    }

    public function test_S_312_NA2_H_a_label_address_is_filled_from_the_chat_and_can_proceed(): void
    {
        $this->answers('Address:', '', ['full_name' => 'Ana Cruz', 'address_line1' => 'Purok 3, Mabini St']);

        $o = $this->liveOrder(self::BLANK_ADDRESS, [4 => "Hi po, order ko 2 pcs\nPurok 3, Mabini St, Bungad, Quezon City"]);

        $this->assertSame('WROTE_NAMEADDR', $this->step($o, 'name_addr')['status'] ?? null);
        $this->assertSame('Purok 3, Mabini St', $this->row()->ADDRESS);
        $this->assertTrue($o->outputs['proceed']);
        $this->assertSame('PROCEED', $this->row()->STATUS);
    }

    public function test_S_312_NA3_H_a_label_with_no_address_anywhere_is_to_fix_with_the_reason(): void
    {
        $this->answers('Address:');

        $o = $this->liveOrder(self::BLANK_ADDRESS, [4 => 'Hi po, order ko 2 pcs. Bungad, Quezon City']);

        $row = $this->row();
        $this->assertSame('', (string) $row->ADDRESS);
        $this->assertNull($row->STATUS);
        $this->assertSame('TO FIX', $row->{'APP SCRIPT CHECKER'});
        $this->assertSame('HOLD R7: no address line', $row->{'AI ANALYZE'});
        $this->assertFalse($o->outputs['proceed']);
        $this->assertSame(['rule' => 'R7', 'reason' => 'no address line'], $o->outputs['hold']);
        $this->assertSame('HOLD:R7', $this->step($o, 'rule_hold')['status'] ?? null);
        $this->assertSame('address', FlowEncode::holdReason($o->outputs, ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => '',
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '9171234567'], null));
    }

    public function test_S_312_NA3_N_an_empty_address_is_to_fix_too(): void
    {
        $this->answers('');

        $o = $this->liveOrder(self::BLANK_ADDRESS);

        $this->assertNull($this->row()->STATUS);
        $this->assertSame('TO FIX', $this->row()->{'APP SCRIPT CHECKER'});
        $this->assertSame('R7', $o->outputs['hold']['rule'] ?? null);
    }

    public function test_S_312_NA3_H_a_real_address_proceeds_as_today(): void
    {
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($this->details());

        $this->assertTrue($o->outputs['proceed']);
        $this->assertNull($o->outputs['hold']);
        $this->assertSame('PROCEED', $this->row()->STATUS);
        $this->assertSame('✅', $this->row()->{'APP SCRIPT CHECKER'});
        $this->assertSame([], $this->step($o, 'rule_hold'));
    }

    /** Amendment 312-2: ang tuldok, emoji, filler at piraso ay laging hindi address line, kaya TO FIX. */
    #[DataProvider('junkLines')]
    public function test_S_312_A2_junk_is_always_to_fix(string $line): void
    {
        $this->answers($line);

        $o = $this->liveOrder(self::BLANK_ADDRESS);

        $this->assertSame('PLACEHOLDER', $this->step($o, 'address_line1')['status'] ?? null);
        $this->assertSame('', (string) $this->row()->ADDRESS);
        $this->assertFalse($o->outputs['proceed']);
        $this->assertNull($this->row()->STATUS);
        $this->assertSame('TO FIX', $this->row()->{'APP SCRIPT CHECKER'});
    }

    public static function junkLines(): array
    {
        return ['dots' => ['...'], 'emoji' => ['🏠'], 'same' => ['same'], 'filler and barangay' => ['Bungad, wala'], 'fragment and barangay' => ['ab Bungad'],
            'label and number' => ['address line 1: 9, Bungad'], 'question mark' => ['?']];
    }

    /**
     * NA-3 E / amendment 312-2: ang barangay/city/province lang ng row ay ayon sa setting ng site: "allow" (default) = gaya ng
     * dati (PROCEED), "fix" = gaya ng ibang hindi address (kinukuha sa chat, kung wala ay TO FIX).
     */
    #[DataProvider('placeOnly')]
    public function test_S_312_NA3_E_an_address_of_only_the_places_follows_the_site_setting(string $line): void
    {
        $this->answers($line);
        $allowed = $this->liveOrder(self::BLANK_ADDRESS, [], self::PSID);
        $this->assertSame($line, MacroOutput::find($allowed->macro_output_id)->ADDRESS);
        $this->assertSame('PROCEED', MacroOutput::find($allowed->macro_output_id)->STATUS, 'allow is the default');

        \App\Models\AppSetting::set(\App\Services\AddressLine::SETTING_LOCATION_ONLY, 'fix');
        $this->answers($line);
        $fixed = $this->liveOrder(self::BLANK_ADDRESS, [], self::PSID + 1);
        $row = MacroOutput::find($fixed->macro_output_id);
        $this->assertSame('PLACEHOLDER', $this->step($fixed, 'address_line1')['status'] ?? null);
        $this->assertSame('', (string) $row->ADDRESS);
        $this->assertNull($row->STATUS);
        $this->assertSame('TO FIX', $row->{'APP SCRIPT CHECKER'});
    }

    public static function placeOnly(): array
    {
        return ['barangay and city' => ['Bungad, Quezon City'], 'barangay only' => ['Bungad'], 'Brgy barangay' => ['Brgy. Bungad'],
            'city and province' => ['Quezon City, Metro Manila']];
    }

    public function test_S_312_A2_the_location_only_setting_is_read_from_app_settings_and_defaults_to_allow(): void
    {
        $this->assertSame('allow', \App\Services\AddressLine::locationOnlyMode());
        \App\Models\AppSetting::set(\App\Services\AddressLine::SETTING_LOCATION_ONLY, 'FIX');
        $this->assertSame('fix', \App\Services\AddressLine::locationOnlyMode());
        $this->assertFalse(\App\Services\AddressLine::isReal('Bungad', 'BUNGAD', 'QUEZON-CITY', 'METRO-MANILA'));
        $this->assertTrue(\App\Services\AddressLine::isReal('Purok 3', 'BUNGAD', 'QUEZON-CITY', 'METRO-MANILA'));
        \App\Models\AppSetting::set(\App\Services\AddressLine::SETTING_LOCATION_ONLY, 'something else');
        $this->assertSame('allow', \App\Services\AddressLine::locationOnlyMode());
    }

    public function test_S_312_NA3_an_open_row_that_keeps_a_staff_label_does_not_proceed(): void
    {
        // Ang staff ang naglagay ng label (edited_address): hindi ito pinapalitan ng re-encode, kaya walang PROCEED.
        $row = $this->existing(['ADDRESS' => 'Address:', 'edited_address' => true]);
        $this->answers('Blk 5 Lot 3');

        $o = $this->liveOrder($this->details(), [0 => '11:00 23-10-2026']);

        $this->assertSame($row->id, $o->macro_output_id);
        $this->assertTrue($o->outputs['proceed'], 'the encode itself has an address line');
        $fresh = $row->fresh();
        $this->assertSame('Address:', $fresh->ADDRESS);
        $this->assertNull($fresh->STATUS);
        $this->assertSame('TO FIX', $fresh->{'APP SCRIPT CHECKER'});
        $this->assertSame('HOLD R7: no address line', $fresh->{'AI ANALYZE'});
    }

    public function test_S_312_NA3_an_open_row_with_a_label_gets_the_real_address_and_proceeds(): void
    {
        $row = $this->existing(['ADDRESS' => 'Address:']);
        $this->answers('Blk 5 Lot 3');

        $this->liveOrder($this->details(), [0 => '11:00 23-10-2026']);

        $fresh = $row->fresh();
        $this->assertSame('Blk 5 Lot 3', $fresh->ADDRESS);
        $this->assertSame('PROCEED', $fresh->STATUS);
    }

    public function test_S_312_NA3_the_no_address_hold_asks_the_address_question(): void
    {
        \App\Models\AppSetting::set(\App\Services\OrderEncode\Settings::SPOT_ASTRA, 'off');
        $seq = $this->addressSequence();
        $this->answers('Address:');

        $o = $this->liveOrder(self::BLANK_ADDRESS);

        $this->assertNull($this->row()->STATUS);
        $this->assertSame('subscribed', $o->input['asked']['result'] ?? null, 'R7 is an address hold');
        $this->assertSame($seq->id, (int) ($o->input['asked']['sequence'] ?? 0));
    }
}

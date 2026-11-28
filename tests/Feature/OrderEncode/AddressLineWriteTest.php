<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\AddressLineWriter;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\Settings;

/**
 * Spec 322 slice S-322.1 (ang malakas na model ang sumusulat ng Address Line 1) at S-322.6 (off, shadow, live). Ang buong
 * encode (Runner) na may fake na OpenAI ng AddressLineTestCase.
 */
class AddressLineWriteTest extends AddressLineTestCase
{
    private const LINE = 'Blk 5 Lot 3, Mabini St, Purok 2, near chapel';

    private function encodeOne(string $cxd = self::FORM, string $chat = self::CHAT, int $psid = self::PSID): OrderEncode
    {
        return $this->liveOrder($cxd, [4 => $chat], $psid);
    }

    // ---- S-322.1 ----------------------------------------------------------------------------------------------------

    public function test_S_322_1_1_the_strong_model_writes_the_address_line_and_the_weak_path_keeps_the_rest(): void
    {
        $this->lineModel('live');
        $this->strong([self::line(self::LINE)]);

        $o = $this->encodeOne();

        $row = MacroOutput::sole();
        $this->assertSame(self::LINE, $row->ADDRESS);
        $this->assertSame(['METRO-MANILA', 'QUEZON-CITY', 'BUNGAD', 'Ana Cruz', '9171234567'], [$row->PROVINCE, $row->CITY, $row->BARANGAY, $row->{'FULL NAME'}, $row->{'PHONE NUMBER'}]);
        $this->assertSame(['PROCEED', '✅'], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}]);
        $this->assertSame([], $this->weakLineCalls, 'no weak-model address-line call');
        $this->assertCount(1, $this->strongCalls);

        // Ang hugis ng request: Responses API, strict json_schema, effort medium, store false, ang prompt na sinubukan.
        $req = $this->strongCalls[0];
        $this->assertSame('gpt-6-astra', $req['model']);
        $this->assertFalse($req['store']);
        $this->assertSame(['effort' => 'medium'], $req['reasoning']);
        $this->assertSame(['type' => 'json_schema', 'name' => 'address_line', 'strict' => true, 'schema' => AddressLineWriter::SCHEMA], $req['text']['format']);
        $this->assertStringStartsWith('You write Address Line 1 for a Philippine J&T COD parcel', $req['instructions']);
        $this->assertSame(AddressLineWriter::SYSTEM, $req['instructions']);
        $this->assertSame("CUSTOMER MESSAGES (oldest first):\n" . $row->all_user_input . "\n\nBOT FORM (may be wrong):\n" . self::FORM . "\n\nPLACE ALREADY SET: Brgy BUNGAD, QUEZON-CITY, METRO-MANILA", $req['input']);
        $this->assertSame('WROTE', $this->step($o, 'address_line_model')['status'] ?? null);
        $this->assertSame('gpt-6-astra', $this->step($o, 'address_line_model')['model'] ?? null);
        $this->assertArrayHasKey('gpt-6-astra', $o->usage, 'the strong call is counted in the usage of the encode');
    }

    public function test_S_322_1_2_a_form_with_address_parts_still_goes_to_the_strong_model(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('12, Purok 5, Rizal St, near chapel')]);
        $form = "- Name: Ana Cruz\n- Phone Number: 09171234567\n- House Number: 12\n- Purok/Sitio: Purok 5\n- Address: Rizal St\n- Brgy: Bungad\n- City: Quezon City\n- Province: Metro Manila\n- Landmark: malapit sa chapel";

        $o = $this->encodeOne($form, 'order po');

        $this->assertCount(1, $this->strongCalls);
        $this->assertStringContainsString("BOT FORM (may be wrong):\n" . $form, $this->strongCalls[0]['input']);
        $this->assertSame('12, Purok 5, Rizal St, near chapel', MacroOutput::sole()->ADDRESS);
        $this->assertNotSame('FORM_PARTS', $this->step($o, 'address_line1')['status'] ?? null, 'the form is not composed in code');
    }

    /** @return array<string, array{0: string, 1: string}> ang sagot ng model, ang matitira pagkatapos ng strip ('' = walang tunay na line) */
    public static function phones(): array
    {
        return [
            'the order phone inside the line' => ['Blk 5 Lot 3, Mabini St, 09171234567', 'Blk 5 Lot 3, Mabini St'],
            'another phone-like number' => ['Purok 2, near chapel, cp 0918 765 4321', 'Purok 2, near chapel'],
            'only the phone' => ['09171234567', ''],
            'only a label and the phone' => ['contact: 09171234567', ''],
            'a label and a +63 phone with spaces' => ['contact: +63 917 123 4567', ''],
            'a cp label and a +63 phone' => ['cp: +639171234567', ''],
            'a line, then a +63 phone' => ['Prk 2, near school, +63 917 123 4567', 'Prk 2, near school'],
        ];
    }

    /** @dataProvider phones */
    public function test_S_322_1_3_a_phone_in_the_line_is_stripped_and_nothing_real_left_is_an_address_line_code(string $answer, string $left): void
    {
        $this->lineModel('live');
        $this->strong([self::line($answer)]);

        $o = $this->encodeOne();

        $row = MacroOutput::sole();
        $this->assertSame($left, (string) $row->ADDRESS);
        $this->assertStringNotContainsString('917', (string) $row->ADDRESS);
        if ($left === '') {
            $this->assertSame([null, 'Address Line'], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}]);
        } else {
            $this->assertSame(['PROCEED', '✅'], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}]);
        }
        $this->assertTrue($this->step($o, 'address_line_model')['phone_stripped'] ?? false);
    }

    /** @return array<string, array{0: array}> */
    public static function notReal(): array
    {
        return [
            'blank' => [self::line('', false, 'purok/kalye o landmark')],
            'N/A' => [self::line('N/A')],
            'a place name only' => [self::line('Bungad, Quezon City')],
            'complete=false' => [self::line('Mabini St', false)],
        ];
    }

    /** @dataProvider notReal */
    public function test_S_322_1_4_no_real_line_from_the_model_is_an_address_line_code_with_no_fallback(array $answer): void
    {
        $this->lineModel('live');
        $this->strong([$answer], ['name_addr' => ['full_name' => 'Ana Cruz', 'address_line1' => 'Rizal St 45']]);
        // Ang lumang ADDRESS ng row na mukhang tunay: hindi ito ang ibinabalik.
        $this->existing(['TIMESTAMP' => '10:00 23-10-2026', 'ADDRESS' => 'Old Street 99', 'PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD']);

        $o = $this->encodeOne(self::FORM . ' Rizal St 45');

        $row = MacroOutput::sole();
        $this->assertSame('', (string) $row->ADDRESS, 'no fallback to the old or the weak-model ADDRESS');
        $this->assertSame([null, 'Address Line'], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}]);
        $this->assertFalse($o->outputs['proceed']);
        $this->assertSame([], $this->weakLineCalls);
    }

    /** @return array<string, array{0: array}> ang dalawang sagot (ang ikalawa ay ang retry) */
    public static function failures(): array
    {
        return [
            'HTTP 500 twice' => [[500, 500]],
            'a timeout twice' => [['connection', 'connection']],
            'invalid JSON twice' => [['{"address_line1": "Blk 5', '{"address_line1": "Blk 5']],
            'JSON of the wrong shape twice' => [[['line' => 'Blk 5'], ['address_line1' => 5, 'complete' => 'yes']]],
        ];
    }

    /** @dataProvider failures */
    public function test_S_322_1_5_a_failed_call_is_retried_once_then_the_order_gets_the_address_line_code(array $answers): void
    {
        $this->lineModel('live');
        $this->strong($answers);

        $o = $this->encodeOne();

        $row = MacroOutput::sole();
        $this->assertCount(2, $this->strongCalls, 'one retry');
        $this->assertSame([null, 'Address Line', ''], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}, (string) $row->ADDRESS]);
        $this->assertSame('done', $o->status, 'never stuck');
        $this->assertSame('FAILED', $this->step($o, 'address_line_model')['status'] ?? null);
        $this->assertSame(2, $this->step($o, 'address_line_model')['requests'] ?? null);
    }

    public function test_S_322_1_5_a_failure_then_a_good_answer_writes_the_line(): void
    {
        $this->lineModel('live');
        $this->strong([500, self::line(self::LINE)]);

        $this->encodeOne();

        $this->assertCount(2, $this->strongCalls);
        $this->assertSame([self::LINE, 'PROCEED'], [MacroOutput::sole()->ADDRESS, MacroOutput::sole()->STATUS]);
    }

    public function test_S_322_1_6_filipino_and_non_ascii_text_survives(): void
    {
        $line = 'Blk 5 Lot 3, Purok Maligaya, tapat ng simbahan, Peñafrancia';
        $this->lineModel('live');
        $this->strong([self::line($line)]);

        $this->encodeOne(self::FORM, "Hi po\n" . $line . ', Bungad, Quezon City');

        $this->assertSame($line, MacroOutput::sole()->ADDRESS);
    }

    public function test_S_322_1_7_an_empty_chat_gives_the_code_without_an_error(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false, 'purok/kalye o landmark')]);

        $o = $this->encodeOne(self::FORM, '');

        $this->assertNull($o->error);
        $this->assertSame('Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
    }

    public function test_S_322_1_7_a_very_long_chat_and_a_line_over_the_limit_are_cut_as_today(): void
    {
        $long = implode(', ', array_map(fn ($i) => 'Blk ' . $i . ' Lot ' . $i . ' Mabini St', range(1, 30)));
        $this->assertGreaterThan(250, mb_strlen($long));
        $this->lineModel('live');
        $this->strong([self::line($long)]);

        $o = $this->encodeOne(self::FORM, str_repeat('order po, Purok 2 Bungad Quezon City. ', 400));

        $address = (string) MacroOutput::sole()->ADDRESS;
        $this->assertNull($o->error);
        $this->assertLessThanOrEqual(250, mb_strlen($address));
        $this->assertStringStartsWith('Blk 1 Lot 1 Mabini St, Blk 2 Lot 2 Mabini St', $address);
        $this->assertStringEndsNotWith(',', $address);
        $this->assertSame('PROCEED', MacroOutput::sole()->STATUS);
    }

    public function test_S_322_1_8_an_address_kept_by_staff_gets_no_paid_call_and_is_not_overwritten(): void
    {
        $this->lineModel('live');
        $this->strong([self::line(self::LINE)]);
        $row = $this->existing(['TIMESTAMP' => '10:00 23-10-2026', 'ADDRESS' => 'Staff St 7, near church', 'edited_address' => true,
            'PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD']);

        $o = $this->encodeOne();

        $this->assertSame([], $this->strongCalls, 'no paid call for a staff ADDRESS');
        $row->refresh();
        $this->assertSame('Staff St 7, near church', $row->ADDRESS);
        $this->assertSame(['PROCEED', '✅'], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}]);
        $this->assertSame('KEPT_STAFF', $this->step($o, 'address_line_model')['status'] ?? null);
    }

    public function test_S_322_1_8_a_staff_line_in_the_history_is_kept_too(): void
    {
        $this->lineModel('live');
        $this->strong([self::line(self::LINE)]);
        $row = $this->existing(['TIMESTAMP' => '10:00 23-10-2026', 'ADDRESS' => 'Staff St 8', 'HISTORICAL LOGS' => '2026-10-23 09:30:00|Maria|ADDRESS||Staff St 8']);

        $this->encodeOne();

        $this->assertSame([], $this->strongCalls);
        $this->assertSame('Staff St 8', $row->fresh()->ADDRESS);
    }

    public function test_S_322_1_8_an_encode_already_in_flight_makes_no_second_paid_call(): void
    {
        $this->lineModel('live');
        $this->strong([self::line(self::LINE)]);
        $graph = $this->graph(['n2' => ['upload_macro', $this->uploadConfig()], 'n5' => ['encode_macro', ['astra' => false]], 'n6' => ['encode_macro', ['astra' => false]], 'n3' => ['end']],
            [['n1', 'next', 'n2'], ['n2', 'next', 'n5'], ['n5', 'next', 'n6'], ['n6', 'next', 'n3']]);

        $this->go($graph);
        foreach (OrderEncode::where('status', 'queued')->get() as $q) app(\App\Services\OrderEncode\Runner::class)->run($q);

        $this->assertCount(1, $this->strongCalls, 'one paid call for one row');
        $this->assertSame(self::LINE, MacroOutput::sole()->ADDRESS);
    }

    // ---- S-322.6 ----------------------------------------------------------------------------------------------------

    public function test_S_322_6_1_off_is_exactly_as_before(): void
    {
        $this->assertSame('off', app(Settings::class)->addressLineModel(), 'ships off');
        $this->strong([self::line(self::LINE)]);

        $o = $this->encodeOne(self::FORM, 'Hi po, order ko 2 pcs. Bungad, Quezon City');

        $this->assertSame([], $this->strongCalls);
        $this->assertNotEmpty($this->weakLineCalls, 'the weak model writes the line as before');
        $this->assertSame(['Weak Line 7', '✅', 'PROCEED'], [MacroOutput::sole()->ADDRESS, MacroOutput::sole()->{'APP SCRIPT CHECKER'}, MacroOutput::sole()->STATUS]);
        $this->assertArrayNotHasKey('line_missing', $o->outputs);
        $this->assertArrayNotHasKey('line_shadow', $o->outputs);
        $this->assertSame([], $this->step($o, 'address_line_model'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function settingValues(): array
    {
        return ['off' => ['off', 'off'], 'shadow' => ['shadow', 'shadow'], 'live' => ['LIVE', 'live'], 'anything else is off' => ['on', 'off'], 'blank is off' => ['', 'off']];
    }

    /** @dataProvider settingValues */
    public function test_S_322_6_1_the_setting_is_read_like_the_other_order_encode_settings(string $stored, string $read): void
    {
        $this->assertSame('order_encode_address_line_model', Settings::ADDRESS_LINE_MODEL);
        $this->assertSame(['off', 'shadow', 'live'], Settings::LINE_MODES);
        $this->lineModel($stored);

        $this->assertSame($read, app(Settings::class)->addressLineModel());
    }

    public function test_S_322_6_2_shadow_saves_the_strong_line_on_the_encode_and_leaves_macro_output_untouched(): void
    {
        $this->lineModel('shadow');
        $this->strong([self::line('Purok 2, near chapel')]);

        $o = $this->encodeOne(self::FORM, 'Hi po, order ko 2 pcs. Bungad, Quezon City');

        $this->assertCount(1, $this->strongCalls);
        $this->assertNotEmpty($this->weakLineCalls, 'the weak path still writes macro_output');
        $this->assertSame('Weak Line 7', MacroOutput::sole()->ADDRESS, 'macro_output gets the old line');
        $shadow = $o->outputs['line_shadow'];
        $this->assertSame(['Purok 2, near chapel', true, '✅'], [$shadow['line'], $shadow['complete'], $shadow['code']]);
        $this->assertArrayNotHasKey('line_missing', $o->outputs);
    }

    public function test_S_322_6_2_shadow_records_the_would_be_code_of_a_missing_line(): void
    {
        $this->lineModel('shadow');
        $this->strong([self::line('', false, 'purok/kalye o landmark')]);

        $o = $this->encodeOne();

        $this->assertSame(['', false, 'Address Line'], [$o->outputs['line_shadow']['line'], $o->outputs['line_shadow']['complete'], $o->outputs['line_shadow']['code']]);
        $this->assertSame('PROCEED', MacroOutput::sole()->STATUS, 'shadow decides nothing');
    }

    public function test_S_322_6_3_live_writes_the_row(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)]);

        $o = $this->encodeOne();

        $this->assertTrue($o->outputs['line_missing']);
        $this->assertSame('Address Line', $o->outputs['final']);
        $this->assertSame('Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
        $this->assertSame('address', FlowEncode::holdReason($o->outputs, ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => '',
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '9171234567'], null));
    }
}

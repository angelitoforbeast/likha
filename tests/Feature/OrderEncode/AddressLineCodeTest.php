<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\AddressLineCode;
use App\Services\OrderEncode\LiveOrder;

/**
 * Spec 322 slice S-322.2: ang Address Line 1 ay isa sa mga code ng checker (16 na kaso). Ang mga inaasahang code ay ang
 * eksaktong baybay ng spec, hindi kinukuwenta ulit.
 */
class AddressLineCodeTest extends AddressLineTestCase
{
    /** @return array<string, array{0: bool, 1: bool, 2: bool, 3: bool, 4: string}> province ok, city ok, barangay ok, line ok, ang code */
    public static function sixteen(): array
    {
        return [
            'all four right' => [true, true, true, true, '✅'],
            'barangay' => [true, true, false, true, 'Barangay'],
            'city' => [true, false, true, true, 'City'],
            'province' => [false, true, true, true, 'Province'],
            'city and barangay' => [true, false, false, true, 'City and Barangay'],
            'province and city' => [false, false, true, true, 'Province and City'],
            'province and barangay' => [false, true, false, true, 'Province and Barangay'],
            'full address' => [false, false, false, true, 'Full Address'],
            'address line' => [true, true, true, false, 'Address Line'],
            'province and address line' => [false, true, true, false, 'Province and Address Line'],
            'city and address line' => [true, false, true, false, 'City and Address Line'],
            'barangay and address line' => [true, true, false, false, 'Barangay and Address Line'],
            'province and city and address line' => [false, false, true, false, 'Province and City and Address Line'],
            'province and barangay and address line' => [false, true, false, false, 'Province and Barangay and Address Line'],
            'city and barangay and address line' => [true, false, false, false, 'City and Barangay and Address Line'],
            'full address and address line' => [false, false, false, false, 'Full Address and Address Line'],
        ];
    }

    /** @dataProvider sixteen */
    public function test_S_322_2_3_each_of_the_sixteen_combinations_is_the_exact_code(bool $p, bool $c, bool $b, bool $line, string $code): void
    {
        $this->assertSame($code, AddressLineCode::of($p, $c, $b, $line));
        $this->assertSame($code === '✅' || !str_contains($code, 'Address Line') ? false : true, AddressLineCode::has($code));
    }

    public function test_S_322_2_3_the_lists_and_the_token(): void
    {
        $this->assertSame('Address Line', AddressLineCode::TOKEN);
        $this->assertSame(['Barangay', 'City', 'Province', 'City and Barangay', 'Province and City', 'Province and Barangay', 'Full Address'], AddressLineCode::PLACES);
        $this->assertSame(['Address Line', 'Province and Address Line', 'City and Address Line', 'Barangay and Address Line', 'Province and City and Address Line',
            'Province and Barangay and Address Line', 'City and Barangay and Address Line', 'Full Address and Address Line'], AddressLineCode::CODES);
        // Ang token ay ang eksaktong "Address Line": ang "Full Address" ay hindi kailanman nababasang address line.
        foreach (['Full Address', 'full address', 'TO FIX', 'TO FIX - SHOP DETAILS', '✅', '', 'Address', 'address line 1: n/a'] as $code) {
            $this->assertFalse(AddressLineCode::has($code), $code);
        }
        $this->assertTrue(AddressLineCode::only('Address Line'));
        $this->assertTrue(AddressLineCode::only(' Address Line '));
        $this->assertFalse(AddressLineCode::only('Barangay and Address Line'));
    }

    public function test_S_322_2_1_only_the_address_line_wrong_is_exactly_address_line_with_a_blank_status(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)]);

        $o = $this->liveOrder(self::FORM, [4 => 'order po, Bungad, Quezon City']);

        $row = MacroOutput::sole();
        $this->assertSame('Address Line', $row->{'APP SCRIPT CHECKER'});
        $this->assertNull($row->STATUS);
        $this->assertSame('Address Line', $o->outputs['final']);
        $this->assertSame('HOLD R7: no address line', $row->{'AI ANALYZE'});
    }

    public function test_S_322_2_2_all_four_right_is_a_check_and_proceed(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('Purok 2, near chapel')]);

        $this->liveOrder(self::FORM, [4 => 'order po, Purok 2 Bungad, Quezon City malapit sa chapel']);

        $this->assertSame(['✅', 'PROCEED'], [MacroOutput::sole()->{'APP SCRIPT CHECKER'}, MacroOutput::sole()->STATUS]);
    }

    public function test_S_322_2_4_a_wrong_place_and_a_good_line_keeps_the_old_place_word(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('Purok 2, near chapel')], ['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);

        $o = $this->liveOrder($this->details('Nowhere'), [4 => 'order po, Purok 2 malapit sa chapel']);

        $this->assertSame('Barangay', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
        $this->assertSame('Purok 2, near chapel', MacroOutput::sole()->ADDRESS);
        $this->assertArrayNotHasKey('line_missing', array_filter($o->outputs));
    }

    public function test_S_322_2_4_a_wrong_place_and_no_line_is_the_place_and_address_line(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)], ['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);

        $this->liveOrder($this->details('Nowhere'), [4 => 'order po']);

        $this->assertSame('Barangay and Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
    }

    public function test_S_322_2_6_an_r6_hold_and_a_missing_line_is_the_place_word_and_address_line_not_to_fix(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)]);

        $o = $this->liveOrder(self::FORM, [4 => 'order po, brgy project 7, Quezon City']);

        $row = MacroOutput::sole();
        $this->assertSame('R6', $o->outputs['hold']['rule'] ?? null);
        $this->assertSame('Barangay and Address Line', $row->{'APP SCRIPT CHECKER'});
        $this->assertStringStartsWith('HOLD R6: Another barangay of the city is also in the chat', (string) $row->{'AI ANALYZE'}, 'the hold reason stays readable');
        $this->assertNull($row->STATUS);
    }

    public function test_S_322_2_6_an_r6_hold_with_a_good_line_stays_to_fix(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('Purok 2, near chapel')]);

        $this->liveOrder(self::FORM, [4 => 'order po, brgy project 7, Quezon City']);

        $this->assertSame('TO FIX', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> ang hold, ang final ng checker, ang code */
    public static function holds(): array
    {
        return [
            'R2 province contradiction' => ['R2', 'Province', 'Province and Address Line'],
            'R4 not a J&T combination' => ['R4', '✅', 'Barangay and Address Line'],
            'R6 another barangay in the chat' => ['R6', '✅', 'Barangay and Address Line'],
            'R7 no address line' => ['R7', '✅', 'Address Line'],
        ];
    }

    /** @dataProvider holds */
    public function test_S_322_2_6_every_rule_hold_with_a_missing_line_is_written_as_its_place_word_and_address_line(string $rule, string $final, string $code): void
    {
        $this->assertSame($code, AddressLineCode::with(AddressLineCode::forHold($rule, $final), true));

        // Ang sulat ng LiveOrder: ang code ang nananalo sa TO FIX ng hold, ang dahilan ay nasa AI ANALYZE.
        $row = $this->existing(['TIMESTAMP' => '10:00 23-10-2026', 'PROVINCE' => '', 'ADDRESS' => 'Old St 1']);
        $o = OrderEncode::create([
            'page' => self::PAGE, 'psid' => self::PSID, 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders', 'mode' => 'live', 'status' => 'done', 'macro_output_id' => $row->id,
            'input' => ['upload' => 'encode', 'fields' => ['date' => '10:15 23-10-2026', 'page' => self::PAGE, 'name' => 'Ana Cruz', 'phone' => '09171234567', 'input' => 'order po', 'shop' => '', 'cxd' => self::FORM]],
            'outputs' => ['proceed' => false, 'final' => $code, 'line_missing' => true, 'hold' => ['rule' => $rule, 'reason' => 'the reason'], 'address_line' => '',
                'province' => 'METRO-MANILA', 'city' => 'QUEZON-CITY', 'barangay' => 'BUNGAD', 'remark' => ''],
        ]);

        app(LiveOrder::class)->encodeRow($row, $o);

        $row->refresh();
        $this->assertSame($code, $row->{'APP SCRIPT CHECKER'});
        $this->assertSame('HOLD ' . $rule . ': the reason', $row->{'AI ANALYZE'});
        $this->assertSame('', (string) $row->ADDRESS, 'the old ADDRESS is not kept as a fallback');
        $this->assertNull($row->STATUS);
    }

    public function test_S_322_2_8_the_longest_code_survives_the_cut_the_column_and_the_log(): void
    {
        $longest = collect(AddressLineCode::CODES)->sortByDesc(fn ($c) => mb_strlen($c))->first();
        $this->assertSame('Province and Barangay and Address Line', $longest);
        $this->assertSame(38, mb_strlen($longest));
        $this->assertSame(29, mb_strlen('Full Address and Address Line'));
        $this->assertSame($longest, mb_substr($longest, 0, 60), "Astra's 60-character cut");

        $row = $this->existing(['APP SCRIPT CHECKER' => $longest]);
        $this->assertSame($longest, $row->fresh()->{'APP SCRIPT CHECKER'});
        // ai_checker_logs.final_code ay string(64) (migration 2026_06_23_130000): kasya ang 38.
        $id = \Illuminate\Support\Facades\DB::table('ai_checker_logs')->insertGetId(['macro_output_id' => $row->id, 'source' => 'spot', 'final_code' => $longest, 'outcome' => 'partial']);
        $this->assertSame($longest, \Illuminate\Support\Facades\DB::table('ai_checker_logs')->where('id', $id)->value('final_code'));
        $this->assertLessThanOrEqual(64, mb_strlen($longest));
    }
}

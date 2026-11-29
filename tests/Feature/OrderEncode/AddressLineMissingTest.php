<?php

namespace Tests\Feature\OrderEncode;

use App\Models\ChatbotFlow;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use Carbon\Carbon;

/**
 * Spec 322 slice S-322.3: walang PROCEED nang walang buong Address Line 1, at alam ng flow kung ano ang itatanong.
 * Incepxion port (walang spec 315, kaya walang order_missing): binabasa ng flow ang order_checker (ang Address Line code)
 * at ang order_hold_reason (address). J&T list: ang Bungad ng LiveRowTestCase.
 */
class AddressLineMissingTest extends AddressLineTestCase
{
    private const PLACE = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-23 10:15:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Ang order_* na nakikita ng isang takbo ng flow na bumabanggit sa order_hold_reason at order_checker. */
    private function vars(): array
    {
        $send = ['send', ['items' => [['type' => 'text', 'value' => 'Ano po ang {{order_hold_reason}} ({{order_checker}})?']]]];
        $run = new FlowRun(9, $this->graph(['n2' => $send], [['n1', 'next', 'n2']]), self::PAGE, self::PAGE_ID, [], $this->fields(), null, '', 'Ana Cruz', now()->format('Y-m-d H:i'));
        $out = [];
        foreach ($run->vars() as $k => $v) if (str_starts_with($k, 'order ')) $out[str_replace(' ', '_', $k)] = $v;

        return $out;
    }

    /** Isang row na na-encode na sa live (ang code ay nasa row at sa outputs ng encode). */
    private function encoded(array $row, array $outputs, ?array $astra = null): MacroOutput
    {
        $m = $this->existing($row);
        OrderEncode::create([
            'page' => self::PAGE, 'psid' => self::PSID, 'chat_id' => 13, 'flow_id' => 5, 'run_id' => 'r322', 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders',
            'row_number' => null, 'mode' => 'live', 'status' => 'done', 'macro_output_id' => $m->id,
            'input' => ['upload' => 'encode', 'encode' => ['node' => 'n5', 'astra' => $astra !== null]] + ($astra ? ['astra' => $astra] : []),
            'outputs' => $outputs + ['proceed' => false, 'r' => '✅'],
        ]);

        return $m;
    }

    /** Ang outputs ng live na encode na walang buong line, na ang final ay $code. */
    private static function missing(string $code, ?string $rule = 'R7'): array
    {
        return ['final' => $code, 'line_missing' => true, 'hold' => $rule ? ['rule' => $rule, 'reason' => 'no address line'] : null];
    }

    public function test_S_322_3_1_the_address_line_code_is_the_checker_and_the_hold_reason_is_address(): void
    {
        $this->encoded(self::PLACE + ['APP SCRIPT CHECKER' => 'Address Line'], self::missing('Address Line'));

        $vars = $this->vars();

        $this->assertSame(['Address Line', 'address'], [$vars['order_checker'], $vars['order_hold_reason']]);
    }

    /** @return array<string, array{0: string}> */
    public static function newCodes(): array
    {
        return [
            'Address Line' => ['Address Line'],
            'Barangay and Address Line' => ['Barangay and Address Line'],
            'City and Address Line' => ['City and Address Line'],
            'City and Barangay and Address Line' => ['City and Barangay and Address Line'],
            'Province and Address Line' => ['Province and Address Line'],
            'Province and City and Address Line' => ['Province and City and Address Line'],
            'Province and Barangay and Address Line' => ['Province and Barangay and Address Line'],
            'Full Address and Address Line' => ['Full Address and Address Line'],
        ];
    }

    /** @dataProvider newCodes */
    public function test_S_322_3_2_each_new_code_is_the_checker_with_an_address_hold(string $code): void
    {
        $this->encoded(self::PLACE + ['APP SCRIPT CHECKER' => $code], self::missing($code, $code === 'Address Line' ? 'R7' : null));

        $this->assertSame([$code, 'address'], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);
    }

    /** @dataProvider newCodes */
    public function test_S_322_3_2_each_new_code_on_a_row_without_a_flow_encode_is_an_address_hold(string $code): void
    {
        // Ang code na isinulat ng Validate 1, ng classic checker o ni Astra (walang encode ng flow).
        $this->existing(self::PLACE + ['APP SCRIPT CHECKER' => $code]);

        $this->assertSame([$code, 'address'], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);
    }

    public function test_S_322_3_2_a_new_code_with_a_duplicate_phone_hold_still_asks_for_the_address_line(): void
    {
        // Ang R5 (doble) ay hindi address, pero ang Address Line code ay ang nananalo (S-322.2.5).
        $this->existing(self::PLACE + ['APP SCRIPT CHECKER' => 'Address Line', 'AI ANALYZE' => 'HOLD R5: Possible duplicate: 12']);

        $this->assertSame(['Address Line', 'address'], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);
    }

    public function test_S_322_3_2_an_address_line_code_beats_a_duplicate_hold_even_when_the_address_looks_real(): void
    {
        // Incepxion port: ang blangkong ADDRESS ay "address" na kahit wala ang spec 322, kaya rito ay may ADDRESS na mukhang tunay
        // (ang parehong row na walang Address Line code ay "duplicate"); ang Address Line code ang nananalo (OrderVars, S-322.2.5).
        $this->existing(['ADDRESS' => 'Blk 5 Lot 3'] + self::PLACE + ['APP SCRIPT CHECKER' => 'Address Line', 'AI ANALYZE' => 'HOLD R5: Possible duplicate: 12']);

        $this->assertSame(['Address Line', 'address'], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);
    }

    public function test_S_322_3_2_the_same_duplicate_hold_with_a_place_code_stays_a_duplicate(): void
    {
        $this->existing(['ADDRESS' => 'Blk 5 Lot 3'] + self::PLACE + ['APP SCRIPT CHECKER' => 'TO FIX', 'AI ANALYZE' => 'HOLD R5: Possible duplicate: 12']);

        $this->assertSame('duplicate', $this->vars()['order_hold_reason']);
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function oldCodes(): array
    {
        $place = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => 'Blk 5 Lot 3'];

        return [
            'Barangay' => ['Barangay', $place],
            'City' => ['City', $place],
            'Province' => ['Province', $place],
            'City and Barangay' => ['City and Barangay', $place],
            'Province and City' => ['Province and City', $place],
            'Province and Barangay' => ['Province and Barangay', $place],
            'Full Address' => ['Full Address', $place],
        ];
    }

    /** @dataProvider oldCodes */
    public function test_S_322_3_3_the_seven_place_codes_keep_their_address_hold(string $code, array $row): void
    {
        $this->encoded($row + ['APP SCRIPT CHECKER' => $code], ['final' => $code, 'hold' => null]);

        $this->assertSame([$code, 'address'], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function otherToFix(): array
    {
        $place = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => 'Blk 5 Lot 3'];

        return [
            'TO FIX for the phone' => ['TO FIX', ['PHONE NUMBER' => ''] + $place],
            'TO FIX for the name' => ['TO FIX', ['FULL NAME' => ''] + $place],
            'TO FIX for a duplicate' => ['TO FIX', ['AI ANALYZE' => 'HOLD R5: Possible duplicate: 12'] + $place],
            'TO FIX - SHOP DETAILS' => ['TO FIX - SHOP DETAILS', $place],
        ];
    }

    /** @dataProvider otherToFix */
    public function test_S_322_3_4_a_to_fix_for_another_reason_keeps_its_checker(string $code, array $row): void
    {
        // Sa Likha ay blangko rito ang order_missing (buo ang address); walang order_missing sa Incepxion, kaya ang code lang.
        $this->existing($row + ['APP SCRIPT CHECKER' => $code]);

        $this->assertSame($code, $this->vars()['order_checker']);
    }

    /** @return array<string, array{0: array}> */
    public static function finals(): array
    {
        return ['PROCEED' => [['STATUS' => 'PROCEED']], 'a waybill' => [['waybill' => 'JT0001']]];
    }

    /** @dataProvider finals */
    public function test_S_322_3_5_a_proceed_or_final_row_has_a_blank_hold_reason(array $final): void
    {
        $this->encoded($final + self::PLACE + ['APP SCRIPT CHECKER' => 'Address Line'], self::missing('Address Line'));

        $this->assertSame('', $this->vars()['order_hold_reason']);
    }

    public function test_S_322_3_6_a_street_line_from_the_customer_and_a_re_encode_moves_the_row_to_proceed(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false, 'purok/kalye o landmark')]);
        $this->liveOrder(self::FORM, [0 => '10:15 23-10-2026', 4 => 'order po, Bungad Quezon City']);
        $this->assertSame([null, 'Address Line'], [MacroOutput::sole()->STATUS, MacroOutput::sole()->{'APP SCRIPT CHECKER'}]);
        $this->assertSame(['Address Line', 'address'], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);

        // Ang sagot ng customer, at ang re-encode ng parehong bukas na row.
        $this->strong([self::line('Purok 4, near basketball court')]);
        $this->liveOrder(self::FORM, [0 => '10:20 23-10-2026', 4 => "order po, Bungad Quezon City\nPurok 4 malapit sa basketball court"]);

        $row = MacroOutput::sole();
        $this->assertSame(['PROCEED', '✅', 'Purok 4, near basketball court'], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}, $row->ADDRESS]);
        $this->assertSame(['✅', ''], [$this->vars()['order_checker'], $this->vars()['order_hold_reason']]);
    }

    public function test_S_322_3_7_a_row_from_before_this_change_still_asks_for_the_address_line(): void
    {
        $this->existing(self::PLACE + ['APP SCRIPT CHECKER' => 'TO FIX', 'AI ANALYZE' => 'HOLD R7: no address line']);

        $this->assertSame('address', $this->vars()['order_hold_reason']);
    }

    public function test_S_322_3_9_the_flow_variable_help_lists_the_new_codes(): void
    {
        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);

        $groups = collect($this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('variable_groups'))->where('group', 'order');
        $checker = $groups->firstWhere('name', 'order_checker')['tip'];

        foreach (\App\Services\AddressLineCode::CODES as $code) $this->assertStringContainsString($code, $checker);
    }
}

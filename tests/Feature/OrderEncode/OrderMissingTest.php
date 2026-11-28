<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\Chatbot\FlowRun;
use App\Services\OrderEncode\OrderVars;
use Carbon\Carbon;

/**
 * Spec 315 OM-1: ang order_missing ay ang eksaktong kulang sa address ng row (barangay, city, province, address_line,
 * full_address), mula sa encode, kay Astra at sa row mismo, walang tawag sa AI. J&T list: ang Bungad ng LiveRowTestCase
 * (METRO-MANILA | QUEZON-CITY | BUNGAD, PROJECT 7; METRO-MANILA | CALOOCAN-CITY | BUNGAD; ISABELA | ISABELA-SAN-PABLO | BUNGAD).
 */
class OrderMissingTest extends UploadEncodeTestCase
{
    private const PLACE = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'ADDRESS' => 'Blk 5 Lot 3'];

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

    /** Ang order_* na nakikita ng isang takbo ng flow na bumabanggit sa order_missing. */
    private function vars(): array
    {
        $send = ['send', ['items' => [['type' => 'text', 'value' => 'Ano po ang {{order_missing}}?']]]];
        $run = new FlowRun(9, $this->graph(['n2' => $send], [['n1', 'next', 'n2']]), self::PAGE, self::PAGE_ID, [], $this->fields(), null, '', 'Ana Cruz', now()->format('Y-m-d H:i'));
        $out = [];
        foreach ($run->vars() as $k => $v) if (str_starts_with($k, 'order ')) $out[str_replace(' ', '_', $k)] = $v;

        return $out;
    }

    /** Isang row na na-encode na (ang huling done na encode nito ang basehan, gaya ng order_hold_reason). */
    private function encoded(array $row, array $outputs, ?array $astra = null): MacroOutput
    {
        $m = $this->existing($row);
        OrderEncode::create([
            'page' => self::PAGE, 'psid' => self::PSID, 'chat_id' => 13, 'flow_id' => 5, 'run_id' => 'r315', 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders',
            'row_number' => null, 'mode' => 'live', 'status' => 'done', 'macro_output_id' => $m->id,
            'input' => ['upload' => 'encode', 'encode' => ['node' => 'n5', 'astra' => $astra !== null]] + ($astra ? ['astra' => $astra] : []),
            'outputs' => $outputs + ['proceed' => false, 'r' => '✅'],
        ]);

        return $m;
    }

    /** @return array<string, array{0: array, 1: array, 2: ?array, 3: string}> ang row ngayon, ang outputs ng encode, si Astra, ang order_missing */
    public static function cases(): array
    {
        $place = self::PLACE;
        $held = ['final' => 'Barangay', 'hold' => null];

        return [
            'H: city and province valid, barangay blank' => [['BARANGAY' => ''] + $place, $held, null, 'barangay'],
            'H: barangay not under that city' => [['BARANGAY' => 'LAHUG'] + $place, $held, null, 'barangay'],
            'H: barangay not in the J&T list at all' => [['BARANGAY' => 'NOWHERE'] + $place, $held, null, 'barangay'],
            'H: R6 ambiguous barangay on a valid place' => [$place, ['final' => '✅', 'hold' => ['rule' => 'R6', 'reason' => 'Another barangay of the city is also in the chat: PROJECT 7']], null, 'barangay'],
            'H: checker word Barangay on a valid place' => [$place, $held, null, 'barangay'],
            'H: city not under that province' => [['CITY' => 'ISABELA-SAN-PABLO'] + $place, ['final' => 'City', 'hold' => null], null, 'city'],
            'H: city blank (barangay cannot be judged)' => [['CITY' => '', 'BARANGAY' => ''] + $place, ['final' => 'City and Barangay', 'hold' => null], null, 'city'],
            'H: checker word City and Barangay on a valid place' => [$place, ['final' => 'City and Barangay', 'hold' => null], null, 'city'],
            'H: province blank, city and barangay valid' => [['PROVINCE' => ''] + $place, ['final' => 'Province', 'hold' => null], null, 'province'],
            'H: province not in the J&T list' => [['PROVINCE' => 'ATLANTIS'] + $place, ['final' => 'Province', 'hold' => null], null, 'province'],
            'H: R2 province contradicts what the customer wrote' => [$place, ['final' => '✅', 'hold' => ['rule' => 'R2', 'reason' => 'Province differs from what the customer wrote']], null, 'province'],
            'H: place valid, address line N/A' => [['ADDRESS' => 'N/A'] + $place, ['final' => '✅', 'hold' => ['rule' => 'R7', 'reason' => 'no address line']], null, 'address_line'],
            'H: place valid, address line is only the barangay name' => [['ADDRESS' => 'Bungad'] + $place, ['final' => '✅', 'hold' => ['rule' => 'R7', 'reason' => 'no address line']], null, 'address_line'],
            'H: place valid, address line blank' => [['ADDRESS' => ''] + $place, ['final' => '✅', 'hold' => ['rule' => 'R7', 'reason' => 'no address line']], null, 'address_line'],
            'H: no place at all' => [['PROVINCE' => '', 'CITY' => '', 'BARANGAY' => '', 'ADDRESS' => ''], ['final' => 'Full Address', 'hold' => null], null, 'full_address'],
            'H: province and city both missing' => [['PROVINCE' => '', 'CITY' => ''] + $place, ['final' => 'Full Address', 'hold' => null], null, 'full_address'],
            'H: province missing and the barangay is not under the city' => [['PROVINCE' => '', 'BARANGAY' => 'LAHUG'] + $place, ['final' => 'Full Address', 'hold' => null], null, 'full_address'],
            'H: checker word Province and City on a valid place' => [$place, ['final' => 'Province and City', 'hold' => null], null, 'full_address'],
            'E: Astra fixed the place but the address line is still not real' => [['ADDRESS' => 'n/a'] + $place, ['final' => 'Barangay', 'hold' => null],
                ['status' => 'partial', 'final_code' => 'TO FIX'], 'address_line'],
            'E: Astra left the barangay open' => [$place, ['final' => 'Barangay', 'hold' => null], ['status' => 'partial', 'final_code' => 'Barangay'], 'barangay'],
            'E: Astra TO FIX on a complete address (a person decides)' => [$place, ['final' => 'Barangay', 'hold' => null], ['status' => 'partial', 'final_code' => 'TO FIX'], ''],
            'E: Astra failed, so the encode decides' => [['BARANGAY' => ''] + $place, $held, ['status' => 'failed'], 'barangay'],
        ];
    }

    /** @dataProvider cases */
    public function test_S_315_1_order_missing_names_the_part_of_the_address_that_is_missing(array $row, array $outputs, ?array $astra, string $missing): void
    {
        $this->encoded($row, $outputs, $astra);

        $vars = $this->vars();

        $this->assertSame(['address', $missing], [$vars['order_hold_reason'], $vars['order_missing']]);
    }

    /** @return array<string, array{0: array, 1: array, 2: string}> ang row, ang outputs, ang order_hold_reason (hindi address) */
    public static function notAddress(): array
    {
        $place = self::PLACE + ['STATUS' => null];

        return [
            'N: PROCEED row' => [['STATUS' => 'PROCEED'] + $place, ['final' => '✅', 'hold' => null], ''],
            'N: waybill row' => [['waybill' => 'JT0001'] + $place, ['final' => '✅', 'hold' => null], ''],
            'N: hold reason phone' => [['PHONE NUMBER' => ''] + $place, ['final' => '✅', 'hold' => null], 'phone'],
            'N: hold reason duplicate' => [$place, ['final' => '✅', 'hold' => ['rule' => 'R5', 'reason' => 'Possible duplicate: 12']], 'duplicate'],
            'N: hold reason price' => [$place, ['final' => '✅', 'hold' => null, 'r' => 'Price mismatch'], 'price'],
            'N: hold reason name' => [['FULL NAME' => ''] + $place, ['final' => '✅', 'hold' => null], 'name'],
        ];
    }

    /** @dataProvider notAddress */
    public function test_S_315_1_order_missing_is_blank_when_the_row_is_final_or_the_hold_is_not_about_the_address(array $row, array $outputs, string $reason): void
    {
        $this->encoded($row, $outputs);

        $vars = $this->vars();

        $this->assertSame([$reason, ''], [$vars['order_hold_reason'], $vars['order_missing']]);
    }

    public function test_S_315_1_order_missing_is_blank_before_the_row_is_encoded_and_without_a_row(): void
    {
        $this->assertSame('', $this->vars()['order_missing']); // walang row

        $this->existing(['BARANGAY' => ''] + self::PLACE); // hindi pa na-encode

        $this->assertSame(['', ''], [$this->vars()['order_hold_reason'], $this->vars()['order_missing']]);
    }

    /** @return array<string, array{0: array, 1: string}> ang row na walang encode ng flow (import, night run), ang order_missing */
    public static function rowsWithoutAFlowEncode(): array
    {
        return [
            'checker Barangay, barangay blank' => [['BARANGAY' => '', 'APP SCRIPT CHECKER' => 'Barangay'] + self::PLACE, 'barangay'],
            'HOLD R7 in AI ANALYZE, address N/A' => [['ADDRESS' => 'N/A', 'AI ANALYZE' => 'HOLD R7: no address line', 'APP SCRIPT CHECKER' => 'TO FIX'] + self::PLACE, 'address_line'],
            'checker City, city of another province' => [['CITY' => 'ISABELA-SAN-PABLO', 'APP SCRIPT CHECKER' => 'City'] + self::PLACE, 'city'],
        ];
    }

    /** @dataProvider rowsWithoutAFlowEncode */
    public function test_S_315_1_a_row_without_a_flow_encode_gets_order_missing_from_its_checker_and_fields(array $row, string $missing): void
    {
        $this->existing($row);

        $this->assertSame(['address', $missing], [$this->vars()['order_hold_reason'], $this->vars()['order_missing']]);
    }

    public function test_S_315_1_a_real_encode_held_for_the_barangay_says_barangay(): void
    {
        // Ang tunay na encode (fake na OpenAI): ang barangay ay wala sa list at hindi ito tinanggap ng verify.
        $o = $this->heldOrder();

        $this->assertSame([false, null], [$o->outputs['proceed'], MacroOutput::sole()->STATUS]);
        $this->assertSame(['address', 'barangay'], [$this->vars()['order_hold_reason'], $this->vars()['order_missing']]);
    }

    public function test_S_315_1_order_missing_is_named_so_a_flow_that_uses_only_it_reads_the_row(): void
    {
        $this->assertTrue(OrderVars::named('{{order_missing}}'));
        $this->assertTrue(OrderVars::named('{{ORDER MISSING}}'));
        $this->assertContains('order_missing', OrderVars::NAMES);
    }
}

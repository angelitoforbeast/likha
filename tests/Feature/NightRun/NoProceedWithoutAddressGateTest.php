<?php

namespace Tests\Feature\NightRun;

use App\Models\MacroOutput;
use App\Services\AstraAddressRules;
use App\Services\MacroChecker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 312 NA-3: ang classic AI check (MacroChecker), si Astra (AstraAddressRules::decide), ang gate (validateRow) at ang
 * Validate button ay walang PROCEED / ✅ kapag ang ADDRESS ay blangko, label o placeholder. Fake ang OpenAI; ang list ay ang
 * totoong jnt_address.txt; gawa-gawa ang mga customer (Holy Spirit, Quezon City).
 */
class NoProceedWithoutAddressGateTest extends NightAstraTestCase
{
    private const HOST = 'https://likhaaitech.com';
    private const SIX = ['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY'];

    private static ?array $maps = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openai.key'                       => 'test-key-not-real',
            'services.openai.ai_checker_search'         => 'required',
            'services.openai.ai_checker_escalate_model' => '',
        ]);
    }

    private function maps(): array
    {
        return self::$maps ??= MacroChecker::loadAddressMaps();
    }

    /** Ang tatlong tawag ng classic engine: resolver (may web search), pangalan/address/phone, at verify. */
    private function fakeClassic(string $addressLine): void
    {
        $resolved = [
            'province' => 'Metro Manila', 'province_aliases' => ['NCR'], 'city' => 'Quezon City', 'city_candidates' => ['Quezon City'],
            'barangay' => 'Holy Spirit', 'barangay_candidates' => ['Holy Spirit'], 'confidence' => 'high', 'evidence' => 'sinabi ng customer',
        ];
        Http::fake([
            'api.openai.com/v1/responses' => Http::response([
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($resolved)]]]],
                'usage'  => ['input_tokens' => 1000, 'output_tokens' => 200],
            ]),
            'api.openai.com/v1/chat/completions' => function (Request $request) use ($addressLine) {
                $verify = str_contains((string) $request['messages'][0]['content'], 'address verifier');

                return Http::response([
                    'choices' => [['message' => ['content' => json_encode($verify
                        ? ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => true, 'evidence' => 'tugma sa chat']
                        : ['full_name' => 'Juan Dela Cruz', 'address_line1' => $addressLine, 'phone_number' => '09171234567'])]]],
                    'usage'   => ['prompt_tokens' => 600, 'completion_tokens' => 20],
                ]);
            },
        ]);
    }

    /** Isang takbo ng classic engine sa isang order na ang ADDRESS ay $address (null = walang laman). */
    private function classic(?string $address, string $aiLine, string $chat = "Juan Dela Cruz\n09171234567\nHoly Spirit, Quezon City"): array
    {
        $this->fakeClassic($aiLine);
        $order = $this->order(['ADDRESS' => $address, 'all_user_input' => $chat]);
        $result = (new MacroChecker())->processRow($order->id, $this->maps(), self::HOST);

        return ['result' => $result, 'row' => $order->fresh()];
    }

    #[DataProvider('noAddress')]
    public function test_S_312_NA3_H_the_classic_check_gives_to_fix_with_the_reason_when_there_is_no_address_line(?string $address): void
    {
        $seen = $this->classic($address, '');

        $this->assertNull($seen['row']->STATUS);
        $this->assertSame('TO FIX', $seen['row']->{'APP SCRIPT CHECKER'});
        $this->assertSame('TO FIX', $seen['result']['final_code']);
        $this->assertSame('partial', $seen['result']['status']);
        $this->assertSame(['hard' => ['no address line'], 'soft' => []], $seen['result']['gate']);
        $this->assertContains('GATE: TO FIX — no address line', $seen['result']['log']['evidence']);
    }

    public static function noAddress(): array
    {
        return ['empty' => [null], 'label' => ['Address:'], 'label with line 1' => ['Address Line 1:'], 'placeholder' => ['n/a'],
            'Incepxion placeholder' => ['address line 1: not provided']];
    }

    public function test_S_312_NA3_the_classic_check_never_writes_a_label_answer(): void
    {
        $seen = $this->classic(null, 'Address:');

        $this->assertNull($seen['row']->ADDRESS);
        $this->assertNull($seen['row']->STATUS);
        $this->assertSame('TO FIX', $seen['row']->{'APP SCRIPT CHECKER'});
    }

    public function test_S_312_NA2_H_the_classic_check_fills_a_label_address_from_the_chat_and_proceeds(): void
    {
        $seen = $this->classic('Address:', '12 Sampaguita St', "Juan Dela Cruz\n09171234567\n12 Sampaguita St, Holy Spirit, Quezon City");

        $this->assertSame('12 Sampaguita St', $seen['row']->ADDRESS);
        $this->assertSame('PROCEED', $seen['row']->STATUS);
        $this->assertSame('✅', $seen['row']->{'APP SCRIPT CHECKER'});
    }

    public function test_S_312_NA3_H_a_real_address_proceeds_as_today_in_the_classic_check(): void
    {
        $seen = $this->classic('12 Sampaguita St', 'Ibang kalye 99');

        $this->assertSame('12 Sampaguita St', $seen['row']->ADDRESS, 'a real address is not replaced');
        $this->assertSame('PROCEED', $seen['row']->STATUS);
        $this->assertSame('fixed', $seen['result']['status']);
    }

    /** Amendment 312-2: ang tuldok, filler, piraso at label + numero ay laging hindi address line, kaya TO FIX. */
    #[DataProvider('junk')]
    public function test_S_312_A2_junk_is_to_fix_in_the_classic_check(string $address): void
    {
        $seen = $this->classic($address, '');

        $this->assertNull($seen['row']->STATUS);
        $this->assertSame('TO FIX', $seen['row']->{'APP SCRIPT CHECKER'});
        $this->assertContains('GATE: TO FIX — no address line', $seen['result']['log']['evidence']);
    }

    public static function junk(): array
    {
        return ['dots' => ['...'], 'same' => ['same'], 'emoji' => ['📍'], 'filler and barangay' => ['Holy Spirit, wala'], 'fragment' => ['ab Holy Spirit'],
            'label and number' => ['address line 1: 9, Holy Spirit']];
    }

    /** NA-3 E / amendments 312-2 at 312-3: ang lugar lang ng row ay TO FIX sa "fix" (default) at PROCEED sa "allow". */
    public function test_S_312_NA3_E_an_address_of_only_the_places_follows_the_site_setting_in_the_classic_check(): void
    {
        $fixed = $this->classic('Brgy. Holy Spirit', '');
        \App\Models\AppSetting::set(\App\Services\AddressLine::SETTING_LOCATION_ONLY, 'allow');
        MacroOutput::whereKey($fixed['row']->id)->delete(); // walang "duplicate phone" sa parehong petsa
        $allowed = $this->classic('Holy Spirit, Quezon City', '');

        $this->assertSame([null, 'TO FIX'], [$fixed['row']->STATUS, $fixed['row']->{'APP SCRIPT CHECKER'}]);
        $this->assertContains('GATE: TO FIX — no address line', $fixed['result']['log']['evidence']);
        $this->assertSame('PROCEED', $allowed['row']->STATUS);
    }

    /** Ang pasya ni Astra (pure): ang form ni Astra ay walang address, ang row ay may $address; pasado ang ibang gate. */
    private function astra(string $address, array $form = [], string $rules = 'new'): array
    {
        $answer = [
            'form' => array_replace(['name' => 'Juan Dela Cruz', 'phone' => '09171234567', 'house_number' => '', 'purok_sitio' => '', 'address' => '',
                'brgy' => 'Holy Spirit', 'city' => 'Quezon City', 'province' => 'Metro Manila', 'landmark' => '', 'price' => '', 'quantity' => ''], $form),
            'jnt' => ['province' => 'METRO-MANILA', 'city' => 'QUEZON-CITY', 'barangay' => 'HOLY SPIRIT'],
            'intent' => 'order', 'issues' => [], 'needs_human' => false, 'human_reason' => '', 'human_kind' => '', 'confidence' => 'high', 'evidence' => 'sinabi ng customer',
        ];
        $row = array_fill_keys(self::SIX, '');
        $row['ADDRESS'] = $address;
        $gateRan = false;
        $d = AstraAddressRules::decide([
            'rules' => $rules, 'answer' => $answer, 'row' => $row, 'chat' => 'Juan Dela Cruz 09171234567 Holy Spirit, Quezon City, Metro Manila',
            'history' => '', 'customer_blocks' => '', 'maps' => $this->maps(), 'list_crc' => 0,
        ], function () use (&$gateRan) {
            $gateRan = true;

            return ['hard' => [], 'soft' => []];
        });

        return $d + ['gate_ran' => $gateRan];
    }

    #[DataProvider('astraNoAddress')]
    public function test_S_312_NA3_H_astra_gives_to_fix_with_the_reason_when_there_is_no_address_line(string $address, string $rules): void
    {
        $d = $this->astra($address, [], $rules);

        $this->assertFalse($d['proceed']);
        $this->assertArrayNotHasKey('STATUS', $d['updates']);
        $this->assertSame('TO FIX', $d['code']);
        $this->assertSame('TO FIX', $d['updates']['APP SCRIPT CHECKER']);
        $this->assertSame('✅', $d['status_code'], 'the place itself is fine');
        $this->assertContains('GATE: TO FIX — no address line', $d['evidence']);
        $this->assertFalse($d['gate_ran']);
    }

    public static function astraNoAddress(): array
    {
        return ['empty, new rules' => ['', 'new'], 'label, new rules' => ['Address:', 'new'], 'placeholder, new rules' => ['n/a', 'new'],
            'empty, old rules' => ['', 'old'], 'label, old rules' => ['Street:', 'old']];
    }

    public function test_S_312_NA3_H_astra_proceeds_with_a_real_address_as_today(): void
    {
        $fromRow = $this->astra('12 Sampaguita St');
        $fromForm = $this->astra('Address:', ['house_number' => '12', 'address' => 'Sampaguita St']);

        $this->assertSame([true, 'PROCEED', '✅'], [$fromRow['proceed'], $fromRow['updates']['STATUS'] ?? null, $fromRow['code']]);
        $this->assertSame([true, 'PROCEED', '12, Sampaguita St'], [$fromForm['proceed'], $fromForm['updates']['STATUS'] ?? null, $fromForm['updates']['ADDRESS'] ?? null]);
    }

    public function test_S_312_NA3_astra_never_writes_a_label_from_its_form(): void
    {
        $d = $this->astra('', ['address' => 'Address:']);

        $this->assertArrayNotHasKey('ADDRESS', $d['updates']);
        $this->assertSame('TO FIX', $d['code']);
    }

    public function test_S_312_A2_astra_gives_to_fix_to_junk_and_follows_the_setting_for_the_places(): void
    {
        foreach (['...', '😊', 'same', 'ab Holy Spirit', 'address line 1: 9'] as $address) {
            $d = $this->astra($address);
            $this->assertSame([false, 'TO FIX'], [$d['proceed'], $d['code']], $address);
        }
        $fromForm = $this->astra('', ['address' => 'n/a, wala']);
        $this->assertArrayNotHasKey('ADDRESS', $fromForm['updates'], 'a junk form address is not written');

        foreach (['Holy Spirit, Quezon City', 'Quezon City, Metro Manila'] as $address) {
            $d = $this->astra($address);
            $this->assertSame([false, 'TO FIX'], [$d['proceed'], $d['code']], $address . ' (fix is the default)');
        }
        \App\Models\AppSetting::set(\App\Services\AddressLine::SETTING_LOCATION_ONLY, 'allow');
        $this->assertTrue($this->astra('Holy Spirit, Quezon City')['proceed']);
    }

    public function test_S_312_NA3_the_shared_gate_names_a_label_address(): void
    {
        $row = $this->order(['ITEM_NAME' => 'Slimming Tea', 'COD' => '599']);
        $final = ['FULL NAME' => 'Juan Dela Cruz', 'PHONE NUMBER' => '9171234567', 'PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'HOLY SPIRIT'];

        $label = (new MacroChecker())->validateRow($row, $final + ['ADDRESS' => 'Address:'], $this->maps());
        $real = (new MacroChecker())->validateRow($row, $final + ['ADDRESS' => '12 Sampaguita St'], $this->maps());

        $this->assertSame(['ADDRESS: no address line'], $label['hard']);
        $this->assertSame([], $real['hard']);
    }

    public function test_S_312_NA3_the_validate_button_gives_to_fix_to_a_label_address(): void
    {
        $this->actingAs($this->user());
        $base = ['FULL NAME' => 'Juan Dela Cruz', 'PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'HOLY SPIRIT', 'APP SCRIPT CHECKER' => '✅'];
        $label = $this->order($base + ['ADDRESS' => 'Address:', 'PHONE NUMBER' => '9171234567']);
        $real = $this->order($base + ['ADDRESS' => '12 Sampaguita St', 'PHONE NUMBER' => '9181234567']);

        $this->postJson('/macro_output/validate1', ['date' => self::ORDERS])->assertOk();

        $this->assertSame('TO FIX', $label->fresh()->{'APP SCRIPT CHECKER'});
        $this->assertSame('✅', $real->fresh()->{'APP SCRIPT CHECKER'});
        $this->assertNull($label->fresh()->STATUS);
    }
}

<?php

namespace Tests\Feature\NightRun;

use App\Models\AppSetting;
use App\Models\MacroOutput;
use App\Models\User;
use App\Services\AddressLineCode;
use App\Services\AstraAddressRules;
use App\Services\MacroChecker;
use App\Services\OrderEncode\Settings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Spec 322: ang ibang sumusulat ng APP SCRIPT CHECKER (classic AI Checker, Astra, Validate 1) ay iisa ang code sa parehong
 * datos (S-322.2.5, S-322.2.7, S-322.7), si Astra at ang night run ay lumalaktaw sa row na Address Line lang ang mali
 * (S-322.4), at ang Checker 1 ay pinupula ang ADDRESS (S-322.5). Fake ang OpenAI; ang list ay ang totoong jnt_address.txt;
 * gawa-gawa ang mga customer (Holy Spirit, Quezon City).
 */
class AddressLineWritersTest extends NightAstraTestCase
{
    private const HOST = 'https://likhaaitech.com';
    private const SIX = ['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY'];
    private const PLACE = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'HOLY SPIRIT'];

    private static ?array $maps = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => 'test-key-not-real', 'services.openai.ai_checker_search' => 'required', 'services.openai.ai_checker_escalate_model' => '']);
    }

    private function live(): void
    {
        AppSetting::set(Settings::ADDRESS_LINE_MODEL, 'live');
    }

    private function maps(): array
    {
        return self::$maps ??= MacroChecker::loadAddressMaps();
    }

    // ---- classic AI Checker -----------------------------------------------------------------------------------------

    /** Ang tatlong tawag ng classic engine; $verify = ang hatol sa lugar. */
    private function fakeClassic(string $addressLine, array $verify = ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => true], string $phone = '09171234567'): void
    {
        $resolved = ['province' => 'Metro Manila', 'province_aliases' => ['NCR'], 'city' => 'Quezon City', 'city_candidates' => ['Quezon City'],
            'barangay' => 'Holy Spirit', 'barangay_candidates' => ['Holy Spirit'], 'confidence' => 'high', 'evidence' => 'sinabi ng customer'];
        Http::fake([
            'api.openai.com/v1/responses' => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($resolved)]]]],
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]]),
            'api.openai.com/v1/chat/completions' => function (Request $request) use ($addressLine, $verify, $phone) {
                $isVerify = str_contains((string) $request['messages'][0]['content'], 'address verifier');

                return Http::response(['choices' => [['message' => ['content' => json_encode($isVerify ? $verify + ['evidence' => 'tugma sa chat']
                    : ['full_name' => 'Juan Dela Cruz', 'address_line1' => $addressLine, 'phone_number' => $phone])]]], 'usage' => ['prompt_tokens' => 600, 'completion_tokens' => 20]]);
            },
        ]);
    }

    private function classic(?string $address, string $aiLine = '', array $verify = ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => true], array $extra = []): array
    {
        $this->fakeClassic($aiLine, $verify);
        $order = $this->order($extra + ['ADDRESS' => $address, 'all_user_input' => "Juan Dela Cruz\n09171234567\nHoly Spirit, Quezon City"]);
        $result = (new MacroChecker())->processRow($order->id, $this->maps(), self::HOST);

        return ['result' => $result, 'row' => $order->fresh()];
    }

    // ---- Astra (pure) -----------------------------------------------------------------------------------------------

    /** Ang pasya ni Astra: ang row ay may $row; ang form ni Astra ay $form; $in = dagdag na input (line_code, line_by_model). */
    private function astra(array $row, array $form = [], array $in = [], array $gate = ['hard' => [], 'soft' => []], array $jnt = ['province' => 'METRO-MANILA', 'city' => 'QUEZON-CITY', 'barangay' => 'HOLY SPIRIT']): array
    {
        $answer = [
            'form' => array_replace(['name' => 'Juan Dela Cruz', 'phone' => '09171234567', 'house_number' => '', 'purok_sitio' => '', 'address' => '',
                'brgy' => 'Holy Spirit', 'city' => 'Quezon City', 'province' => 'Metro Manila', 'landmark' => '', 'price' => '', 'quantity' => ''], $form),
            'jnt' => $jnt, 'intent' => 'order', 'issues' => [], 'needs_human' => false, 'human_reason' => '', 'human_kind' => '', 'confidence' => 'high', 'evidence' => 'sinabi ng customer',
        ];
        $six = array_replace(array_fill_keys(self::SIX, ''), $row);

        return AstraAddressRules::decide([
            'rules' => 'new', 'answer' => $answer, 'row' => $six, 'chat' => 'Juan Dela Cruz 09171234567 Holy Spirit, Quezon City, Metro Manila',
            'history' => '', 'customer_blocks' => '', 'maps' => $this->maps(), 'list_crc' => 0,
        ] + $in, fn () => $gate);
    }

    // ---- Validate 1 -------------------------------------------------------------------------------------------------

    private function validate1(): void
    {
        $this->actingAs($this->ceo());
        $this->postJson('/macro_output/validate1', ['date' => self::ORDERS])->assertOk();
    }

    /** Iisang CEO sa buong test (ang email ay unique). */
    private function ceo(): User
    {
        return User::where('email', 'ceo@example.test')->first() ?? $this->user();
    }

    private function base(array $extra = []): array
    {
        return $extra + ['FULL NAME' => 'Juan Dela Cruz', 'PHONE NUMBER' => '9171234567', 'APP SCRIPT CHECKER' => '✅'] + self::PLACE;
    }

    // ---- S-322.2 ----------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array}> ang ibang problema ng row, kasabay ng walang address line */
    public static function otherProblems(): array
    {
        return [
            'phone' => [['PHONE NUMBER' => '12345']],
            'name' => [['FULL NAME' => '']],
            'duplicate phone' => [['PHONE NUMBER' => '9171234567', 'duplicate' => true]],
            'blacklisted fb name' => [['fb_name' => 'Spam Account', 'blacklist' => true]],
        ];
    }

    /** @dataProvider otherProblems */
    public function test_S_322_2_5_a_missing_line_plus_another_problem_is_the_address_line_code_in_validate_1(array $problem): void
    {
        $this->live();
        if (!empty($problem['blacklist'])) \App\Models\FbnameBlacklist::create(['fb_name' => 'Spam Account', 'host_scope' => 'likha']);
        if (!empty($problem['duplicate'])) $this->order($this->base(['ADDRESS' => '1 Real St', 'APP SCRIPT CHECKER' => 'TO FIX']));
        $row = $this->order($this->base(array_diff_key($problem, ['duplicate' => 1, 'blacklist' => 1]) + ['ADDRESS' => '']));

        $this->validate1();

        $this->assertSame('Address Line', $row->fresh()->{'APP SCRIPT CHECKER'});
    }

    public function test_S_322_2_5_a_missing_line_plus_a_gate_problem_is_the_address_line_code_from_astra_and_the_reason_stays(): void
    {
        $d = $this->astra(['ADDRESS' => ''], ['phone' => '12345'], ['line_code' => true]);

        $this->assertSame('Address Line', $d['code']);
        $this->assertSame('Address Line', $d['updates']['APP SCRIPT CHECKER']);
        $this->assertStringContainsString('Phone: 12345', $d['updates']['AI ANALYZE'], 'the other reason stays readable in AI ANALYZE');
        $this->assertFalse($d['proceed']);
    }

    public function test_S_322_2_7_every_writer_gives_address_line_for_a_good_place_and_no_line(): void
    {
        $this->live();
        // Classic AI Checker
        $classic = $this->classic(null);
        $this->assertSame(['Address Line', 'Address Line', null], [$classic['row']->{'APP SCRIPT CHECKER'}, $classic['result']['final_code'], $classic['row']->STATUS]);
        // Astra
        $this->assertSame('Address Line', $this->astra(['ADDRESS' => ''], [], ['line_code' => true])['code']);
        // Validate 1 on a ✅ row with no real address (no more TO FIX for that)
        $v = $this->order($this->base(['ADDRESS' => 'n/a', 'PHONE NUMBER' => '9181234567']));
        $this->validate1();
        $this->assertSame('Address Line', $v->fresh()->{'APP SCRIPT CHECKER'});
        // Ang encode (Encoder at LiveOrder): AddressLineCodeTest at AddressLineWriteTest; ang iisang tuntunin:
        $this->assertSame('Address Line', AddressLineCode::with('✅', true));
    }

    public function test_S_322_2_7_every_writer_gives_the_place_and_address_line_for_a_wrong_barangay_and_no_line(): void
    {
        $this->live();
        $classic = $this->classic(null, '', ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false], ['BARANGAY' => 'NOWHERE']);
        $this->assertSame('Barangay and Address Line', $classic['row']->{'APP SCRIPT CHECKER'});
        $this->assertSame('Barangay and Address Line', $this->astra(['ADDRESS' => ''], ['brgy' => 'Nowhere'], ['line_code' => true], jnt: ['province' => 'METRO-MANILA', 'city' => 'QUEZON-CITY', 'barangay' => ''])['code']);
        $v = $this->order($this->base(['ADDRESS' => '', 'BARANGAY' => 'NOWHERE', 'APP SCRIPT CHECKER' => '']));
        $this->validate1();
        $this->assertSame('Barangay and Address Line', $v->fresh()->{'APP SCRIPT CHECKER'});
    }

    public function test_S_322_2_8_astra_keeps_the_longest_code_whole(): void
    {
        $d = $this->astra(['ADDRESS' => ''], ['brgy' => 'Nowhere', 'province' => 'Atlantis'], ['line_code' => true], jnt: ['province' => '', 'city' => 'QUEZON-CITY', 'barangay' => '']);

        $this->assertSame(mb_substr($d['code'], 0, 60), $d['updates']['APP SCRIPT CHECKER']);
        $this->assertContains($d['code'], AddressLineCode::CODES);
        $this->assertSame('Province and Barangay and Address Line', AddressLineCode::with('Province and Barangay', true));
        $this->assertSame('Province and Barangay and Address Line', mb_substr(AddressLineCode::with('Province and Barangay', true), 0, 60));
    }

    // ---- S-322.4 ----------------------------------------------------------------------------------------------------

    public function test_S_322_4_2_the_night_run_does_not_select_rows_coded_exactly_address_line(): void
    {
        $only = $this->order(['APP SCRIPT CHECKER' => 'Address Line']);
        $padded = $this->order(['APP SCRIPT CHECKER' => ' Address Line ']);
        $both = $this->order(['APP SCRIPT CHECKER' => 'Barangay and Address Line']);
        $toFix = $this->order(['APP SCRIPT CHECKER' => 'TO FIX']);
        $blank = $this->order();

        $ids = $this->night()->selection(self::ORDERS)->pluck('id')->all();

        $this->assertNotContains($only->id, $ids);
        $this->assertNotContains($padded->id, $ids);
        $this->assertEqualsCanonicalizing([$both->id, $toFix->id, $blank->id], $ids);

        // Ang summary ng gabi ay gumagana pa: ang bilang ng nakita ay ang napili.
        $this->macroImport('done', ['done']);
        $step = $this->night()->start(self::NIGHT, 'test');
        $this->assertSame(3, (int) $step->rows_found);
    }

    public function test_S_322_4_4_astra_fixing_the_place_of_an_and_address_line_row_never_proceeds_and_keeps_the_strong_line(): void
    {
        // Ang row: "Barangay and Address Line" mula sa encode (ang malakas na model ay walang buong line), blangkong ADDRESS.
        $d = $this->astra(['ADDRESS' => '', 'BARANGAY' => 'NOWHERE'] + self::PLACE, ['house_number' => '12', 'address' => 'Sampaguita St'], ['line_code' => true, 'line_by_model' => true]);

        $this->assertFalse($d['proceed']);
        $this->assertArrayNotHasKey('STATUS', $d['updates']);
        $this->assertSame('Address Line', $d['code']);
        $this->assertArrayNotHasKey('ADDRESS', $d['updates'], "the strong model's line is kept, Astra does not write its own");
        $this->assertSame('HOLY SPIRIT', $d['final']['BARANGAY']);
    }

    public function test_S_322_4_4_astra_keeps_a_real_strong_line_too(): void
    {
        $d = $this->astra(['ADDRESS' => 'Purok 2, near chapel', 'BARANGAY' => 'NOWHERE'] + self::PLACE, ['house_number' => '12', 'address' => 'Sampaguita St'], ['line_code' => true, 'line_by_model' => true]);

        $this->assertArrayNotHasKey('ADDRESS', $d['updates']);
        $this->assertSame(['✅', true], [$d['code'], $d['proceed']]);
    }

    public function test_S_322_4_4_off_astra_is_as_today(): void
    {
        $d = $this->astra(['ADDRESS' => ''], []);
        $this->assertSame('TO FIX', $d['code']);
        $fromForm = $this->astra(['ADDRESS' => ''], ['house_number' => '12', 'address' => 'Sampaguita St']);
        $this->assertSame('12, Sampaguita St', $fromForm['updates']['ADDRESS'] ?? null);
    }

    /** @return array<string, array{0: string}> */
    public static function scopes(): array
    {
        return ['all (incomplete)' => [''], 'scope=blank' => ['blank']];
    }

    /** @dataProvider scopes */
    public function test_S_322_4_5_the_manual_astra_buttons_do_not_select_rows_coded_exactly_address_line(string $scope): void
    {
        $this->actingAs($this->ceo());
        $only = $this->order(['APP SCRIPT CHECKER' => 'Address Line', 'PHONE NUMBER' => '']);
        $both = $this->order(['APP SCRIPT CHECKER' => 'Barangay and Address Line', 'PHONE NUMBER' => '']);
        $plain = $this->order(['PHONE NUMBER' => '']);
        $q = ['date' => self::ORDERS] + ($scope !== '' ? ['scope' => $scope] : []);

        $this->assertSame(2, $this->getJson('/encoder/checker_1/ai-checker/count?' . http_build_query($q))->assertOk()->json('count'));
        $ids = $this->postJson('/encoder/checker_1/ai-checker/start', $q)->assertOk()->json('ids');

        $this->assertEqualsCanonicalizing([$both->id, $plain->id], $ids);
        $this->assertNotContains($only->id, $ids);
    }

    public function test_S_322_4_7_a_staff_fix_on_an_address_line_row_keeps_the_code_and_validate_1_does_not_pick_it(): void
    {
        $this->live();
        $row = $this->order($this->base(['APP SCRIPT CHECKER' => 'Address Line', 'ADDRESS' => '']));
        $this->actingAs($this->ceo());
        $this->postJson('/encoder/checker_1/update-field', ['id' => $row->id, 'field' => 'ADDRESS', 'value' => '12 Sampaguita St'])->assertOk();
        $this->assertSame('12 Sampaguita St', $row->fresh()->ADDRESS);

        $this->validate1();

        $this->assertSame(['Address Line', null], [$row->fresh()->{'APP SCRIPT CHECKER'}, $row->fresh()->STATUS]);
    }

    // ---- S-322.5 ----------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: array}> */
    public static function reds(): array
    {
        return [
            'S-322.5.1 Address Line' => ['Address Line', ['ADDRESS']],
            'S-322.5.2 Barangay and Address Line' => ['Barangay and Address Line', ['BARANGAY', 'ADDRESS']],
            'S-322.5.3 Full Address and Address Line' => ['Full Address and Address Line', ['PROVINCE', 'CITY', 'BARANGAY', 'ADDRESS']],
            'S-322.5.4 Full Address' => ['Full Address', ['PROVINCE', 'CITY', 'BARANGAY']],
            'S-322.5.5 check' => ['✅', []],
            'S-322.5.5 blank' => ['', []],
            'Province and City and Address Line' => ['Province and City and Address Line', ['PROVINCE', 'CITY', 'ADDRESS']],
            'City and Barangay' => ['City and Barangay', ['CITY', 'BARANGAY']],
            'TO FIX' => ['TO FIX', []],
        ];
    }

    /** @dataProvider reds */
    public function test_S_322_5_1_to_5_checker_1_paints_the_wrong_parts_red(string $code, array $red): void
    {
        $this->assertSame($red, AddressLineCode::red($code));
    }

    /** Ang mga field na pula sa Checker 1 page para sa isang row. */
    private function redOnPage(TestResponse $page, int $id): array
    {
        preg_match('/<tr class="[^"]*" data-id="' . $id . '">.*?<\/tr>/s', $page->getContent(), $m);
        preg_match_all('/data-field="([A-Z ]+)"\s+class="[^"]*bg-red-200[^"]*"/', $m[0] ?? '', $f);

        return $f[1];
    }

    public function test_S_322_5_1_to_5_the_page_paints_the_cells_from_the_code(): void
    {
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $only = $this->order(['APP SCRIPT CHECKER' => 'Address Line'] + self::PLACE);
        $brgy = $this->order(['APP SCRIPT CHECKER' => 'Barangay and Address Line'] + self::PLACE);
        $full = $this->order(['APP SCRIPT CHECKER' => 'Full Address and Address Line'] + self::PLACE);
        $old = $this->order(['APP SCRIPT CHECKER' => 'Full Address'] + self::PLACE);
        $ok = $this->order(['APP SCRIPT CHECKER' => '✅'] + self::PLACE);

        $page = $this->actingAs($this->ceo())->get('/encoder/checker_1?date=' . self::ORDERS)->assertOk();

        $this->assertSame(['ADDRESS'], $this->redOnPage($page, $only->id));
        $this->assertSame(['ADDRESS', 'BARANGAY'], $this->redOnPage($page, $brgy->id));
        $this->assertSame(['ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY'], $this->redOnPage($page, $full->id));
        $this->assertSame(['PROVINCE', 'CITY', 'BARANGAY'], $this->redOnPage($page, $old->id));
        $this->assertSame([], $this->redOnPage($page, $ok->id));
    }

    public function test_S_322_5_6_the_to_fix_filter_has_every_new_code_and_not_the_check(): void
    {
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $ids = [];
        foreach (AddressLineCode::CODES as $code) $ids[] = $this->order(['APP SCRIPT CHECKER' => $code])->id;
        $ok = $this->order(['APP SCRIPT CHECKER' => '✅']);

        $page = $this->actingAs($this->ceo())->get('/encoder/checker_1?date=' . self::ORDERS . '&checker=__TO_FIX__')->assertOk();
        preg_match_all('/<tr class="[^"]*" data-id="(\d+)">/', $page->getContent(), $m);

        $this->assertEqualsCanonicalizing($ids, array_map('intval', $m[1]));
        $this->assertNotContains($ok->id, array_map('intval', $m[1]));
    }

    // ---- S-322.7 ----------------------------------------------------------------------------------------------------

    public function test_S_322_7_1_classic_ai_checker_on_a_row_with_no_line_writes_the_new_code_when_live(): void
    {
        $off = $this->classic(null);
        $this->assertSame('TO FIX', $off['row']->{'APP SCRIPT CHECKER'}, 'off is as before');
        MacroOutput::whereKey($off['row']->id)->delete();

        $this->live();
        $live = $this->classic('Address:');
        $this->assertSame('Address Line', $live['row']->{'APP SCRIPT CHECKER'});
        $this->assertContains('GATE: Address Line — no address line', $live['result']['log']['evidence']);
    }

    public function test_S_322_7_2_a_real_to_fix_with_a_good_line_stays_to_fix(): void
    {
        $this->live();
        // Ang pangalan at ang lugar ay tama, ang line ay tunay, pero blangko ang COD: TO FIX ng gate (hindi address).
        $classic = $this->classic('12 Sampaguita St', '', ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => true], ['COD' => '']);
        $this->assertSame('TO FIX', $classic['row']->{'APP SCRIPT CHECKER'});

        $this->assertSame('TO FIX', $this->astra(['ADDRESS' => '12 Sampaguita St'], [], ['line_code' => true], ['hard' => ['PHONE: invalid'], 'soft' => []])['code']);
        $this->assertSame('TO FIX - SHOP DETAILS', $this->astra(['ADDRESS' => '12 Sampaguita St'], [], ['line_code' => true], ['hard' => [], 'soft' => ['COD mismatch']])['code']);

        $v = $this->order($this->base(['ADDRESS' => '12 Sampaguita St', 'PHONE NUMBER' => '12345']));
        $this->validate1();
        $this->assertSame('TO FIX', $v->fresh()->{'APP SCRIPT CHECKER'});
    }
}

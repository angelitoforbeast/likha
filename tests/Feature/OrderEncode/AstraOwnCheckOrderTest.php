<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\RunEncodeAstra;
use App\Models\AppSetting;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\AstraEncoder;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\OrderVars;
use App\Services\OrderEncode\Runner;
use App\Services\OrderEncode\Settings;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 347, ang buong daan: Upload to macro at Encode order (tunay na FlowEngine at Runner), ang tunay na Astra job ng encode,
 * saka ang order_* variable ng flow. Iisang peke ng OpenAI ang para sa encode at kay Astra (iisa ang URL nila), at bawat takbo
 * ay nagpapatunay na umabot ang sagot ni Astra. Gawa-gawa ang customer.
 */
class AstraOwnCheckOrderTest extends UploadEncodeTestCase
{
    private int $astraCalls = 0;

    /** Ang sagot ni Astra: [province, city, brgy] ng form. */
    private function fakeBoth(array $place): void
    {
        $astra = ['form' => ['name' => '', 'phone' => '09171234567', 'province' => $place[0], 'city' => $place[1], 'brgy' => $place[2]],
            'jnt' => ['province' => '', 'city' => '', 'barangay' => ''], 'intent' => 'order', 'issues' => [], 'needs_human' => true,
            'human_reason' => 'hindi makita sa list', 'confidence' => 'low', 'evidence' => ''];
        Http::swap(new Factory(app('events')));
        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/v1/responses' => function ($r) use ($astra) {
                if (str_contains((string) ($r->data()['instructions'] ?? ''), 'ORDER ENCODER')) {
                    $this->astraCalls++;

                    return Http::response(['id' => 'r1', 'output_text' => json_encode($astra), 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
                }
                $text = json_encode($r->data(), JSON_UNESCAPED_UNICODE);
                $answer = str_contains($text, 'province_ok') ? ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]
                    : (str_contains($text, 'correct BARANGAY') ? new \stdClass() : ['full_name' => 'Ana Cruz', 'address_line1' => 'Blk 5 Lot 3']);

                return Http::response(Fixtures::responses(json_encode($answer)));
            },
            'api.openai.com/v1/chat/completions' => fn ($r) => Http::response(Fixtures::chat(str_contains(json_encode($r->data()), 'Extract Address Line 1') ? 'Blk 5 Lot 3' : '')),
        ]);
    }

    /** @return array<string, array{0: string, 1: string, 2: array, 3: string, 4: string}> rules, setting ng address line, form, code, order_missing */
    public static function cases(): array
    {
        $out = [];
        foreach (['0' => 'old rules', '1' => 'new rules'] as $mode => $rules) {
            foreach (['off', 'live'] as $line) {
                $out["$rules, line $line, barangay"] = [(string) $mode, $line, ['Metro Manila', 'Quezon City', 'Testing Uno'], 'Barangay', 'barangay'];
                $out["$rules, line $line, city"] = [(string) $mode, $line, ['Metro Manila', 'Nowhere City', 'Testing Uno'], 'City and Barangay', 'city'];
                $out["$rules, line $line, full address"] = [(string) $mode, $line, ['', '', ''], 'Full Address', 'full_address'];
            }
        }

        return $out;
    }

    /** @dataProvider cases */
    public function test_S_347_1_4_encode_then_astra_then_the_order_variables(string $mode, string $line, array $place, string $code, string $missing): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-10-23 10:20', new \DateTimeZone('Asia/Manila'))); // binabasa ng OrderVars ang huling 7 araw lang
        config(['services.openai.key' => 'test-key-not-real', 'app.url' => 'https://likha.example.test']);
        AppSetting::set(Settings::SPOT_ASTRA, 'on');
        AppSetting::set(Settings::ADDRESS_LINE_MODEL, 'off'); // ang encode: gaya ng dati; si Astra ay nasa $line
        AstraEncoder::storeAddressRulesMode($mode);
        // Ang unang barangay ng city ang iniiwan ng encode (hindi ito ginagalaw ng spec).
        $this->writeList([['METRO-MANILA', 'QUEZON-CITY', 'ALICIA'], ['METRO-MANILA', 'QUEZON-CITY', 'HOLY SPIRIT']]);
        $this->fakeBoth($place);
        $this->fields()->set('PHONE', '0917 123 4567');
        $this->fields()->set('CXD', $this->details('Testing Uno'));
        $this->go($this->graph(['n2' => ['upload_macro', $this->uploadConfig()], 'n5' => ['encode_macro', ['astra' => true]], 'n3' => ['end']],
            [['n1', 'next', 'n2'], ['n2', 'next', 'n5'], ['n5', 'next', 'n3']]), 'order po', '2026-10-23 10:15', 'run-347');
        foreach (Queue::pushed(EncodeOrder::class) as $job) $job->handle(app(Runner::class));
        $o = OrderEncode::sole();
        $row = MacroOutput::sole();
        $this->assertSame(['Barangay', 'ALICIA', null], [$row->{'APP SCRIPT CHECKER'}, $row->BARANGAY, $row->STATUS], 'the encode');
        Queue::assertPushed(RunEncodeAstra::class, 1);

        AppSetting::set(Settings::ADDRESS_LINE_MODEL, $line);
        (new RunEncodeAstra($o->id))->handle(app(FlowEncode::class));

        $detail = json_decode((string) DB::table('ai_checker_logs')->value('detail'), true);
        $this->assertSame([$place[2], 1], [$detail['form']['brgy'], $this->astraCalls], 'the fake answer reached decide()');
        $row->refresh();
        $this->assertSame([$code, 'ALICIA', null], [$row->{'APP SCRIPT CHECKER'}, $row->BARANGAY, $row->STATUS]);
        $this->assertSame(['partial', $code], [$o->fresh()->input['astra']['status'], $o->fresh()->input['astra']['final_code']]);
        $vars = OrderVars::read(self::PAGE, (string) self::PSID);
        $this->assertSame([$code, 'address'], [$vars['order_checker'], $vars['order_hold_reason']]);
        if (in_array('order_missing', OrderVars::NAMES, true)) $this->assertSame($missing, $vars['order_missing']);
    }
}

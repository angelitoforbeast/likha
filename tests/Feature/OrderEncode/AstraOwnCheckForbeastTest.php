<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\ResumeChatbotAi;
use App\Jobs\RunEncodeAstra;
use App\Jobs\RunSpotAstra;
use App\Jobs\SendOrderToForbeast;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\AiCheckerRowRunner;
use App\Services\AstraAddressRules;
use App\Services\AstraEncoder;
use App\Services\OrderEncode\Encoder;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\Input;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\Runner;
use App\Services\PageSettings;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 347, amendment 3: para sa Forbeast, ang code ng sariling check ni Astra (may marka sa simula ng AI ANALYZE) ay parang TO FIX
 * pa rin. Ang bawat kaso ay pinapatakbo mula sa row na iniwan ng Astra ng base (TO FIX) at mula sa row na may marka; ang sagot,
 * ang mga padala at ang buong body ay dapat pareho: walang kulang at walang sobra. Gawa-gawa ang customer.
 */
class AstraOwnCheckForbeastTest extends UploadEncodeTestCase
{
    private const CODES = ['Barangay', 'City and Barangay', 'Full Address'];
    private const PLACE = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'ALICIA'];

    private array $answer = [];
    private array $bodies = [];
    private ?array $kept = null;
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_15_100000_add_forbeast_to_order_encodes_table.php']]);
        config([
            'app.url' => 'https://likha.example.test', 'services.openai.key' => 'test-key-not-real',
            'services.gateway.url' => 'https://fb.example.test/api', 'services.forbeast_site.key' => 'fbs_test_key_000000000000', 'services.forbeast_site.secret' => 'fb-site-secret',
            'order_encode.forbeast.since' => '2026-01-01T00:00:00+08:00',
        ]);
        app(PageSettings::class)->set(self::PAGE, 'chatbot', 'provider', 'gateway');
        app(PageSettings::class)->set(self::PAGE, 'chatbot', 'gateway', 'forbeast', false, null, true);
        $this->travelTo(new \DateTimeImmutable('2026-10-23 10:20', new \DateTimeZone('Asia/Manila')));
        Http::swap(new Factory(app('events')));
        Http::preventStrayRequests();
        Http::fake([
            'fb.example.test/*' => function (Request $r) {
                $this->bodies[] = [$r->method(), $r->data()];
                // Gaya ng SiteOrderController: ang mas mataas na version lang ang pumapalit.
                $new = $this->kept === null || $r->data()['version'] > $this->kept['version'];
                $same = !$new && $r->data()['version'] === $this->kept['version'];
                if ($new) $this->kept = $r->data();

                return Http::response(['order_id' => 812] + ($new ? [] : ($same ? ['duplicate' => true] : ['stale' => true])), 200);
            },
            'api.openai.com/v1/responses' => function (Request $r) {
                if (str_contains((string) ($r->data()['instructions'] ?? ''), 'ORDER ENCODER')) {
                    return Http::response(['id' => 'r1', 'output_text' => json_encode($this->answer), 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
                }
                $text = json_encode($r->data(), JSON_UNESCAPED_UNICODE);
                $answer = str_contains($text, 'province_ok') ? ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]
                    : (str_contains($text, 'correct BARANGAY') ? new \stdClass() : ['full_name' => 'Ana Cruz', 'address_line1' => 'Blk 5 Lot 3']);

                return Http::response(Fixtures::responses(json_encode($answer)));
            },
            'api.openai.com/v1/chat/completions' => fn (Request $r) => Http::response(Fixtures::chat(str_contains(json_encode($r->data()), 'Extract Address Line 1') ? 'Blk 5 Lot 3' : '')),
        ]);
        $this->resetQueue();
    }

    private function resetQueue(): void
    {
        Queue::fake([EncodeOrder::class, ResumeChatbotAi::class, RunSpotAstra::class, RunEncodeAstra::class, SendOrderToForbeast::class]);
        [$this->bodies, $this->kept, $this->ran] = [[], null, []];
    }

    /** @param array $over outputs, at price o input ng fields */
    private function encode(MacroOutput $row, string $final, array $over = []): OrderEncode
    {
        $fields = array_intersect_key($over, ['price' => 1, 'input' => 1]) + ['date' => '2026-10-23 10:15', 'page' => self::PAGE, 'name' => 'Ana Cruz', 'phone' => '09171234567',
            'input' => 'order po', 'shop' => "PAGE: Page Uno\nPRICE: ₱998", 'cxd' => 'Ana Cruz 09171234567', 'price' => '998'];

        return OrderEncode::create([
            'page' => self::PAGE, 'psid' => self::PSID, 'chat_id' => 13, 'flow_id' => 5, 'run_id' => bin2hex(random_bytes(4)), 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders',
            'row_number' => null, 'mode' => 'live', 'status' => 'done', 'macro_output_id' => $row->id,
            'input' => ['page_id' => self::PAGE_ID, 'upload' => 'encode', 'fields' => $fields],
            'outputs' => array_diff_key($over, ['price' => 1, 'input' => 1]) + ['name' => 'Ana Cruz', 'phone' => '09171234567', 'address_line' => 'Blk 5 Lot 3', 'province' => 'METRO-MANILA',
                'city' => 'QUEZON-CITY', 'barangay' => 'ALICIA', 'item' => 'Glow Serum', 'cod' => '998', 'remark' => '', 'r' => '✅', 'final' => $final, 'proceed' => false, 'hold' => null],
        ]);
    }

    private function send(): void
    {
        foreach (Queue::pushed(SendOrderToForbeast::class) as $job) {
            if (in_array($job, $this->ran, true)) continue;
            $this->ran[] = $job;
            $job->withFakeQueueInteractions()->handle(app(ForbeastOrders::class));
        }
    }

    /**
     * Ang row na may lahat ng resulta ng encode (kaya ang code lang ang puwedeng magbago), ang iniwan ni Astra dito (base: TO FIX;
     * head: ang code at ang marka), at ang sunod-sunod na encode, bawat isa ay pagkalipas ng isang minuto.
     *
     * @param array $steps bawat isa: [final, over, race (fn (int $id): void, pagkatapos mabasa ang row)]
     * @param array $row mga column ng row bago ang unang encode (hal. STATUS, HISTORICAL LOGS, AI ANALYZE)
     * @return array{steps: array, kept: ?array, code: ?string, note: ?string, logs: array}
     */
    private function chain(string $method, ?string $own, array $steps, array $row = [], ?string $lastState = null): array
    {
        MacroOutput::query()->delete();
        OrderEncode::query()->delete();
        $this->travelTo(new \DateTimeImmutable('2026-10-23 10:20', new \DateTimeZone('Asia/Manila')));
        $m = $this->existing(self::PLACE + ['PHONE NUMBER' => '9171234567', 'ADDRESS' => 'Blk 5 Lot 3']);
        $first = $this->encode($m, 'City');
        $this->assertTrue(app(LiveOrder::class)->{$method}($m, $first));
        $note = 'METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 hindi makita';
        $astra = $own === null ? ['APP SCRIPT CHECKER' => 'TO FIX', 'AI ANALYZE' => '✅ ' . $note . ' · TO FIX']
            : ['APP SCRIPT CHECKER' => $own, 'AI ANALYZE' => '⚠ ' . $own . ' (own check) · ' . $note];
        DB::table('macro_output')->where('id', $m->id)->update($row + $astra + ['HISTORICAL LOGS' => null]);
        if ($lastState !== null) {
            $first->forceFill(['forbeast_state' => $lastState, 'forbeast_version' => 1000, 'forbeast' => ['ref' => ForbeastOrders::ref((int) $m->id), 'row' => (int) $m->id, 'gateway' => 'forbeast',
                'stage' => 'uploaded', 'tries' => 1, 'reason' => null, 'queued_at' => now()->toIso8601String()]])->save();
        } else {
            $first->forceFill(['forbeast_state' => null, 'forbeast_version' => null, 'forbeast' => null])->save();
        }
        $this->resetQueue();
        $out = [];
        foreach ($steps as $step) {
            [$final, $over, $race] = $step + [1 => [], 2 => null];
            $this->travel(1)->minutes();
            $o = $this->encode($m, $final, $over);
            $loaded = MacroOutput::find($m->id);
            if ($race) $race((int) $m->id);
            [$sends, $puts] = [Queue::pushed(SendOrderToForbeast::class)->count(), count($this->bodies)];
            $ok = $loaded === null ? null : app(LiveOrder::class)->{$method}($loaded, $o);
            $this->send();
            $out[] = ['ok' => $ok, 'sends' => Queue::pushed(SendOrderToForbeast::class)->count() - $sends, 'bodies' => array_slice($this->bodies, $puts),
                'states' => OrderEncode::orderBy('id')->pluck('forbeast_state')->all()];
        }
        $now = DB::table('macro_output')->where('id', $m->id)->first();

        return ['steps' => $out, 'kept' => $this->kept, 'code' => $now->{'APP SCRIPT CHECKER'} ?? null, 'note' => $now->{'AI ANALYZE'} ?? null,
            'logs' => array_map(fn ($l) => implode('|', array_slice(explode('|', $l), 1)), array_values(array_filter(explode("\n", (string) ($now->{'HISTORICAL LOGS'} ?? '')))))];
    }

    /** Pareho ang lahat ng hakbang, ang itinabi ng Forbeast at ang code (maliban sa code na TO FIX sa base kapag may marka pa). */
    private function assertAsBase(string $method, string $own, array $steps, string $case, array $row = [], ?string $lastState = null, bool $sameCode = true): array
    {
        $base = $this->chain($method, null, $steps, $row, $lastState);
        $head = $this->chain($method, $own, $steps, $row, $lastState);
        $this->assertSame($base['steps'], $head['steps'], $case);
        $this->assertSame($base['kept'], $head['kept'], "$case: the order Forbeast keeps");
        if ($sameCode) $this->assertSame($base['code'], $head['code'], "$case: the code");

        return [$base, $head];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function methodsAndCodes(): array
    {
        $out = [];
        foreach (['encodeRow', 'update'] as $method) foreach (self::CODES as $code) $out["$method, $code"] = [$method, $code];

        return $out;
    }

    /** @return array<string, array{0: string}> */
    public static function methods(): array
    {
        return ['encodeRow' => ['encodeRow'], 'update' => ['update']];
    }

    public function test_S_347_2_7_the_marker_is_the_same_text_in_both_files(): void
    {
        $value = fn (string $class, string $name) => (new \ReflectionClassConstant($class, $name))->getValue();
        $this->assertSame(' (own check)', $value(LiveOrder::class, 'OWN_CHECK_MARK'));
        $this->assertSame($value(AstraAddressRules::class, 'OWN_CHECK_MARK'), $value(LiveOrder::class, 'OWN_CHECK_MARK'));
        $this->assertSame(self::CODES, $value(LiveOrder::class, 'OWN_CHECK_CODES'));
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_7_every_row_of_the_table_is_as_the_base(string $method, string $own): void
    {
        $other = ['address_line' => 'Blk 9 Lot 9'];
        $another = self::CODES[(array_search($own, self::CODES, true) + 1) % 3];
        $rest = 'METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 hindi makita';
        $note = '⚠ ' . $own . ' · ' . $rest;
        foreach ([null, ForbeastOrders::SENT, ForbeastOrders::FAILED, ForbeastOrders::PAUSED, ForbeastOrders::QUEUED] as $state) {
            $case = $state ?? 'never sent';
            [, $head] = $this->assertAsBase($method, $own, [[$own]], "same code, $case", [], $state);
            $this->assertSame([[true, 1], $own, $note], [[$head['steps'][0]['ok'], $head['steps'][0]['sends']], $head['code'], $head['note']], $case);
        }
        // Ang parehong code: ang marka ay naaalis at nasa log, gaya ng ibang pagbabago.
        $this->assertContains('Likha encode|AI ANALYZE|⚠ ' . $own . ' (own check) · ' . $rest . '|' . $note, $head['logs']);

        [$base, $head] = $this->assertAsBase($method, $own, [['TO FIX']], 'TO FIX, no other change');
        $this->assertSame([true, 0, [], 'TO FIX', $note], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $base['logs'], $head['code'], $head['note']]);
        $this->assertContains('Likha encode|APP SCRIPT CHECKER|' . $own . '|TO FIX', $head['logs']);

        [, $head] = $this->assertAsBase($method, $own, [['TO FIX', $other]], 'TO FIX, with another change');
        $this->assertSame([true, 1, $note], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $head['note']]);

        foreach (['City', '✅', $another, 'Barangay and Address Line'] as $final) {
            [, $head] = $this->assertAsBase($method, $own, [[$final]], "another code: $final");
            $this->assertSame([true, 1, $note], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $head['note']], $final);
        }

        // Blangko ang code, o binago ng staff: hindi ginagalaw ang code at ang marka, may remark man o wala.
        $staff = ['HISTORICAL LOGS' => '2026-10-23 10:00:00|Ana Staff|APP SCRIPT CHECKER|x|' . $own];
        foreach (['blank' => ['', []], 'staff' => [$own, $staff], 'staff, TO FIX' => ['TO FIX', $staff], 'staff, another code' => ['City', $staff]] as $name => [$final, $row]) {
            foreach (['' => $rest, 'Barangay' => '· Barangay'] as $remark => $text) {
                [, $head] = $this->assertAsBase($method, $own, [[$final, ['remark' => $remark]], [$final, ['remark' => $remark]]], "$name, remark \"$remark\"", $row, null, false);
                $this->assertSame([$own, '⚠ ' . $own . ' (own check) · ' . $text], [$head['code'], $head['note']], "$name, remark \"$remark\"");
            }
        }

        // Ang bagong remark ang nananalo.
        foreach ([$own, 'TO FIX', 'City'] as $final) {
            [$base, $head] = $this->assertAsBase($method, $own, [[$final, ['remark' => 'Barangay']]], "a new remark, $final");
            $this->assertSame(['Barangay', 'Barangay'], [$base['note'], $head['note']], $final);
        }
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_7_encodes_in_a_row_are_as_the_base(string $method, string $own): void
    {
        $remark = ['remark' => 'Barangay'];
        foreach ([
            'three unchanged' => [[$own], [$own], [$own]],
            'the code changes and comes back' => [[$own], ['City'], [$own], [$own]],
            'TO FIX, then the code twice' => [['TO FIX'], [$own], [$own]],
            'TO FIX three times' => [['TO FIX'], ['TO FIX'], ['TO FIX']],
            'another code, then the code twice' => [['City'], [$own], [$own]],
            'a blank code, then the code twice' => [[''], [$own], [$own]],
            'the same remark three times' => [[$own, $remark], [$own, $remark], [$own, $remark]],
            'a blank code with a remark, then the code' => [['', $remark], ['', $remark], [$own, $remark], [$own, $remark]],
            'a blank code with a remark, the code with none, then both' => [['', $remark], [$own], [$own, $remark], [$own]],
            'a blank code with a remark, TO FIX, then both' => [['', $remark], ['TO FIX'], ['TO FIX', $remark], [$own, $remark]],
            'a remark that starts like a kept note' => [['', ['remark' => '· x']], ['', ['remark' => 'x']], ['', ['remark' => '· x']], [$own, ['remark' => '· x']], [$own, ['remark' => '· x']]],
            'the three replies' => [[$own, ['price' => '998', 'input' => 'reply one']], [$own, ['price' => '1500', 'input' => 'reply two']], [$own, ['price' => '499', 'input' => 'reply three']]],
        ] as $case => $steps) {
            [, $head] = $this->assertAsBase($method, $own, $steps, $case);
            if ($case === 'three unchanged') $this->assertSame([1, 0, 0], array_column($head['steps'], 'sends'));
            if ($case === 'TO FIX three times') $this->assertSame([0, 0, 0], array_column($head['steps'], 'sends'));
        }
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_a_code_without_the_marker_sends_only_when_something_changed(string $method): void
    {
        foreach (self::CODES as $own) {
            $mark = '⚠ ' . $own . ' (own check) · ';
            $another = self::CODES[(array_search($own, self::CODES, true) + 1) % 3];
            foreach ([null, '', 'Barangay', '⚠ ' . $own . ' · METRO-MANILA', 'METRO-MANILA · 👤 ' . $mark . 'x', ' ' . $mark . 'x', '⚠ ' . $own . ' (own check)', '⚠ ' . strtolower($own) . ' (own check) · x',
                '⚠ ' . $another . ' (own check) · x', 'HOLD R4: ' . $mark, '✅ METRO-MANILA · 👤 ' . $mark . ' · TO FIX'] as $note) {
                $c = $this->chain($method, $own, [[$own], [$own]], ['AI ANALYZE' => $note]);
                $this->assertSame([[true, true], [0, 0], $note, []], [array_column($c['steps'], 'ok'), array_column($c['steps'], 'sends'), $c['note'], $c['logs']], "$own: " . json_encode($note, JSON_UNESCAPED_UNICODE));
            }
        }
        foreach (['TO FIX', '✅', 'City', 'Address Line', 'Barangay and Address Line'] as $code) {
            $c = $this->chain($method, 'Barangay', [[$code]], ['APP SCRIPT CHECKER' => $code, 'AI ANALYZE' => '⚠ ' . $code . ' (own check) · x']);
            $this->assertSame([true, 0, []], [$c['steps'][0]['ok'], $c['steps'][0]['sends'], $c['logs']], $code);
        }
    }

    /**
     * Ang naiwang marka (hal. ang classic button ay code lang ang binabago) ay hindi binibilang, at hindi na babalik: inaalis ito
     * kapag may isinusulat na code ang encode.
     *
     * @dataProvider methodsAndCodes
     */
    public function test_S_347_2_7_a_stale_marker_never_counts_again(string $method, string $own): void
    {
        $another = self::CODES[(array_search($own, self::CODES, true) + 1) % 3];
        foreach (['TO FIX', 'City', '✅', $another] as $code) {
            foreach (['METRO-MANILA · x' => '⚠ ' . $own . ' · METRO-MANILA · x', '· Barangay' => 'Barangay'] as $rest => $clean) {
                $row = fn (string $note) => ['APP SCRIPT CHECKER' => $code, 'AI ANALYZE' => $note];
                foreach ([[[$own], [$own], [$own]], [[$own, ['remark' => 'Barangay']], [$own, ['remark' => 'Barangay']]]] as $steps) {
                    $base = $this->chain($method, null, $steps, $row($rest === '· Barangay' ? 'Barangay' : 'x'));
                    $head = $this->chain($method, null, $steps, $row('⚠ ' . $own . ' (own check) · ' . $rest));
                    $case = "$code, $rest, " . json_encode($steps);
                    $this->assertSame([$base['steps'], $base['kept'], $base['code']], [$head['steps'], $head['kept'], $head['code']], $case);
                    $this->assertSame(isset($steps[0][1]) ? 'Barangay' : $clean, $head['note'], $case);
                }
            }
        }
        // Walang isinusulat na code: hindi ginagalaw ang naiwang marka, at walang padala.
        $head = $this->chain($method, null, [['City']], ['APP SCRIPT CHECKER' => 'City', 'AI ANALYZE' => '⚠ ' . $own . ' (own check) · x']);
        $this->assertSame([true, 0, '⚠ ' . $own . ' (own check) · x', []], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $head['note'], $head['logs']]);
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_the_words_of_the_marker_in_a_reason_or_a_remark_never_count(string $method): void
    {
        $words = '⚠ Barangay (own check) · ';
        // Ang dahilan ni Astra sa loob ng note na may marka: ang nasa simula lang ang naaalis.
        $reason = ['AI ANALYZE' => $words . 'METRO-MANILA · 👤 ' . $words . 'x'];
        $head = $this->chain($method, 'Barangay', [['Barangay'], ['Barangay']], $reason);
        $this->assertSame([[1, 0], '⚠ Barangay · METRO-MANILA · 👤 ' . $words . 'x'], [array_column($head['steps'], 'sends'), $head['note']]);
        // Ang remark ng encode na may mga salitang ito pagkatapos ng sariling simula nito.
        $remark = ['remark' => 'HOLD R4: ' . $words];
        [, $head] = $this->assertAsBase($method, 'Barangay', [['Barangay', $remark], ['Barangay', $remark]], 'remark');
        $this->assertSame([1, 0], array_column($head['steps'], 'sends'));
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_7_a_refused_write_never_sends_and_answers_as_the_base(string $method, string $own): void
    {
        $set = fn (array $values) => fn (int $id) => DB::table('macro_output')->where('id', $id)->update($values);
        $races = ['STATUS set after the load' => $set(['STATUS' => 'PROCEED']), 'CANNOT PROCEED set after the load' => $set(['STATUS' => 'CANNOT PROCEED']),
            'deleted' => fn (int $id) => DB::table('macro_output')->where('id', $id)->delete()];
        $rows = ['tab' => ["STATUS" => "\t"], 'line break' => ['STATUS' => "\n"], 'PROCEED' => ['STATUS' => 'PROCEED']];
        foreach ([$own, 'TO FIX', 'City'] as $final) {
            foreach ([[], ['address_line' => 'Blk 9 Lot 9']] as $over) {
                foreach ($races as $name => $race) {
                    [, $head] = $this->assertAsBase($method, $own, [[$final, $over, $race]], "$name, $final", [], null, false);
                    $this->assertSame(0, $head['steps'][0]['sends'], "$name, $final");
                }
                foreach ($rows as $name => $row) {
                    [, $head] = $this->assertAsBase($method, $own, [[$final, $over]], "$name, $final", $row, null, false);
                    $this->assertSame([0, $own], [$head['steps'][0]['sends'], $head['code']], "$name, $final");
                }
                $this->assertAsBase($method, $own, [[$final, $over]], "spaces, $final", ['STATUS' => '  ']);
                $this->assertAsBase($method, $own, [[$final, $over]], "waybill, $final", ['waybill' => 'JT0001'], null, $method === 'update');
            }
        }
        $this->assertSame(1, $this->chain($method, $own, [[$own]], ['STATUS' => '  '])['steps'][0]['sends']);
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_7_the_proceed_path_is_as_the_base(string $method, string $own): void
    {
        $proceed = ['proceed' => true];
        foreach (['PROCEED' => $proceed, 'no real address line' => $proceed + ['address_line' => '.'], 'the line is missing' => $proceed + ['address_line' => '', 'line_missing' => true]] as $name => $over) {
            foreach (['' => [], 'staff changed the address' => ['edited_address' => 1, 'ADDRESS' => 'n/a'], 'staff changed the place' => ['edited_barangay' => 1],
                'staff changed the code' => ['HISTORICAL LOGS' => '2026-10-23 10:00:00|Ana Staff|APP SCRIPT CHECKER|x|y']] as $who => $row) {
                [$base, $head] = $this->assertAsBase($method, $own, [['✅', $over], ['✅', $over]], "$name, $who", $row, null, false);
                if (!str_contains($who, 'the code')) $this->assertSame($base['code'], $head['code'], "$name, $who");
                $this->assertSame(str_starts_with((string) $base['note'], 'HOLD R7'), str_starts_with((string) $head['note'], 'HOLD R7'), "$name, $who");
            }
        }
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_7_only_the_marker_is_removed_from_a_note_staff_changed(string $method, string $own): void
    {
        // Ang lumang linya ng staff para sa AI ANALYZE ay nananatili kahit sinulatan na ulit ito ni Astra.
        $staff = ['HISTORICAL LOGS' => '2026-10-23 10:00:00|Ana Staff|AI ANALYZE|x|y'];
        foreach ([[[$own], [$own], [$own]], [['TO FIX'], [$own], [$own]], [['City'], [$own]], [[$own, ['remark' => 'Barangay']], [$own, ['remark' => 'Barangay']]]] as $steps) {
            [, $head] = $this->assertAsBase($method, $own, $steps, json_encode($steps), $staff);
            $this->assertSame('⚠ ' . $own . ' · METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 hindi makita', $head['note']);
        }
    }

    /** @return array<string, array{0: string, 1: ?string, 2: bool}> */
    public static function late(): array
    {
        $out = [];
        foreach (['encodeRow', 'update'] as $method) foreach ([null, 'Barangay'] as $own) foreach ([true, false] as $sent) {
            $out[$method . ', ' . ($own === null ? 'no marker' : 'marker') . ', the newer upload ' . ($sent ? 'was sent' : 'is waiting')] = [$method, $own, $sent];
        }

        return $out;
    }

    /**
     * Ang encode ng unang sagot ay natatapos pagkatapos ng Upload ng ikalawa: ang lumang datos ay hindi babalik sa Forbeast
     * kapag walang nabago; kapag may marka, ang lahat ay gaya ng sa base.
     *
     * @dataProvider late
     */
    public function test_S_347_2_7_a_late_encode_never_puts_back_older_data_that_the_base_would_not(string $method, ?string $own, bool $sent): void
    {
        $run = function (string $code, string $note) use ($method, $sent): array {
            MacroOutput::query()->delete();
            OrderEncode::query()->delete();
            $this->travelTo(new \DateTimeImmutable('2026-10-23 10:20', new \DateTimeZone('Asia/Manila')));
            $m = $this->existing(self::PLACE + ['PHONE NUMBER' => '9171234567', 'ADDRESS' => 'Blk 5 Lot 3']);
            app(LiveOrder::class)->{$method}($m, $this->encode($m, 'City'));
            DB::table('macro_output')->where('id', $m->id)->update(['APP SCRIPT CHECKER' => $code, 'AI ANALYZE' => $note]);
            $this->resetQueue();
            [$one, $two] = [$this->encode($m, 'Barangay', ['price' => '998', 'input' => 'REPLY ONE']), $this->encode($m, 'Barangay', ['price' => '1500', 'input' => 'REPLY TWO'])];
            // Nasa row na ang usapan ng unang sagot (sinusulat din ito ng update()), kaya walang mababago ang huling encode nito.
            DB::table('macro_output')->where('id', $m->id)->update(['all_user_input' => Encoder::allUserInput(new Input((array) $one->input['fields']))]);
            $this->travel(1)->minutes();
            app(ForbeastOrders::class)->queue($one, $m, ForbeastOrders::UPLOADED);
            $this->send();
            $this->travel(1)->minutes();
            app(ForbeastOrders::class)->queue($two, $m, ForbeastOrders::UPLOADED);
            if ($sent) $this->send();
            $this->travel(1)->minutes();
            $ok = app(LiveOrder::class)->{$method}(MacroOutput::find($m->id), $one); // ang huling encode ng unang sagot
            $this->send();

            return [$ok, Queue::pushed(SendOrderToForbeast::class)->count(), $this->bodies, $this->kept, OrderEncode::orderBy('id')->pluck('forbeast_state')->all()];
        };
        if ($own === null) {
            // Hindi 347 ang nagbigay ng code: walang nabago, walang padala, at ang ikalawang sagot ang nananatili.
            [$ok, $sends, , $kept] = $run('Barangay', 'Barangay');
            $this->assertSame([true, 2, 'REPLY TWO', '1500'], [$ok, $sends, str_contains($kept['details'], 'REPLY TWO') ? 'REPLY TWO' : 'REPLY ONE', $kept['price']]);

            return;
        }
        $this->assertSame($run('TO FIX', '✅ METRO-MANILA · TO FIX'), $run($own, '⚠ ' . $own . ' (own check) · METRO-MANILA'));
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_the_only_added_update_writes_to_fix_back(string $method): void
    {
        $queries = function (?string $own, string $final, array $row = []) use ($method): array {
            $this->chain($method, $own, [], $row);
            $m = MacroOutput::sole();
            $o = $this->encode($m, $final);
            $this->travel(1)->minutes();
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(LiveOrder::class)->{$method}(MacroOutput::find($m->id), $o);
            DB::disableQueryLog();

            return array_map(fn ($q) => preg_replace('/^update "macro_output" set .*? where/', 'update "macro_output" where', $q['query']), DB::getQueryLog());
        };
        foreach (self::CODES as $own) {
            foreach ([$own, 'City'] as $final) $this->assertSame($queries(null, $final), $queries($own, $final), "$own, $final");
            $base = $queries(null, 'TO FIX');
            $head = $queries($own, 'TO FIX');
            $this->assertSame([1, 2], [count($base), count($head)]);
            $this->assertSame([$base[0], 'update "macro_output" where "macro_output"."id" = ? and ("STATUS" is null or TRIM("STATUS") = \'\') and ("APP SCRIPT CHECKER" = ? and "AI ANALYZE" = ? and "HISTORICAL LOGS" is null)'], $head);
            $unmarked = ['APP SCRIPT CHECKER' => $own, 'AI ANALYZE' => 'x'];
            $this->assertSame($base, $queries($own, $own, $unmarked), 'no marker, nothing changed: only the read of the row');
        }
    }

    /** Ang kaso ng review: ang na-import na order na hindi pa naipapadala, ang button ni Astra, saka ang Encode order na walang upload. */
    public function test_S_347_2_7_the_first_send_of_an_imported_order_is_made_after_astra_and_an_unchanged_encode(): void
    {
        foreach (['0', '1'] as $mode) {
            MacroOutput::query()->delete();
            OrderEncode::query()->delete();
            $this->resetQueue();
            AstraEncoder::storeAddressRulesMode($mode);
            $this->writeList([['METRO-MANILA', 'QUEZON-CITY', 'ALICIA'], ['METRO-MANILA', 'QUEZON-CITY', 'COMMONWEALTH']]);
            $this->answer = ['form' => ['name' => '', 'phone' => '09171234567', 'province' => '', 'city' => '', 'brgy' => ''], 'jnt' => ['province' => '', 'city' => '', 'barangay' => ''],
                'intent' => 'order', 'issues' => [], 'needs_human' => true, 'human_reason' => 'walang address', 'confidence' => 'low', 'evidence' => ''];
            $row = $this->existing(self::PLACE + ['PHONE NUMBER' => '9171234567', 'ADDRESS' => 'Blk 5 Lot 3', 'ITEM_NAME' => 'Tea', 'COD' => '998',
                'all_user_input' => 'Ana Cruz 09171234567 order po', 'shop_details' => "PAGE: Page Uno\nPRICE: ₱998", 'extracted_details' => null]);

            $out = app(AiCheckerRowRunner::class)->run($row->id, 'astra', 'https://likha.example.test', ['source' => 'single']);
            $this->assertSame(['walang address', 'Full Address'], [$out['result']['log']['passes'][0]['resolve'][0]['answer']['human_reason'], $row->fresh()->{'APP SCRIPT CHECKER'}], 'the fake answer reached decide()');
            $this->assertStringStartsWith('⚠ Full Address (own check) · METRO-MANILA', $row->fresh()->{'AI ANALYZE'});
            Queue::assertNotPushed(SendOrderToForbeast::class);

            $this->go($this->graph(['n5' => ['encode_macro', ['astra' => false]], 'n3' => ['end']], [['n1', 'next', 'n5'], ['n5', 'next', 'n3']]), 'hello po', '2026-10-23 10:21', 'run-' . $mode);
            foreach (Queue::pushed(EncodeOrder::class) as $job) $job->handle(app(Runner::class));

            $o = OrderEncode::sole();
            $this->assertSame(['done', 'Full Address', 'Full Address'], [$o->status, $o->outputs['final'], $row->fresh()->{'APP SCRIPT CHECKER'}]);
            $this->assertStringStartsWith('⚠ Full Address · METRO-MANILA', $row->fresh()->{'AI ANALYZE'});
            Queue::assertPushed(SendOrderToForbeast::class, 1);
            foreach (Queue::pushed(SendOrderToForbeast::class) as $job) $job->withFakeQueueInteractions()->handle(app(ForbeastOrders::class));
            $this->assertSame(['sent', 1, 'PUT', 'encoded'], [$o->fresh()->forbeast_state, count($this->bodies), $this->bodies[0][0], $this->bodies[0][1]['status']]);
        }
    }

    /**
     * Amendment 4: ang import (walang row lock) ay sumulat pagkatapos mabasa ng encode ang row na may marka. Ang dagdag na UPDATE
     * (TO FIX, walang ibang nabago) ay hindi pumapalit sa mas bagong value.
     *
     * @dataProvider methodsAndCodes
     */
    public function test_S_347_2_9_the_write_back_never_replaces_the_code_or_the_note_of_an_import(string $method, string $own): void
    {
        $another = self::CODES[(array_search($own, self::CODES, true) + 1) % 3];
        $mark = '⚠ ' . $own . ' (own check) · METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 hindi makita';
        $cases = [
            'the code' => ['APP SCRIPT CHECKER' => 'City'], 'the code, another place code' => ['APP SCRIPT CHECKER' => $another],
            'the note' => ['AI ANALYZE' => 'HOLD R4: x'], 'the note, blank' => ['AI ANALYZE' => ''], 'the note, null' => ['AI ANALYZE' => null],
            'both' => ['APP SCRIPT CHECKER' => 'City', 'AI ANALYZE' => 'City'], 'both, the same code as a place code' => ['APP SCRIPT CHECKER' => $another, 'AI ANALYZE' => 'x'],
        ];
        foreach ($cases as $name => $values) {
            $race = fn (int $id) => DB::table('macro_output')->where('id', $id)->update($values);
            [, $head] = $this->assertAsBase($method, $own, [['TO FIX', [], $race]], $name, [], null, false);
            $this->assertSame([true, 0, []], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $head['logs']], $name);
            $now = $values + ['APP SCRIPT CHECKER' => $own, 'AI ANALYZE' => $mark];
            $this->assertSame([$now['APP SCRIPT CHECKER'], $now['AI ANALYZE']], [$head['code'], $head['note']], $name);
            // Kapag parehong sinulat ng import, ang mga susunod na encode ay gaya rin ng base.
            if (count($values) === 2) {
                foreach ([$values['APP SCRIPT CHECKER'], 'TO FIX', $own] as $next) $this->assertAsBase($method, $own, [['TO FIX', [], $race], [$next], [$next]], "$name, then $next");
            }
        }
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_9_the_write_back_still_works_and_no_other_write_has_its_condition(string $method, string $own): void
    {
        // Walang nagbago, o ibang column lang ang nagbago, sa pagitan: isinusulat ang TO FIX at inaalis ang marka.
        $note = '⚠ ' . $own . ' · METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 hindi makita';
        foreach ([null, fn (int $id) => DB::table('macro_output')->where('id', $id)->update(['extracted_details' => 'x'])] as $race) {
            [, $head] = $this->assertAsBase($method, $own, [['TO FIX', [], $race]], 'write-back');
            $this->assertSame([true, 0, 'TO FIX', $note], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $head['code'], $head['note']]);
        }
        // Ang write na ginagawa rin ng base ay hindi tinatanggihan: hindi nawawala ang padala nito.
        $race = fn (int $id) => DB::table('macro_output')->where('id', $id)->update(['APP SCRIPT CHECKER' => 'Province', 'AI ANALYZE' => 'x']);
        foreach ([[$own, []], ['City', []], ['TO FIX', ['address_line' => 'Blk 9 Lot 9']]] as [$final, $over]) {
            [, $head] = $this->assertAsBase($method, $own, [[$final, $over, $race]], "a write of the base, $final", [], null, false);
            $this->assertSame([true, 1], [$head['steps'][0]['ok'], $head['steps'][0]['sends']], $final);
        }
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_a_refused_write_with_a_change_answers_false(string $method): void
    {
        $races = ['STATUS' => fn (int $id) => DB::table('macro_output')->where('id', $id)->update(['STATUS' => 'PROCEED']), 'deleted' => fn (int $id) => DB::table('macro_output')->where('id', $id)->delete()];
        foreach ([null, 'Barangay'] as $own) {
            foreach ($races as $name => $race) {
                foreach (['Barangay', 'City'] as $final) {
                    $step = $this->chain($method, $own, [[$final, [], $race]])['steps'][0];
                    $this->assertSame([false, 0], [$step['ok'], $step['sends']], "$name, $final");
                }
            }
        }
    }

    /** Isang encode lang: inaalis ng ikalawa ang maling marka, kaya hindi ito makikita roon. @dataProvider methodsAndCodes */
    public function test_S_347_2_7_the_hold_of_proceed_has_no_marker_when_staff_changed_the_code(string $method, string $own): void
    {
        $staff = ['HISTORICAL LOGS' => '2026-10-23 10:00:00|Ana Staff|APP SCRIPT CHECKER|x|' . $own];
        [$base, $head] = $this->assertAsBase($method, $own, [['✅', ['proceed' => true, 'address_line' => '.']]], 'the hold', $staff);
        $this->assertStringStartsWith('HOLD R7', $head['note']);
        $this->assertSame([$base['note'], 'TO FIX'], [$head['note'], $head['code']]);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function methodsAndHistories(): array
    {
        $out = [];
        foreach (['encodeRow', 'update'] as $method) foreach (['null' => null, 'a line' => '2026-10-23 09:00:00|Ana Staff|COD|1|998'] as $name => $history) $out["$method, history $name"] = [$method, $history];

        return $out;
    }

    /**
     * Amendment 5: inayos ng staff ang ibang column (at may linya sa HISTORICAL LOGS) pagkatapos basahin ng encode ang row na may marka.
     * Ang dagdag na UPDATE (TO FIX, walang ibang nabago) ay hindi pumapalit sa mas bagong kasaysayan.
     *
     * @dataProvider methodsAndHistories
     */
    public function test_S_347_2_9_the_write_back_never_replaces_a_newer_edit_history(string $method, ?string $history): void
    {
        $line = '2026-10-23 10:20:30|Ana Staff|ADDRESS|Blk 5 Lot 3|Blk 7 Lot 1';
        $staff = function (int $id) use ($line) {
            $old = trim((string) DB::table('macro_output')->where('id', $id)->value('HISTORICAL LOGS'));
            DB::table('macro_output')->where('id', $id)->update(['ADDRESS' => 'Blk 7 Lot 1', 'edited_address' => 1, 'HISTORICAL LOGS' => ($old === '' ? '' : $old . "\n") . $line]);
        };
        $mark = '⚠ Barangay (own check) · METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 hindi makita';
        foreach (self::CODES as $own) {
            [, $head] = $this->assertAsBase($method, $own, [['TO FIX', [], $staff]], "$own, history " . json_encode($history), ['HISTORICAL LOGS' => $history], null, false);
            $logs = array_values(array_filter([$history, $line]));
            $this->assertSame([true, 0], [$head['steps'][0]['ok'], $head['steps'][0]['sends']], $own);
            $this->assertSame([$own, str_replace('Barangay', $own, $mark), array_map(fn ($l) => implode('|', array_slice(explode('|', $l), 1)), $logs)], [$head['code'], $head['note'], $head['logs']], $own);
            $this->assertSame('Blk 7 Lot 1', DB::table('macro_output')->value('ADDRESS'));
        }
    }

    /** @dataProvider methods */
    public function test_S_347_2_9_the_write_back_works_with_any_edit_history_when_nothing_changed(string $method): void
    {
        foreach (['null' => null, 'empty' => '', 'lines' => "2026-10-23 09:00:00|Ana Staff|COD|1|998\n2026-10-23 09:01:00|Ana Staff|ITEM_NAME|a|b"] as $name => $history) {
            foreach (self::CODES as $own) {
                $head = $this->chain($method, $own, [['TO FIX']], ['HISTORICAL LOGS' => $history]);
                $this->assertSame([true, 0, 'TO FIX'], [$head['steps'][0]['ok'], $head['steps'][0]['sends'], $head['code']], "$name, $own");
                $this->assertStringStartsWith('⚠ ' . $own . ' · ', $head['note'], "$name, $own");
                $this->assertContains('Likha encode|APP SCRIPT CHECKER|' . $own . '|TO FIX', $head['logs'], "$name, $own");
                $this->assertSame($name === 'lines' ? 4 : 2, count($head['logs']), "$name, $own");
            }
        }
    }
}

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
use App\Services\AstraEncoder;
use App\Services\OrderEncode\ForbeastOrders;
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
 * Spec 347, amendment 2: ang encode na walang nabagong column ay nagpapadala pa rin sa Forbeast kapag ang code nito ay isa sa
 * tatlong code na naibibigay ng sariling check ni Astra. Sa base, TO FIX ang nasa row, kaya ang nabagong code ang dahilan ng
 * padala. Ang bawat kaso ay pinapatakbo mula sa row ng dalawang panig, at ikinukumpara ang buong body. Gawa-gawa ang customer.
 */
class AstraOwnCheckForbeastTest extends UploadEncodeTestCase
{
    private const CODES = ['Barangay', 'City and Barangay', 'Full Address'];
    private const PLACE = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'ALICIA'];

    private array $answer = [];
    private array $bodies = [];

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

                return Http::response(['order_id' => 812], 201);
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
        $this->bodies = [];
    }

    private function encode(MacroOutput $row, string $final): OrderEncode
    {
        return OrderEncode::create([
            'page' => self::PAGE, 'psid' => self::PSID, 'chat_id' => 13, 'flow_id' => 5, 'run_id' => bin2hex(random_bytes(4)), 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders',
            'row_number' => null, 'mode' => 'live', 'status' => 'done', 'macro_output_id' => $row->id,
            'input' => ['page_id' => self::PAGE_ID, 'upload' => 'encode', 'fields' => ['date' => '2026-10-23 10:15', 'page' => self::PAGE, 'name' => 'Ana Cruz', 'phone' => '09171234567',
                'input' => 'order po', 'shop' => "PAGE: Page Uno\nPRICE: ₱998", 'cxd' => 'Ana Cruz 09171234567', 'price' => '998']],
            'outputs' => ['name' => 'Ana Cruz', 'phone' => '09171234567', 'address_line' => 'Blk 5 Lot 3', 'province' => 'METRO-MANILA', 'city' => 'QUEZON-CITY', 'barangay' => 'ALICIA',
                'item' => 'Glow Serum', 'cod' => '998', 'remark' => '', 'r' => '✅', 'final' => $final, 'proceed' => false, 'hold' => null],
        ]);
    }

    /**
     * Ang row na may lahat ng resulta ng encode (kaya ang code lang ang puwedeng magbago), ang code ni Astra dito, at ang
     * re-encode. Ibinabalik ang [sagot ng sulat, mga padala, mga body pagkatapos ng job, state, mga linya ng log].
     */
    private function reEncode(string $method, string $rowCode, string $final, ?string $lastState = null, array $edit = [], array $row = []): array
    {
        MacroOutput::query()->delete();
        OrderEncode::query()->delete();
        $m = $this->existing(self::PLACE + ['PHONE NUMBER' => '9171234567', 'ADDRESS' => 'Blk 5 Lot 3']);
        $this->assertTrue(app(LiveOrder::class)->{$method}($m, $this->encode($m, $final)));
        DB::table('macro_output')->where('id', $m->id)->update($edit + $row + ['APP SCRIPT CHECKER' => $rowCode, 'AI ANALYZE' => 'note ni Astra', 'HISTORICAL LOGS' => null]);
        $o = $this->encode($m, $final);
        if ($lastState !== null) {
            $o->forceFill(['forbeast_state' => $lastState, 'forbeast_version' => 1000, 'forbeast' => ['ref' => ForbeastOrders::ref((int) $m->id), 'row' => (int) $m->id, 'gateway' => 'forbeast',
                'stage' => 'uploaded', 'tries' => 1, 'reason' => null, 'queued_at' => now()->toIso8601String()]])->save();
        }
        $this->resetQueue();

        $ok = app(LiveOrder::class)->{$method}(MacroOutput::find($m->id), $o);

        $jobs = Queue::pushed(SendOrderToForbeast::class);
        foreach ($jobs as $job) $job->withFakeQueueInteractions()->handle(app(ForbeastOrders::class));

        return [$ok, $jobs->count(), $this->bodies, $o->fresh()->forbeast_state, array_filter(explode("\n", (string) $m->fresh()->{'HISTORICAL LOGS'}))];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function methodsAndCodes(): array
    {
        $out = [];
        foreach (['encodeRow', 'update'] as $method) foreach (self::CODES as $code) $out["$method, $code"] = [$method, $code];

        return $out;
    }

    /** @dataProvider methodsAndCodes */
    public function test_S_347_2_7_every_send_of_the_base_is_made_with_the_same_body(string $method, string $code): void
    {
        $edits = ['no edit' => [], 'name' => ['FULL NAME' => 'Ana Reyes', 'edited_full_name' => 1], 'price' => ['COD' => '1200', 'edited_cod' => 1]];
        foreach ([null, ForbeastOrders::SENT, ForbeastOrders::FAILED, ForbeastOrders::PAUSED, ForbeastOrders::QUEUED] as $state) {
            foreach ($edits as $name => $edit) {
                $case = ($state ?? 'never sent') . ', ' . $name;
                $base = $this->reEncode($method, 'TO FIX', $code, $state, $edit);
                $head = $this->reEncode($method, $code, $code, $state, $edit);

                $this->assertSame([true, 1, 1, 'sent'], [$base[0], $base[1], count($base[2]), $base[3]], "base: $case");
                $this->assertSame(array_slice($base, 0, 4), array_slice($head, 0, 4), $case);
                $this->assertSame('encoded', $head[2][0][1]['status'], $case);
                // Ang linya ng log lang ang wala: walang nabago sa row.
                $this->assertSame([1, 0], [count($base[4]), count($head[4])], $case);
            }
        }
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_any_other_unchanged_code_sends_nothing_as_at_the_base(string $method): void
    {
        foreach (['TO FIX', '✅', 'City', 'Province', 'Province and City', 'Province and Barangay', 'Address Line', 'Barangay and Address Line', 'City and Barangay and Address Line',
            'Full Address and Address Line', 'barangay', 'Barangay '] as $code) {
            $this->assertSame([true, 0, []], array_slice($this->reEncode($method, $code, $code), 0, 3), $code);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function methods(): array
    {
        return ['encodeRow' => ['encodeRow'], 'update' => ['update']];
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_a_row_with_a_status_sends_nothing_as_at_the_base(string $method): void
    {
        foreach (self::CODES as $code) {
            foreach (['PROCEED', 'CANNOT PROCEED'] as $status) {
                foreach (['TO FIX', $code] as $rowCode) {
                    $this->assertSame([0, []], array_slice($this->reEncode($method, $rowCode, $code, null, [], ['STATUS' => $status]), 1, 2), "$code, $status, row $rowCode");
                }
            }
            // Ang STATUS na puro espasyo ay blangko, gaya ng sa kondisyon ng UPDATE.
            $this->assertSame(1, $this->reEncode($method, $code, $code, null, [], ['STATUS' => '  '])[1], $code);
        }
    }

    public function test_S_347_2_7_a_row_with_a_waybill_is_as_at_the_base_in_each_path(): void
    {
        foreach (self::CODES as $code) {
            foreach (['encodeRow' => [false, 0], 'update' => [true, 1]] as $method => $expected) {
                foreach (['TO FIX', $code] as $rowCode) {
                    $this->assertSame($expected, array_slice($this->reEncode($method, $rowCode, $code, null, [], ['waybill' => 'JT0001']), 0, 2), "$method, $code, row $rowCode");
                }
            }
        }
    }

    /** @dataProvider methods */
    public function test_S_347_2_7_the_extra_send_adds_only_the_queries_of_the_queue(string $method): void
    {
        $m = $this->existing(self::PLACE + ['PHONE NUMBER' => '9171234567', 'ADDRESS' => 'Blk 5 Lot 3']);
        $log = function (callable $run): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $run();
            DB::disableQueryLog();

            return array_column(DB::getQueryLog(), 'query');
        };
        $queries = [];
        foreach (['City', 'Barangay'] as $code) {
            app(LiveOrder::class)->{$method}(MacroOutput::find($m->id), $this->encode($m, $code));
            $row = MacroOutput::find($m->id);
            $o = $this->encode($m, $code);
            $queries[$code] = $log(fn () => app(LiveOrder::class)->{$method}($row, $o));
        }
        $row = MacroOutput::find($m->id);
        $o = $this->encode($m, 'Barangay');
        $queue = $log(fn () => app(ForbeastOrders::class)->queue($o, $row, ForbeastOrders::ENCODED));

        $this->assertSame([], $queries['City']);
        $this->assertSame($queue, $queries['Barangay']);
        $this->assertNotSame([], array_filter($queue, fn ($q) => str_starts_with($q, 'update "order_encodes"')));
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
            Queue::assertNotPushed(SendOrderToForbeast::class);

            $this->go($this->graph(['n5' => ['encode_macro', ['astra' => false]], 'n3' => ['end']], [['n1', 'next', 'n5'], ['n5', 'next', 'n3']]), 'hello po', '2026-10-23 10:21', 'run-' . $mode);
            foreach (Queue::pushed(EncodeOrder::class) as $job) $job->handle(app(Runner::class));

            $o = OrderEncode::sole();
            $this->assertSame(['done', 'Full Address', ''], [$o->status, $o->outputs['final'], (string) $row->fresh()->{'HISTORICAL LOGS'}], 'the encode changed nothing');
            Queue::assertPushed(SendOrderToForbeast::class, 1);
            foreach (Queue::pushed(SendOrderToForbeast::class) as $job) $job->withFakeQueueInteractions()->handle(app(ForbeastOrders::class));
            $this->assertSame(['sent', 1, 'PUT', 'encoded'], [$o->fresh()->forbeast_state, count($this->bodies), $this->bodies[0][0], $this->bodies[0][1]['status']]);
        }
    }
}

<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\ResumeChatbotAi;
use App\Jobs\RunEncodeAstra;
use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotSequence;
use App\Models\ChatbotSequenceSubscription;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\Chatbot\ChatbotAiPool;
use App\Services\Chatbot\ChatbotAiQueue;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\ChatbotSequences;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\OrderEncode\FlowEncode;
use App\Services\OrderEncode\Runner;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 315 OM-2: ang Encode order na "Wait for the result (and Astra)": humihinto ang takbo (gaya ng AI step na naghihintay)
 * at itinutuloy sa parehong step kapag tapos na ang encode (at si Astra), sa main flow at sa sequence step; lampas sa max
 * wait: ang port na timeout (o next), at tuloy ang encode sa background.
 */
class EncodeWaitTest extends UploadEncodeTestCase
{
    use AddressLineFakes;

    /** @var array<int, int> ang mga job na napatakbo na */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-23 10:15:00', 'Asia/Manila'));
        $this->fields()->set('PHONE', '09181112222');
        $this->fields()->set('CXD', $this->details());
        $this->poolAlive();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function poolAlive(bool $alive = true): void
    {
        $alive ? Cache::put(ChatbotAiPool::BEAT, ['at' => now()->getTimestamp(), 'owner' => 'test-pool'], 3600) : Cache::forget(ChatbotAiPool::BEAT);
    }

    /** Ang tala ng resulta: ang Set field ng bawat daan (n7 PROCEED, n8 hindi, n9 timeout) ay isinusulat sa "seen". */
    private static function seen(string $what): array
    {
        return ['set', ['ops' => [['op' => 'set', 'field' => 'seen', 'value' => $what]]]];
    }

    /**
     * Start → n2 Upload to macro → n5 Encode order → next n6 Condition (order_status is PROCEED → n7, hindi → n8); timeout → n9
     * (kapag $timeout); failed → n4 End.
     */
    private function graphWith(array $encode, bool $timeout = true, bool $withUpload = true): array
    {
        $nodes = ['n5' => ['encode_macro', $encode + ['wait_result' => true]],
            'n6' => ['condition', ['rows' => [['variable' => 'order_status', 'rule' => 'is', 'value' => 'PROCEED']]]],
            'n7' => self::seen('proceed:{{order_missing}}'), 'n8' => self::seen('held:{{order_missing}}'), 'n9' => self::seen('timeout:{{order_encode_state}}'), 'n4' => ['end']];
        if ($withUpload) $nodes = ['n2' => ['upload_macro', $this->uploadConfig()]] + $nodes;
        $edges = [['n5', 'next', 'n6'], ['n6', 'row_1', 'n7'], ['n6', 'no', 'n8'], ['n5', 'failed', 'n4']];
        $edges = array_merge($withUpload ? [['n1', 'next', 'n2'], ['n2', 'next', 'n5'], ['n2', 'failed', 'n4']] : [['n1', 'next', 'n5']], $edges);
        if ($timeout) $edges[] = ['n5', 'timeout', 'n9'];

        return $this->graph($nodes, $edges);
    }

    private function flowWith(array $encode = [], bool $timeout = true, bool $withUpload = true): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => 'Orders', 'graph' => $this->graphWith($encode, $timeout, $withUpload)]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(ChatbotPage::class)->link(self::PAGE, $flow);

        return $flow->fresh();
    }

    private function chat(string $message): BotcakeChat
    {
        return BotcakeChat::create(['page_id' => self::PAGE_ID, 'page_name' => self::PAGE, 'psid' => (string) self::PSID, 'name' => 'Ana Cruz', 'message' => $message,
            'payload' => [], 'received_at' => now()]);
    }

    private function says(string $message): string
    {
        return app(ChatbotRunner::class)->handle($this->chat($message)->id);
    }

    /** Ang mga naka-queue na EncodeOrder (at RunEncodeAstra) na hindi pa napapatakbo. */
    private function encodeJobs(bool $astra = true): void
    {
        foreach (Queue::pushed(EncodeOrder::class) as $job) {
            if (in_array(spl_object_id($job), $this->ran, true)) continue;
            $this->ran[] = spl_object_id($job);
            $job->handle(app(Runner::class));
        }
        if (!$astra) return;
        foreach (Queue::pushed(RunEncodeAstra::class) as $job) {
            if (in_array(spl_object_id($job), $this->ran, true)) continue;
            $this->ran[] = spl_object_id($job);
            $job->handle(app(FlowEncode::class));
        }
    }

    /** Ang mga ResumeChatbotAi na hindi pa napapatakbo. @return int ilan ang pinatakbo */
    private function resumes(): int
    {
        $n = 0;
        foreach (Queue::pushed(ResumeChatbotAi::class) as $job) {
            if (in_array(spl_object_id($job), $this->ran, true)) continue;
            $this->ran[] = spl_object_id($job);
            $job->handle(app(ChatbotRunner::class));
            $n++;
        }

        return $n;
    }

    private function ticket(): ?object
    {
        return DB::table(ChatbotAiQueue::TABLE)->where('model', FlowEncode::MODEL)->orderByDesc('id')->first();
    }

    /** @return array<int, array> ang detail ng bawat `run` event, ayon sa ayos */
    private function runs(): array
    {
        return DB::table('chatbot_events')->where('type', 'run')->orderBy('id')->pluck('detail')->map(fn ($d) => (array) json_decode($d, true))->all();
    }

    /** @return array<int, array> ang detail ng mga encode_macro event */
    private function encodeEvents(): array
    {
        return DB::table('chatbot_events')->where('type', 'encode_macro')->orderBy('id')->pluck('detail')->map(fn ($d) => (array) json_decode($d, true))->all();
    }

    public function test_S_315_2_main_flow_waits_and_the_condition_sees_the_final_result_without_a_delay_step(): void
    {
        $this->flowWith(['astra' => false]);

        $this->assertSame('done', $this->says('order po'));

        // Humihinto sa Encode order: ticket, ang marka ng customer, walang Condition pa.
        $t = $this->ticket();
        $this->assertSame([FlowEncode::STATUS, $t->request_id], [$t->status, $this->fields()->get(CustomerFields::AI)]);
        $this->assertSame(180, (int) Carbon::parse($t->created_at)->diffInSeconds(Carbon::parse($t->deadline_at)));
        $this->assertSame(['waiting for the encode', 'n5'], [$this->runs()[0]['reason'], last($this->runs()[0]['path'])]);
        $this->assertNull($this->fields()->get('seen'));
        Queue::assertPushedOn('encode-live', EncodeOrder::class);

        $this->encodeJobs(); // tapos ang encode: ang resume agad (hindi hinihintay ang sweep)
        $this->assertSame(['answered', 'done'], [$this->ticket()->status, $this->ticket()->answer]);
        $this->assertSame(1, $this->resumes());

        $this->assertSame('proceed:', $this->fields()->get('seen'));
        $this->assertSame(['resumed after the encode', 'no next step'], [$this->runs()[1]['start'], $this->runs()[1]['reason']]);
        $this->assertSame(['n5', 'n6', 'n7'], $this->runs()[1]['path']);
        $this->assertSame([null, 'resumed'], [$this->fields()->get(CustomerFields::AI), $this->ticket()->status]);
        $this->assertSame('PROCEED', MacroOutput::sole()->STATUS);
        $this->assertSame('waited', last($this->encodeEvents())['result']);
    }

    public function test_S_315_2_main_flow_wait_on_a_held_order_reads_order_missing(): void
    {
        $this->gpt(['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);
        $this->fields()->set('CXD', $this->details('Nowhere'));
        $this->flowWith(['astra' => false]);

        $this->says('order po');
        $this->encodeJobs();
        $this->resumes();

        $this->assertSame('held:barangay', $this->fields()->get('seen'));
    }

    public function test_S_315_2_astra_runs_so_the_run_resumes_only_after_astra(): void
    {
        $calls = $this->astra(fix: true);
        $this->gpt(['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);
        $this->fields()->set('CXD', $this->details('Nowhere'));
        $this->flowWith(['astra' => true]);
        $this->says('order po');

        $this->encodeJobs(astra: false); // ang encode ay hold: si Astra ay naka-queue pa
        Queue::assertPushedOn('astra-live', RunEncodeAstra::class);
        $this->assertSame(FlowEncode::STATUS, $this->ticket()->status);
        Queue::assertNotPushed(ResumeChatbotAi::class);

        $this->encodeJobs(); // si Astra: PROCEED
        $this->assertSame(1, count($calls));
        $this->assertSame(1, $this->resumes());
        $this->assertSame('proceed:', $this->fields()->get('seen'));
    }

    public function test_S_315_2_astra_on_but_not_needed_resumes_after_the_encode(): void
    {
        $this->astra(fix: true);
        $this->flowWith(['astra' => true]); // PROCEED agad: walang Astra

        $this->says('order po');
        $this->encodeJobs();

        Queue::assertNotPushed(RunEncodeAstra::class);
        $this->assertSame(1, $this->resumes());
        $this->assertSame('proceed:', $this->fields()->get('seen'));
    }

    /** @return array<string, array{0: bool, 1: string}> may wire ang timeout, ang huling node */
    public static function timeouts(): array
    {
        return ['timeout wired' => [true, 'n9'], 'timeout not wired: next' => [false, 'n8']];
    }

    /** @dataProvider timeouts */
    public function test_S_315_2_past_the_max_wait_the_run_goes_to_timeout_and_the_row_is_still_encoded_later(bool $wired, string $last): void
    {
        $this->flowWith(['astra' => false, 'max_wait' => 30], $wired);
        $this->says('order po');

        Carbon::setTestNow(now()->addSeconds(20));
        ChatbotAiQueue::sweep();
        $this->assertSame(FlowEncode::STATUS, $this->ticket()->status); // hindi pa lampas

        Carbon::setTestNow(now()->addSeconds(11));
        ChatbotAiQueue::sweep(); // ang job ay hindi pa tumatakbo (mabagal ang worker)
        $this->assertSame(['failed', 'The encode did not finish in time.'], [$this->ticket()->status, $this->ticket()->error]);
        $this->assertSame(1, $this->resumes());

        $this->assertSame($last, last(last($this->runs())['path']));
        $this->assertSame($wired ? 'timeout:queued' : 'held:', $this->fields()->get('seen'));
        $this->assertSame(['timeout', 'No result in 30 s: the encode goes on in the background'], [last($this->encodeEvents())['result'], last($this->encodeEvents())['error']]);

        $this->encodeJobs(); // ang encode sa background, pagkatapos
        $this->assertSame('PROCEED', MacroOutput::sole()->STATUS);
        $this->assertSame(0, $this->resumes());
    }

    public function test_S_315_2_a_saved_max_wait_above_180_waits_180_on_run_amendment_315_1(): void
    {
        $flow = $this->flowWith(['astra' => false]);
        $graph = $flow->graph;
        foreach ($graph['nodes'] as &$n) if ($n['id'] === 'n5') $n['config']['max_wait'] = 600; // naka-save bago ang amendment, hindi dumaan sa clean
        unset($n);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['graph' => json_encode($graph)]);
        \App\Services\Chatbot\BotConfigCache::forgetFlow($flow->id);

        $this->says('order po');

        $t = $this->ticket();
        $this->assertSame([180, 180], [(int) Carbon::parse($t->created_at)->diffInSeconds(Carbon::parse($t->deadline_at)), json_decode($t->context, true)['wait']]);
    }

    public function test_S_315_2_wait_off_goes_on_at_once_as_in_143(): void
    {
        $graph = $this->graphWith(['astra' => false, 'wait_result' => false], timeout: false);
        $this->assertSame(['next', 'failed'], FlowGraph::ports(collect($graph['nodes'])->firstWhere('id', 'n5')));
        $flow = ChatbotFlow::create(['name' => 'Orders', 'graph' => $graph]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(ChatbotPage::class)->link(self::PAGE, $flow);

        $this->says('order po');

        $this->assertSame(0, DB::table(ChatbotAiQueue::TABLE)->count());
        $this->assertSame('held:', $this->fields()->get('seen')); // ang Condition ay agad: hindi pa na-encode
        Queue::assertPushed(EncodeOrder::class, 1);
    }

    public function test_S_315_2_a_customer_message_during_the_wait_waits_like_after_an_ai_step_and_nothing_is_encoded_twice(): void
    {
        $this->flowWith(['astra' => false]);
        $this->says('order po');

        $second = $this->chat('pakibilisan po');
        $this->assertSame('locked', app(ChatbotRunner::class)->handle($second->id)); // ang job ay ibinabalik sa queue
        Queue::assertPushed(EncodeOrder::class, 1);
        $this->assertSame(1, OrderEncode::count());

        $this->encodeJobs();
        $this->resumes();
        $this->assertSame('proceed:', $this->fields()->get('seen'));

        $this->assertSame('done', app(ChatbotRunner::class)->handle($second->id)); // tumatakbo na pagkatapos ng resume
    }

    public function test_S_315_2_a_row_already_being_encoded_is_waited_for_without_a_second_encode(): void
    {
        $row = $this->existing(['TIMESTAMP' => '09:00 23-10-2026', 'all_user_input' => "FB NAME: Ana Cruz\norder po", 'extracted_details' => $this->details(), 'CXD' => $this->details()]);
        $busy = OrderEncode::create([
            'page' => self::PAGE, 'psid' => self::PSID, 'chat_id' => 12, 'flow_id' => 5, 'run_id' => 'other', 'spreadsheet_id' => 'flow-node', 'tab' => 'All Orders',
            'row_number' => null, 'mode' => 'live', 'status' => 'queued', 'macro_output_id' => $row->id,
            'input' => ['row' => [], 'node' => 'n5', 'page_id' => self::PAGE_ID, 'upload' => 'encode', 'linked' => true, 'encode' => ['node' => 'n5', 'astra' => false],
                'fields' => ['date' => '09:00 23-10-2026', 'page' => self::PAGE, 'name' => 'Ana Cruz', 'phone' => '09171234567', 'input' => 'order po',
                    'shop' => "PAGE: Page Uno\nPRICE: ₱998", 'cxd' => $this->details(), 'price' => '998']],
        ]);
        $this->flowWith(['astra' => false], withUpload: false);

        $this->says('order po');

        Queue::assertNotPushed(EncodeOrder::class);
        $this->assertSame($busy->id, json_decode($this->ticket()->context, true)['order_encode']);
        (new EncodeOrder($busy->id, true))->handle(app(Runner::class));
        $this->assertSame(1, $this->resumes());
        $this->assertSame('proceed:', $this->fields()->get('seen'));
    }

    public function test_S_315_2_the_test_tab_queues_nothing_and_does_not_wait(): void
    {
        $run = $this->go($this->graphWith(['astra' => false]), test: true);

        $this->assertSame(['next', 'Test: would encode'], [$this->step($run, 'n5')['port'], $this->step($run, 'n5')['note']]);
        $this->assertFalse($run->aiPending);
        $this->assertSame([0, 0], [OrderEncode::count(), DB::table(ChatbotAiQueue::TABLE)->count()]);
        Queue::assertNothingPushed();
    }

    public function test_S_315_2_a_failed_encode_job_resumes_through_timeout_at_once(): void
    {
        $this->flowWith(['astra' => false]);
        $this->says('order po');

        (new EncodeOrder(OrderEncode::sole()->id))->failed(new \RuntimeException('worker died'));

        $this->assertSame(['answered', 'failed'], [$this->ticket()->status, $this->ticket()->answer]);
        $this->assertSame(1, $this->resumes());
        $this->assertSame('timeout:failed', $this->fields()->get('seen'));
        $this->assertSame('The encode failed', last($this->encodeEvents())['error']);
    }

    public function test_S_315_2_a_lost_encode_job_resumes_through_timeout_by_the_sweep(): void
    {
        $this->flowWith(['astra' => false, 'max_wait' => 60]);
        $this->says('order po'); // ang job ay hindi kailanman tumakbo

        Carbon::setTestNow(now()->addSeconds(61));
        ChatbotAiQueue::sweep();
        $this->resumes();

        $this->assertSame('timeout:queued', $this->fields()->get('seen'));
        $this->assertNull($this->fields()->get(CustomerFields::AI)); // hindi naiipit ang customer
    }

    public function test_S_315_2_without_a_running_ai_pool_the_step_does_not_wait(): void
    {
        $this->poolAlive(false);
        $this->flowWith(['astra' => false]);

        $this->says('order po');

        $this->assertSame(0, DB::table(ChatbotAiQueue::TABLE)->count());
        $this->assertSame('held:', $this->fields()->get('seen'));
        $wait = (array) json_decode((string) DB::table('chatbot_events')->where('type', 'encode_wait')->value('detail'), true);
        $this->assertSame(['queued', 'not_waiting', 'the AI pool is not running'], [last($this->encodeEvents())['result'], $wait['result'] ?? null, $wait['reason'] ?? null]);
    }

    /** Isang sequence na ang step 1 ay ang flow na ito, at ang customer ay naka-subscribe at due na. */
    private function sequenceWith(array $encode): ChatbotSequenceSubscription
    {
        $flow = ChatbotFlow::create(['name' => 'Ask address step', 'graph' => $this->graphWith($encode)]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        $seq = ChatbotSequence::create(['name' => 'Ask address', 'active' => true, 'exit_on_reply' => true]);
        $seq->steps()->create(['position' => 1, 'delay_amount' => 0, 'delay_unit' => 'minutes', 'flow_id' => $flow->id, 'active' => true]);
        $seq->steps()->create(['position' => 2, 'delay_amount' => 1, 'delay_unit' => 'hours', 'flow_id' => $flow->id, 'active' => true]);
        app(PageSettings::class)->set(self::PAGE, 'botcake', 'page_id', self::PAGE_ID);
        $this->chat('order po'); // ang huling mensahe ng customer (24 oras)
        app(ChatbotSequences::class)->subscribe($seq->id, (int) self::PAGE_ID, self::PSID, 'inbox');

        return ChatbotSequenceSubscription::sole();
    }

    public function test_S_315_2_a_sequence_step_waits_and_resumes_inside_the_step(): void
    {
        $sub = $this->sequenceWith(['astra' => false]);

        $this->assertSame('waiting', app(ChatbotSequences::class)->runStep($sub->id));

        // Hindi umusad ang step, at hindi ito kukunin ulit ng tick habang naghihintay.
        $sub->refresh();
        $this->assertSame([1, 'active'], [(int) $sub->current_step, $sub->status]);
        $this->assertTrue($sub->next_send_at->gt(now()->addSeconds(180)));
        $this->assertSame(0, app(ChatbotSequences::class)->tick());
        $this->assertSame(1, json_decode($this->ticket()->context, true)['sequence']['subscription_id']);
        $this->assertNull($this->fields()->get('seen'));

        $this->encodeJobs();
        $this->assertSame(1, $this->resumes());

        $this->assertSame('proceed:', $this->fields()->get('seen'));
        $sub->refresh();
        $this->assertSame([2, 'active'], [(int) $sub->current_step, $sub->status]); // umusad sa step 2 (1 oras)
        $this->assertSame(['resumed after the encode', ['n5', 'n6', 'n7']], [last($this->runs())['start'], last($this->runs())['path']]);
        $this->assertSame('ran', json_decode(DB::table('chatbot_events')->where('type', 'sequence')->orderByDesc('id')->value('detail'), true)['op']);
        $this->assertSame('PROCEED', MacroOutput::sole()->STATUS);
    }

    public function test_S_315_2_a_sequence_step_whose_customer_left_the_sequence_while_waiting_is_not_continued(): void
    {
        $sub = $this->sequenceWith(['astra' => false]);
        app(ChatbotSequences::class)->runStep($sub->id);
        app(ChatbotSequences::class)->exitOnReply((int) self::PAGE_ID, self::PSID); // sumagot ang customer

        $this->encodeJobs();
        $this->resumes();

        $this->assertNull($this->fields()->get('seen'));
        $this->assertNull($this->fields()->get(CustomerFields::AI));
        $this->assertSame('unsubscribed', $sub->fresh()->status);
        $this->assertSame('PROCEED', MacroOutput::sole()->STATUS); // ang encode ay tapos pa rin
    }

    public function test_S_315_2_a_sequence_step_past_the_max_wait_goes_to_timeout(): void
    {
        $sub = $this->sequenceWith(['astra' => false, 'max_wait' => 30]);
        app(ChatbotSequences::class)->runStep($sub->id);

        Carbon::setTestNow(now()->addSeconds(31));
        ChatbotAiQueue::sweep();
        $this->resumes();

        $this->assertSame('timeout:queued', $this->fields()->get('seen'));
        $this->assertSame(2, (int) $sub->fresh()->current_step);
    }

    /** Spec 322 S-322.3.8: ang paghihintay ng resulta ay nakikita ang bagong code at ang order_missing, walang delay step. */
    public function test_S_322_3_8_a_wait_for_result_encode_sees_the_address_line_code_and_order_missing_without_a_delay_step(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false, 'purok/kalye o landmark')]);
        $this->flowWith(['astra' => false]);

        $this->says('order po');
        $this->encodeJobs();
        $this->assertSame(1, $this->resumes());

        $this->assertSame('held:address_line', $this->fields()->get('seen'));
        $this->assertSame('Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
    }

    /** Spec 322 S-322.4.1: ang code na "Address Line" lang: walang Astra, at tuloy agad ang naghihintay na takbo. */
    public function test_S_322_4_1_only_the_address_line_wrong_queues_no_astra_and_the_wait_resumes_after_the_encode(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)]);
        $this->flowWith(['astra' => true]);

        $this->says('order po');
        $this->encodeJobs(astra: false);

        Queue::assertNotPushed(RunEncodeAstra::class);
        $this->assertSame(1, $this->resumes());
        $this->assertSame('held:address_line', $this->fields()->get('seen'));
        $o = OrderEncode::where('status', 'done')->sole();
        $this->assertContains('Astra: skipped (only the address line is wrong: Astra fixes places, not the street line)', $o->input['live_notes'] ?? []);
        $this->assertArrayNotHasKey('astra_queued', $o->input['encode']);
    }
}

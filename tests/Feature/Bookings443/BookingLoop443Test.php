<?php

namespace Tests\Feature\Bookings443;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\ChatbotFlow;
use App\Services\Bookings\GenericBookingFlow;
use App\Services\Chatbot\ChatbotAi;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Bookings412\BookingTestCase;

require_once __DIR__ . '/../Bookings412/BookingTestCase.php';

/**
 * Spec 443: the one-loop booking flow, from flow.json through create.php, run by the real flow engine with a fake AI on a
 * fake Appointments page "Tech Flask Ph" (Likha; Cleaning 45 min, Filling 30 min asking "Preferred branch" (required) and
 * "Payment method"; Dr. Sofia Reyes and Dr. Carlo Lim, Mon-Fri 9-12 and 13-17). Now is Tuesday 2026-12-15 10:00 Manila.
 * The fake AI answers by the field each AI step saves to; every turn says what each step answers.
 */
class BookingLoop443Test extends BookingTestCase
{
    private const TF = 'Tech Flask Ph';
    private const TF_ID = '5001';

    /** What each AI step was sent in the last turn, by its field. @var array<string, list<array{role: string, content: string}>> */
    public array $asked = [];
    /** @var array<string, string> */
    public array $answers = [];

    private static function dir(): string
    {
        return getenv('BOOKING_LOOP_DIR') ?: 'C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/bookingloop';
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->seedPage(self::TF, self::TF_ID);
        $test = $this;
        $this->app->instance(ChatbotAi::class, new class($test) extends ChatbotAi {
            public function __construct(private $test)
            {
            }

            public function answer(FlowRun $run, string $nodeId, string $model, array $messages, int $maxTokens): array
            {
                $node = collect($run->graph['nodes'])->firstWhere('id', $nodeId);
                $field = ChatbotVars::norm((string) $node['config']['save_to']);
                $this->test->asked[$field] = $messages;

                return ['ok' => true, 'text' => $this->test->answers[$field] ?? '', 'error' => null];
            }
        });
        if (!defined('BOOKING_LOOP_NO_RUN')) define('BOOKING_LOOP_NO_RUN', true);
        require_once self::dir() . '/create.php';
    }

    private function flow(): ChatbotFlow
    {
        return bookingLoopCreate((string) file_get_contents(self::dir() . '/flow.json'))['flow'];
    }

    /** One message of customer $psid, through the flow engine (a real customer run, the test outbox). */
    private function turn(ChatbotFlow $flow, int $psid, string $text, array $answers): FlowRun
    {
        $this->asked = [];
        $this->answers = $answers;
        $run = new FlowRun($flow->id, $flow->graph, self::TF, self::TF_ID, [], new CustomerFields((int) self::TF_ID, $psid), null, $text, 'Isabel Mendoza', now('Asia/Manila')->format('Y-m-d H:i'));
        Company::as('likha', fn () => app(FlowEngine::class)->run($run, new TestOutbox()));
        // After every reply the flow waits for the next message at the wait step.
        $this->assertNull($run->stopped, json_encode($run->path));
        $this->assertSame($flow->id . ':n29', (string) (new CustomerFields((int) self::TF_ID, $psid))->get(CustomerFields::WAIT), 'waits at n29: ' . json_encode($run->path));

        return $run;
    }

    private function field(int $psid, string $name): string
    {
        return (string) (new CustomerFields((int) self::TF_ID, $psid))->get(ChatbotVars::norm($name));
    }

    private static function sends(FlowRun $run): array
    {
        return array_map(fn ($s) => (string) ($s['messages'][0]['text'] ?? ''), $run->sends);
    }

    private static function steps(FlowRun $run): array
    {
        return array_map(fn ($p) => $p['node'] . ($p['port'] !== null ? ':' . $p['port'] : ''), $run->path);
    }

    public function test_443_flow_json_is_the_editor_clean_graph_and_create_makes_one_published_unlinked_flow(): void
    {
        $json = (string) file_get_contents(self::dir() . '/flow.json');
        $graph = json_decode($json, true);
        $this->assertSame(FlowGraph::clean(BookingLoopGraph::graph()), $graph, 'flow.json is the builder graph as the editor saves it');
        $this->assertSame($graph, FlowGraph::clean($graph));
        $this->assertNull(FlowGraph::publishProblems($graph));
        $types = array_values(array_unique(array_column($graph['nodes'], 'type')));
        sort($types);
        $this->assertSame(['ai', 'booking_book', 'booking_change', 'booking_fields', 'booking_open_times', 'condition', 'send', 'set', 'start'], $types);
        $places = array_map(fn ($n) => $n['x'] . ',' . $n['y'], $graph['nodes']);
        $this->assertCount(count($places), array_unique($places), 'every node has its own place in the editor');
        // History: no AI step reads the chat (specs 440, 442; AI 1 since the fix of 2026-12-20). Only AI 2 sends.
        $ai = collect($graph['nodes'])->where('type', 'ai')->mapWithKeys(fn ($n) => [$n['id'] => [$n['config']['save_to'], $n['config']['history'], $n['config']['send']]])->all();
        $this->assertSame(['n3' => ['booking intent', 0, false], 'n6' => ['booking date', 0, false], 'n7' => ['booking service', 0, false], 'n8' => ['booking staff', 0, false],
            'n9' => ['booking time', 0, false], 'n28' => ['booking answer', 0, true]], $ai);
        $reply = collect($graph['nodes'])->firstWhere('id', 'n28')['config']['system'];
        $this->assertStringContainsString(GenericBookingFlow::OPEN_RULE, $reply);
        $this->assertStringContainsString('Never ask for a mobile number or a phone number.', $reply);
        $this->assertStringNotContainsString('mobile number ninyo', $json, 'no step asks for the mobile number');
        $this->assertStringNotContainsString("answer with today's date", $json, 'the date is never today by default');
        // The day words the date step may answer are read by the booking steps (Tuesday Dec 15 now); NONE is no date.
        $day = fn (string $t) => \App\Services\Bookings\OpenTimes::day($t)?->toDateString();
        $this->assertSame(['2026-12-16', '2026-12-15', '2026-12-21', '2026-12-21', '2026-12-19', '2026-12-18', null, null],
            [$day('tomorrow'), $day('today'), $day('monday'), $day('next monday'), $day('saturday'), $day('2026-12-18'), $day('NONE'), $day('')]);

        // An existing flow and a page linked to it: neither is changed.
        $other = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);
        $other->forceFill(['published_at' => now()->subDay()])->save();
        Company::as('likha', fn () => app(ChatbotPage::class)->link(self::TF, $other, null));
        $before = DB::table('chatbot_flows')->where('id', $other->id)->first();

        $made = bookingLoopCreate($json, null);
        $this->assertTrue($made['created']);
        $flow = $made['flow'];
        $this->assertSame([BookingLoopGraph::NAME, true, $graph], [$flow->name, $flow->published_at !== null, $flow->graph]);
        $this->assertNull($flow->draft_graph);
        $this->assertSame(['Booking loop (spec 443)'], DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->pluck('note')->all());
        $this->assertSame($other->id, Company::as('likha', fn () => app(ChatbotPage::class)->flow(self::TF))?->id, 'the page keeps its flow (no link)');
        $this->assertSame(0, DB::table('page_settings')->where('key', 'flow_id')->where('value', (string) $flow->id)->count(), 'no page is linked to the new flow');
        $this->assertEquals($before, DB::table('chatbot_flows')->where('id', $other->id)->first(), 'the other flow is untouched');
        // Run again: the same flow, nothing written.
        $again = bookingLoopCreate($json, null);
        $this->assertSame([false, $flow->id, 1], [$again['created'], $again['flow']->id, ChatbotFlow::where('name', BookingLoopGraph::NAME)->count()]);
    }

    /** Fix 2026-12-20: the date step answers the weekday word only; the reply names the result's day and is polite. */
    public function test_443_date_and_reply_prompts_have_the_weekday_and_polite_rules(): void
    {
        $graph = json_decode((string) file_get_contents(self::dir() . '/flow.json'), true);
        $date = collect($graph['nodes'])->firstWhere('id', 'n6')['config'];
        $reply = collect($graph['nodes'])->firstWhere('id', 'n28')['config'];
        $this->assertSame([0, 0], [$date['history'], $reply['history']], 'neither reads the chat history');
        foreach (['Never work out a calendar date yourself.', 'answer only its English name in lowercase: monday, tuesday,', 'answer like: next monday',
            'ngayon, today or mamaya: answer today. bukas or tomorrow: answer tomorrow.', 'Answer YYYY-MM-DD only when the customer writes a month and a day',
            'A day in the customer\'s last message always replaces the saved day.',
            '"may bakante po ba sa Tuesday para sa Dental Check-up?" -> tuesday', '"sa Monday po?" (saved day 2026-12-22) -> monday'] as $rule) {
            $this->assertStringContainsString($rule, $date['system']);
        }
        foreach (['Always name the day exactly as it is written in the result (like "Monday, Dec 21")', 'Say there is no open time only when the result starts with NONE',
            'OPEN (the result starts with OPEN): there are open times; list them', 'Never say there is no open time.', 'use po and opo, and niyo, kayo and inyo',
            'never use mo, ka, iyo or iyong', 'Never ask for a mobile number or a phone number.', 'Do not start with "Pasensya na"', GenericBookingFlow::OPEN_RULE] as $rule) {
            $this->assertStringContainsString($rule, $reply['system']);
        }
    }

    /** Fix 2026-12-20: on Sunday Dec 20 the date step answers "tuesday", then "monday": the open times of those days. */
    public function test_443_a_weekday_word_from_the_date_step_looks_up_that_coming_day(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 03:59:00', 'Asia/Manila'));
        $flow = $this->flow();
        $look = ['booking intent' => 'TINGNAN_ORAS', 'booking service' => 'Cleaning', 'booking staff' => 'any', 'booking time' => 'NONE', 'booking answer' => 'May bakante po.'];
        $run = $this->turn($flow, 7010, 'may bakante po ba sa Tuesday para sa Cleaning?', $look + ['booking date' => 'tuesday']);
        $this->assertSame(['n10:row_2', 'n13:open', 'n21:next'], array_slice(self::steps($run), 11, 3));
        $this->assertSame('2026-12-22', $this->field(7010, 'booking_date'));
        $this->assertStringStartsWith('OPEN: the open times for Cleaning on Tuesday, Dec 22: 9:00 AM', $this->field(7010, 'booking_result'));
        $this->assertStringContainsString('[OPEN: the open times for Cleaning on Tuesday, Dec 22:', $this->asked['booking answer'][0]['content']);
        $this->assertSame('may bakante po ba sa Tuesday para sa Cleaning?', $this->asked['booking date'][1]['content'], 'the date step reads the message');
        // A day in the newest message replaces the saved one.
        $this->turn($flow, 7010, 'sa Monday po?', $look + ['booking date' => 'monday']);
        $this->assertSame('2026-12-21', $this->field(7010, 'booking_date'));
        $this->assertStringStartsWith('OPEN: the open times for Cleaning on Monday, Dec 21: 9:00 AM', $this->field(7010, 'booking_result'));
        $this->assertSame(0, Appointment::count());
    }

    /** Fix 2026-12-20 (2): AI 1 reads no chat history and is asked for the word; the reply never invents a day on an empty result. */
    public function test_443_decide_step_has_no_history_and_the_reply_has_the_empty_result_rule(): void
    {
        $graph = json_decode((string) file_get_contents(self::dir() . '/flow.json'), true);
        $decide = collect($graph['nodes'])->firstWhere('id', 'n3')['config'];
        $this->assertSame([0, 10], [$decide['history'], $decide['max_tokens']]);
        $this->assertSame("Customer's last message: {{last_input}}\nAnswer with one word only: BOOK_NA, TINGNAN_ORAS, PALIT_ORAS, CANCEL or SAGOT.", $decide['user']);
        foreach (['The last message sent to the customer: [{{booking_answer}}]', 'Saved so far: service [{{booking_service}}]',
            'A question about open days or times (like "may bakante po ba sa Tuesday?") is always TINGNAN_ORAS, even when the customer asked it before.',
            'BOOK_NA - ', 'TINGNAN_ORAS - ', 'PALIT_ORAS - ', 'CANCEL - ', 'SAGOT - ', 'Answer with the word only, nothing else.'] as $rule) {
            $this->assertStringContainsString($rule, $decide['system']);
        }
        $this->assertStringContainsString('- When the result is empty: never say a day has no open time and never name a date or a day that is not in the result; ask for what is missing or answer their question.',
            collect($graph['nodes'])->firstWhere('id', 'n28')['config']['system']);
    }

    /** Fix 2026-12-20 (2): after "Wala pong bakanteng oras..." replies, the same question still looks up and lists the open times. */
    public function test_443_a_repeated_open_times_question_after_wala_replies_lists_the_open_times(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 04:30:00', 'Asia/Manila'));
        $flow = $this->flow();
        foreach (range(1, 6) as $i) {
            DB::table('botcake_chats')->insert(['page_id' => self::TF_ID, 'page_name' => self::TF, 'psid' => '7020', 'name' => 'Isabel Mendoza',
                'message' => 'Wala pong bakanteng oras sa Tuesday, Dec 22.', 'payload' => '[]', 'received_at' => now()->subMinutes(20 - $i)]);
        }
        $q = 'may bakante po ba sa Tuesday para sa Cleaning?';
        // The old failure: a step word missing, nothing checked; the reply only gets an empty result.
        $run = $this->turn($flow, 7020, $q, ['booking intent' => 'Wala pong bakanteng oras sa Tuesday para', 'booking answer' => 'Para po saan pong service?']);
        $this->assertSame(['n1:next', 'n2:next', 'n33:no', 'n3:success', 'n4:no', 'n5:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertStringContainsString('What the booking system did this turn: []', $this->asked['booking answer'][0]['content']);
        $this->assertStringContainsString('When the result is empty: never say a day has no open time', $this->asked['booking answer'][0]['content']);
        // Asked again: AI 1 gets only its prompt and the message (no "Wala..." lines), answers TINGNAN_ORAS, the open times are listed.
        $run = $this->turn($flow, 7020, $q, ['booking intent' => 'TINGNAN_ORAS', 'booking date' => 'tuesday', 'booking service' => 'Cleaning', 'booking staff' => 'any',
            'booking time' => 'NONE', 'booking answer' => 'May bakante po sa Tuesday, Dec 22: 9:00 AM, 9:15 AM. Anong oras po?']);
        $this->assertSame(['system', 'user'], array_column($this->asked['booking intent'], 'role'), 'AI 1 reads no chat history');
        $this->assertStringNotContainsString('Wala pong bakanteng oras sa Tuesday, Dec 22', json_encode($this->asked['booking intent']));
        $this->assertSame("Customer's last message: {$q}\nAnswer with one word only: BOOK_NA, TINGNAN_ORAS, PALIT_ORAS, CANCEL or SAGOT.", $this->asked['booking intent'][1]['content']);
        $this->assertStringContainsString('The last message sent to the customer: [Para po saan pong service?]', $this->asked['booking intent'][0]['content']);
        $this->assertSame(['n33:no', 'n3:success', 'n4:row_2', 'n6:success', 'n34:no', 'n7:success', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_2', 'n13:open', 'n21:next', 'n28:success'], array_slice(self::steps($run), 2, 13));
        $this->assertStringStartsWith('OPEN: the open times for Cleaning on Tuesday, Dec 22: 9:00 AM', $this->field(7020, 'booking_result'));
        $this->assertStringContainsString('[OPEN: the open times for Cleaning on Tuesday, Dec 22: 9:00 AM', $this->asked['booking answer'][0]['content']);
        $this->assertSame(['May bakante po sa Tuesday, Dec 22: 9:00 AM, 9:15 AM. Anong oras po?'], self::sends($run));
        // The step word is matched whatever its case.
        $this->assertTrue(FlowEngine::matches('contains', 'tingnan_oras', 'TINGNAN_ORAS'));
        $this->assertSame(0, Appointment::count());
    }

    /** Fix 2026-12-20 (3): the time step reads the times offered (booking_offer), a non-time is cleared, the reply never reads its last message. */
    public function test_443_time_step_reads_the_offer_and_the_reply_reads_no_last_message(): void
    {
        $graph = json_decode((string) file_get_contents(self::dir() . '/flow.json'), true);
        $nodes = collect($graph['nodes'])->keyBy('id');
        $time = $nodes['n9']['config']['system'];
        $this->assertStringContainsString('The times offered to the customer last: [{{booking_offer}}].', $time);
        $this->assertStringContainsString('or picks or says yes to a time offered to them,', $time);
        $this->assertStringNotContainsString('{{booking_answer}}', $time);
        $this->assertSame([['variable' => 'booking_time', 'rule' => 'contains_any', 'value' => 'am, pm, :, NONE']], $nodes['n31']['config']['rows']);
        $this->assertSame([['op' => 'clear', 'field' => 'booking time', 'value' => '', 'separator' => ', ']], $nodes['n32']['config']['ops']);
        $wires = array_map(fn ($e) => $e['from'] . ':' . $e['port'] . '>' . $e['to'], $graph['edges']);
        foreach (['n9:success>n31', 'n31:row_1>n10', 'n31:no>n32', 'n32:next>n10', 'n9:failed>n28'] as $w) $this->assertContains($w, $wires);
        $this->assertNotContains('n9:success>n10', $wires);
        $ops = fn (string $id) => array_map(fn ($o) => $o['op'] . ' ' . $o['field'] . ($o['op'] === 'set' ? '=' . $o['value'] : ''), $nodes[$id]['config']['ops']);
        foreach (['n19', 'n21'] as $id) $this->assertContains('set booking offer={{booking_times}}', $ops($id));
        foreach (['n18', 'n23', 'n25'] as $id) $this->assertContains('clear booking offer', $ops($id));
        $reply = $nodes['n28']['config'];
        $this->assertSame(['booking answer', true, 0], [$reply['save_to'], $reply['send'], $reply['history']], 'the reply is still saved to booking answer');
        $this->assertStringNotContainsString('{{booking_answer}}', $reply['system']);
        $this->assertStringNotContainsString('Your last message', $reply['system']);
        $this->assertStringNotContainsString('Do not greet again', $reply['system']);
        foreach (['- Do not start with "Pasensya na" or "Pasensya na, pero". Greet only when the customer greets.',
            '- Never copy an earlier message; write a new reply from this turn\'s result.', GenericBookingFlow::OPEN_RULE,
            '- When the result is empty: never say a day has no open time', 'Never ask for a mobile number or a phone number.'] as $rule) {
            $this->assertStringContainsString($rule, $reply['system']);
        }
        // n3 and n6 still read the last reply.
        $this->assertStringContainsString('[{{booking_answer}}]', $nodes['n3']['config']['system']);
        $this->assertStringContainsString('[{{booking_answer}}]', $nodes['n6']['config']['system']);
        // The condition matches a time whatever its case, and not an old sentence.
        $this->assertSame([true, true, true, true, false], array_map(fn ($v) => FlowEngine::matches('contains_any', $v, 'am, pm, :, NONE'),
            ['9:00 AM', '2pm', '10:30', 'none', 'Wala pong bakanteng oras sa Tuesday, Dec 22.']));
    }

    /** Fix 2026-12-20 (3): booking_answer holds an old "Wala pong bakante..." reply and the time step echoes it: the time is cleared, OPEN, the reply never sees it. */
    public function test_443_an_old_wala_reply_echoed_by_the_time_step_is_cleared_and_not_repeated(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 04:30:00', 'Asia/Manila'));
        $flow = $this->flow();
        $old = 'Wala pong bakanteng oras sa Tuesday, Dec 22. Gusto niyo po bang';
        $fields = new CustomerFields((int) self::TF_ID, 7030);
        $fields->set(ChatbotVars::norm('booking answer'), $old);
        $fields->set(ChatbotVars::norm('booking time'), $old);
        $fields->set(CustomerFields::WAIT, $flow->id . ':n29');
        $run = $this->turn($flow, 7030, 'may bakante po ba sa Tuesday para sa Cleaning?', ['booking intent' => 'TINGNAN_ORAS', 'booking date' => 'tuesday',
            'booking service' => 'Cleaning', 'booking staff' => 'any', 'booking time' => $old, 'booking answer' => 'May bakante po sa Tuesday, Dec 22: 9:00 AM, 9:15 AM. Anong oras po?']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_2', 'n6:success', 'n34:no', 'n7:success', 'n8:success', 'n9:success', 'n31:no', 'n32:next', 'n10:row_2', 'n13:open', 'n21:next', 'n28:success', 'n29:reply'], self::steps($run));
        // The old sentence reaches the time step only as the saved (bad) time, never as the last offer.
        $this->assertStringContainsString('The times offered to the customer last: [].', $this->asked['booking time'][0]['content']);
        $this->assertSame('', $this->field(7030, 'booking_time'), 'the echoed sentence is cleared');
        $this->assertStringStartsWith('OPEN: the open times for Cleaning on Tuesday, Dec 22: 9:00 AM', $this->field(7030, 'booking_result'));
        $this->assertStringStartsWith('9:00 AM', $this->field(7030, 'booking_offer'));
        $request = json_encode($this->asked['booking answer'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Wala pong bakante', $request, "the reply's request does not carry the old sentence");
        $this->assertStringContainsString('[OPEN: the open times for Cleaning on Tuesday, Dec 22: 9:00 AM', $request);
        $this->assertStringContainsString('time []', $request);
        $this->assertSame(['May bakante po sa Tuesday, Dec 22: 9:00 AM, 9:15 AM. Anong oras po?'], self::sends($run));
        $this->assertSame('May bakante po sa Tuesday, Dec 22: 9:00 AM, 9:15 AM. Anong oras po?', $this->field(7030, 'booking_answer'), 'the new reply is saved');
        $this->assertSame(0, Appointment::count());
    }

    public function test_443_one_loop_answers_looks_books_retries_a_taken_time_moves_and_cancels(): void    {
        $flow = $this->flow();
        // An old chat of the customer that says a time was taken: no AI step reads it.
        DB::table('botcake_chats')->insert(['page_id' => self::TF_ID, 'page_name' => self::TF, 'psid' => '7001', 'name' => 'Isabel Mendoza',
            'message' => 'Kahapon sabi ninyo taken na ang 10:00 AM', 'payload' => '[]', 'received_at' => now()->subDay()]);

        // 1. "hello": SAGOT, straight to AI 2, no booking step, no value step.
        $run = $this->turn($flow, 7001, 'hello', ['booking intent' => 'SAGOT', 'booking answer' => 'Hello po! Ano pong service ang gusto ninyong i-book?']);
        $this->assertSame(['Hello po! Ano pong service ang gusto ninyong i-book?'], self::sends($run));
        $this->assertSame(['n1:next', 'n2:next', 'n33:no', 'n3:success', 'n4:no', 'n5:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['booking intent', 'booking answer'], array_keys($this->asked));
        $this->assertStringNotContainsString('Kahapon sabi ninyo', json_encode($this->asked['booking intent']), 'AI 1 reads no chat history');
        $this->assertSame(['system', 'user'], array_column($this->asked['booking answer'], 'role'), 'AI 2 reads no chat history');
        $this->assertStringContainsString('What the booking system did this turn: []', $this->asked['booking answer'][0]['content']);
        $this->assertSame(0, Appointment::count());

        // 2. "may bakante ba bukas?": TINGNAN_ORAS, the open times, AI 2. The turn starts at step 2 (after the wait).
        $run = $this->turn($flow, 7001, 'may bakante ba bukas?', ['booking intent' => 'TINGNAN_ORAS', 'booking date' => 'tomorrow', 'booking service' => 'Cleaning',
            'booking staff' => 'any', 'booking time' => 'NONE', 'booking answer' => 'May bakante po bukas: 9:00 AM, 9:15 AM. Anong oras po?']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_2', 'n6:success', 'n34:no', 'n7:success', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_2', 'n13:open', 'n21:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['May bakante po bukas: 9:00 AM, 9:15 AM. Anong oras po?'], self::sends($run));
        $this->assertStringStartsWith('OPEN: the open times for Cleaning on Wednesday, Dec 16: 9:00 AM, 9:15 AM', $this->field(7001, 'booking_result'));
        $this->assertSame('2026-12-16', $this->field(7001, 'booking_date'), 'the open times step wrote the real date');
        $reply = $this->asked['booking answer'][0]['content'];
        $this->assertStringContainsString('What the booking system did this turn: [OPEN: the open times for Cleaning on Wednesday, Dec 16: 9:00 AM', $reply);
        $this->assertStringContainsString(GenericBookingFlow::OPEN_RULE, $reply);
        $this->assertSame(['system', 'user'], array_column($this->asked['booking date'], 'role'), 'value steps read no chat history');
        $this->assertStringContainsString('The times offered to the customer last: []', $this->asked['booking time'][0]['content'], 'nothing offered yet');
        $this->assertStringNotContainsString('Hello po!', $this->asked['booking time'][0]['content'], 'the time step never reads the last reply');
        $this->assertStringStartsWith('9:00 AM, 9:15 AM', $this->field(7001, 'booking_offer'), 'the times offered are kept for the time step');
        $this->assertSame(0, Appointment::count());

        // 3. "book 10am bukas cleaning": BOOK_NA, booked.
        $run = $this->turn($flow, 7001, 'book 10am bukas cleaning', ['booking intent' => 'BOOK_NA', 'booking date' => 'tomorrow', 'booking service' => 'Cleaning',
            'booking staff' => 'any', 'booking time' => '10:00 AM', 'booking answer' => 'Booked na po kayo: Cleaning bukas, Dec 16, 10:00 AM.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_1', 'n6:success', 'n34:no', 'n7:success', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n11:done', 'n12:booked', 'n18:next', 'n28:success', 'n29:reply'], self::steps($run));
        $a = Appointment::where('psid', '7001')->sole();
        $this->assertSame([(int) $this->cleaning->id, '2026-12-16 10:00', 'Isabel Mendoza'], [(int) $a->service_id, $a->starts_at->format('Y-m-d H:i'), $a->customer_name]);
        $this->assertSame('BOOKED: booking #' . $a->id . ', Cleaning on Wednesday, Dec 16 at 10:00 AM (Manila time) with Dr. Sofia Reyes, status ' . $a->status . '.', $this->field(7001, 'booking_result'));
        $this->assertSame('', $this->field(7001, 'booking_time'), 'the booked time is not reused by a later turn');
        $this->assertStringContainsString('[BOOKED: booking #' . $a->id, $this->asked['booking answer'][0]['content']);

        // 4. Another customer asks for Dr. Sofia at 10:00 AM: taken, the open times again, AI 2 offers others.
        $run = $this->turn($flow, 7002, '10am bukas cleaning kay Dr. Sofia', ['booking intent' => 'BOOK_NA', 'booking date' => 'tomorrow', 'booking service' => 'Cleaning',
            'booking staff' => 'Sofia Reyes', 'booking time' => '10:00 AM', 'booking answer' => 'Kakabook lang po ng 10:00 AM. Open pa po: 9:00 AM, 10:45 AM. Alin po?']);
        $this->assertSame(['n1:next', 'n2:next', 'n33:no', 'n3:success', 'n4:row_1', 'n6:success', 'n34:no', 'n7:success', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n11:done', 'n12:taken', 'n14:open', 'n19:next', 'n28:success', 'n29:reply'], self::steps($run));
        $result = $this->field(7002, 'booking_result');
        $this->assertStringStartsWith('TAKEN: 10:00 AM is no longer open. The open times for Cleaning on Wednesday, Dec 16 now: 9:00 AM', $result);
        $this->assertStringNotContainsString('10:00 AM,', substr($result, strpos($result, 'now:')), 'the taken time is not offered');
        $this->assertStringContainsString('[TAKEN: 10:00 AM is no longer open.', $this->asked['booking answer'][0]['content']);
        $this->assertSame(0, Appointment::where('psid', '7002')->count());
        // 5. The next message starts at step 2 again and books an offered time.
        $pick = $this->field(7002, 'booking_first');
        $run = $this->turn($flow, 7002, $pick . ' po', ['booking intent' => 'BOOK_NA', 'booking date' => '2026-12-16', 'booking service' => 'Cleaning',
            'booking staff' => 'Sofia Reyes', 'booking time' => $pick, 'booking answer' => 'Booked na po kayo.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success'], array_slice(self::steps($run), 0, 4));
        $this->assertSame('n12:booked', self::steps($run)[13]);
        $this->assertSame('2026-12-16 ' . \Carbon\Carbon::parse($pick)->format('H:i'), Appointment::where('psid', '7002')->sole()->starts_at->format('Y-m-d H:i'));
        $this->assertStringContainsString('The times offered to the customer last: [9:00 AM', $this->asked['booking time'][0]['content'], 'the time step reads the TAKEN offer');
        $this->assertSame('', $this->field(7002, 'booking_offer'), 'the offer is cleared once booked');

        // 6. PALIT_ORAS: the booking moves to 2:00 PM.
        $run = $this->turn($flow, 7001, 'palit po sa 2pm', ['booking intent' => 'PALIT_ORAS', 'booking date' => '2026-12-16', 'booking service' => 'Cleaning',
            'booking staff' => 'any', 'booking time' => '2:00 PM', 'booking answer' => 'Nalipat na po sa 2:00 PM.']);
        $this->assertSame(['n10:row_3', 'n16:changed', 'n23:next'], array_slice(self::steps($run), 11, 3));
        $this->assertSame('2026-12-16 14:00', $a->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertStringStartsWith('RESCHEDULED: booking #' . $a->id . ' is now on Wednesday, Dec 16 at 2:00 PM', $this->field(7001, 'booking_result'));

        // 7. CANCEL: straight to Booking: change (cancel), no value step.
        $run = $this->turn($flow, 7001, 'cancel ko na lang po', ['booking intent' => 'CANCEL', 'booking answer' => 'Na-cancel na po.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_4', 'n15:changed', 'n25:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame('cancelled', $a->fresh()->status);
        $this->assertStringStartsWith('CANCELLED: booking #' . $a->id, $this->field(7001, 'booking_result'));
        $this->assertSame(['booking intent', 'booking answer'], array_keys($this->asked));
        // 8. Nothing left to cancel: NOT_FOUND.
        $this->turn($flow, 7001, 'cancel po', ['booking intent' => 'CANCEL', 'booking answer' => 'Wala po akong nakitang booking.']);
        $this->assertSame('NOT_FOUND: This customer has no upcoming booking on this page.', $this->field(7001, 'booking_result'));
    }

    /** Fix 2026-12-20 (4): a pending custom-field question takes the next message as its answer, straight to the custom fields step. */
    public function test_443_custom_fields_are_asked_one_per_turn_and_each_next_message_is_the_answer(): void
    {
        $flow = $this->flow();
        $base = ['booking intent' => 'BOOK_NA', 'booking date' => 'tomorrow', 'booking service' => 'Filling', 'booking staff' => 'any', 'booking time' => '9:00 AM', 'booking answer' => 'ok po'];
        $run = $this->turn($flow, 7003, 'book filling bukas 9am', $base);
        $this->assertSame('n11:ask', self::steps($run)[12]);
        $this->assertSame('ASK_FIELD: Pakisagot po: Preferred branch', $this->field(7003, 'booking_result'));
        $this->assertSame('preferred_branch', $this->field(7003, 'booking_field'), 'the question is pending');
        // The answer: no decide step, no value step (the AI answers here would change the service if they were asked).
        $wrong = ['booking intent' => 'SAGOT', 'booking service' => 'Cleaning', 'booking date' => 'NONE', 'booking time' => 'NONE', 'booking answer' => 'ok po'];
        $run = $this->turn($flow, 7003, 'Makati po', $wrong);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_1', 'n11:ask', 'n17:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['booking answer'], array_keys($this->asked), 'only the reply step is asked');
        $this->assertSame('ASK_FIELD: Pakisagot po: Payment method (puwedeng "wala" kung wala po)', $this->field(7003, 'booking_result'));
        $run = $this->turn($flow, 7003, 'wala', $wrong);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_1', 'n11:done', 'n12:booked', 'n18:next', 'n28:success', 'n29:reply'], self::steps($run));
        $a = Appointment::where('psid', '7003')->sole();
        $this->assertSame([(int) $this->filling->id, '2026-12-16 09:00'], [(int) $a->service_id, $a->starts_at->format('Y-m-d H:i')]);
        $this->assertSame(['preferred_branch' => 'Makati po'], AppointmentField::where('appointment_id', $a->id)->where('value', '!=', '')->pluck('value', 'key')->all());
        $this->assertNull($a->phone ?: null, 'no mobile number was asked');
        $this->assertSame('', $this->field(7003, 'booking_field'), 'nothing pending once booked');
        // The next message goes through the decide step again.
        $run = $this->turn($flow, 7003, 'salamat po', ['booking intent' => 'SAGOT', 'booking answer' => 'Walang anuman po.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:no', 'n5:next', 'n28:success', 'n29:reply'], self::steps($run));
    }

    /**
     * Fix 2026-12-20 (4): the live test of 04:24-04:26 Manila, replayed with the answers the live AI steps gave. Sunday Dec 20;
     * "Dental Check-up" asks one custom field, Concern (optional). Before the fix "Masakit po ang ngipin ko" went to the decide
     * step (SAGOT), the pending question was dropped and the service asked again; and "10:30 AM po" turned the day into NONE.
     */
    public function test_443_live_replay_the_concern_answer_books_tuesday_dec_22_at_1030(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 04:24:00', 'Asia/Manila'));
        Company::as('likha', function () {
            $setup = app(\App\Services\Bookings\BookingSetup::class);
            $setup->saveServices('likha', self::TF, [
                ['name' => 'Cleaning', 'duration_min' => 45, 'price' => 1500, 'color' => 'green'],
                ['name' => 'Filling', 'duration_min' => 30, 'color' => 'blue', 'fields' => [['label' => 'Preferred branch', 'required' => true], ['label' => 'Payment method']]],
                ['name' => 'Dental Check-up', 'duration_min' => 30, 'color' => 'teal', 'fields' => [['label' => 'Concern']]],
            ], null);
        });
        $dental = Company::as('likha', fn () => collect(app(\App\Services\Bookings\BookingSetup::class)->services('likha', self::TF))->firstWhere('name', 'Dental Check-up'));
        $flow = $this->flow();
        $psid = 7040;
        $fields = new CustomerFields((int) self::TF_ID, $psid);
        $fields->set(ChatbotVars::norm('booking service'), 'Dental Check-up');
        $fields->set(ChatbotVars::norm('booking date'), '2026-12-22');
        $fields->set(CustomerFields::WAIT, $flow->id . ':n29');

        // 1. The open times of Tuesday (live: TINGNAN_ORAS, tuesday, Dental Check-up, any, 9:00 AM).
        $run = $this->turn($flow, $psid, 'may bakante po ba sa Tuesday para sa Dental Check-up?', ['booking intent' => 'TINGNAN_ORAS', 'booking date' => 'tuesday',
            'booking service' => 'Dental Check-up', 'booking staff' => 'any', 'booking time' => '9:00 AM', 'booking answer' => 'Oo, may mga bakante po sa Dental Check-up sa Tuesday, Dec 22.']);
        $this->assertContains('n13:open', self::steps($run));
        $this->assertStringStartsWith('OPEN: the open times for Dental Check-up on Tuesday, Dec 22: 9:00 AM', $this->field($psid, 'booking_result'));

        // 2. "10:30 AM po" (live: BOOK_NA, date NONE, Dental Check-up, any, 10:30 AM): the day is kept, Concern is asked.
        $run = $this->turn($flow, $psid, '10:30 AM po', ['booking intent' => 'BOOK_NA', 'booking date' => 'NONE', 'booking service' => 'Dental Check-up',
            'booking staff' => 'any', 'booking time' => '10:30 AM', 'booking answer' => 'Pakisagot po: Concern (puwedeng "wala" kung wala po).']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_1', 'n6:success', 'n34:row_1', 'n35:next', 'n7:success', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n11:ask', 'n17:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame('2026-12-22', $this->field($psid, 'booking_date'), 'NONE from the date step keeps the saved day');
        $this->assertSame('concern', $this->field($psid, 'booking_field'));
        $this->assertSame('ASK_FIELD: Pakisagot po: Concern (puwedeng "wala" kung wala po)', $this->field($psid, 'booking_result'));
        $reply = $this->asked['booking answer'][0]['content'];
        $this->assertStringContainsString('- ASK_FIELD: ask only that question, nothing else; never ask for the service, the day or the time in the same reply.', $reply);
        $this->assertStringContainsString('Saved booking details: service [Dental Check-up], date [2026-12-22], time [10:30 AM].', $reply);
        $this->assertSame(0, Appointment::count());

        // 3. "Masakit po ang ngipin ko" is the Concern answer (live: the decide step said SAGOT and the service was asked again).
        $run = $this->turn($flow, $psid, 'Masakit po ang ngipin ko', ['booking intent' => 'SAGOT', 'booking service' => 'Tooth Filling', 'booking date' => 'NONE',
            'booking answer' => 'Booked na po kayo: Dental Check-up sa Tuesday, Dec 22, 10:30 AM (Manila time).']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_1', 'n11:done', 'n12:booked', 'n18:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['booking answer'], array_keys($this->asked));
        $a = Appointment::where('psid', (string) $psid)->sole();
        $this->assertSame([(int) $dental->id, '2026-12-22 10:30'], [(int) $a->service_id, $a->starts_at->format('Y-m-d H:i')]);
        $this->assertSame(['concern' => 'Masakit po ang ngipin ko'], AppointmentField::where('appointment_id', $a->id)->pluck('value', 'key')->all());
        $this->assertStringStartsWith('BOOKED: booking #' . $a->id . ', Dental Check-up on Tuesday, Dec 22 at 10:30 AM', $this->field($psid, 'booking_result'));
        $this->assertSame(['', '', 'Dental Check-up'], [$this->field($psid, 'booking_field'), $this->field($psid, 'booking_answers'), $this->field($psid, 'booking_service')]);
        $this->assertSame(['Booked na po kayo: Dental Check-up sa Tuesday, Dec 22, 10:30 AM (Manila time).'], self::sends($run));
    }

    /** Fix 2026-12-20 (4): the service step keeps the saved service for a symptom; the reply never asks the service when one is saved. */
    public function test_443_service_step_keeps_the_saved_service_and_the_reply_asks_only_the_field(): void
    {
        $graph = json_decode((string) file_get_contents(self::dir() . '/flow.json'), true);
        $nodes = collect($graph['nodes'])->keyBy('id');
        $service = $nodes['n7']['config']['system'];
        $this->assertStringContainsString('The saved service: [{{booking_service}}].', $service);
        $this->assertStringContainsString('A symptom, a problem or a concern (like "masakit po ang ngipin ko") is not a service: answer with the saved service.', $service);
        $this->assertStringContainsString('clearly names another service of the list by its name', $service);
        $this->assertStringContainsString('- Never ask for the service when a service is saved above.', $nodes['n28']['config']['system']);
        $this->assertSame([['variable' => 'booking_field', 'rule' => 'is_not_empty', 'value' => '']], $nodes['n33']['config']['rows']);
        $wires = array_map(fn ($e) => $e['from'] . ':' . $e['port'] . '>' . $e['to'], $graph['edges']);
        foreach (['n2:next>n33', 'n33:row_1>n11', 'n33:no>n3', 'n11:done>n12', 'n6:success>n34', 'n34:row_1>n35', 'n34:row_2>n35', 'n34:no>n7', 'n35:next>n7'] as $w) $this->assertContains($w, $wires);
        $this->assertNotContains('n2:next>n3', $wires);
        $this->assertNotContains('n6:success>n7', $wires);
    }
}

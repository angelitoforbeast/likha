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
        return getenv('BOOKING_LOOP_DIR') ?: __DIR__ . '/fixtures';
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
            '- If the last message gives no day, answer NONE.',
            '"may bakante po ba sa Tuesday para sa Dental Check-up?" -> tuesday', '"10:30 AM po" -> NONE'] as $rule) {
            $this->assertStringContainsString($rule, $date['system']);
        }
        foreach (['Name days exactly as written in the result (like "Tuesday, Dec 22")', '- NONE: say there is no open time on that day and ask for another day.',
            '- OPEN: say there are open times on that day, list the times as written', 'po and opo, and niyo, kayo and inyo', 'never in full English',
            'never mo, ka, iyo or iyong', 'Never ask for a mobile number or a phone number.', 'Do not start with "Pasensya na"', GenericBookingFlow::OPEN_RULE] as $rule) {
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
        $this->assertSame(['n31:no', 'n32:next', 'n10:row_2', 'n13:open', 'n21:next'], array_slice(self::steps($run), 11, 5));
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
            'TINGNAN_ORAS - they ask which days or times are open (like "may bakante po ba sa Tuesday?" or "anong oras po available?"), even when they asked it before.',
            'BOOK_NA - ', 'TINGNAN_ORAS - ', 'PALIT_ORAS - ', 'CANCEL - ', 'SAGOT - ', 'Answer with the word only, nothing else.'] as $rule) {
            $this->assertStringContainsString($rule, $decide['system']);
        }
        $this->assertStringContainsString('- Empty result otherwise: answer their message. When they want to book, ask only for what is missing (the service, the day or the time). Never say a day has no open time and never name a day or a time.',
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
        $this->assertStringContainsString('This turn\'s result from the booking system (always right): []', $this->asked['booking answer'][0]['content']);
        $this->assertStringContainsString('Empty result otherwise: answer their message.', $this->asked['booking answer'][0]['content']);
        // Asked again: AI 1 gets only its prompt and the message (no "Wala..." lines), answers TINGNAN_ORAS, the open times are listed.
        $run = $this->turn($flow, 7020, $q, ['booking intent' => 'TINGNAN_ORAS', 'booking date' => 'tuesday', 'booking service' => 'Cleaning', 'booking staff' => 'any',
            'booking time' => 'NONE', 'booking answer' => 'May bakante po sa Tuesday, Dec 22: 9:00 AM, 9:15 AM. Anong oras po?']);
        $this->assertSame(['system', 'user'], array_column($this->asked['booking intent'], 'role'), 'AI 1 reads no chat history');
        $this->assertStringNotContainsString('Wala pong bakanteng oras sa Tuesday, Dec 22', json_encode($this->asked['booking intent']));
        $this->assertSame("Customer's last message: {$q}\nAnswer with one word only: BOOK_NA, TINGNAN_ORAS, PALIT_ORAS, CANCEL or SAGOT.", $this->asked['booking intent'][1]['content']);
        $this->assertStringContainsString('The last message sent to the customer: [Para po saan pong service?]', $this->asked['booking intent'][0]['content']);
        $this->assertSame(['n33:no', 'n3:success', 'n4:row_2', 'n6:success', 'n34:no', 'n7:success', 'n38:no', 'n8:success', 'n9:success', 'n31:no', 'n32:next', 'n10:row_2', 'n13:open', 'n21:next', 'n28:success'], array_slice(self::steps($run), 2, 15));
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
        $this->assertStringContainsString('- When they pick or say yes to a time offered to them ([{{booking_offer}}])', $time);
        $this->assertStringContainsString('"pa-book po ng Dental Check-up sa Tuesday, 10:30 AM" -> 10:30 AM', $time);
        $this->assertStringNotContainsString('{{booking_answer}}', $time);
        // Fix (5): NONE is no time: it is cleared and the turn shows the open times (TINGNAN_ORAS).
        $this->assertSame([['variable' => 'booking_time', 'rule' => 'contains_any', 'value' => 'am, pm, :']], $nodes['n31']['config']['rows']);
        $this->assertSame([['op' => 'clear', 'field' => 'booking time', 'value' => '', 'separator' => ', '], ['op' => 'set', 'field' => 'booking intent', 'value' => 'TINGNAN_ORAS', 'separator' => ', ']],
            $nodes['n32']['config']['ops']);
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
        foreach (['Do not start with "Pasensya na". Greet only when the customer greets.',
            '- Never write the first word of the result (BOOKED, ASK_FIELD, OPEN, NONE, TAKEN, FAILED, CONFIRM_CANCEL) or copy its English', GenericBookingFlow::OPEN_RULE,
            '- Empty result otherwise: answer their message.', 'Never say a day has no open time', 'Never ask for a mobile number or a phone number.'] as $rule) {
            $this->assertStringContainsString($rule, $reply['system']);
        }
        // Fix (5): the reply is asked with the result in the user message too, on gpt-4.1-mini (the other AI steps gpt-4o-mini).
        $this->assertSame("Customer's last message: {{last_input}}\nThis turn's result: [{{booking_result}}]\nWrite the reply that follows the result.", $reply['user']);
        $this->assertSame(['n3' => 'gpt-4o-mini', 'n6' => 'gpt-4o-mini', 'n7' => 'gpt-4o-mini', 'n8' => 'gpt-4o-mini', 'n9' => 'gpt-4o-mini', 'n28' => 'gpt-4.1-mini'],
            $nodes->where('type', 'ai')->map(fn ($n) => $n['config']['model'])->all());
        // n3 and n6 still read the last reply.
        $this->assertStringContainsString('[{{booking_answer}}]', $nodes['n3']['config']['system']);
        $this->assertStringContainsString('[{{booking_answer}}]', $nodes['n6']['config']['system']);
        // The condition matches a time whatever its case, and not an old sentence.
        $this->assertSame([true, true, true, false, false], array_map(fn ($v) => FlowEngine::matches('contains_any', $v, 'am, pm, :'),
            ['9:00 AM', '2pm', '10:30', 'NONE', 'Wala pong bakanteng oras sa Tuesday, Dec 22.']));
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
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_2', 'n6:success', 'n34:no', 'n7:success', 'n38:no', 'n8:success', 'n9:success', 'n31:no', 'n32:next', 'n10:row_2', 'n13:open', 'n21:next', 'n28:success', 'n29:reply'], self::steps($run));
        // The old sentence reaches the time step only as the saved (bad) time, never as the last offer.
        $this->assertStringContainsString('a time offered to them ([])', $this->asked['booking time'][0]['content']);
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
        $this->assertStringContainsString('This turn\'s result from the booking system (always right): []', $this->asked['booking answer'][0]['content']);
        $this->assertSame(0, Appointment::count());

        // 2. "may bakante ba bukas?": TINGNAN_ORAS, the open times, AI 2. The turn starts at step 2 (after the wait).
        $run = $this->turn($flow, 7001, 'may bakante ba bukas?', ['booking intent' => 'TINGNAN_ORAS', 'booking date' => 'tomorrow', 'booking service' => 'Cleaning',
            'booking staff' => 'any', 'booking time' => 'NONE', 'booking answer' => 'May bakante po bukas: 9:00 AM, 9:15 AM. Anong oras po?']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_2', 'n6:success', 'n34:no', 'n7:success', 'n38:no', 'n8:success', 'n9:success', 'n31:no', 'n32:next', 'n10:row_2', 'n13:open', 'n21:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['May bakante po bukas: 9:00 AM, 9:15 AM. Anong oras po?'], self::sends($run));
        $this->assertStringStartsWith('OPEN: the open times for Cleaning on Wednesday, Dec 16: 9:00 AM, 9:15 AM', $this->field(7001, 'booking_result'));
        $this->assertSame('2026-12-16', $this->field(7001, 'booking_date'), 'the open times step wrote the real date');
        $reply = $this->asked['booking answer'][0]['content'];
        $this->assertStringContainsString('(always right): [OPEN: the open times for Cleaning on Wednesday, Dec 16: 9:00 AM', $reply);
        $this->assertStringContainsString("This turn's result: [OPEN: the open times for Cleaning on Wednesday, Dec 16: 9:00 AM", $this->asked['booking answer'][1]['content'], 'the user message carries the result too');
        $this->assertStringContainsString(GenericBookingFlow::OPEN_RULE, $reply);
        $this->assertSame(['system', 'user'], array_column($this->asked['booking date'], 'role'), 'value steps read no chat history');
        $this->assertStringContainsString('a time offered to them ([])', $this->asked['booking time'][0]['content'], 'nothing offered yet');
        $this->assertStringNotContainsString('Hello po!', $this->asked['booking time'][0]['content'], 'the time step never reads the last reply');
        $this->assertStringStartsWith('9:00 AM, 9:15 AM', $this->field(7001, 'booking_offer'), 'the times offered are kept for the time step');
        $this->assertSame(0, Appointment::count());

        // 3. "book 10am bukas cleaning": BOOK_NA, booked.
        $run = $this->turn($flow, 7001, 'book 10am bukas cleaning', ['booking intent' => 'BOOK_NA', 'booking date' => 'tomorrow', 'booking service' => 'Cleaning',
            'booking staff' => 'any', 'booking time' => '10:00 AM', 'booking answer' => 'Booked na po kayo: Cleaning bukas, Dec 16, 10:00 AM.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_1', 'n6:success', 'n34:no', 'n7:success', 'n38:no', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n36:open', 'n37:row_1', 'n11:done', 'n12:booked', 'n18:next', 'n28:success', 'n29:reply'], self::steps($run));
        $a = Appointment::where('psid', '7001')->sole();
        $this->assertSame([(int) $this->cleaning->id, '2026-12-16 10:00', 'Isabel Mendoza'], [(int) $a->service_id, $a->starts_at->format('Y-m-d H:i'), $a->customer_name]);
        $this->assertSame('BOOKED: booking #' . $a->id . ', Cleaning on Wednesday, Dec 16 at 10:00 AM (Manila time) with Dr. Sofia Reyes, status ' . $a->status . '.', $this->field(7001, 'booking_result'));
        $this->assertSame('', $this->field(7001, 'booking_time'), 'the booked time is not reused by a later turn');
        $this->assertStringContainsString('[BOOKED: booking #' . $a->id, $this->asked['booking answer'][0]['content']);

        // 4. Another customer asks for Dr. Sofia at 10:00 AM: taken, the open times again, AI 2 offers others.
        $run = $this->turn($flow, 7002, '10am bukas cleaning kay Dr. Sofia', ['booking intent' => 'BOOK_NA', 'booking date' => 'tomorrow', 'booking service' => 'Cleaning',
            'booking staff' => 'Sofia Reyes', 'booking time' => '10:00 AM', 'booking answer' => 'Kakabook lang po ng 10:00 AM. Open pa po: 9:00 AM, 10:45 AM. Alin po?']);
        // Fix (5): the open times are read first; 10:00 AM is not one of Dr. Sofia's, so the booking step itself says taken.
        $this->assertSame(['n1:next', 'n2:next', 'n33:no', 'n3:success', 'n4:row_1', 'n6:success', 'n34:no', 'n7:success', 'n38:no', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n36:open', 'n37:no', 'n12:taken', 'n14:open', 'n19:next', 'n28:success', 'n29:reply'], self::steps($run));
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
        $this->assertSame(['n36:open', 'n37:row_1', 'n11:done', 'n12:booked'], array_slice(self::steps($run), 13, 4));
        $this->assertSame('2026-12-16 ' . \Carbon\Carbon::parse($pick)->format('H:i'), Appointment::where('psid', '7002')->sole()->starts_at->format('Y-m-d H:i'));
        $this->assertStringContainsString('a time offered to them ([9:00 AM', $this->asked['booking time'][0]['content'], 'the time step reads the TAKEN offer');
        $this->assertSame('', $this->field(7002, 'booking_offer'), 'the offer is cleared once booked');

        // 6. PALIT_ORAS: the booking moves to 2:00 PM.
        $run = $this->turn($flow, 7001, 'palit po sa 2pm', ['booking intent' => 'PALIT_ORAS', 'booking date' => '2026-12-16', 'booking service' => 'Cleaning',
            'booking staff' => 'any', 'booking time' => '2:00 PM', 'booking answer' => 'Nalipat na po sa 2:00 PM.']);
        $this->assertSame(['n10:row_3', 'n16:changed', 'n23:next'], array_slice(self::steps($run), 12, 3));
        $this->assertSame('2026-12-16 14:00', $a->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertStringStartsWith('RESCHEDULED: booking #' . $a->id . ' is now on Wednesday, Dec 16 at 2:00 PM', $this->field(7001, 'booking_result'));

        // 7. Fix 2026-12-20 (6): CANCEL only asks first (n40); no booking step, nothing is cancelled.
        $status = $a->fresh()->status;
        $ask = fn () => $this->turn($flow, 7001, 'cancel ko na lang po', ['booking intent' => 'CANCEL', 'booking answer' => 'I-cancel po ba namin ang appointment niyo? Reply CANCEL para kumpirmahin.']);
        $run = $ask();
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_4', 'n40:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame($status, $a->fresh()->status, 'typed text never cancels at once');
        $this->assertSame(['CONFIRM_CANCEL: ask if they want to cancel their upcoming booking', '1'], [$this->field(7001, 'booking_result'), $this->field(7001, 'booking_cancel_ask')]);
        $this->assertSame(['booking intent', 'booking answer'], array_keys($this->asked));
        $this->assertStringContainsString('- CONFIRM_CANCEL: nothing is cancelled yet.', $this->asked['booking answer'][0]['content']);
        $this->assertStringContainsString("This turn's result: [CONFIRM_CANCEL: ask if", $this->asked['booking answer'][1]['content']);
        // 7b. Anything but a bare "cancel" next: the ask is cleared, the turn goes on as normal, nothing is cancelled.
        $run = $this->turn($flow, 7001, 'hindi na po', ['booking intent' => 'SAGOT', 'booking answer' => 'Sige po, tuloy po ang appointment niyo.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_2', 'n42:no', 'n44:next', 'n3:success', 'n4:no', 'n5:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame([$status, '', ''], [$a->fresh()->status, $this->field(7001, 'booking_cancel_ask'), $this->field(7001, 'booking_result')]);
        // "oo" is no bare "cancel" either; and a later message after that is a normal turn (no ask left).
        $ask();
        $this->turn($flow, 7001, 'oo', ['booking intent' => 'SAGOT', 'booking answer' => 'Sige po.']);
        $this->assertSame([$status, ''], [$a->fresh()->status, $this->field(7001, 'booking_cancel_ask')]);
        $run = $this->turn($flow, 7001, 'cancel', ['booking intent' => 'SAGOT', 'booking answer' => 'Ano pong gusto niyo?']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:no'], array_slice(self::steps($run), 0, 5), 'no ask pending: the decide step runs');
        $this->assertSame($status, $a->fresh()->status);
        // 7c. Asked, then "CANCEL" (any case, trimmed): Booking: change (cancel), no AI step but the reply.
        $ask();
        $run = $this->turn($flow, 7001, ' CANCEL ', ['booking answer' => 'Na-cancel na po.']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_2', 'n42:row_1', 'n43:next', 'n15:changed', 'n25:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame('cancelled', $a->fresh()->status);
        $this->assertStringStartsWith('CANCELLED: booking #' . $a->id, $this->field(7001, 'booking_result'));
        $this->assertSame(['booking answer'], array_keys($this->asked));
        $this->assertSame('', $this->field(7001, 'booking_cancel_ask'));
        // 8. Nothing left to cancel: asked, then "Cancel po": NOT_FOUND.
        $ask();
        $run = $this->turn($flow, 7001, 'Cancel po', ['booking answer' => 'Wala po akong nakitang booking.']);
        $this->assertSame(['n42:row_2', 'n43:next', 'n15:not_found', 'n26:next'], array_slice(self::steps($run), 3, 4));
        $this->assertSame('NOT_FOUND: This customer has no upcoming booking on this page.', $this->field(7001, 'booking_result'));
    }

    /** Fix 2026-12-20 (4): a pending custom-field question takes the next message as its answer, straight to the custom fields step. */
    public function test_443_custom_fields_are_asked_one_per_turn_and_each_next_message_is_the_answer(): void
    {
        $flow = $this->flow();
        $base = ['booking intent' => 'BOOK_NA', 'booking date' => 'tomorrow', 'booking service' => 'Filling', 'booking staff' => 'any', 'booking time' => '9:00 AM', 'booking answer' => 'ok po'];
        $run = $this->turn($flow, 7003, 'book filling bukas 9am', $base);
        $this->assertSame(['n36:open', 'n37:row_1', 'n11:ask'], array_slice(self::steps($run), 13, 3));
        $this->assertSame('ASK_FIELD: 9:00 AM on Wednesday, Dec 16 is open for Filling. Before booking, ask only this question: Pakisagot po: Preferred branch', $this->field(7003, 'booking_result'));
        $this->assertSame('preferred_branch', $this->field(7003, 'booking_field'), 'the question is pending');
        // The answer: no decide step, no value step (the AI answers here would change the service if they were asked).
        $wrong = ['booking intent' => 'SAGOT', 'booking service' => 'Cleaning', 'booking date' => 'NONE', 'booking time' => 'NONE', 'booking answer' => 'ok po'];
        $run = $this->turn($flow, 7003, 'Makati po', $wrong);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_1', 'n11:ask', 'n17:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['booking answer'], array_keys($this->asked), 'only the reply step is asked');
        $this->assertSame('ASK_FIELD: 9:00 AM on Wednesday, Dec 16 is open for Filling. Before booking, ask only this question: Pakisagot po: Payment method (puwedeng "wala" kung wala po)', $this->field(7003, 'booking_result'));
        $run = $this->turn($flow, 7003, 'wala', $wrong);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_1', 'n11:done', 'n12:booked', 'n18:next', 'n28:success', 'n29:reply'], self::steps($run));
        $a = Appointment::where('psid', '7003')->sole();
        $this->assertSame([(int) $this->filling->id, '2026-12-16 09:00'], [(int) $a->service_id, $a->starts_at->format('Y-m-d H:i')]);
        $this->assertSame(['preferred_branch' => 'Makati po'], AppointmentField::where('appointment_id', $a->id)->where('value', '!=', '')->whereNotIn('key', Appointment::SYSTEM_FIELDS)->pluck('value', 'key')->all());
        $this->assertSame('Isabel Mendoza', AppointmentField::where('appointment_id', $a->id)->where('key', 'contact_name')->value('value'), 'spec 444: the chat person is the contact');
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
        $this->assertSame(['n29:reply', 'n2:next', 'n33:no', 'n3:success', 'n4:row_1', 'n6:success', 'n34:row_1', 'n35:next', 'n7:success', 'n38:no', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n36:open', 'n37:row_1', 'n11:ask', 'n17:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame('2026-12-22', $this->field($psid, 'booking_date'), 'NONE from the date step keeps the saved day');
        $this->assertSame('concern', $this->field($psid, 'booking_field'));
        $this->assertSame('ASK_FIELD: 10:30 AM on Tuesday, Dec 22 is open for Dental Check-up. Before booking, ask only this question: Pakisagot po: Concern (puwedeng "wala" kung wala po)', $this->field($psid, 'booking_result'));
        $reply = $this->asked['booking answer'][0]['content'];
        $this->assertStringContainsString('- ASK_FIELD: say that the time is available, then ask only the question written after "ask only this question:". Never say that a time is taken or not open', $reply);
        $this->assertStringContainsString('Saved booking details: service [Dental Check-up], time [10:30 AM].', $reply);
        $this->assertSame(0, Appointment::count());

        // 3. "Masakit po ang ngipin ko" is the Concern answer (live: the decide step said SAGOT and the service was asked again).
        $run = $this->turn($flow, $psid, 'Masakit po ang ngipin ko', ['booking intent' => 'SAGOT', 'booking service' => 'Tooth Filling', 'booking date' => 'NONE',
            'booking answer' => 'Booked na po kayo: Dental Check-up sa Tuesday, Dec 22, 10:30 AM (Manila time).']);
        $this->assertSame(['n29:reply', 'n2:next', 'n33:row_1', 'n11:done', 'n12:booked', 'n18:next', 'n28:success', 'n29:reply'], self::steps($run));
        $this->assertSame(['booking answer'], array_keys($this->asked));
        $a = Appointment::where('psid', (string) $psid)->sole();
        $this->assertSame([(int) $dental->id, '2026-12-22 10:30'], [(int) $a->service_id, $a->starts_at->format('Y-m-d H:i')]);
        $this->assertSame(['concern' => 'Masakit po ang ngipin ko'], AppointmentField::where('appointment_id', $a->id)->whereNotIn('key', Appointment::SYSTEM_FIELDS)->pluck('value', 'key')->all());
        $this->assertSame('Isabel Mendoza', AppointmentField::where('appointment_id', $a->id)->where('key', 'contact_name')->value('value'), 'spec 444: the chat person is the contact');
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
        // Fix (5): the service named now, in the last message sent, or in the customer's message before; else NONE, and
        // n38/n39 put back the service saved at turn start.
        foreach (['The last message sent to the customer: [{{booking_answer}}]', 'The customer\'s message before their last one: [{{booking_previous_message}}]',
            'A symptom, a problem or a concern (like "masakit po ang ngipin ko") is not a service.', '5. Otherwise answer NONE.'] as $rule) {
            $this->assertStringContainsString($rule, $service);
        }
        $this->assertStringNotContainsString('{{booking_service}}', $service);
        $this->assertStringContainsString('- Never ask for the service when a service is saved.', $nodes['n28']['config']['system']);
        $this->assertSame([['variable' => 'booking_field', 'rule' => 'is_not_empty', 'value' => ''], ['variable' => 'booking_cancel_ask', 'rule' => 'is', 'value' => '1']], $nodes['n33']['config']['rows']);
        $ops = array_map(fn ($o) => $o['op'] . ' ' . $o['field'] . ($o['op'] === 'set' ? '=' . $o['value'] : ''), $nodes['n2']['config']['ops']);
        $this->assertSame(['clear booking result', 'clear booking error', 'set booking date kept={{booking_date}}', 'set booking service kept={{booking_service}}',
            'set booking previous message={{booking_last_message}}', 'set booking last message={{last_input}}'], $ops);
        $this->assertSame([['variable' => 'booking_service', 'rule' => 'contains', 'value' => 'NONE'], ['variable' => 'booking_service', 'rule' => 'is_empty', 'value' => '']], $nodes['n38']['config']['rows']);
        $this->assertSame([['op' => 'set', 'field' => 'booking service', 'value' => '{{booking_service_kept}}', 'separator' => ', ']], $nodes['n39']['config']['ops']);
        $this->assertSame([['variable' => 'booking_times', 'rule' => 'regex', 'value' => '(^|, ){{booking_time}}(,|$)']], $nodes['n37']['config']['rows']);
        $wires = array_map(fn ($e) => $e['from'] . ':' . $e['port'] . '>' . $e['to'], $graph['edges']);
        foreach (['n2:next>n33', 'n33:row_1>n11', 'n33:no>n3', 'n11:done>n12', 'n6:success>n34', 'n34:row_1>n35', 'n34:row_2>n35', 'n34:no>n7', 'n35:next>n7',
            'n7:success>n38', 'n38:row_1>n39', 'n38:row_2>n39', 'n38:no>n8', 'n39:next>n8', 'n10:row_1>n36', 'n36:open>n37', 'n36:none>n22', 'n36:failed>n27',
            'n37:row_1>n11', 'n37:no>n12'] as $w) $this->assertContains($w, $wires);
        foreach (['n2:next>n3', 'n6:success>n7', 'n7:success>n8', 'n10:row_1>n11'] as $w) $this->assertNotContains($w, $wires);
        // The regex of n37 matches a listed time only, whole.
        $times = '9:00 AM, 10:30 AM, 11:00 AM';
        $this->assertSame([true, true, false, false], array_map(fn ($t) => FlowEngine::matches('regex', $times, '(^|, )' . $t . '(,|$)'), ['9:00 AM', '11:00 AM', '1:00 AM', 'NONE']));
    }

    /**
     * Fix 2026-12-20 (5): the live failure of 04:33 Manila (version 5), replayed with the answers the live AI steps gave:
     * "pa-book po ng Dental Check-up sa Tuesday, 10:30 AM" with the time step's NONE reached the custom fields, and the reply
     * then said Tuesday had no time. Now a booking with no time shows the open times; a closed day says NONE before any field
     * is asked; the service step's NONE keeps the saved service; the reply is asked with the result in its user message.
     */
    public function test_443_fix5_no_time_shows_the_open_times_and_a_closed_day_asks_no_field(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 04:33:00', 'Asia/Manila'));
        Company::as('likha', function () {
            app(\App\Services\Bookings\BookingSetup::class)->saveServices('likha', self::TF, [
                ['name' => 'Cleaning', 'duration_min' => 45, 'price' => 1500, 'color' => 'green'],
                ['name' => 'Filling', 'duration_min' => 30, 'color' => 'blue', 'fields' => [['label' => 'Preferred branch', 'required' => true], ['label' => 'Payment method']]],
                ['name' => 'Dental Check-up', 'duration_min' => 30, 'color' => 'teal', 'fields' => [['label' => 'Concern']]],
            ], null);
        });
        $flow = $this->flow();
        $psid = 7050;
        // 1. The live answers: BOOK_NA, tuesday, Dental Check-up, any, NONE.
        $run = $this->turn($flow, $psid, 'pa-book po ng Dental Check-up sa Tuesday, 10:30 AM', ['booking intent' => 'BOOK_NA', 'booking date' => 'tuesday',
            'booking service' => 'Dental Check-up', 'booking staff' => 'any', 'booking time' => 'NONE', 'booking answer' => 'May bakante po sa Tuesday, Dec 22.']);
        $this->assertSame(['n31:no', 'n32:next', 'n10:row_2', 'n13:open', 'n21:next'], array_slice(self::steps($run), 11, 5));
        $this->assertSame(['TINGNAN_ORAS', '', ''], [$this->field($psid, 'booking_intent'), $this->field($psid, 'booking_time'), $this->field($psid, 'booking_field')]);
        $this->assertStringStartsWith('OPEN: the open times for Dental Check-up on Tuesday, Dec 22: 9:00 AM', $this->field($psid, 'booking_result'));
        $this->assertStringContainsString("This turn's result: [OPEN: the open times for Dental Check-up on Tuesday, Dec 22:", $this->asked['booking answer'][1]['content']);
        // 2. Sunday (closed), with a time: NONE before any field; the service step's NONE keeps Dental Check-up.
        $run = $this->turn($flow, $psid, 'book po Linggo 10am', ['booking intent' => 'BOOK_NA', 'booking date' => 'sunday', 'booking service' => 'NONE',
            'booking staff' => 'any', 'booking time' => '10:00 AM', 'booking answer' => 'Wala pong bakante sa Sunday, Dec 20.']);
        $this->assertSame(['n7:success', 'n38:row_1', 'n39:next', 'n8:success', 'n9:success', 'n31:row_1', 'n10:row_1', 'n36:none', 'n22:next', 'n28:success'], array_slice(self::steps($run), 7, 10));
        $this->assertSame(['Dental Check-up', 'NONE: no open time for Dental Check-up on Sunday, Dec 20.', ''],
            [$this->field($psid, 'booking_service'), $this->field($psid, 'booking_result'), $this->field($psid, 'booking_field')]);
        // 3. The customer's message before this one is what the service step reads next.
        $run = $this->turn($flow, $psid, 'Monday na lang po 10am', ['booking intent' => 'BOOK_NA', 'booking date' => 'monday', 'booking service' => 'Dental Check-up',
            'booking staff' => 'any', 'booking time' => '10:00 AM', 'booking answer' => 'Available po ang 10:00 AM.']);
        $this->assertStringContainsString("The customer's message before their last one: [book po Linggo 10am]", $this->asked['booking service'][0]['content']);
        $this->assertSame(['n36:open', 'n37:row_1', 'n11:ask', 'n17:next'], array_slice(self::steps($run), 13, 4));
        $this->assertSame('ASK_FIELD: 10:00 AM on Monday, Dec 21 is open for Dental Check-up. Before booking, ask only this question: Pakisagot po: Concern (puwedeng "wala" kung wala po)', $this->field($psid, 'booking_result'));
        $run = $this->turn($flow, $psid, 'wala', ['booking answer' => 'Booked na po.']);
        $this->assertSame(['n33:row_1', 'n11:done', 'n12:booked', 'n18:next'], array_slice(self::steps($run), 2, 4));
        $this->assertSame('2026-12-21 10:00', Appointment::where('psid', (string) $psid)->sole()->starts_at->format('Y-m-d H:i'));
    }
}

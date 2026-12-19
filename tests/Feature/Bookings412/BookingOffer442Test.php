<?php

namespace Tests\Feature\Bookings412;

use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Services\Bookings\BookingFlow;
use App\Services\Chatbot\ChatbotAi;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 442: the offer of open times and the retry after "time just taken" read only the open times (history 0, the
 * customer's last message as {{last_input}}), never the old chat; the retry names the taken time from the booking step's
 * result. `bookings:refresh-flow` refreshes a flow that 440 already refreshed once.
 */
class BookingOffer442Test extends BookingTestCase
{
    /** What each AI step was sent, by the field it saves to (every call). @var array<string, list<list<array{role: string, content: string}>>> */
    public array $asked = [];
    /** The fake's answer per field (save_to). @var array<string, string> */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->seedPage();
    }

    /** @return list<array> the AI steps that write the offer and the retry message (save_to booking_answer) */
    private static function writers(array $graph): array
    {
        return collect($graph['nodes'])->filter(fn ($n) => $n['type'] === 'ai' && ChatbotVars::norm((string) $n['config']['save_to']) === 'booking answer')->values()->all();
    }

    public function test_442_1_the_offer_and_the_retry_have_history_0_and_say_every_listed_time_is_open(): void
    {
        $template = BookingFlow::graph(['Cleaning', 'Filling'], ['Dr. Sofia Reyes', 'Dr. Carlo Lim']);
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        foreach ([$template, $flow->graph] as $graph) {
            $writers = self::writers($graph);
            $this->assertCount(2, $writers, 'the offer and the retry');
            [$offer, $retry] = $writers;
            foreach ($writers as $w) {
                $c = $w['config'];
                $this->assertSame(0, $c['history'], 'no chat history: only the open times');
                $this->assertSame('{{last_input}}', $c['user'], 'the customer\'s last message');
                $this->assertStringContainsString('{{booking_times}}', $c['system']);
                $this->assertStringContainsString('Every time in this list is open.', $c['system']);
                $this->assertStringContainsString('Never say that a listed time is taken or already booked.', $c['system']);
                $this->assertStringContainsString('Answer in Taglish unless the customer writes in another language', $c['system']);
            }
            $this->assertStringNotContainsString('could not be booked', $offer['config']['system'], 'the offer never says a time was taken');
            $this->assertStringContainsString('The booking step could not book {{booking_time}}: that time was just taken.', $retry['config']['system']);
            $this->assertStringContainsString('Name only {{booking_time}} as taken.', $retry['config']['system']);
        }
    }

    /** One message of customer 7001 to Luna Dental, through the flow engine (a real customer run, the test outbox). */
    private function say(ChatbotFlow $flow, string $text): FlowRun
    {
        $run = new FlowRun($flow->id, $flow->graph, self::PAGE, '5001', [], new CustomerFields(5001, 7001), null, $text, 'Isabel Mendoza', now('Asia/Manila')->format('Y-m-d H:i'));
        Company::as('likha', fn () => app(FlowEngine::class)->run($run, new TestOutbox()));

        return $run;
    }

    /** The AI fake: records every request; the offer/retry answer echoes the chat history it was sent (as the bug did). */
    private function fakeAi(): void
    {
        $test = $this;
        $this->app->instance(ChatbotAi::class, new class($test) extends ChatbotAi {
            public function __construct(private $test)
            {
            }

            public function answer(FlowRun $run, string $nodeId, string $model, array $messages, int $maxTokens): array
            {
                $node = collect($run->graph['nodes'])->firstWhere('id', $nodeId);
                $field = ChatbotVars::norm((string) $node['config']['save_to']);
                $this->test->asked[$field][] = $messages;
                $text = $this->test->answers[$field] ?? '';
                if ($field === 'booking answer') {
                    // Everything between the prompt and the customer's last message is chat history: said back.
                    $history = array_column(array_slice($messages, 1, -1), 'content');
                    $text = trim(implode(' ', $history) . ' ' . $text);
                }

                return ['ok' => true, 'text' => $text, 'error' => null];
            }
        });
    }

    /** The customer's earlier failed attempt in the chat: their message and our "9:00 AM ay na-book na" reply. */
    private function oldFailedAttempt(): void
    {
        BotcakeChat::create(['page_id' => '5001', 'page_name' => self::PAGE, 'psid' => '7001', 'name' => 'Isabel Mendoza',
            'message' => 'Pa-book po ng cleaning, 9:00 AM sa Dec 16', 'received_at' => now()->subHours(3)]);
        ChatbotReply::create(['page_id' => 5001, 'psid' => 7001, 'kind' => 'send', 'status' => 'sent', 'sent_at' => now()->subHours(3)->addMinute(),
            'content' => [['type' => 'text', 'text' => 'Pasensya na po, 9:00 AM ay na-book na. That time was just taken. Pick another time.']]]);
        BotcakeChat::create(['page_id' => '5001', 'page_name' => self::PAGE, 'psid' => '7001', 'name' => 'Isabel Mendoza',
            'message' => 'Ay sige po, next time na lang', 'received_at' => now()->subHours(3)->addMinutes(2)]);
    }

    public function test_442_1_the_offer_never_reads_an_earlier_failed_attempt_in_the_chat(): void
    {
        $this->fakeAi();
        $this->oldFailedAttempt();
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'any',
            'booking answer' => 'Bakante po ang 9:00 AM, 9:15 AM at 9:30 AM. Anong oras po ang gusto ninyo?', 'booking time' => '9:00 AM'];
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));

        $this->say($flow, 'Pa-book po ng cleaning sa Dec 16');
        $r2 = $this->say($flow, '0917 000 0000');
        $offer = (string) (end($r2->sends)['messages'][0]['text'] ?? '');
        $this->assertStringStartsWith('Bakante po ang 9:00 AM', $offer, (string) json_encode($r2->path));
        foreach (['na-book na', 'taken', 'Pick another time', 'next time'] as $old) $this->assertStringNotContainsString($old, $offer, 'the offer read the old chat');

        // The AI request of the offer: its prompt (the open times in it) and the customer's last message, no history.
        $req = $this->asked['booking answer'][0];
        $this->assertSame(['system', 'user'], array_column($req, 'role'), 'no history messages');
        $this->assertSame('0917 000 0000', $req[1]['content']);
        $this->assertStringContainsString('9:00 AM, ', $req[0]['content'], 'the open times are in the prompt');
        $this->assertStringContainsString('Every time in this list is open.', $req[0]['content']);
        $this->assertStringNotContainsString('na-book na', json_encode($this->asked), 'no AI step was sent the old chat');

        // The customer picks 9:00 AM; it books (it was open).
        $this->say($flow, '9 na lang po');
        $this->assertSame(['2026-12-16 09:00', '7001'], [\App\Models\Appointment::sole()->starts_at->format('Y-m-d H:i'), \App\Models\Appointment::sole()->psid]);
    }

    public function test_442_1_the_retry_names_the_taken_time_from_the_booking_step_and_reads_no_history(): void
    {
        $this->fakeAi();
        $this->oldFailedAttempt();
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'any',
            'booking answer' => 'Pumili po ng ibang oras.', 'booking time' => '9:00 AM po'];
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));

        $this->say($flow, 'Pa-book po ng cleaning sa Dec 16');
        $this->say($flow, '0917 000 0000');
        // Both staff members get 9:00 AM from other customers before this customer picks it.
        foreach (['8001', '8002'] as $psid) $this->book(['date' => '2026-12-16', 'time' => '9:00 AM', 'psid' => $psid, 'phone' => '0917 111 1111']);
        $r3 = $this->say($flow, '9 na lang po');

        $this->assertSame(2, \App\Models\Appointment::count(), 'the taken time was not booked');
        $retry = end($this->asked['booking answer']);
        $this->assertCount(2, $this->asked['booking answer'], 'the offer, then the retry');
        $this->assertSame(['system', 'user'], array_column($retry, 'role'), 'the retry: no history messages');
        $this->assertSame('9 na lang po', $retry[1]['content']);
        // The taken time comes from the booking step's result (its clean time), not from the AI pick's words or the chat.
        $this->assertStringContainsString('The booking step could not book 9:00 AM: that time was just taken.', $retry[0]['content']);
        $this->assertSame('9:00 AM', (new CustomerFields(5001, 7001))->get('booking time'));
        $this->assertStringNotContainsString('9:00 AM,', $retry[0]['content'], '9:00 AM is not in the new open times');
        $this->assertSame('Pumili po ng ibang oras.', end($r3->sends)['messages'][0]['text'] ?? null, (string) json_encode($r3->path));
    }

    public function test_442_2_refresh_updates_a_flow_already_refreshed_once_by_440(): void
    {
        // A flow made by "Create booking flow", then refreshed by 440 (offer and retry with history 10 then).
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        $g = $flow->graph;
        foreach ($g['nodes'] as &$n) if ($n['type'] === 'ai' && ChatbotVars::norm((string) $n['config']['save_to']) === 'booking answer') $n['config']['history'] = 10;
        unset($n);
        $this->assertNotSame($flow->graph, $g, 'the 440 graph differs from the template');
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['graph' => json_encode($g), 'draft_graph' => null]);
        DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($g), 'note' => 'Booking flow refreshed from the template (spec 440)', 'published_by' => null, 'created_at' => now()]);

        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha', '--dry-run' => true])
            ->expectsOutputToContain('(history 10)')
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->assertExitCode(0);
        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha'])
            ->expectsOutputToContain('Refreshed flow #' . $flow->id)
            ->assertExitCode(0);

        $now = $flow->fresh();
        $this->assertSame($flow->id, app(BookingFlow::class)->pageFlow(self::PAGE)?->id, 'the same flow, still linked');
        foreach (self::writers($now->graph) as $w) $this->assertSame(0, $w['config']['history']);
        $notes = DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->orderBy('id')->pluck('note')->all();
        $this->assertSame([BookingFlow::CREATE_NOTE, 'Booking flow refreshed from the template (spec 440)', 'Booking flow refreshed from the template (spec 442)'], $notes);
        $this->assertSame(BookingFlow::REFRESH_NOTE, $notes[2]);

        // Refreshed by 442 too: still unedited (a later template can refresh it again); now nothing to do.
        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha'])->expectsOutputToContain('already the current template')->assertExitCode(0);
        // An editor Publish after the refreshes still refuses.
        DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($now->graph), 'note' => null, 'published_by' => null, 'created_at' => now()]);
        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha'])->expectsOutputToContain('edited')->assertExitCode(1);
    }
}

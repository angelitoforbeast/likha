<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\ChatbotFlow;
use App\Services\Bookings\BookingFlow;
use App\Services\Bookings\OpenTimes;
use App\Services\Chatbot\ChatbotAi;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 440: the AI steps of the booking flow that read a value answer with the value only (history 0, a value-only
 * instruction); "Booking: book" takes a time out of a chatty reply when it holds exactly one; the template's texts are
 * Taglish; `bookings:refresh-flow` rebuilds a page's booking flow from the template only while the owner has not edited it.
 */
class BookingFlowSteps440Test extends BookingTestCase
{
    /** The AI fake: what each step was sent, by the field it saves to. @var array<string, list<array{role: string, content: string}>> */
    public array $asked = [];
    /** The fake's answer per field (save_to). @var array<string, string> */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The customer's chats (the history the offer step still reads).
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->seedPage();
    }

    /** The template of Luna Dental (raw, as BookingFlow::graph makes it). */
    private function template(): array
    {
        return BookingFlow::graph(['Cleaning', 'Filling'], ['Dr. Sofia Reyes', 'Dr. Carlo Lim'],
            [['key' => 'preferred_branch', 'label' => 'Preferred branch', 'services' => ['Filling']]]);
    }

    /** The AI node of the graph that saves to $field. */
    private static function aiNode(array $graph, string $field): array
    {
        $n = collect($graph['nodes'])->first(fn ($n) => $n['type'] === 'ai' && ChatbotVars::norm((string) ($n['config']['save_to'] ?? '')) === ChatbotVars::norm($field));
        self::assertNotNull($n, 'an AI step saves to ' . $field);

        return $n;
    }

    /** @return list<string> the texts of the Send message steps */
    private static function texts(array $graph): array
    {
        return collect($graph['nodes'])->where('type', 'send')->map(fn ($n) => (string) ($n['config']['items'][0]['value'] ?? ''))->values()->all();
    }

    public function test_440_1_the_value_steps_have_history_0_and_answer_with_the_value_only(): void
    {
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        foreach ([$this->template(), $flow->graph] as $graph) {
            foreach (['booking_date' => 'Answer with the date only', 'booking_service' => 'Answer with the service only', 'booking_staff' => 'Answer with the name only',
                'booking_time' => 'Answer with the time only, like 9:00 AM, nothing else.'] as $field => $says) {
                $c = self::aiNode($graph, $field)['config'];
                $this->assertSame(0, $c['history'], $field . ': no chat history (the reply and the lists are in the prompt)');
                $this->assertSame('{{last_input}}', $c['user']);
                $this->assertStringContainsString($says, $c['system'], $field);
                $this->assertStringEndsWith('nothing else.', $c['system'], $field . ': the prompt ends with the value-only instruction');
            }
            // The existing none/unclear handling stays.
            $this->assertStringContainsString("answer with today's date", self::aiNode($graph, 'booking_date')['config']['system']);
            $this->assertStringContainsString('answer with the first service', self::aiNode($graph, 'booking_service')['config']['system']);
            $this->assertStringContainsString('Otherwise answer with: any', self::aiNode($graph, 'booking_staff')['config']['system']);
            $this->assertStringContainsString('answer with {{booking_first}}', self::aiNode($graph, 'booking_time')['config']['system']);

            // The steps that write to the customer (the offer and the retry): spec 442 gives them history 0 too.
            $writers = collect($graph['nodes'])->filter(fn ($n) => $n['type'] === 'ai' && ChatbotVars::norm((string) $n['config']['save_to']) === 'booking answer')->values();
            $this->assertCount(2, $writers);
            foreach ($writers as $w) $this->assertSame(0, $w['config']['history']);
        }

        // The retry pick: the retry message's reply goes to the same value-only time pick.
        $g = $flow->graph;
        $byId = array_column($g['nodes'], null, 'id');
        $pick = self::aiNode($g, 'booking_time');
        $into = collect($g['edges'])->where('to', $pick['id'])->map(fn ($e) => $byId[$e['from']])->values();
        $this->assertCount(2, $into, 'the offer and the retry message both lead to the pick');
        foreach ($into as $send) $this->assertSame('{{booking_answer}}', $send['config']['items'][0]['value']);
    }

    public function test_440_3_the_customer_texts_are_taglish_and_the_offer_answers_in_taglish(): void
    {
        $texts = self::texts($this->template());
        $this->assertContains('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', $texts);
        $this->assertContains('Pakisagot po: Preferred branch', $texts);
        $this->assertContains('Pasensya na po, walang bakanteng oras para sa {{booking_service}} sa {{booking_day}}. Pumili po ng ibang araw.', $texts);
        $done = collect($texts)->first(fn ($t) => str_starts_with($t, 'Booked na po kayo: {{booking_service}} sa {{booking_day}}, {{booking_time}}'));
        $this->assertNotNull($done);
        $sorry = collect($texts)->first(fn ($t) => str_starts_with($t, 'Pasensya na po, hindi po namin na-book: {{booking_error}}'));
        $this->assertNotNull($sorry);
        foreach ($texts as $t) {
            $this->assertStringNotContainsString("You're booked", $t);
            $this->assertStringNotContainsString('Sorry', $t);
        }
        foreach (collect($this->template()['nodes'])->filter(fn ($n) => $n['type'] === 'ai' && $n['config']['save_to'] === 'booking_answer') as $w) {
            $this->assertStringContainsString('Answer in Taglish unless the customer writes in another language', $w['config']['system']);
        }

        // Each page's flow is its own copy: an owner's text stays; a second page gets the template, not that text.
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        $g = $flow->graph;
        foreach ($g['nodes'] as &$n) if ($n['type'] === 'send' && str_starts_with((string) ($n['config']['items'][0]['value'] ?? ''), 'Pakibigay')) $n['config']['items'][0]['value'] = 'Number niyo po?';
        unset($n);
        $flow->forceFill(['graph' => $g])->save();
        $this->seedPage('Sol Spa', '5002');
        $other = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', 'Sol Spa', null));
        $this->assertNotSame($flow->id, $other->id);
        $this->assertContains('Number niyo po?', self::texts($flow->fresh()->graph), 'the owner\'s text is kept');
        $this->assertContains('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', self::texts($other->graph));
    }

    public function test_440_2_a_reply_with_exactly_one_time_is_that_time_and_never_a_pick_between_two(): void
    {
        $d = OpenTimes::day('2026-12-18');
        foreach (['9:00 AM po', 'Oras: 9:00 AM', 'Sige po, 9am.', '9:00 a.m. po', 'Oras: 9:00 AM (9:00 AM)',
            "Salamat po! Nakapag-book na ako ng check-up para sa inyo. Narito ang detalye:\nPetsa: 2026-12-18\nOras: 9:00 AM\nSerbisyo"] as $text) {
            $this->assertSame('09:00', OpenTimes::time($d, $text)?->format('H:i'), $text);
        }
        $this->assertSame('13:30', OpenTimes::time($d, 'Yung 1:30 PM po')?->format('H:i'));
        $this->assertSame('14:15', OpenTimes::time($d, 'mga 14:15 po')?->format('H:i'));
        foreach (['', '9:00 or 10:00', '9:00 AM o 10:30 AM po', 'Kahit anong oras po', 'po', '9:00 - 9:30'] as $text) {
            $this->assertNull(OpenTimes::time($d, $text), '"' . $text . '"');
        }
        // The whole-reply forms stay as before.
        $this->assertSame('09:00', OpenTimes::time($d, '9')->format('H:i'));
        $this->assertNull(OpenTimes::time($d, '25:00'));

        // The date: a reply with exactly one YYYY-MM-DD date is that date; two different ones are none.
        $this->assertSame('2026-12-16', OpenTimes::day('Petsa: 2026-12-16 po')?->toDateString());
        $this->assertSame('2026-12-16', OpenTimes::day('Sige po, sa 2026-12-16 (Wednesday) na lang po, salamat sa paghihintay ninyo')?->toDateString());
        $this->assertNull(OpenTimes::day('2026-12-16 o 2026-12-17 po'));
        $this->assertSame('2026-12-18', OpenTimes::day('Dec 18')->toDateString(), 'the other forms stay');
    }

    /** One message of customer 7001 to Luna Dental, through the flow engine (a real customer run, the test outbox). */
    private function say(ChatbotFlow $flow, string $text): FlowRun
    {
        $run = new FlowRun($flow->id, $flow->graph, self::PAGE, '5001', [], new CustomerFields(5001, 7001), null, $text, 'Isabel Mendoza', now('Asia/Manila')->format('Y-m-d H:i'));
        Company::as('likha', fn () => app(FlowEngine::class)->run($run, new TestOutbox()));

        return $run;
    }

    public function test_440_5_a_chatty_time_pick_books_through_the_flow_engine(): void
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
                $this->test->asked[$field] = $messages;

                return ['ok' => true, 'text' => $this->test->answers[$field] ?? '', 'error' => null];
            }
        });
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'any',
            'booking answer' => 'Open po kami sa 9:00 AM, 9:15 AM at 9:30 AM. Anong oras po ang gusto ninyo?',
            // What the AI answered in the bug: the chatbot's reply, with one time in it, cut short.
            'booking time' => "Salamat po! Nakapag-book na ako ng check-up para sa inyo. Narito ang detalye:\nPetsa: Wednesday, Dec 16\nOras: 9:00 AM\nSerbisyo: Clea"];
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));

        $r1 = $this->say($flow, 'Pa-book po ng cleaning sa Dec 16');
        $this->assertSame('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', end($r1->sends)['messages'][0]['text'] ?? null, (string) json_encode($r1->path));
        $r2 = $this->say($flow, '0917 000 0000');
        $this->assertSame($this->answers['booking answer'], end($r2->sends)['messages'][0]['text'] ?? null, (string) json_encode($r2->path));
        $r3 = $this->say($flow, '9 na lang po');

        $a = Appointment::sole();
        $this->assertSame(['2026-12-16 09:00', (int) $this->cleaning->id, '0917 000 0000', '7001'], [$a->starts_at->format('Y-m-d H:i'), (int) $a->service_id, $a->phone, $a->psid]);
        $last = end($r3->sends)['messages'][0]['text'] ?? '';
        $this->assertStringStartsWith('Booked na po kayo: Cleaning sa Wednesday, Dec 16, 9:00 AM', $last, (string) json_encode($r3->path));
        $this->assertSame('9:00 AM', (new CustomerFields(5001, 7001))->get('booking time'), 'the booking saves the time it booked');

        // The value steps were sent their prompt and the customer's reply only.
        foreach (['booking date', 'booking service', 'booking staff', 'booking time'] as $f) {
            $this->assertSame(['system', 'user'], array_column($this->asked[$f], 'role'), $f);
        }
        $this->assertSame('9 na lang po', $this->asked['booking time'][1]['content']);
    }

    // ---- 440-4: bookings:refresh-flow ----

    /** A flow made by the template before this spec: its graph and its first version row are the old graph. */
    private function oldFlow(): ChatbotFlow
    {
        $flow = Company::as('likha', fn () => app(BookingFlow::class)->create('likha', self::PAGE, null));
        $g = $flow->graph;
        foreach ($g['nodes'] as &$n) {
            if ($n['type'] === 'ai') $n['config']['history'] = 10;
            if ($n['type'] === 'send' && str_starts_with((string) ($n['config']['items'][0]['value'] ?? ''), 'Pakibigay')) $n['config']['items'][0]['value'] = 'May we have your mobile number?';
        }
        unset($n);
        $flow->forceFill(['graph' => $g])->save();
        DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->update(['graph' => json_encode($g)]);

        return $flow->fresh();
    }

    private function versions(ChatbotFlow $flow): array
    {
        return DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->orderBy('id')->pluck('note')->all();
    }

    public function test_440_4_refresh_updates_an_unedited_booking_flow_in_place_and_dry_run_writes_nothing(): void
    {
        $flow = $this->oldFlow();
        $before = $flow->graph;
        // The page changed since: a new service.
        Company::as('likha', function () {
            $setup = app(\App\Services\Bookings\BookingSetup::class);
            $all = array_map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'duration_min' => $s->duration_min, 'color' => $s->color, 'fields' => $s->fields ?? []], $setup->services('likha', self::PAGE));
            $all[] = ['name' => 'Whitening', 'duration_min' => 60, 'color' => 'green'];
            $setup->saveServices('likha', self::PAGE, $all, null);
        });

        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha', '--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->expectsOutputToContain('May we have your mobile number?')
            ->expectsOutputToContain('Pakibigay po ng mobile number')
            ->assertExitCode(0);
        $this->assertSame($before, $flow->fresh()->graph, 'dry run: the graph is unchanged');
        $this->assertCount(1, $this->versions($flow), 'dry run: no version');

        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha'])
            ->expectsOutputToContain('Refreshed flow #' . $flow->id)
            ->assertExitCode(0);
        $now = $flow->fresh();
        $this->assertSame($flow->id, app(BookingFlow::class)->pageFlow(self::PAGE)?->id, 'the same flow, still linked');
        $this->assertSame(1, ChatbotFlow::count());
        $this->assertNull($now->draft_graph);
        $this->assertNotNull($now->published_at);
        $this->assertSame(0, self::aiNode($now->graph, 'booking_time')['config']['history']);
        $this->assertStringContainsString('Whitening', json_encode($now->graph), 'the page\'s current services');
        $this->assertContains('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', self::texts($now->graph));
        $notes = $this->versions($flow);
        $this->assertCount(2, $notes);
        $this->assertSame(BookingFlow::REFRESH_NOTE, $notes[1], 'spec 442: the refresh note names 442');
        $this->assertSame($now->graph, json_decode((string) DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->orderByDesc('id')->value('graph'), true));

        // A second run: nothing to do (still a template flow, not edited).
        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha'])->expectsOutputToContain('already the current template')->assertExitCode(0);
        $this->assertCount(2, $this->versions($flow));
    }

    public function test_440_4_refresh_refuses_an_edited_flow_or_one_that_is_not_the_booking_template(): void
    {
        $flow = $this->oldFlow();
        $refused = function (string $says) use ($flow) {
            $g = $flow->fresh()->graph;
            $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'likha'])->expectsOutputToContain($says)->assertExitCode(1);
            $this->assertSame($g, $flow->fresh()->graph, 'nothing written');
        };

        // An unpublished edit in the editor.
        $draft = $flow->graph;
        $draft['nodes'][1]['config']['system'] .= ' Be brief.';
        $flow->forceFill(['draft_graph' => $draft])->save();
        $refused('edited');
        $this->assertCount(1, $this->versions($flow));

        // A published edit (the editor's Publish writes the graph and a version row).
        $flow->forceFill(['draft_graph' => null, 'graph' => $draft])->save();
        DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($draft), 'note' => null, 'published_by' => null, 'created_at' => now()]);
        $refused('edited');

        // Not the booking template: renamed, or without its booking steps.
        $other = $this->oldFlow2('My own booking flow');
        $refused('not a booking flow made by "Create booking flow"');
        $this->assertNotNull($other);

        $this->artisan('bookings:refresh-flow', ['page' => 'No Such Page', '--company' => 'likha'])->expectsOutputToContain('has no flow')->assertExitCode(1);
        $this->artisan('bookings:refresh-flow', ['page' => self::PAGE, '--company' => 'nope'])->assertExitCode(1);
    }

    /** Rename the page's flow (no longer "Booking – <page>"), its graph and versions as they were made. */
    private function oldFlow2(string $name): ChatbotFlow
    {
        $flow = app(BookingFlow::class)->pageFlow(self::PAGE);
        DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->where('id', '>', DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->min('id'))->delete();
        $first = json_decode((string) DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->value('graph'), true);
        $flow->forceFill(['name' => $name, 'graph' => $first, 'draft_graph' => null])->save();

        return $flow;
    }
}

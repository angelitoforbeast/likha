<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\ChatbotFlow;
use App\Services\Bookings\BookingSetup;
use App\Services\Bookings\BookingSteps;
use App\Services\Bookings\GenericBookingFlow;
use App\Services\Chatbot\ChatbotAi;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\DefaultFlows;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;

require_once __DIR__ . '/BookingTestCase.php';

/**
 * Spec 441-8: the generic booking flow ("Booking – default") books on ANY Appointments page with that page's own
 * services, staff and custom fields, read from its Bookings setup at run time ({{page_services}}, {{page_staff}} and the
 * step "Booking: custom fields"). Two pages: Luna Dental (Likha: Cleaning, Filling asking "Preferred branch" (required)
 * and "Payment method"; Dr. Sofia Reyes, Dr. Carlo Lim) and Glow Spa (Incepxion: Massage asking "Pressure" (required),
 * Facial; Mara Santos). The AI is faked by the field each step saves to. Now is Tuesday 2026-12-15 10:00 Manila.
 */
class GenericBookingFlow441Test extends BookingTestCase
{
    private const SPA = 'Glow Spa';

    /** What each AI step was sent, by the field it saves to. @var array<string, list<array{role: string, content: string}>> */
    public array $asked = [];
    /** The fake's answer per field (save_to). @var array<string, string> */
    public array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->seedPage(); // Luna Dental, Likha
        $this->appointmentsCompany('incepxion');
        $this->fbPage(self::SPA, '6002', 'incepxion');
        Company::as('incepxion', function () {
            $setup = app(BookingSetup::class);
            $setup->saveServices('incepxion', self::SPA, [
                ['name' => 'Massage', 'duration_min' => 60, 'color' => 'violet', 'fields' => [['label' => 'Pressure', 'required' => true]]],
                ['name' => 'Facial', 'duration_min' => 30, 'color' => 'rose'],
            ], null);
            $setup->saveStaff('incepxion', self::SPA, [['name' => 'Mara Santos']], null);
            $week = [];
            foreach ([1, 2, 3, 4, 5] as $d) $week[$d] = [['start' => '09:00', 'end' => '17:00']];
            foreach ($setup->staff('incepxion', self::SPA) as $s) $setup->saveHours('incepxion', $s, ['weekly' => $week], false);
        });
        $test = $this;
        $this->app->instance(ChatbotAi::class, new class($test) extends ChatbotAi {
            public function __construct(private $test)
            {
            }

            public function answer(FlowRun $run, string $nodeId, string $model, array $messages, int $maxTokens): array
            {
                $node = collect($run->graph['nodes'])->firstWhere('id', $nodeId);
                $field = ChatbotVars::norm((string) $node['config']['save_to']);
                $this->test->asked[$run->pageName][$field] = $messages;

                return ['ok' => true, 'text' => $this->test->answers[$field] ?? '', 'error' => null];
            }
        });
    }

    private function flow(): ChatbotFlow
    {
        return GenericBookingFlow::create(null)['flow'];
    }

    /** One message of customer $psid to $page, through the flow engine (a real customer run, the test outbox): the texts sent. */
    private function say(ChatbotFlow $flow, string $page, string $pageId, int $psid, string $text): array
    {
        $co = $page === self::SPA ? 'incepxion' : 'likha';
        $run = new FlowRun($flow->id, $flow->graph, $page, $pageId, [], new CustomerFields((int) $pageId, $psid), null, $text, 'Isabel Mendoza', now('Asia/Manila')->format('Y-m-d H:i'));
        Company::as($co, fn () => app(FlowEngine::class)->run($run, new TestOutbox()));

        return array_map(fn ($s) => (string) ($s['messages'][0]['text'] ?? ''), $run->sends) ?: ['(no send) ' . json_encode($run->path)];
    }

    public function test_441_8_the_generic_flow_is_made_once_published_and_page_independent(): void
    {
        $made = GenericBookingFlow::create(7);
        $this->assertTrue($made['created']);
        $flow = $made['flow'];
        $this->assertSame(['Booking – default', true], [$flow->name, $flow->published_at !== null]);
        $again = GenericBookingFlow::create(7);
        $this->assertSame([false, $flow->id], [$again['created'], $again['flow']->id], 'made once');
        $this->assertSame(1, ChatbotFlow::where('name', GenericBookingFlow::NAME)->count());
        $this->assertSame($flow->graph, FlowGraph::clean($flow->graph));
        $this->assertNull(FlowGraph::publishProblems($flow->graph));

        // No page's names in it: the lists come from the running page.
        $json = json_encode($flow->graph, JSON_UNESCAPED_UNICODE);
        foreach (['Cleaning', 'Filling', 'Massage', 'Sofia', 'Mara', 'Preferred branch', 'Pressure'] as $name) $this->assertStringNotContainsString($name, $json);
        $this->assertStringContainsString('{{page_services}}', $json);
        $this->assertStringContainsString('{{page_staff}}', $json);
        // The rules of spec 440: the value steps answer with the value only; the texts are Taglish. Amendment 441-3: every
        // AI step has no chat history, the offer and the retry too, and they say every listed time is open.
        $ais = collect($flow->graph['nodes'])->where('type', 'ai');
        $this->assertCount(6, $ais);
        foreach ($ais as $n) {
            $this->assertSame(0, $n['config']['history'], (string) $n['config']['save_to']);
            $writes = ChatbotVars::norm((string) $n['config']['save_to']) === 'booking answer';
            if (!$writes) $this->assertStringEndsWith('nothing else.', $n['config']['system']);
            else $this->assertStringContainsString('Every time in this list is open. Never say that a listed time is taken or already booked.', $n['config']['system']);
        }
        $texts = collect($flow->graph['nodes'])->where('type', 'send')->map(fn ($n) => (string) $n['config']['items'][0]['value'])->all();
        $this->assertContains('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', $texts);
        foreach ($texts as $t) $this->assertStringNotContainsString('Sorry', $t);
        $types = array_values(array_unique(array_column($flow->graph['nodes'], 'type')));
        sort($types);
        $this->assertSame(['ai', 'booking_book', 'booking_fields', 'booking_open_times', 'send', 'set', 'start'], $types);
        $book = collect($flow->graph['nodes'])->firstWhere('type', 'booking_book');
        $this->assertSame('{{booking_answers}}', $book['config']['inputs']['answers']);

        // The run variables of each page, from its own Bookings setup.
        $this->assertSame(['page_services' => 'Cleaning, Filling', 'page_staff' => 'Dr. Sofia Reyes, Dr. Carlo Lim'], GenericBookingFlow::pageVars(self::PAGE));
        $this->assertSame(['page_services' => 'Massage, Facial', 'page_staff' => 'Mara Santos'], GenericBookingFlow::pageVars(self::SPA));
        // The step is a flow step with every input, output and exit.
        $this->assertSame(['ask', 'done', 'failed'], FlowGraph::ports(['type' => 'booking_fields', 'config' => []]));
        $this->assertSame(['service', 'answers', 'field', 'answer'], array_keys(BookingSteps::clean('booking_fields', [])['inputs']));
    }

    public function test_441_8_it_books_on_two_pages_with_their_own_services_staff_and_custom_fields(): void
    {
        $flow = $this->flow();

        // Luna Dental: Filling asks its two custom fields, one at a time.
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Filling', 'booking staff' => 'any',
            'booking answer' => 'Open po kami sa 9:00 AM, 9:15 AM. Anong oras po?', 'booking time' => '9:00 AM'];
        $this->assertSame(['Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.'], $this->say($flow, self::PAGE, '5001', 7001, 'Pa-book po ng filling sa Dec 16'));
        $this->assertSame(['Pakisagot po: Preferred branch'], $this->say($flow, self::PAGE, '5001', 7001, '0917 000 0000'));
        $this->assertSame(['Pakisagot po: Payment method (puwedeng "wala" kung wala po)'], $this->say($flow, self::PAGE, '5001', 7001, 'Makati po'));
        $this->assertSame([$this->answers['booking answer']], $this->say($flow, self::PAGE, '5001', 7001, 'GCash'));
        $done = $this->say($flow, self::PAGE, '5001', 7001, '9 na lang po');
        $this->assertStringStartsWith('Booked na po kayo: Filling sa Wednesday, Dec 16, 9:00 AM', $done[0]);
        $luna = Appointment::where('psid', '7001')->sole();
        $this->assertSame([(int) $this->filling->id, '0917 000 0000', '2026-12-16 09:00'], [(int) $luna->service_id, $luna->phone, $luna->starts_at->format('Y-m-d H:i')]);
        $this->assertSame(['payment_method' => 'GCash', 'preferred_branch' => 'Makati po'], AppointmentField::where('appointment_id', $luna->id)->whereNotIn('key', Appointment::SYSTEM_FIELDS)->orderBy('key')->pluck('value', 'key')->all());
        // Its AI read Luna's lists.
        $this->assertStringContainsString('The services are: Cleaning, Filling.', $this->asked[self::PAGE]['booking service'][0]['content']);
        $this->assertStringContainsString('The staff are: Dr. Sofia Reyes, Dr. Carlo Lim.', $this->asked[self::PAGE]['booking staff'][0]['content']);
        $this->assertSame(['system', 'user'], array_column($this->asked[self::PAGE]['booking service'], 'role'), 'no chat history');

        // Glow Spa: the same flow, its own lists, its own field (Pressure), its staff member.
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Massage', 'booking staff' => 'Mara Santos',
            'booking answer' => 'May 10:00 AM po. Ok po ba?', 'booking time' => '10:00 AM'];
        $this->say($flow, self::SPA, '6002', 8001, 'Massage po kay Mara sa Dec 16');
        $this->assertSame(['Pakisagot po: Pressure'], $this->say($flow, self::SPA, '6002', 8001, '0918 111 2222'));
        $this->assertSame([$this->answers['booking answer']], $this->say($flow, self::SPA, '6002', 8001, 'Medium'));
        $this->assertStringStartsWith('Booked na po kayo: Massage sa Wednesday, Dec 16, 10:00 AM', $this->say($flow, self::SPA, '6002', 8001, 'ok po 10')[0]);
        $spa = Appointment::where('psid', '8001')->sole();
        $this->assertSame([self::SPA, 'Mara Santos', ['pressure' => 'Medium']], [$spa->page_name, \App\Models\BookingStaff::find($spa->staff_id)->name,
            AppointmentField::where('appointment_id', $spa->id)->whereNotIn('key', Appointment::SYSTEM_FIELDS)->pluck('value', 'key')->all()]);
        $this->assertStringContainsString('The services are: Massage, Facial.', $this->asked[self::SPA]['booking service'][0]['content']);
        $this->assertStringContainsString('The staff are: Mara Santos.', $this->asked[self::SPA]['booking staff'][0]['content']);

        // A second booking of the same Luna customer starts with no answers of the first (asked again).
        $this->answers['booking service'] = 'Filling';
        $this->answers['booking staff'] = 'any';
        $this->say($flow, self::PAGE, '5001', 7001, 'Isa pa po, filling ulit');
        $this->assertSame(['Pakisagot po: Preferred branch'], $this->say($flow, self::PAGE, '5001', 7001, '0917 000 0000'));
    }

    public function test_amendment_441_3_the_offer_reads_no_old_chat_and_only_the_booking_step_says_taken(): void
    {
        $flow = $this->flow();
        // An old chat of the customer that says a time was taken: the offer must not read it.
        \Illuminate\Support\Facades\DB::table('botcake_chats')->insert(['page_id' => '5001', 'page_name' => self::PAGE, 'psid' => '7005', 'name' => 'Isabel Mendoza',
            'message' => 'Kahapon sabi ninyo taken na ang 9:00 AM', 'payload' => '[]', 'received_at' => now()->subDay()]);
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'Sofia Reyes',
            'booking answer' => 'Open po: 9:00 AM, 9:15 AM. Anong oras po?', 'booking time' => '9:00 AM'];
        $this->say($flow, self::PAGE, '5001', 7005, 'Cleaning po kay Dr. Sofia sa Dec 16');
        $this->assertSame([$this->answers['booking answer']], $this->say($flow, self::PAGE, '5001', 7005, '0917 555 0000'));
        $offer = $this->asked[self::PAGE]['booking answer'];
        $this->assertSame(['system', 'user'], array_column($offer, 'role'), 'the offer is sent no chat history');
        $this->assertStringNotContainsString('Kahapon', json_encode($offer));
        $this->assertStringContainsString('Every time in this list is open.', $offer[0]['content']);
        $this->assertStringContainsString('9:00 AM', $offer[0]['content'], 'the listed times are in the prompt');

        // Another customer takes 9:00 AM with Dr. Sofia before this one picks it: only now the booking step says taken,
        // and the retry offers the times still open.
        $this->book(['date' => '2026-12-16', 'time' => '9:00 AM', 'staff' => 'Sofia Reyes', 'psid' => '7099']);
        $this->answers['booking answer'] = 'Na-book na po ng iba ang 9:00 AM. Open pa po: 9:45 AM. Ok po ba?';
        $this->assertSame([$this->answers['booking answer']], $this->say($flow, self::PAGE, '5001', 7005, '9 po'));
        $retry = $this->asked[self::PAGE]['booking answer'];
        $this->assertSame(['system', 'user'], array_column($retry, 'role'), 'the retry is sent no chat history');
        $this->assertStringContainsString('The booking step could not book 9:00 AM: that time was just taken.', $retry[0]['content']);
        $this->assertStringContainsString('Every time in this list is open.', $retry[0]['content']);
        $this->assertStringNotContainsString('9:00 AM,', $retry[0]['content'], 'the taken time is not in the new list');
        $this->assertSame(0, Appointment::where('psid', '7005')->count());
        $this->answers['booking time'] = '9:45 AM';
        $this->assertStringStartsWith('Booked na po kayo: Cleaning sa Wednesday, Dec 16, 9:45 AM', $this->say($flow, self::PAGE, '5001', 7005, '9:45 po')[0]);
    }
    public function test_441_8_a_service_or_staff_member_of_another_page_is_refused(): void
    {
        $flow = $this->flow();
        // Glow Spa asked for Luna's service: refused at the custom fields step, nothing booked.
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'any'];
        $this->say($flow, self::SPA, '6002', 8002, 'Cleaning po');
        $sorry = $this->say($flow, self::SPA, '6002', 8002, '0918 000 0000');
        $this->assertSame(['Pasensya na po, hindi po namin na-book: Service: "Cleaning" is not a service of this page. Pakisend po ulit ang detalye, o subukan po ulit after a few minutes.'], $sorry);

        // Glow Spa asked for Luna's dentist: refused at the open times, nothing booked.
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Facial', 'booking staff' => 'Dr. Sofia Reyes'];
        $this->say($flow, self::SPA, '6002', 8003, 'Facial kay Dr. Sofia');
        $sorry = $this->say($flow, self::SPA, '6002', 8003, '0918 000 0001');
        $this->assertSame(['Pasensya na po, hindi po namin na-book: Staff: "Dr. Sofia Reyes" is not a staff member of this page. Pakisend po ulit ang detalye, o subukan po ulit after a few minutes.'], $sorry);
        $this->assertSame(0, Appointment::count());
    }

    public function test_441_8_as_the_appointments_default_a_new_page_gets_it_and_books_while_existing_pages_keep_none(): void
    {
        $flow = $this->flow();
        $this->assertNull(DefaultFlows::save('appointments', $flow->id, now('Asia/Manila')->toDateString(), 7));
        // Amendment 441-4: the existing pages are not changed.
        $this->assertNull(Company::as('likha', fn () => app(ChatbotPage::class)->flow(self::PAGE)));
        $this->assertNull(Company::as('incepxion', fn () => app(ChatbotPage::class)->flow(self::SPA)));
        // A new Likha Appointments page (asked before its first row, as every add path does): linked, then it books.
        $new = DefaultFlows::isNewPage('Sol Clinic');
        $this->assertTrue($new);
        $this->seedPage('Sol Clinic', '5003');
        $this->assertSame($flow->id, Company::as('incepxion', fn () => DefaultFlows::linkNewPage('Sol Clinic', $new))?->id, 'its type read in its own company (Likha), under the server\'s context');
        $linked = Company::as('likha', fn () => app(ChatbotPage::class)->flow('Sol Clinic'));
        $this->assertSame($flow->id, $linked?->id);
        $this->answers = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'any',
            'booking answer' => 'Open po: 9:00 AM. Ok po ba?', 'booking time' => '9:00 AM'];
        $this->say($linked, 'Sol Clinic', '5003', 9001, 'Cleaning po sa Dec 16');
        $this->say($linked, 'Sol Clinic', '5003', 9001, '0917 222 3333');
        $this->assertStringStartsWith('Booked na po kayo: Cleaning sa Wednesday, Dec 16, 9:00 AM', $this->say($linked, 'Sol Clinic', '5003', 9001, 'ok po')[0]);
        $this->assertSame('Sol Clinic', Appointment::where('psid', '9001')->sole()->page_name);
        // An existing page can still make its own booking flow (Create booking flow).
        $own = Company::as('likha', fn () => app(\App\Services\Bookings\BookingFlow::class)->create('likha', self::PAGE, null));
        $this->assertSame($own->id, Company::as('likha', fn () => app(ChatbotPage::class)->flow(self::PAGE))?->id);
    }
}

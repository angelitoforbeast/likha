<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Services\Bookings\BookingSteps;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;

/**
 * Amendment 412-3 (c): the booking steps of the flow editor ("Booking: open times", "Booking: book", "Booking: change")
 * read and write the site's own booking tables for the chat's page and customer (no API, no key); every input and output
 * is in the step's config with its default; refusals go to their exit with the reason in an output; the Test tab saves
 * nothing; a run books once.
 */
class BookingStepsTest extends BookingTestCase
{
    private const PSID = 7001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
    }

    /** A graph: Start -> the step (n2). */
    private function graph(string $type, array $config): array
    {
        return FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0], ['id' => 'n2', 'type' => $type, 'x' => 0, 'y' => 0, 'config' => $config]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]]);
    }

    /** One step from Start, on Luna Dental for customer $psid with these customer fields first. */
    private function step(string $type, array $config, array $fields = [], bool $test = false, int $psid = self::PSID, ?string $runId = null, string $page = self::PAGE): FlowRun
    {
        $cf = new CustomerFields(5001, $test ? CustomerFields::TEST_PSID : $psid);
        foreach ($fields as $k => $v) $cf->set($k, $v);
        $run = new FlowRun(1, $this->graph($type, $config), $page, '5001', [], $cf, null, 'hi', 'Isabel Mendoza', now('Asia/Manila')->format('Y-m-d H:i'), $test);
        $run->runId = $runId;
        Company::as('likha', fn () => app(FlowEngine::class)->run($run, new TestOutbox()));

        return $run;
    }

    /** @return array{0: ?string, 1: ?string} the step's exit and note */
    private static function out(FlowRun $run): array
    {
        foreach ($run->path as $p) if ($p['node'] === 'n2') return [$p['port'], $p['note']];

        return [null, $run->stopped];
    }

    private function field(string $key, int $psid = self::PSID): ?string
    {
        return (new CustomerFields(5001, $psid))->get($key);
    }

    private const ASK = ['booking date' => '2026-12-16', 'booking service' => 'Cleaning', 'booking staff' => 'any'];

    public function test_the_steps_are_flow_steps_with_every_input_and_output(): void
    {
        $this->assertSame(['booking_open_times' => 'Booking: open times', 'booking_book' => 'Booking: book', 'booking_change' => 'Booking: change', 'booking_fields' => 'Booking: custom fields'], BookingSteps::TYPES);
        foreach (array_keys(BookingSteps::TYPES) as $type) {
            $this->assertContains($type, FlowGraph::TYPES);
            $this->assertSame(BookingSteps::PORTS[$type], FlowGraph::ports(['type' => $type, 'config' => []]));
            $c = FlowGraph::clean($this->graph($type, []))['nodes'][1]['config'];
            $this->assertSame(array_keys(BookingSteps::INPUTS[$type]), array_keys($c['inputs']), $type . ': every input, with its default');
            $this->assertSame(array_keys(BookingSteps::OUTPUTS[$type]), array_keys($c['outputs']), $type . ': every output');
        }
        $c = FlowGraph::clean($this->graph('booking_book', ['inputs' => ['time' => '{{picked}}'], 'outputs' => ['id' => 'My_Booking', 'staff' => ''], 'fields' => [['key' => 'Preferred_Branch', 'value' => 'Makati']]]))['nodes'][1]['config'];
        $this->assertSame('{{picked}}', $c['inputs']['time']);
        $this->assertSame('{{booking_date}}', $c['inputs']['date'], 'a missing input takes its default');
        $this->assertSame('my booking', $c['outputs']['id'], 'a field name as the editor names it');
        $this->assertSame('', $c['outputs']['staff'], 'empty = not saved');
        $this->assertSame([['key' => 'preferred_branch', 'value' => 'Makati']], $c['fields']);

        // Publish needs the required inputs.
        $g = $this->graph('booking_book', ['inputs' => ['service' => '']]);
        $this->assertSame('Booking: book step n2 needs "Service".', FlowGraph::publishProblems($g));
        $g = $this->graph('booking_change', ['find' => 'id', 'action' => 'cancel', 'inputs' => ['booking_id' => '']]);
        $this->assertSame('Booking: change step n2 needs "Booking number".', FlowGraph::publishProblems($g));
        $this->assertNull(FlowGraph::publishProblems($this->graph('booking_change', ['action' => 'cancel'])), 'cancel needs no date or time');

        // The editor gets their description, and the company's custom field keys.
        $d = Company::as('likha', fn () => BookingSteps::forEditor('likha'));
        $this->assertTrue($d['on']);
        $this->assertSame(['open', 'none', 'failed'], array_column($d['types']['booking_open_times']['ports'], 'port'));
        $this->assertSame(['date', 'service', 'staff'], array_column($d['types']['booking_open_times']['inputs'], 'key'));
        $this->assertSame(['Page', 'Customer'], array_column($d['types']['booking_book']['fixed'], 'label'));
        $this->assertSame(['preferred_branch', 'payment_method'], array_column($d['fields'], 'key'));
        $this->assertFalse(BookingSteps::forEditor('incepxion')['on'], 'an Orders company');
    }

    public function test_open_times_reads_the_tables_and_saves_its_outputs(): void
    {
        $this->book(['date' => '2026-12-16', 'time' => '9:00 AM', 'staff' => 'Sofia Reyes', 'psid' => '7009']);
        $run = $this->step('booking_open_times', [], ['booking staff' => 'Sofia Reyes'] + self::ASK);
        [$port, $note] = self::out($run);
        $this->assertSame('open', $port);
        $this->assertStringContainsString('open times for Cleaning on Wednesday, Dec 16', $note);
        $this->assertStringStartsWith('9:45 AM, 10:00 AM', $this->field('booking times'), 'her 9:00 booking is not open');
        $this->assertSame('9:45 AM', $this->field('booking first'));
        $this->assertSame('Wednesday, Dec 16', $this->field('booking day'));
        $this->assertSame('', $this->field('booking error'));
        $this->assertSame(0, Appointment::where('psid', '7001')->count(), 'reading books nothing');

        // A Saturday: none. No such service: failed, with the reason.
        $this->assertSame('none', self::out($this->step('booking_open_times', [], ['booking date' => '2026-12-19'] + self::ASK))[0]);
        $this->assertSame('0', $this->field('booking count'));
        [$port] = self::out($this->step('booking_open_times', [], ['booking service' => 'Massage'] + self::ASK));
        $this->assertSame('failed', $port);
        $this->assertSame('Service: "Massage" is not a service of this page.', $this->field('booking error'));
    }

    public function test_book_saves_a_booking_for_the_chat_customer_with_its_custom_fields(): void
    {
        $config = ['fields' => [['key' => 'preferred_branch', 'value' => '{{branch}}'], ['key' => 'payment_method', 'value' => 'Cash']]];
        $run = $this->step('booking_book', $config, ['booking date' => '2026-12-17', 'booking time' => '9:00 AM', 'booking service' => 'Filling', 'booking staff' => 'any',
            'customer phone' => '0917 000 0000', 'branch' => 'Makati'], runId: 'r1');
        [$port, $note] = self::out($run);
        $this->assertSame('booked', $port, (string) $note);
        $a = Appointment::sole();
        $this->assertSame(['7001', 'Isabel Mendoza', '0917 000 0000', 'messenger', 'Luna Dental', '2026-12-17 09:00'], [$a->psid, $a->customer_name, $a->phone, $a->source, $a->page_name, $a->starts_at->format('Y-m-d H:i')]);
        $this->assertSame(['payment_method' => 'Cash', 'preferred_branch' => 'Makati'], AppointmentField::where('appointment_id', $a->id)->whereNotIn('key', Appointment::SYSTEM_FIELDS)->orderBy('key')->pluck('value', 'key')->all());
        $this->assertSame('Isabel Mendoza', AppointmentField::where('appointment_id', $a->id)->where('key', 'contact_name')->value('value'), 'spec 444: the chat person is the contact');
        $this->assertSame((string) $a->id, $this->field('booking id'));
        $this->assertSame('9:00 AM', $this->field('booking time'));
        $this->assertSame('Dr. Sofia Reyes', $this->field('booking staff name'));
        $this->assertSame('pending', $this->field('booking status'));
        $this->assertSame("Booked #{$a->id}: Filling on Thursday, Dec 17 at 9:00 AM with Dr. Sofia Reyes", $note);

        // The same run passing the step again books nothing more.
        $again = $this->step('booking_book', $config, ['branch' => 'Makati'], runId: 'r1');
        $this->assertSame('booked', self::out($again)[0]);
        $this->assertStringStartsWith('Already done in this run', self::out($again)[1]);
        $this->assertSame(1, Appointment::count());
    }

    public function test_book_refusals_go_to_taken_or_failed_with_the_reason(): void
    {
        $at = ['booking date' => '2026-12-16', 'booking time' => '9:00 AM', 'booking service' => 'Cleaning', 'booking staff' => 'any'];
        $this->book(['date' => '2026-12-16', 'time' => '9:00 AM', 'psid' => '7008']);
        $this->book(['date' => '2026-12-16', 'time' => '9:00 AM', 'psid' => '7009']);
        $this->assertSame('taken', self::out($this->step('booking_book', [], $at))[0], 'both doctors are booked at 9:00');
        $this->assertSame('That time was just taken. Pick another time.', $this->field('booking error'));
        $this->assertSame('taken', self::out($this->step('booking_book', [], ['booking time' => '7:00 AM'] + $at))[0], 'outside the hours');

        [$port] = self::out($this->step('booking_book', [], ['booking service' => 'Filling', 'booking time' => '10:00 AM'] + $at));
        $this->assertSame('failed', $port);
        $this->assertSame('"Preferred branch" is missing.', $this->field('booking error'));
        $this->assertSame(2, Appointment::count());

        // Bookings off for the page; a page of another company.
        Company::as('likha', fn () => app(\App\Services\Bookings\BookingSettings::class)->save(self::PAGE, ['enabled' => false], null));
        $this->assertSame('failed', self::out($this->step('booking_book', [], ['booking time' => '10:00 AM'] + $at))[0]);
        $this->assertSame('Bookings are off for this page.', $this->field('booking error'));
    }

    public function test_the_test_tab_saves_nothing(): void
    {
        $at = ['booking date' => '2026-12-16', 'booking time' => '9:00 AM', 'booking service' => 'Cleaning', 'booking staff' => 'any'];
        [$port, $note] = self::out($this->step('booking_book', [], $at, test: true));
        $this->assertSame('booked', $port);
        $this->assertSame('Test: would book Cleaning on Wednesday, Dec 16 at 9:00 AM with Dr. Sofia Reyes (nothing saved)', $note);
        $this->assertSame(0, Appointment::count());

        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM']);
        [$port, $note] = self::out($this->step('booking_change', ['find' => 'id', 'action' => 'cancel'], ['booking id' => (string) $a->id], test: true));
        $this->assertSame('changed', $port);
        $this->assertStringContainsString('nothing saved', $note);
        $this->assertNotSame('cancelled', $a->fresh()->status, 'not cancelled');
        $this->assertSame(1, $a->fresh()->slot_hold);
    }

    public function test_change_reschedules_cancels_and_confirms_the_customers_own_booking(): void
    {
        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);

        [$port, $note] = self::out($this->step('booking_change', ['action' => 'reschedule'], ['booking date' => '2026-12-17', 'booking time' => '2:00 PM']));
        $this->assertSame('changed', $port, (string) $note);
        $this->assertSame('2026-12-17 14:00', $a->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame((int) $this->reyes->id, $a->fresh()->staff_id, 'keeps the staff member when free');
        $this->assertSame('2:00 PM', $this->field('booking time'));

        $this->assertSame('changed', self::out($this->step('booking_change', ['action' => 'confirm'], []))[0]);
        $this->assertSame('confirmed', $a->fresh()->status);

        // Another customer's booking number is not theirs.
        $b = $this->book(['date' => '2026-12-16', 'time' => '2:00 PM', 'psid' => '7002']);
        $this->assertSame('not_found', self::out($this->step('booking_change', ['find' => 'id', 'action' => 'cancel'], ['booking id' => (string) $b->id]))[0]);
        $this->assertNotSame('cancelled', $b->fresh()->status);

        // A taken time.
        $this->book(['date' => '2026-12-18', 'time' => '9:00 AM', 'psid' => '7003']);
        $this->book(['date' => '2026-12-18', 'time' => '9:00 AM', 'psid' => '7004']);
        $this->assertSame('taken', self::out($this->step('booking_change', ['action' => 'reschedule'], ['booking date' => '2026-12-18', 'booking time' => '9:00 AM']))[0]);

        [$port] = self::out($this->step('booking_change', ['action' => 'cancel', 'inputs' => ['reason' => 'Sick']], []));
        $this->assertSame('changed', $port);
        $this->assertSame(['cancelled', 'Cancelled by customer in Messenger – Sick', null], [$a->fresh()->status, $a->fresh()->cancel_reason, $a->fresh()->slot_hold]); // spec 449
        $this->assertSame('cancelled', $this->field('booking status'));

        // No upcoming booking any more.
        $this->assertSame('not_found', self::out($this->step('booking_change', ['action' => 'cancel'], []))[0]);
        $this->assertSame('This customer has no upcoming booking on this page.', $this->field('booking error'));
    }

    public function test_the_editor_gets_the_steps_inputs_outputs_and_exits(): void
    {
        $this->allowIp('likha', '127.0.0.1');
        $ceo = $this->person('likha', 'CEO');
        $graph = ['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []], ['id' => 'n2', 'type' => 'booking_open_times', 'x' => 0, 'y' => 0, 'config' => []]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]];
        $flow = \App\Models\ChatbotFlow::create(['name' => 'Mine', 'graph' => FlowGraph::clean($graph)]);
        $data = $this->actingAs($ceo)->getJson('/chatbot/flows/' . $flow->id . '/graph')->assertOk()->json();
        $steps = $data['booking_steps'];
        $this->assertTrue($steps['on']);
        $this->assertSame(['booking_open_times', 'booking_book', 'booking_change', 'booking_fields'], array_keys($steps['types']));
        $this->assertSame(['date', 'time', 'service', 'staff', 'customer_name', 'phone', 'notes', 'answers'], array_column($steps['types']['booking_book']['inputs'], 'key'));
        $this->assertSame(['id', 'date', 'date_label', 'time', 'service', 'staff', 'status', 'reason'], array_column($steps['types']['booking_change']['outputs'], 'key'));
        $this->assertSame(['changed', 'taken', 'not_found', 'failed'], array_column($steps['types']['booking_change']['ports'], 'port'));
        $this->assertContains('BOOKING TIMES', $data['variables'], 'the outputs are customer fields of the flow');
        $this->assertStringContainsString('n2 (Booking: open times)', collect($data['variable_groups'])->firstWhere('name', 'BOOKING TIMES')['tip']);

        $html = $this->actingAs($ceo)->get('/chatbot/flows/' . $flow->id)->assertOk()->getContent();
        foreach (['data-add="booking_open_times"', 'data-add="booking_book"', 'data-add="booking_change"', 'function bookingForm'] as $s) $this->assertStringContainsString($s, $html);
    }

    public function test_the_steps_need_an_appointments_company(): void
    {
        \App\Support\BusinessType::set('likha', 'orders');
        $this->assertSame('failed', self::out($this->step('booking_open_times', [], self::ASK))[0]);
        $this->assertSame('Bookings are for Appointments companies.', $this->field('booking error'));
    }
}

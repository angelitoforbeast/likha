<?php

namespace Tests\Feature\Bookings444;

use App\Models\AppointmentField;
use App\Services\Bookings\Bookings;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;

/**
 * Spec 444 story 4 (cancel with confirmation: frees the time at once, stops the reminder, the booking and its history
 * stay in the day panel as cancelled) and story 5 (the patient and, for a Messenger booking, the contact: one contact
 * can have two bookings and editing one never changes the other).
 */
class CancelAndContactTest extends Desk444TestCase
{
    public function test_cancel_frees_the_time_stops_the_reminder_and_stays_in_the_day_panel(): void
    {
        $a = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->assertSame('scheduled', $this->a($a->id)->reminder_status);
        $this->assertNotContains('10:00', $this->open('2026-12-17', $this->reyes->id));

        $this->change($a->id, ['action' => 'cancel', 'reason' => 'Patient called', 'version' => $this->version($a->id)])->assertOk()->assertJsonPath('booking.status', 'cancelled');
        $row = $this->a($a->id);
        $this->assertNull($row->slot_hold);
        $this->assertSame('off', $row->reminder_status);
        $this->assertContains('10:00', $this->open('2026-12-17', $this->reyes->id), 'the time is open at once');

        $card = $this->card($a->id, '2026-12-17');
        $this->assertSame(['cancelled', 'Patient called', false, false], [$card['status'], $card['cancel_reason'], $card['can_edit'], $card['can_cancel']]);
        $this->assertSame(['create', 'cancel'], array_column($card['history'], 'action'));
        $this->travelTo(\Carbon\Carbon::parse('2026-12-16 10:01:00', 'Asia/Manila'));
        Artisan::call('bookings:remind');
        $this->assertSame([], $this->sent);
        $this->change($a->id, ['action' => 'cancel', 'version' => $this->version($a->id)])->assertStatus(422);
    }

    public function test_a_messenger_booking_keeps_the_chat_person_as_its_contact(): void
    {
        $graph = FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0],
            ['id' => 'n2', 'type' => 'booking_book', 'x' => 0, 'y' => 0, 'config' => ['inputs' => ['customer_name' => 'Lola Mendoza']]]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]]);
        $cf = new CustomerFields(5001, 7001);
        foreach (['booking date' => self::DAY, 'booking time' => '9:00 AM', 'booking service' => 'Cleaning', 'booking staff' => 'any'] as $k => $v) $cf->set($k, $v);
        $run = new FlowRun(1, $graph, self::PAGE, '5001', [], $cf, null, 'hi', 'Isabel Mendoza', now('Asia/Manila')->format('Y-m-d H:i'), false);
        $run->runId = 'r444';
        Company::as('likha', fn () => app(FlowEngine::class)->run($run, new TestOutbox()));

        $a = \App\Models\Appointment::sole();
        $card = $this->card($a->id);
        $this->assertSame(['Lola Mendoza', 'Isabel Mendoza'], [$card['customer_name'], $card['contact_name']], 'the patient and the chat person');
        $this->assertSame('Isabel Mendoza', AppointmentField::where('appointment_id', $a->id)->where('key', 'contact_name')->value('value'));
        $this->assertSame([], $card['fields'], 'the contact is not a custom field');
    }

    public function test_one_contact_with_two_bookings_editing_one_never_changes_the_other(): void
    {
        $self = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes', 'contact_name' => 'Isabel Mendoza', 'customer_name' => 'Isabel Mendoza']);
        $mom = $this->book(['date' => '2026-12-17', 'time' => '10:00 AM', 'staff' => 'Carlo Lim', 'contact_name' => 'Isabel Mendoza', 'customer_name' => 'Rosa Mendoza',
            'service' => 'Filling', 'fields' => ['preferred_branch' => 'Makati']]);
        $before = [$this->a($mom->id)->toArray(), AppointmentField::where('appointment_id', $mom->id)->orderBy('key')->pluck('value', 'key')->all()];

        $this->change($self->id, ['action' => 'edit', 'version' => $this->version($self->id), 'customer_name' => 'Isabel M.', 'date' => '2026-12-18', 'time' => '14:00'])->assertOk();
        $this->assertSame($before, [$this->a($mom->id)->toArray(), AppointmentField::where('appointment_id', $mom->id)->orderBy('key')->pluck('value', 'key')->all()]);
        $this->assertSame('2026-12-16 10:00', $this->a($mom->id)->reminder_at->format('Y-m-d H:i'), 'her reminder is untouched');
        $this->assertSame('2026-12-17 14:00', $this->a($self->id)->reminder_at->format('Y-m-d H:i'));
        $this->assertSame($mom->id, Company::as('likha', fn () => app(Bookings::class)->nextOf('likha', self::PAGE, '7001'))->id, 'both stay the contact\'s bookings');
    }
}

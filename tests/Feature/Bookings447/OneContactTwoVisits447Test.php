<?php

namespace Tests\Feature\Bookings447;

use App\Models\AppointmentField;
use App\Services\Bookings\BookingSteps;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use App\Support\Company;

require_once __DIR__ . '/Reply447TestCase.php';

/**
 * Spec 447 story 6 (handoff test 5): Ana books for herself and for Lorna from one chat. Editing, rescheduling or
 * reminding one never changes the other's fields, reminder or reply_status; the reply handler acts on the booking its
 * payload names; a typed reply with two bookings waiting asks which one; "Booking: change" never guesses between two
 * upcoming bookings (not_found, "which booking").
 */
class OneContactTwoVisits447Test extends Reply447TestCase
{
    private function snapshot(int $id): array
    {
        $a = $this->a($id);

        return ['row' => [$a->starts_at->format('Y-m-d H:i'), $a->status, $a->reminder_status, $a->reminder_at?->format('Y-m-d H:i'), $a->customer_name, $a->slot_hold],
            'fields' => AppointmentField::query()->where('appointment_id', $id)->orderBy('key')->pluck('value', 'key')->all()];
    }

    public function test_447_handoff_5_one_contact_two_visits_never_changes_the_other(): void
    {
        $self = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'customer_name' => 'Ana Santos', 'contact_name' => 'Ana Santos', 'staff' => 'Sofia Reyes']);
        $lorna = $this->book(['date' => '2026-12-17', 'time' => '3:00 PM', 'customer_name' => 'Lorna Santos', 'contact_name' => 'Ana Santos', 'staff' => 'Sofia Reyes',
            'service' => 'Filling', 'fields' => ['preferred_branch' => 'Makati']]);
        $this->at('2026-12-16 15:00:30');
        $this->remind();
        $this->assertSame(['7001', '7001'], array_column($this->sent, 'psid'), 'both reminded, each once, in the one chat');
        $this->assertStringContainsString('Ana Santos', $this->sent[0]['text']);
        $this->assertStringContainsString('Lorna Santos', $this->sent[1]['text']);
        $this->assertSame(['Ana Santos', 'Ana Santos'], [$this->card($self->id, '2026-12-17')['reminder']['recipient'], $this->card($lorna->id, '2026-12-17')['reminder']['recipient']]);

        // Lorna's reply: by her booking ID only.
        $before = $this->snapshot($self->id);
        $this->assertTrue($this->tap('BKR:' . $lorna->id . ':yes'));
        $this->assertSame('reconfirmed', $this->field($lorna->id, 'reply_status'));
        $this->assertSame($before, $this->snapshot($self->id));

        // Ana's reschedule: her booking moves; Lorna's stays as it was.
        $before = $this->snapshot($lorna->id);
        $this->tap('BKR:' . $self->id . ':resched');
        $this->tap('BKR:' . $self->id . ':move:202612180900');
        $this->assertSame('2026-12-18 09:00', $this->a($self->id)->starts_at->format('Y-m-d H:i'));
        $this->assertSame($before, $this->snapshot($lorna->id));

        // The desk edits Lorna's name, fields and reminder: Ana's booking stays as it was.
        $before = $this->snapshot($self->id);
        $this->change($lorna->id, ['action' => 'edit', 'version' => $this->version($lorna->id), 'customer_name' => 'Lorna S. Santos', 'fields' => ['preferred_branch' => 'Pasig']])->assertOk();
        $this->assertSame($before, $this->snapshot($self->id));
        $this->assertSame('Pasig', $this->field($lorna->id, 'preferred_branch'));
        $this->assertSame('Ana Santos', $this->field($lorna->id, 'contact_name'), 'the contact stays the chat person');

        // Both cards open the one chat.
        $this->assertSame('/chatbot/inbox?page_id=5001&psid=7001', $this->card($lorna->id, '2026-12-17')['conversation_url']);
        $this->assertSame('/chatbot/inbox?page_id=5001&psid=7001', $this->card($self->id, '2026-12-18')['conversation_url']);
    }

    public function test_447_6_a_typed_reply_with_two_bookings_waiting_asks_which_booking_and_changes_none(): void
    {
        $self = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'customer_name' => 'Ana Santos', 'contact_name' => 'Ana Santos']);
        $lorna = $this->book(['date' => '2026-12-17', 'time' => '3:00 PM', 'customer_name' => 'Lorna Santos', 'contact_name' => 'Ana Santos']);
        $this->at('2026-12-16 15:00:30');
        $this->remind();
        $this->assertTrue($this->say('yes po'));
        $this->assertSame(['awaiting_reply', 'awaiting_reply'], [$this->field($self->id, 'reply_status'), $this->field($lorna->id, 'reply_status')]);
        $this->assertStringContainsString('Para po saan', $this->last()['text']);
        $this->assertSame(['BKR:' . $self->id . ':yes', 'BKR:' . $lorna->id . ':yes'], array_column($this->lastQuick(), 'payload'));
        $this->assertSame(['Ana Dec 17 2:00PM', 'Lorna Dec 17 3:00PM'], array_column($this->lastQuick(), 'title'));
    }

    /** "Booking: change" (next booking, cancel) run for customer 7001. */
    private function changeStep(string $action = 'cancel', ?string $tap = null): array
    {
        $graph = FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0],
            ['id' => 'n2', 'type' => 'booking_change', 'x' => 0, 'y' => 0, 'config' => BookingSteps::clean('booking_change', ['find' => 'next', 'action' => $action])]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]]);
        $run = new FlowRun(1, $graph, self::PAGE, '5001', [], new CustomerFields(5001, 7001), null, 'cancel po', 'Ana Santos', now('Asia/Manila')->format('Y-m-d H:i'));
        $run->tap = $tap;
        Company::as('likha', fn () => app(FlowEngine::class)->run($run, new TestOutbox()));
        foreach ($run->path as $p) if ($p['node'] === 'n2') return [$p['port'], (string) (new CustomerFields(5001, 7001))->get('booking error')];

        return [null, $run->stopped];
    }

    public function test_447_6_booking_change_does_not_guess_between_two_upcoming_bookings(): void
    {
        $self = $this->book(['date' => '2026-12-17', 'time' => '2:00 PM', 'customer_name' => 'Ana Santos', 'contact_name' => 'Ana Santos']);
        $lorna = $this->book(['date' => '2026-12-18', 'time' => '3:00 PM', 'customer_name' => 'Lorna Santos', 'contact_name' => 'Ana Santos']);
        [$port, $why] = $this->changeStep();
        $this->assertSame('not_found', $port);
        $this->assertStringStartsWith('This customer has 2 upcoming bookings on this page; which booking?', $why);
        $this->assertStringContainsString('#' . $self->id . ' ', $why);
        $this->assertStringContainsString('#' . $lorna->id . ' ', $why);
        $this->assertSame(['pending', 'pending'], [$this->a($self->id)->status, $this->a($lorna->id)->status], 'neither changed');

        // A tap that names one of them (a reminder's payload) picks that one.
        [$port] = $this->changeStep('cancel', 'BKR:' . $lorna->id . ':cancel');
        $this->assertSame('changed', $port);
        $this->assertSame(['pending', 'cancelled'], [$this->a($self->id)->status, $this->a($lorna->id)->status]);

        // One upcoming booking left: it is the next one, as before.
        [$port] = $this->changeStep();
        $this->assertSame('changed', $port);
        $this->assertSame('cancelled', $this->a($self->id)->status);
    }
}

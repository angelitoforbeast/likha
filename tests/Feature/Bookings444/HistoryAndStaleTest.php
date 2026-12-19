<?php

namespace Tests\Feature\Bookings444;

use App\Models\AppointmentHistory;

/**
 * Spec 444 story 9 (every change is recorded: who, when in Manila, what changed; shown in the card's History) and story
 * 10 (an edit, status or cancel from a form older than the booking's last change is refused).
 */
class HistoryAndStaleTest extends Desk444TestCase
{
    public function test_every_change_is_in_the_history_with_who_when_and_what(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-15 10:20:00', 'Asia/Manila'));
        $this->change($a->id, ['action' => 'confirm', 'version' => $this->version($a->id)])->assertOk();
        $this->change($a->id, ['action' => 'edit', 'version' => $this->version($a->id), 'customer_name' => 'Isabel M.', 'time' => '11:00', 'date' => self::DAY])->assertOk();
        $this->change($a->id, ['action' => 'status', 'status' => 'arrived', 'version' => $this->version($a->id)])->assertOk();
        $this->change($a->id, ['action' => 'cancel', 'reason' => 'Left early', 'version' => $this->version($a->id)])->assertOk();

        $h = $this->card($a->id)['history'];
        $this->assertSame(['create', 'status', 'edit', 'status', 'cancel'], array_column($h, 'action'));
        $this->assertSame(['Messenger', $this->ceo->name, $this->ceo->name, $this->ceo->name, $this->ceo->name], array_column($h, 'by'));
        $this->assertSame('Dec 15, 2026 · 10:00 AM', $h[0]['at'], 'Manila time');
        $this->assertSame('Dec 15, 2026 · 10:20 AM', $h[1]['at']);
        $this->assertSame([['field' => 'status', 'label' => 'Status', 'from' => 'Pending confirmation', 'to' => 'Confirmed']], $h[1]['changes']);
        $edit = collect($h[2]['changes'])->keyBy('field');
        $this->assertSame(['Isabel Mendoza', 'Isabel M.'], [$edit['customer_name']['from'], $edit['customer_name']['to']]);
        $this->assertSame(['Dec 16, 2026 · 10:00 AM', 'Dec 16, 2026 · 11:00 AM'], [$edit['starts_at']['from'], $edit['starts_at']['to']]);
        $this->assertSame(['Arrived', 'Cancelled'], [$h[4]['changes'][0]['from'], $h[4]['changes'][0]['to']]);
        $this->assertSame('Left early', collect($h[4]['changes'])->firstWhere('field', 'cancel_reason')['to']);

        $desk = $this->create(['staff' => $this->lim->id, 'time' => '09:00'])->json('booking.id');
        $row = AppointmentHistory::where('appointment_id', $desk)->sole();
        $this->assertSame([$this->ceo->id, $this->ceo->name, 'create'], [$row->by_user_id, $row->by_label, $row->action]);
        $this->assertSame('walk_in', $row->changes['source']);
    }

    public function test_a_stale_form_is_refused(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $old = $this->card($a->id)['version'];
        $this->change($a->id, ['action' => 'confirm', 'version' => $old])->assertOk(); // another person, a moment ago
        $stale = 'This booking changed. Reload to see the latest.';

        $this->change($a->id, ['action' => 'edit', 'version' => $old, 'customer_name' => 'X'])->assertStatus(409)->assertJsonPath('error', 'stale')->assertJsonPath('message', $stale);
        $this->change($a->id, ['action' => 'status', 'status' => 'arrived', 'version' => $old])->assertStatus(409)->assertJsonPath('message', $stale);
        $this->change($a->id, ['action' => 'cancel', 'version' => $old])->assertStatus(409)->assertJsonPath('message', $stale);
        $this->assertSame(['confirmed', 'Isabel Mendoza'], [$this->a($a->id)->status, $this->a($a->id)->customer_name], 'nothing saved');

        $fresh = $this->card($a->id)['version'];
        $this->assertGreaterThan($old, $fresh);
        $this->change($a->id, ['action' => 'edit', 'version' => $fresh, 'customer_name' => 'X'])->assertOk();
        $this->change($a->id, ['action' => 'edit', 'version' => 'abc', 'customer_name' => 'Y'])->assertStatus(422);
        // The bot's calls, which send no version, are not refused.
        $this->change($a->id, ['action' => 'status', 'status' => 'arrived'])->assertOk();
    }
}

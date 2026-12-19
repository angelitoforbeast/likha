<?php

namespace Tests\Feature\Bookings447;

use App\Models\Appointment;
use App\Models\AppointmentField;

require_once __DIR__ . '/Reply447TestCase.php';

/** Amendment 447-1: what spec 446 reads from 447 (skipped + reason, reminder_sent_at, one reply_status row). */
class Amendment4471Test extends Reply447TestCase
{
    public function test_447_1_a_a_skipped_reminder_stores_exactly_skipped_with_the_reason(): void
    {
        $a = $this->messenger('2026-12-15', '1:00 PM');
        $this->change($a->id, ['action' => 'reminder', 'reminder_preset' => '4h'])->assertOk();
        $row = Appointment::query()->whereKey($a->id)->first(['reminder_status', 'reminder_error', 'reminder_sent_at']);
        $this->assertSame('skipped', $row->getRawOriginal('reminder_status'));
        $this->assertSame('Time already passed', $row->reminder_error);
        $this->assertNull($row->reminder_sent_at);
    }

    public function test_447_1_b_c_a_sent_reminder_keeps_its_sent_time_and_one_reply_status_row(): void
    {
        $a = $this->messenger('2026-12-17', '2:00 PM');
        $rows = fn () => AppointmentField::query()->where('appointment_id', $a->id)->where('key', 'reply_status')->pluck('value')->all();
        $this->at('2026-12-16 14:00');
        $this->remind();
        $this->assertSame('2026-12-16 14:00:00', Appointment::find($a->id)->reminder_sent_at->format('Y-m-d H:i:s'));
        $this->assertSame(['awaiting_reply'], $rows());

        $this->at('2026-12-16 15:10');
        $this->assertTrue($this->tap('BKR:' . $a->id . ':resched'));
        $this->assertSame(['reschedule_requested'], $rows());
        $this->assertTrue($this->tap('BKR:' . $a->id . ':yes'));
        $this->assertSame(['reconfirmed'], $rows());
        $this->assertSame('2026-12-16 14:00:00', Appointment::find($a->id)->reminder_sent_at->format('Y-m-d H:i:s'), 'a reply never clears the sent time');
    }
}

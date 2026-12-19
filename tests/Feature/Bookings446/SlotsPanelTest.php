<?php

namespace Tests\Feature\Bookings446;

use App\Support\Company;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 6: the Available slots panel: staff and service picked, the open times of the day split Morning /
 * Afternoon from OpenTimes (the one checker), a time fills + Add booking, and a full or closed day names the next date
 * with an open time within 31 days.
 */
class SlotsPanelTest extends Views446TestCase
{
    private function slots(array $q): array
    {
        return $this->read('slots', $q + ['date' => self::DAY, 'service' => $this->cleaning->id])->assertOk()->json();
    }

    public function test_the_times_are_the_one_checkers_split_morning_and_afternoon(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00'])->assertCreated();
        $s = $this->slots(['staff' => $this->reyes->id]);
        $all = array_merge(array_column($s['morning'], 'value'), array_column($s['afternoon'], 'value'));
        $this->assertSame($this->open(self::DAY, $this->reyes->id, 'Cleaning', true), $all, 'exactly the desk open times of OpenTimes');
        $this->assertSame(['09:00', '09:15', '10:45', '11:00', '11:15'], array_column($s['morning'], 'value'), 'around the 10:00-10:45 booking');
        $this->assertSame('13:00', $s['afternoon'][0]['value']);
        $this->assertNotContains('15:00', $all, 'the block');
        $this->assertTrue(collect($s['morning'])->every(fn ($t) => $t['value'] < '12:00'));
        $this->assertTrue(collect($s['afternoon'])->every(fn ($t) => $t['value'] >= '12:00'));
        $this->assertSame(['9:00 AM', $this->reyes->id], [$s['morning'][0]['time'], $s['morning'][0]['staff_id']]);
        $this->assertSame([self::DAY, 'Cleaning', 45, null], [$s['date'], $s['service'], $s['duration_min'], $s['next']]);
        $this->assertSame(count($all) . ' open times on Wed, Dec 16', $s['message']);

        // Any staff member: the union, each with the staff member a booking of that time gets.
        $any = $this->slots([]);
        $this->assertContains('10:00', array_column($any['morning'], 'value'), 'Dr. Lim is free at 10:00');
        $this->assertSame($this->lim->id, collect($any['morning'])->firstWhere('value', '10:00')['staff_id']);
    }

    public function test_a_closed_day_names_the_next_open_date(): void
    {
        $this->settings(['closed_dates' => [self::DAY, '2026-12-17']]);
        $s = $this->slots(['staff' => $this->reyes->id]);
        $this->assertSame([[], []], [$s['morning'], $s['afternoon']]);
        $this->assertSame('2026-12-18', $s['next']['date']);
        $this->assertSame('09:00', $s['next']['morning'][0]['value']);
        $this->assertSame('Closed on Wed, Dec 16. Next open date: Fri, Dec 18 (' . $s['next']['count'] . ' open times).', $s['message']);
    }

    public function test_a_full_day_names_the_next_open_date_and_none_in_31_days_says_so(): void
    {
        // Dr. Sofia works only 9:00-9:45 on Wednesday and that is booked: the day is full; Thursday is open.
        Company::as('likha', fn () => app(\App\Services\Bookings\BookingSetup::class)->saveHours('likha', $this->reyes, ['dates' => [['date' => self::DAY, 'ranges' => [['start' => '09:00', 'end' => '09:45']]]]], false));
        $this->book(['date' => self::DAY, 'time' => '9:00 AM', 'staff' => 'Sofia Reyes']);
        $s = $this->slots(['staff' => $this->reyes->id]);
        $this->assertSame('2026-12-17', $s['next']['date']);
        $this->assertStringStartsWith('No open times on Wed, Dec 16. Next open date: Thu, Dec 17', $s['message']);

        // No working hours at all: nothing within 31 days.
        Company::as('likha', fn () => app(\App\Services\Bookings\BookingSetup::class)->saveHours('likha', $this->lim, ['weekly' => []], false));
        $none = $this->slots(['staff' => $this->lim->id]);
        $this->assertNull($none['next']);
        $this->assertSame('No open times on Wed, Dec 16. No open time in the next 31 days.', $none['message']);
    }

    public function test_a_wrong_service_or_staff_member_is_refused(): void
    {
        $this->read('slots', ['date' => self::DAY, 'service' => 999999])->assertStatus(422);
        $this->read('slots', ['date' => self::DAY, 'service' => $this->cleaning->id, 'staff' => 999999])->assertStatus(422);
        $this->read('slots', ['date' => 'soon', 'service' => $this->cleaning->id])->assertStatus(422);
    }

    public function test_a_time_fills_add_booking(): void
    {
        $html = $this->screen();
        foreach (['bkv-s-staff', 'bkv-s-service', 'bkv-s-date', 'bkv-s-morning', 'bkv-s-afternoon', 'bkv-s-msg'] as $id) $this->assertStringContainsString('id="' . $id . '"', $html);
        $this->assertStringContainsString("'/bookings/data/slots?'", $html);
        $this->assertStringContainsString('prefillAdd(', $html);
        $this->assertStringContainsString("f.elements.service.value = String(want.service)", $html);
        $this->assertStringContainsString("f.elements.time.value = want.time", $html);
        $this->assertStringContainsString('Morning', $html);
        $this->assertStringContainsString('Afternoon', $html);
    }
}

<?php

namespace Tests\Feature\Bookings412;

use App\Services\Bookings\BookingSettings;
use App\Services\Bookings\BookingSetup;
use App\Services\Bookings\OpenTimes;
use App\Support\Company;

/**
 * Spec 412 "Open times": the day's ranges minus day-offs, date overrides, existing bookings, past and minimum-notice
 * times, stepped by the slot step, within the horizon; a service that does not fit at the end of a range; the union
 * without a staff member (the first free one by sort).
 */
class OpenTimesTest extends BookingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
    }

    /** @return list<string> "9:00 AM" labels, with "@Name" when $who */
    private function open(string $date, string $service = 'Cleaning', ?string $staff = null, bool $who = false): array
    {
        return Company::as('likha', function () use ($date, $service, $staff, $who) {
            $svc = $service === 'Cleaning' ? $this->cleaning : $this->filling;
            $st = $staff === null ? null : ($staff === 'Reyes' ? $this->reyes : $this->lim);
            $names = [$this->reyes->id => 'Reyes', $this->lim->id => 'Lim'];

            return array_map(fn ($o) => OpenTimes::label($o['at']) . ($who ? '@' . $names[$o['staff_id']] : ''), app(OpenTimes::class)->times('likha', self::PAGE, $date, $svc, $st));
        });
    }

    private function hours(string $who, array $in): void
    {
        Company::as('likha', fn () => app(BookingSetup::class)->saveHours('likha', $who === 'Reyes' ? $this->reyes : $this->lim, $in, true));
    }

    public function test_split_ranges_stepped_by_the_slot_step_and_a_service_that_does_not_fit_at_the_end_of_a_range(): void
    {
        $times = $this->open('2026-12-16', 'Cleaning', 'Reyes'); // Wednesday
        $this->assertSame('9:00 AM', $times[0]);
        $this->assertContains('11:15 AM', $times, '11:15 + 45 min ends at 12:00: fits');
        $this->assertNotContains('11:30 AM', $times, '11:30 + 45 min passes 12:00: does not fit');
        $this->assertNotContains('12:00 PM', $times, 'the lunch gap');
        $this->assertContains('1:00 PM', $times);
        $this->assertSame('4:15 PM', end($times));
        $this->assertCount(10 + 14, $times, '9:00-11:15 and 1:00-4:15, every 15 minutes');

        Company::as('likha', fn () => app(BookingSettings::class)->save(self::PAGE, ['slot_step' => 30], null));
        $this->assertSame(['9:00 AM', '9:30 AM', '10:00 AM', '10:30 AM', '11:00 AM', '1:00 PM', '1:30 PM', '2:00 PM', '2:30 PM', '3:00 PM', '3:30 PM', '4:00 PM'],
            $this->open('2026-12-16', 'Cleaning', 'Reyes'));
    }

    public function test_a_day_off_and_other_hours_on_a_date_replace_the_weekday_hours(): void
    {
        $this->hours('Reyes', ['dates' => [['date' => '2026-12-17', 'off' => true, 'note' => 'Seminar']]]);
        $this->assertSame([], $this->open('2026-12-17', 'Cleaning', 'Reyes'));
        $this->assertNotSame([], $this->open('2026-12-17', 'Cleaning', 'Lim'), 'only her day');

        $this->hours('Reyes', ['dates' => [['date' => '2026-12-18', 'ranges' => [['start' => '14:00', 'end' => '15:30']]]]]);
        $this->assertSame(['2:00 PM', '2:15 PM', '2:30 PM', '2:45 PM'], $this->open('2026-12-18', 'Cleaning', 'Reyes'));

        // A Saturday is off by the week; a date row opens it.
        $this->assertSame([], $this->open('2026-12-19', 'Filling', 'Reyes'));
        $this->hours('Reyes', ['dates' => [['date' => '2026-12-19', 'ranges' => [['start' => '10:00', 'end' => '11:00']]]]]);
        $this->assertSame(['10:00 AM', '10:15 AM', '10:30 AM'], $this->open('2026-12-19', 'Filling', 'Reyes'));

        // Back to the weekly hours: the date with neither off nor ranges.
        $this->hours('Reyes', ['dates' => [['date' => '2026-12-18', 'ranges' => []]]]);
        $this->assertSame('9:00 AM', $this->open('2026-12-18', 'Cleaning', 'Reyes')[0]);
    }

    public function test_bookings_that_overlap_are_taken_out_and_a_cancelled_one_frees_its_time(): void
    {
        $a = $this->book(['date' => '2026-12-16', 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']); // 10:00-10:45
        $times = $this->open('2026-12-16', 'Cleaning', 'Reyes');
        foreach (['9:30 AM', '9:45 AM', '10:00 AM', '10:15 AM', '10:30 AM'] as $t) $this->assertNotContains($t, $times, $t . ' overlaps 10:00-10:45');
        $this->assertContains('9:15 AM', $times, '9:15-10:00 ends as the booking starts');
        $this->assertContains('10:45 AM', $times);

        Company::as('likha', fn () => app(\App\Services\Bookings\Bookings::class)->setStatus($a, 'cancel', 'Sick'));
        $this->assertContains('10:00 AM', $this->open('2026-12-16', 'Cleaning', 'Reyes'), 'cancelled: the time is free again');
    }

    public function test_past_and_minimum_notice_times_are_left_out_and_dates_past_the_horizon_have_none(): void
    {
        // Now is 10:00 on Tuesday Dec 15; two hours' notice: the first time is 1:00 PM (12:00 is lunch).
        $this->assertSame('1:00 PM', $this->open('2026-12-15', 'Cleaning', 'Reyes')[0]);
        Company::as('likha', fn () => app(BookingSettings::class)->save(self::PAGE, ['min_notice_min' => 0], null));
        $this->assertSame('10:00 AM', $this->open('2026-12-15', 'Cleaning', 'Reyes')[0]);
        $this->assertSame([], $this->open('2026-12-14', 'Cleaning', 'Reyes'), 'yesterday');
        $this->assertNotSame([], $this->open('2027-01-14', 'Cleaning', 'Reyes'), 'day 30 (Thursday)');
        $this->assertSame([], $this->open('2027-01-15', 'Cleaning', 'Reyes'), 'day 31: past the horizon');
    }

    public function test_without_a_staff_member_the_union_goes_to_the_first_free_staff_member_by_sort(): void
    {
        $this->book(['date' => '2026-12-16', 'time' => '9:00 AM', 'staff' => 'Sofia Reyes']);
        $this->hours('Lim', ['dates' => [['date' => '2026-12-16', 'ranges' => [['start' => '09:00', 'end' => '10:00']]]]]);
        $times = $this->open('2026-12-16', 'Cleaning', null, true);
        $this->assertSame('9:00 AM@Lim', $times[0], 'Reyes is booked at 9:00: Lim gets it');
        $this->assertContains('9:15 AM@Lim', $times);
        $this->assertContains('9:45 AM@Reyes', $times, 'Reyes first by sort once she is free');
        $this->assertNotContains('9:30 AM@Lim', $times, '9:30 + 45 min passes Lim\'s 10:00');

        // A staff member who does not do the service is never offered.
        Company::as('likha', fn () => app(BookingSetup::class)->saveStaff('likha', self::PAGE, [
            ['id' => $this->reyes->id, 'name' => 'Sofia Reyes', 'title' => 'Dr.', 'services' => [$this->filling->id]],
            ['id' => $this->lim->id, 'name' => 'Carlo Lim', 'title' => 'Dr.'],
        ], null));
        $this->assertSame([], array_filter($this->open('2026-12-17', 'Cleaning', null, true), fn ($t) => str_ends_with($t, '@Reyes')));
    }

    public function test_the_customer_words_for_a_date_and_a_time_in_manila(): void
    {
        $this->assertSame('2026-12-18', OpenTimes::day('2026-12-18')->toDateString());
        $this->assertSame('2026-12-18', OpenTimes::day('Dec 18')->toDateString());
        $this->assertSame('2026-12-18', OpenTimes::day('December 18, 2026')->toDateString());
        $this->assertSame('2026-12-16', OpenTimes::day('tomorrow')->toDateString());
        $this->assertSame('2027-01-05', OpenTimes::day('Jan 5')->toDateString(), 'a date that passed this year is next year');
        $this->assertNull(OpenTimes::day('sometime soon'));
        $d = OpenTimes::day('2026-12-18');
        $this->assertSame('09:00', OpenTimes::time($d, '9:00 AM')->format('H:i'));
        $this->assertSame('13:30', OpenTimes::time($d, '1:30 pm')->format('H:i'));
        $this->assertSame('09:00', OpenTimes::time($d, '9am')->format('H:i'));
        $this->assertSame('14:15', OpenTimes::time($d, '14:15')->format('H:i'));
        $this->assertNull(OpenTimes::time($d, '25:00'));
    }
}

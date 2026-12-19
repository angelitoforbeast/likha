<?php

namespace Tests\Feature\Bookings446;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 3: the Day view: one column per staff member, rows every 15 minutes over the page's hours, bookings and
 * blocks placed by time and duration with their status, cancelled ones behind a toggle (off by default), a click opens
 * the 444 booking card with its actions, and the counts of bookings and blocks apart.
 */
class DayViewTest extends Views446TestCase
{
    private function schedule(string $date = self::DAY): array
    {
        return $this->read('schedule', ['date' => $date])->assertOk()->json();
    }

    public function test_one_column_per_staff_member_and_rows_every_15_minutes_over_the_hours(): void
    {
        $s = $this->schedule();
        $this->assertSame('Wednesday, Dec 16', $s['heading']);
        $this->assertSame(['Dr. Sofia Reyes', 'Dr. Carlo Lim'], array_column($s['columns'], 'label'));
        $this->assertSame([$this->reyes->id, $this->lim->id], array_column($s['columns'], 'id'));
        $this->assertSame([['09:00', '12:00'], ['13:00', '17:00']], $s['columns'][0]['hours']);
        $this->assertSame(['09:00', '17:00', 15], [$s['start'], $s['end'], $s['step']]);
        $this->assertCount(32, $s['rows']);
        $this->assertSame(['09:00', '09:15', '09:30'], array_slice($s['rows'], 0, 3));
        $this->assertSame('16:45', end($s['rows']));

        // A staff member off that day keeps a column, with no hours; a day nobody works still has a grid.
        \App\Support\Company::as('likha', fn () => app(\App\Services\Bookings\BookingSetup::class)->saveHours('likha', $this->lim, ['dates' => [['date' => self::DAY, 'off' => true]]], false));
        $off = $this->schedule();
        $this->assertSame([[], true], [$off['columns'][1]['hours'], $off['columns'][1]['off']]);
        $sunday = $this->schedule('2026-12-20');
        $this->assertSame(['09:00', '17:00'], [$sunday['start'], $sunday['end']]);
        $this->read('schedule', ['date' => 'not a date'])->assertStatus(422);
    }

    public function test_bookings_and_blocks_are_placed_by_time_and_duration_with_their_status(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $walk = $this->create(['staff' => $this->lim->id, 'time' => '14:00', 'duration_min' => 90, 'customer_name' => 'Walk-in Paolo'])->assertCreated()->json('booking.id');
        $block = $this->block(['staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00', 'reason' => 'Meeting'])->assertCreated()->json('booking.id');
        $this->change($walk, ['action' => 'status', 'status' => 'arrived'])->assertOk();
        // An early booking outside the hours (a clash) widens the grid to its hour.
        $early = $this->book(['date' => self::DAY, 'time' => '9:00 AM', 'psid' => '7009', 'customer_name' => 'Early Bird', 'staff' => 'Carlo Lim']);
        $this->set($early->id, ['starts_at' => self::DAY . ' 08:15:00', 'ends_at' => self::DAY . ' 09:00:00', 'clash' => true]);

        $s = $this->schedule();
        $this->assertSame('08:00', $s['start']);
        $this->assertSame([$this->reyes->id, 600, 645], [$s['place'][$a->id]['col'], $s['place'][$a->id]['from'], $s['place'][$a->id]['to']]);
        $this->assertSame([$this->lim->id, 840, 930], [$s['place'][$walk]['col'], $s['place'][$walk]['from'], $s['place'][$walk]['to']]);
        $this->assertSame([$this->reyes->id, 900, 960], [$s['place'][$block]['col'], $s['place'][$block]['from'], $s['place'][$block]['to']]);
        $cards = collect($s['cards'])->keyBy('id');
        $this->assertSame(['booking', 'pending'], [$cards[$a->id]['kind'], $cards[$a->id]['status']]);
        $this->assertSame(['booking', 'arrived'], [$cards[$walk]['kind'], $cards[$walk]['status']]);
        $this->assertSame(['block', 'blocked', 'Meeting'], [$cards[$block]['kind'], $cards[$block]['status'], $cards[$block]['notes']]);
        // The card is 444's (the same keys as the day panel), so a click opens it with its actions.
        $this->assertSame(array_keys($this->card($a->id)), array_keys($cards[$a->id]));
        $this->assertNotEmpty($cards[$a->id]['statuses']);

        $html = $this->screen();
        $this->assertStringContainsString("'bkv-ev bkv-st-' + b.status", $html);
        $this->assertStringContainsString('bkDesk.card(b)', $html);
        $this->assertStringContainsString('bkDesk.blockCard(b)', $html);
        $this->assertStringContainsString('id="bkv-card"', $html);
    }

    public function test_a_whole_day_block_does_not_stretch_the_grid(): void
    {
        $block = $this->block(['staff' => $this->lim->id, 'whole_day' => true, 'reason' => 'Leave'])->assertCreated()->json('booking.id');
        $s = $this->schedule();
        $this->assertSame(['09:00', '17:00'], [$s['start'], $s['end']]);
        $this->assertSame([$this->lim->id, 540, 1020], [$s['place'][$block]['col'], $s['place'][$block]['from'], $s['place'][$block]['to']], 'shown over the grid');
    }

    public function test_cancelled_ones_are_behind_a_toggle_and_the_counts_are_apart(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $b = $this->book(['date' => self::DAY, 'time' => '11:00 AM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'staff' => 'Sofia Reyes']);
        $this->change($b->id, ['action' => 'cancel', 'reason' => 'Sick'])->assertOk();
        $this->block(['staff' => $this->lim->id, 'start' => '13:00', 'end' => '14:00'])->assertCreated();
        $gone = $this->block(['staff' => $this->lim->id, 'start' => '15:00', 'end' => '16:00'])->assertCreated()->json('booking.id');
        $this->change($gone, ['action' => 'unblock'])->assertOk();

        $s = $this->schedule();
        $this->assertSame(['bookings' => 1, 'blocks' => 1, 'cancelled' => 1], $s['counts']);
        $this->assertSame('1 booking · 1 block', $s['summary']);
        $this->assertContains($b->id, self::ids($s['cards']), 'the cancelled one comes, the page hides it until the toggle');
        $this->assertNotContains($gone, self::ids($s['cards']), 'an unblocked time is gone');

        $html = $this->screen();
        $this->assertMatchesRegularExpression('/<input type="checkbox" id="bkv-show-cancelled"(?![^>]*checked)[^>]*>/', $html);
        $this->assertStringContainsString("b.status === 'cancelled' && !showCancelled", $html);
        $this->assertStringContainsString('id="bkv-day-counts"', $html);
    }
}

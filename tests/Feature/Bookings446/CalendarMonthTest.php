<?php

namespace Tests\Feature\Bookings446;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 2: the month calendar: month switch, Today and arrow keys; the booking count of each day; the Service
 * filter with its color legend; each day's first entry and "+N more"; blocks visible whatever the filter; a click on a
 * day opens its schedule (on a phone the screen switches to it).
 */
class CalendarMonthTest extends Views446TestCase
{
    private function month(array $q = []): array
    {
        return $this->read('calendar', $q + ['month' => '2026-12'])->assertOk()->json();
    }

    public function test_each_day_has_its_count_and_its_first_entry_and_more(): void
    {
        $this->book(['date' => self::DAY, 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Makati']]);
        $first = $this->book(['date' => self::DAY, 'time' => '9:00 AM', 'customer_name' => 'Isabel Mendoza']);
        $this->book(['date' => self::DAY, 'time' => '3:00 PM', 'psid' => '7003', 'customer_name' => 'Ana Cruz']);
        $this->book(['date' => '2026-12-17', 'time' => '10:00 AM', 'psid' => '7004', 'customer_name' => 'Lito Ramos']);

        $m = $this->month();
        $this->assertSame([self::DAY => 3, '2026-12-17' => 1], array_column($m['days'], 'count', 'date'));
        $this->assertSame(['date' => self::DAY, 'id' => $first->id, 'time' => '9:00 AM', 'name' => 'Isabel Mendoza', 'service' => 'Cleaning', 'color' => 'green', 'count' => 3, 'more' => 2],
            $m['firsts'][0]);
        $this->assertSame(['2026-12-17', 'Lito Ramos', 0], [$m['firsts'][1]['date'], $m['firsts'][1]['name'], $m['firsts'][1]['more']]);
        // The bot's day entries keep their shape (two chips and more).
        $this->assertSame(['date', 'count', 'chips', 'more', 'clashes'], array_keys($m['days'][0]));

        // The page draws the count, the first entry and "+N more" (text only), hiding the old chips.
        $html = $this->screen();
        $this->assertStringContainsString("'bkv-count'", $html);
        $this->assertStringContainsString("'bkv-first'", $html);
        $this->assertStringContainsString("'+' + f.more + ' more'", $html);
        $this->assertStringContainsString('.bkv-on .bk-cell .bk-chip', $html);
    }

    public function test_the_service_filter_narrows_the_entries_and_blocks_stay(): void
    {
        $this->book(['date' => self::DAY, 'time' => '9:00 AM']);
        $marco = $this->book(['date' => self::DAY, 'time' => '1:00 PM', 'psid' => '7002', 'customer_name' => 'Marco Diaz', 'service' => 'Filling', 'fields' => ['preferred_branch' => 'Makati']]);
        $this->block(['staff' => $this->lim->id, 'start' => '12:00', 'end' => '13:00', 'reason' => 'Lunch'])->assertCreated();
        $this->block(['staff' => $this->reyes->id, 'date' => '2026-12-18', 'whole_day' => true, 'reason' => 'Leave'])->assertCreated();

        $all = $this->month();
        $this->assertSame([self::DAY => 1, '2026-12-18' => 1], array_column($all['blocks'], 'count', 'date'));
        $only = $this->month(['service' => $this->filling->id]);
        $this->assertSame(1, $only['total']);
        $this->assertSame([[self::DAY, 'Marco Diaz', $marco->id, 'blue', 0]], array_map(fn ($f) => [$f['date'], $f['name'], $f['id'], $f['color'], $f['more']], $only['firsts']));
        $this->assertSame($all['blocks'], $only['blocks'], 'blocks are shown whatever the service filter');
        $this->assertSame(['Lunch'], $only['blocks'][0]['reasons']);
        // The legend's colors come with the services; the page draws the blocks marker.
        $this->assertSame(['Cleaning' => 'green', 'Filling' => 'blue'], array_column($only['services'], 'color', 'name'));
        $html = $this->screen();
        $this->assertStringContainsString('id="bk-legend"', $html);
        $this->assertStringContainsString('id="bk-service"', $html);
        $this->assertStringContainsString("'bkv-blocks'", $html);
    }

    public function test_month_switch_today_and_arrow_keys(): void
    {
        $html = $this->screen();
        foreach (['id="bk-prev"', 'id="bk-next"', 'id="bk-today"'] as $id) $this->assertStringContainsString($id, $html);
        // Arrow keys move the selected day (a week up/down), Page Up/Down the month, Home today; never while typing.
        foreach (["'ArrowLeft'", "'ArrowRight'", "'ArrowUp'", "'ArrowDown'", "'PageUp'", "'PageDown'", "'Home'"] as $key) $this->assertStringContainsString($key, $html);
        $this->assertStringContainsString("isTyping(e.target)", $html);
        // Another month answers its own days.
        $jan = $this->month(['month' => '2027-01']);
        $this->assertSame('January 2027', $jan['label']);
    }

    public function test_a_click_on_a_day_opens_its_schedule_and_on_a_phone_switches_to_it(): void
    {
        $html = $this->screen();
        $this->assertStringContainsString("matchMedia('(max-width: 900px)')", $html);
        $this->assertStringContainsString("classList.add('bkv-m-day')", $html);
        $this->assertStringContainsString('.bkv-m-day .bk-cal', $html);
        $this->assertStringContainsString('id="bkv-back"', $html);
        $this->assertStringContainsString('Back to month', $html);
    }
}

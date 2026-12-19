<?php

namespace Tests\Feature\Bookings446;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 7: Calendar, Day, List and Needs attention refresh their data every 30 s while the tab is visible and
 * at once on focus, never while a form is open; a booking made in Messenger shows at the next refresh, no reload (the
 * refresh reads the same JSON endpoints, checked here as JSON).
 */
class AutoRefreshTest extends Views446TestCase
{
    public function test_the_page_refreshes_every_30_seconds_while_visible_and_on_focus_without_losing_a_form(): void
    {
        $html = $this->screen();
        $this->assertStringContainsString('const EVERY = 30000;', $html);
        $this->assertStringContainsString('setInterval(() => tick(false), EVERY)', $html);
        $this->assertStringContainsString("document.visibilityState !== 'visible'", $html);
        $this->assertStringContainsString("addEventListener('visibilitychange'", $html);
        $this->assertStringContainsString("window.addEventListener('focus'", $html);
        // An open form (the 444 dialogs) is never redrawn under the person: that tick is skipped.
        $this->assertStringContainsString("if (formOpen()) return;", $html);
        $this->assertStringContainsString("document.getElementById('bk-dlg')", $html);
        // Each view reloads its own data; the calendar through the 444 refresh (month and day panel).
        foreach (['bkDesk.refresh()', 'loadSchedule()', 'loadList()', 'loadAttention()'] as $call) $this->assertStringContainsString($call, $html);
    }

    public function test_a_messenger_booking_shows_at_the_next_refresh_of_every_view(): void
    {
        $before = [
            'calendar' => $this->read('calendar', ['month' => '2026-12'])->assertOk()->json('total'),
            'schedule' => count($this->read('schedule', ['date' => self::DAY])->assertOk()->json('cards')),
            'list' => $this->read('list')->assertOk()->json('total'),
            'attention' => $this->read('attention')->assertOk()->json('total'),
        ];
        $this->assertSame(['calendar' => 0, 'schedule' => 0, 'list' => 0, 'attention' => 0], $before);

        // The chat books (spec 412's Bookings::book, as the Messenger flow does) and its reminder then fails.
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $this->set($a->id, ['reminder_status' => 'failed']);

        $this->assertSame(1, $this->read('calendar', ['month' => '2026-12'])->assertOk()->assertHeader('Content-Type', 'application/json')->json('total'));
        $this->assertSame([$a->id], self::ids($this->read('schedule', ['date' => self::DAY])->assertOk()->json('cards')));
        $this->assertSame([$a->id], self::ids($this->read('list')->assertOk()->json('cards')));
        $this->assertSame(1, $this->read('attention')->assertOk()->json('total'));
        $this->assertSame([$a->id], self::ids($this->read('day', ['date' => self::DAY])->assertOk()->json('cards')));
    }
}

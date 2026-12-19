<?php

namespace Tests\Feature\Bookings446;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 1: the bookings screen has the tabs Calendar | Day | List | Needs attention | Raw data (445's link is
 * now the Raw data tab), and keeps the page picker, + Add booking and Block time.
 */
class TabsTest extends Views446TestCase
{
    public function test_the_screen_has_the_five_tabs_in_order(): void
    {
        $html = $this->screen();
        $tabs = [];
        foreach (['calendar' => 'Calendar', 'day' => 'Day', 'list' => 'List', 'attention' => 'Needs attention'] as $key => $label) {
            $this->assertMatchesRegularExpression('/<button[^>]*id="bkv-tab-' . $key . '"[^>]*data-view="' . $key . '"[^>]*>\s*' . $label . '/', $html);
            $tabs[] = strpos($html, 'id="bkv-tab-' . $key . '"');
        }
        // Raw data is the last tab: a link to 445's screen of the same page, with the id the page picker keeps in step.
        $this->assertMatchesRegularExpression('/<a[^>]*class="bkv-tab"[^>]*id="bk-raw"[^>]*href="[^"]*\/bookings\/raw\?page=Luna%20Dental"[^>]*>Raw data<\/a>/', $html);
        $tabs[] = strpos($html, 'id="bk-raw"');
        $sorted = $tabs;
        sort($sorted);
        $this->assertSame($sorted, $tabs, 'Calendar, Day, List, Needs attention, Raw data');
        $this->assertSame(1, substr_count($html, 'id="bk-raw"'), 'the Raw data link is the tab, not a second button');
        $this->assertStringContainsString('role="tablist"', $html);
        // The Calendar tab is the one open by default; ?view= opens another (kept in the address).
        $this->assertMatchesRegularExpression('/id="bkv-tab-calendar"[^>]*aria-selected="true"/', $html);
        $this->assertStringContainsString("get('view')", $html);
        $this->assertStringContainsString("searchParams.set('view'", $html);
    }

    public function test_the_page_picker_add_booking_and_block_time_stay(): void
    {
        $this->fbPage('Sol Spa', '5002');
        \App\Support\Company::as('likha', fn () => app(\App\Services\Bookings\BookingSetup::class)->saveServices('likha', 'Sol Spa', [['name' => 'Massage', 'duration_min' => 60]], null));
        $html = $this->screen();
        $this->assertStringContainsString('id="bk-page"', $html, 'the page picker');
        $this->assertStringContainsString('id="bk-add"', $html);
        $this->assertStringContainsString('id="bk-block"', $html);
        // The other views reach the same two dialogs (the 444 functions) from their own buttons.
        $this->assertStringContainsString('id="bkv-add"', $html);
        $this->assertStringContainsString('id="bkv-block"', $html);
        $this->assertStringContainsString('bkDesk.addBooking()', $html);
        $this->assertStringContainsString('bkDesk.blockTime(null)', $html);
        // The panels of the other views.
        foreach (['bkv-day', 'bkv-list', 'bkv-attention', 'bkv-slots'] as $id) $this->assertStringContainsString('id="' . $id . '"', $html);
    }
}

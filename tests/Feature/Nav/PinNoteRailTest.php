<?php

namespace Tests\Feature\Nav;

/**
 * Spec 429: on the collapsed sidebar (the 64 px rail) the six-pins note is hidden by the layout's rail rule; the
 * expanded sidebar still shows it, and the pin error message is left alone in both states.
 */
class PinNoteRailTest extends NavTestCase
{
    private function page(): string
    {
        return $this->actingAs($this->user('CEO'))->get('/nav-probe')->assertOk()->getContent();
    }

    /** Every selector of a `{ display: none; }` rule in the rendered layout. */
    private function hiddenSelectors(string $html): array
    {
        preg_match_all('/([^{}]+)\{\s*display:\s*none;\s*\}/', $html, $m);
        $out = [];
        foreach ($m[1] as $list) {
            foreach (explode(',', $list) as $selector) {
                $out[] = trim(preg_replace('/\s+/', ' ', $selector));
            }
        }

        return $out;
    }

    public function test_429_1_the_rail_hides_the_six_pins_note(): void
    {
        $this->assertContains('html[data-nav-rail] .lk-pin-note', $this->hiddenSelectors($this->page()));
    }

    public function test_429_2_the_expanded_sidebar_still_shows_the_note(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('<p class="lk-pin-note" x-show="pins.length >= 6 && !error" x-cloak>Six pins is the most. Unpin one to pin another.</p>', $html);
        $notes = array_filter($this->hiddenSelectors($html), fn ($s) => str_contains($s, '.lk-pin-note'));
        $this->assertSame(['html[data-nav-rail] .lk-pin-note'], array_values($notes), 'only the rail hides the note');
    }

    public function test_429_3_the_pin_error_is_unchanged(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('<p class="lk-pin-error" role="status" x-show="error" x-text="error" x-cloak></p>', $html);
        $errors = array_filter($this->hiddenSelectors($html), fn ($s) => str_contains($s, '.lk-pin-error'));
        $this->assertSame([], array_values($errors));
    }
}

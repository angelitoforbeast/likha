<?php

namespace Tests\Feature\AdsDailyOutput;

use Illuminate\Support\Facades\DB;

/**
 * Spec 352 S-352.5: the lists use the width the layout gives the content area. The markup rules are checked here; the
 * widths themselves (scrollWidth <= clientWidth at 1512×795 and 1366×768 with the sidebar open) are measured in a
 * headless browser by tests/browser/ads-daily-output-fit-352.mjs on the page this test renders when RENDER_352_DIR is
 * set (made-up long names, every list filled, and a New ad that has not spent).
 */
class AdsDailyOutputFitWidthTest extends AdsDailyOutputTestCase
{
    private const CAMPAIGN = ['c-long', 'Sample Kitchen Store | SALES VIDEO 1-1-3 | STAINLESS RICE COOKER 1.8L | FB | NOV'];

    private const SET = ['s-long', 'Broad 25-55 All Genders Philippines Advantage+ Placements Set 01'];

    /** Every list filled with long names and big numbers. */
    private function seedLong(): void
    {
        $d = self::D;
        $p = self::PREV;
        $camp = fn (int $i) => ['c-long'.$i, self::CAMPAIGN[1].' '.$i];
        $set = fn (int $i) => ['s-long'.$i, self::SET[1].' v'.$i];
        $page = 'Sample Kitchen Store Philippines';

        // New: created today, one spending, one not yet.
        foreach ([1, 2] as $i) {
            DB::table('ad_catalog')->insert(['ad_id' => 'n'.$i, 'first_started' => $i === 1 ? $d : null, 'ad_created_day' => $d,
                'page_name' => $page, 'campaign_id' => $camp($i)[0], 'campaign_name' => $camp($i)[1], 'ad_set_id' => $set($i)[0],
                'ad_set_name' => $set($i)[1], 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->report($d, $page, $camp(1), $set(1), 'n1', 4321.09, 5000, null, 321, 45);
        // Back on, Turned off, Budget up and down, with lifetime history.
        foreach ([3, 4, 5, 6] as $i) {
            DB::table('ad_catalog')->insert(['ad_id' => 'x'.$i, 'first_started' => '2026-09-20', 'ad_created_day' => '2026-09-19',
                'page_name' => $page, 'campaign_id' => $camp($i)[0], 'campaign_name' => $camp($i)[1], 'ad_set_id' => $set($i)[0],
                'ad_set_name' => $set($i)[1], 'created_at' => now(), 'updated_at' => now()]);
            for ($k = 1; $k <= 20; $k++) {
                $this->report(date('Y-m-d', strtotime($d.' -'.($k + 1).' days')), $page, $camp($i), $set($i), 'x'.$i, 6543.21, 10000, null, 987, 123);
            }
            $this->orders('2026-11-01', 'x'.$i, 40);
        }
        $this->report($p, $page, $camp(3), $set(3), 'x3', 0, 10000);
        $this->report($d, $page, $camp(3), $set(3), 'x3', 9876.54, 10000, null, 1234, 99);
        $this->report($p, $page, $camp(4), $set(4), 'x4', 8765.43, 10000, null, 765, 87);
        $this->report($p, $page, $camp(5), $set(5), 'x5', 7654.32, 10000, null, 654, 76);
        $this->report($d, $page, $camp(5), $set(5), 'x5', 9654.32, 125000, null, 854, 96);
        $this->report($p, $page, $camp(6), $set(6), 'x6', 7654.32, 125000, null, 654, 76);
        $this->report($d, $page, $camp(6), $set(6), 'x6', 5654.32, 10000, null, 454, 56);
        $this->item($page, '1 x STAINLESS RICE COOKER 1.8L WITH STEAMER TRAY', 'BUY 1 TAKE 1 + FREE SHIPPING NATIONWIDE + FREE MEASURING CUP AND LADLE (UNTIL NOV 30 ONLY)', '2026-11-01');
        $this->primary($d, $page, '1 x STAINLESS RICE COOKER 1.8L WITH STEAMER TRAY');
        $this->primary($p, $page, '1 x STAINLESS RICE COOKER 1.8L WITH STEAMER TRAY');
    }

    public function test_S_352_5_long_text_columns_wrap_within_a_set_width_and_numbers_keep_their_format(): void
    {
        $this->seedLong();
        $html = $this->open()->assertOk()->getContent();

        foreach (['page', 'campaign', 'item', 'promo', 'ad-set'] as $col) {
            $this->assertMatchesRegularExpression('#<td class="[^"]*\bdo-wrap\b[^"]*" data-col="'.$col.'"#', $html, $col.' wraps');
            $this->assertDoesNotMatchRegularExpression('#<td class="[^"]*whitespace-nowrap[^"]*" data-col="'.$col.'"#', $html, $col.' is not kept on one line');
        }
        // The set widths and the wrapping rule are the page's own CSS.
        $this->assertMatchesRegularExpression('#\.do-wrap\s*\{[^}]*overflow-wrap:\s*anywhere#', $html);
        foreach (['page', 'campaign', 'item', 'promo', 'ad-set'] as $col) {
            $this->assertMatchesRegularExpression('#\[data-col="'.$col.'"\][^{]*\{[^}]*width:#', $html, $col.' has a set width');
        }
        // Numbers and their format are unchanged.
        $this->assertStringContainsString('₱9,876.54', $html);
        $this->assertStringContainsString('₱10,000 → ₱125,000', $html);
        $this->assertStringContainsString('₱139,629.63', $html); // x4's lifetime spend (Turned off)
    }

    public function test_S_352_5_no_text_under_12_px_and_the_tables_still_scroll_inside_their_box_on_narrow_screens(): void
    {
        $this->seedLong();
        $html = $this->open()->assertOk()->getContent();
        // The lists (from the first list to the note under them) and the page's own styles.
        $start = strpos($html, 'data-list="new"');
        $page = substr($html, $start, strpos($html, 'data-test="orders-note"') - $start);
        $css = substr($html, strpos($html, '<style data-352>'));
        $css = substr($css, 0, strpos($css, '</style>'));

        $this->assertNotSame('', $css);
        foreach (['lists' => $page, 'styles' => $css] as $name => $part) {
            $this->assertDoesNotMatchRegularExpression('#text-\[(\d|1[01])px\]#', $part, "{$name}: no text under 12 px");
            $this->assertDoesNotMatchRegularExpression('#font-size:\s*(\d|1[01])px#', $part, "{$name}: no text under 12 px");
        }
        $this->assertSame(5, substr_count($page, 'class="do-scroll'), 'each list table keeps its own scroll box');
    }

    /** Amendment 352-1: one group of 7 cells per row, the Araw value over the Lifetime value (smaller, gray). */
    public function test_S_352_5_a1_each_result_cell_stacks_the_lifetime_value_under_the_araw_value(): void
    {
        $this->seedLong();
        $html = $this->open()->assertOk()->getContent();

        $tr = substr($html, strpos($html, 'data-ad-set-row="s-long5"'));
        $tr = substr($tr, 0, strpos($tr, '</tr>'));
        preg_match_all('#<td[^>]*data-res="([a-z-]+)"[^>]*>\s*<div class="do-num do-day" data-col="day-\1">(.*?)</div>\s*<div class="do-num do-life" data-col="life-\1">(.*?)</div>\s*</td>#s', $tr, $m);
        $this->assertSame(['spend', 'messages', 'orders', 'purchases', 'cpp-orders', 'cpp-meta', 'cpm'], $m[1]);
        $this->assertSame('₱9,654.32', $m[2][0], 'Araw spend (budget up ad set, D)');
        $this->assertSame('₱148,172.84', $m[3][0], 'Lifetime spend under it');
        $this->assertStringNotContainsString('data-col="day-spend"></td>', $tr);
        $this->assertMatchesRegularExpression('#\.do-table \.do-life\s*\{[^}]*font-size:\s*12px;[^}]*color:\s*\#6b7280#', $html);
        $this->assertMatchesRegularExpression('#\.do-table \.do-day\s*\{[^}]*font-size:\s*13px#', $html);
    }

    public function test_S_352_5_this_page_alone_drops_the_layouts_max_width(): void
    {
        $html = $this->open()->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#main > div:has\(\[data-page-352\]\)\s*\{[^}]*max-width:\s*none#', $html);
        $this->assertStringContainsString('data-page-352', $html);
    }

    /** Writes the rendered page for the browser width check and the screenshots (skipped unless RENDER_352_DIR is set). */
    public function test_S_352_5_render_for_the_browser_check(): void
    {
        $dir = getenv('RENDER_352_DIR');
        if (! $dir || ! is_dir($dir)) {
            $this->markTestSkipped('RENDER_352_DIR is not set');
        }
        $this->seedLong();
        file_put_contents($dir.DIRECTORY_SEPARATOR.'daily-output-352.html', $this->open()->assertOk()->getContent());
        $this->assertTrue(true);
    }
}

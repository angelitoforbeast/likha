<?php

namespace Tests\Feature\SupplyFinance\Slice423;

/**
 * Spec 423 S-A2: the column header sticks under the fixed top bar, the table is full width, phones keep stacked rows.
 * These check the markup that makes it so; the screenshots in docs/specs/423-assets show it in a browser.
 */
class StickyHeaderTest extends Slice423TestCase
{
    private string $html;
    private int $oid;

    protected function setUp(): void
    {
        parent::setUp();
        $sid = $this->supplier();
        $this->oid = $this->order($sid, 'delivered', [['Test Item One', 30, 5, null], ['Test Item Two', 12, 5, null]]);
        $this->payment($sid, 10);
        $this->html = $this->actingAs($this->granted('encode'))->get('/finance/supply')->assertOk()->getContent();
    }

    /** The opening tag of the first element with $attr. */
    private function tagWith(string $attr): string
    {
        $this->assertSame(1, preg_match('#<div[^>]*\b' . preg_quote($attr, '#') . '\b[^>]*>#', $this->html, $m), $attr);

        return $m[0];
    }

    public function test_S_A2_1_the_header_sticks_below_the_top_bar(): void
    {
        $head = $this->tagWith('data-tx-head');
        $this->assertStringContainsString('sticky top-16 z-20', $head, 'the fixed top bar is 4rem (top-16) high');
        $this->assertStringContainsString('bg-gray-50', $head, 'opaque, so rows scroll under it');
        // The top bar stays above it.
        $this->assertStringContainsString('.lk-topbar { position: fixed; top: 0; right: 0; left: 0; z-index: 40; height: var(--lk-top)', $this->html);
        $this->assertStringContainsString('--lk-top: 4rem', $this->html);
    }

    public function test_S_A2_2_the_table_is_full_width(): void
    {
        foreach (['/finance/supply', '/finance/supply/' . $this->supplier(['name' => 'Sample Supplier B'])] as $url) {
            $html = $this->actingAs($this->ceo())->get($url)->assertOk()->getContent();
            $main = substr($html, strpos($html, '<main>'), 200);
            $this->assertStringContainsString('data-wide-page', $main, $url);
            $this->assertStringNotContainsString('max-w-7xl', $main, $url);
        }
        // The other Supply Finance tabs keep the usual width.
        $main = $this->actingAs($this->ceo())->get('/finance/supply/stock-in')->assertOk()->getContent();
        $this->assertStringContainsString('max-w-7xl', substr($main, strpos($main, '<main>'), 200));
    }

    public function test_S_A2_3_nothing_clips_the_sticky_header(): void
    {
        // An overflow box between the header and the page's scroller would hold the header in place.
        $list = $this->tagWith('data-tx-list');
        $this->assertDoesNotMatchRegularExpression('#overflow-(hidden|auto|scroll|x-auto|y-auto|clip)#', $list);
        $before = substr($this->html, strpos($this->html, '<main>'), strpos($this->html, 'data-tx-list') - strpos($this->html, '<main>'));
        $this->assertDoesNotMatchRegularExpression('#<div class="[^"]*overflow-(hidden|auto|scroll|clip)[^"]*" data-page#', $before);
    }

    public function test_S_A2_4_the_header_and_a_tall_open_detail_share_the_list(): void
    {
        // The detail opens inside the list, under its order's lines, so the header stays stuck over it.
        $list = strpos($this->html, 'data-tx-list');
        $head = strpos($this->html, 'data-tx-head');
        $detail = strpos($this->html, 'data-detail');
        $this->assertTrue($list < $head && $head < $detail);
        $this->assertStringContainsString('Count this delivery', substr($this->html, $detail));
    }

    public function test_S_A2_5_the_count_form_and_anchors_stop_below_the_header(): void
    {
        $this->assertMatchesRegularExpression('#x-ref="countForm" class="scroll-mt-32 #', $this->html);
        $this->assertMatchesRegularExpression('#data-edit-form class="scroll-mt-32 #', $this->html);
        $this->assertStringContainsString('id="tx-order-' . $this->oid . '" data-tx="order-' . $this->oid . '" class="scroll-mt-32 ', $this->html);
    }

    public function test_S_A2_6_a_phone_gets_stacked_rows(): void
    {
        // Under xl the header is hidden and each row is a two-column stack (item and total, then details and state).
        $this->assertStringContainsString('hidden', $this->tagWith('data-tx-head'));
        $this->assertSame(3, substr_count($this->html, 'class="grid cursor-pointer grid-cols-[minmax(0,1fr)_auto]'));
        $this->assertStringContainsString('[grid-area:1/1/2/2] xl:order-2 xl:[grid-area:auto]', $this->html);
        $this->assertStringContainsString('<span class="xl:hidden">Qty</span> 30', $this->html);
    }

    public function test_S_A2_7_a_1024_wide_screen_is_still_stacked(): void
    {
        // The table starts at xl (1280px): nothing switches to the table at lg (1024px).
        $head = $this->tagWith('data-tx-head');
        $this->assertStringContainsString('xl:grid', $head);
        $this->assertDoesNotMatchRegularExpression('#\blg:grid\b|\blg:grid-cols#', $head);
        $this->assertDoesNotMatchRegularExpression('#data-line="line"[^>]*\blg:grid-cols#', $this->html);
    }
}

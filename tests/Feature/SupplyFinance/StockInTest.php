<?php

namespace Tests\Feature\SupplyFinance;

/**
 * Spec 365 R4: Stock-in — every counted line across suppliers with its variance, filters by supplier and count date,
 * totals over every matching line. Deleted orders and lines not counted stay out. Made-up data.
 */
class StockInTest extends SupplyFinanceTestCase
{
    public function test_counted_lines_are_listed_with_variance_and_totals(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A']);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        $this->order($a, 'counted', [['Test Item One', 10, 50, 8], ['Discount', 1, -20, null]], ['counted_at' => '2026-11-03 02:00:00']);
        $this->order($b, 'counted', [['Test Item Two', 4, 25, 5]], ['counted_at' => '2026-11-05 02:00:00']);
        $this->order($a, 'delivered', [['Test Item Never', 9, 9, null]]);
        $this->order($a, 'counted', [['Test Item Gone', 7, 7, 7]], ['counted_at' => '2026-11-04 02:00:00', 'deleted_at' => now()]);

        $res = $this->actingAs($this->granted('view'))->get('/finance/supply/stock-in')->assertOk();

        $res->assertSeeInOrder(['Test Item Two', 'Test Item One']);
        $res->assertDontSee('Test Item Never')->assertDontSee('Test Item Gone')->assertDontSee('>Discount<', false);
        $res->assertSee('Nov 3, 2026')->assertSee('Sample Supplier A')->assertSee('Sample Supplier B');
        $res->assertSee('−2')->assertSee('+1');
        $totals = $res->viewData('totals');
        $this->assertSame(2, (int) $totals->lines);
        $this->assertSame(14, (int) $totals->ordered);
        $this->assertSame(13, (int) $totals->received);
        $this->assertEqualsWithDelta(600, (float) $totals->total, 0.001);
        $res->assertSee('₱600.00');
    }

    public function test_filters_by_supplier_and_count_date(): void
    {
        $a = $this->supplier(['name' => 'Sample Supplier A']);
        $b = $this->supplier(['name' => 'Sample Supplier B']);
        // The app timezone is Manila; a count date is a Manila day, both ends included.
        $this->order($a, 'counted', [['Test Item Early', 1, 1, 1]], ['counted_at' => '2026-11-03 00:30:00']);
        $this->order($a, 'counted', [['Test Item Before', 1, 1, 1]], ['counted_at' => '2026-11-02 23:30:00']);
        $this->order($a, 'counted', [['Test Item Late', 1, 1, 1]], ['counted_at' => '2026-11-10 02:00:00']);
        $this->order($b, 'counted', [['Test Item Other', 1, 1, 1]], ['counted_at' => '2026-11-03 02:00:00']);
        $ceo = $this->ceo();

        $this->actingAs($ceo)->get("/finance/supply/stock-in?supplier=$a")->assertOk()
            ->assertSee('Test Item Early')->assertSee('Test Item Late')->assertDontSee('Test Item Other');
        $res = $this->actingAs($ceo)->get('/finance/supply/stock-in?from=2026-11-03&to=2026-11-03')->assertOk()
            ->assertSee('Test Item Early')->assertSee('Test Item Other')->assertDontSee('Test Item Late')->assertDontSee('Test Item Before');
        $this->assertSame(2, (int) $res->viewData('totals')->lines);
        $this->actingAs($ceo)->get('/finance/supply/stock-in?supplier=abc&from=junk')->assertOk()->assertSee('Test Item Late');
    }

    public function test_empty_states_are_english(): void
    {
        $sid = $this->supplier();
        $this->actingAs($this->ceo())->get('/finance/supply/stock-in')->assertOk()
            ->assertSee('Nothing has been counted yet.')->assertSee('data-empty', false);
        $this->actingAs($this->ceo())->get("/finance/supply/stock-in?supplier=$sid&from=2026-01-01")->assertOk()
            ->assertSee('No counted lines match these filters.');
    }
}

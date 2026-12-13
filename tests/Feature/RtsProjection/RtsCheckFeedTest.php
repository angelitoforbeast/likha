<?php

namespace Tests\Feature\RtsProjection;

use Illuminate\Support\Facades\DB;

/**
 * GET /api/owner/rts-check: sariling key, mga page+item na may ≥30 matched, flagged muna, walang customer data.
 */
class RtsCheckFeedTest extends RtsProjectionTestCase
{
    private const URL = '/api/owner/rts-check?from=2026-10-02&to=2026-10-23';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.rts_check.key' => 'secret-rts-key']);

        $this->rates([3 => 0.61]);
        $sub = '2026-10-20 12:00:00';
        // Item C: 55.11% projected, set 30 → gap −25.11 (flag)
        $this->orders(24, 'Page B', 'Item C', $sub, 'Returned');
        $this->orders(25, 'Page B', 'Item C', $sub, 'Delivered');
        $this->orders(51, 'Page B', 'Item C', $sub, 'In Transit');
        // Item G: 40 returned + 60 delivered = 40% projected, set 42 → gap +2 (walang flag)
        $this->orders(40, 'Page B', 'Item G', $sub, 'Returned');
        $this->orders(60, 'Page B', 'Item G', $sub, 'Delivered');
        // Item H: 9 orders lang, malayo ang set → wala sa feed
        $this->orders(9, 'Page B', 'Item H', $sub, 'Returned');
        DB::table('page_item_settings')->insert([
            ['page_name' => 'Page B', 'item_name' => 'Item C', 'rts_pct' => 30, 'effective_date' => '2026-10-10', 'mode_cod_int' => 599],
            ['page_name' => 'Page B', 'item_name' => 'Item G', 'rts_pct' => 42, 'effective_date' => '2026-10-10', 'mode_cod_int' => 599],
            ['page_name' => 'Page B', 'item_name' => 'Item H', 'rts_pct' => 10, 'effective_date' => '2026-10-10', 'mode_cod_int' => 599],
        ]);
    }

    public function test_needs_the_key(): void
    {
        $this->getJson(self::URL)->assertStatus(401);
        $this->getJson(self::URL, ['X-RTS-CHECK-KEY' => 'wrong'])->assertStatus(401);

        config(['services.rts_check.key' => '']);
        $this->getJson(self::URL, ['X-RTS-CHECK-KEY' => ''])->assertStatus(401);
    }

    public function test_lists_rows_with_enough_orders_flagged_first_and_no_customer_data(): void
    {
        $res = $this->getJson(self::URL, ['X-RTS-CHECK-KEY' => 'secret-rts-key'])->assertOk();

        $rows = $res->json('rows');
        $this->assertSame(['Item C', 'Item G'], array_column($rows, 'item'));
        $this->assertTrue($rows[0]['flag']);
        $this->assertFalse($rows[1]['flag']);
        $this->assertEqualsWithDelta(-25.11, $rows[0]['gap'], 0.01);
        $this->assertEqualsWithDelta(55.11, $rows[0]['projected_rts'], 0.01);
        $this->assertSame(['page', 'item', 'orders', 'unmatched', 'matched', 'delivered', 'returned', 'for_return',
            'in_transit', 'in_transit_pct', 'projected_rts', 'actual_rts', 'set_rts', 'gap', 'error_pts', 'gap_ratio', 'level', 'flag', 'set_by', 'set_at', 'analyst_rts', 'analyst_reason', 'analyst_at'],
            array_keys($rows[0]));
        $this->assertStringNotContainsString('WB', $res->getContent());
    }

    public function test_bad_date_is_422(): void
    {
        $this->getJson('/api/owner/rts-check?from=nope', ['X-RTS-CHECK-KEY' => 'secret-rts-key'])->assertStatus(422);
    }

    // ── Spec 376: the feed reads the latest price only, and its Set RTS is the setting at that exact price ──────

    private function feed(): array
    {
        return array_column($this->getJson(self::URL, ['X-RTS-CHECK-KEY' => 'secret-rts-key'])->assertOk()->json('rows'), null, 'item');
    }

    public function test_S_376_the_feed_counts_only_the_orders_at_the_latest_price(): void
    {
        // An older price of Item C: 20 returned at ₱499 on Oct 5. The latest price is ₱599 (Oct 20).
        $this->orders(20, 'Page B', 'Item C', '2026-10-05 12:00:00', 'Returned', [], '499');

        $c = $this->feed()['Item C'];
        $this->assertSame(100, $c['orders'], 'the ₱499 orders are left out');
        $this->assertEqualsWithDelta(55.11, $c['projected_rts'], 0.01);
        $this->assertEqualsWithDelta(30.0, $c['set_rts'], 0.001);
    }

    public function test_S_376_set_rts_comes_only_from_the_setting_at_that_exact_price(): void
    {
        // Item K sells at ₱349; its only setting is at ₱350.
        $this->orders(40, 'Page B', 'Item K', '2026-10-20 12:00:00', 'Returned', [], '349');
        $this->orders(60, 'Page B', 'Item K', '2026-10-20 12:00:00', 'Delivered', [], '349');
        DB::table('page_item_settings')->insert(['page_name' => 'Page B', 'item_name' => 'Item K', 'rts_pct' => 20, 'effective_date' => '2026-10-10', 'mode_cod_int' => 350]);

        $k = $this->feed()['Item K'];
        $this->assertEqualsWithDelta(40.0, $k['projected_rts'], 0.01);
        $this->assertNull($k['set_rts']);
        $this->assertNull($k['gap']);
        $this->assertNull($k['set_by']);

        DB::table('page_item_settings')->insert(['page_name' => 'Page B', 'item_name' => 'Item K', 'rts_pct' => 35, 'effective_date' => '2026-10-11', 'mode_cod_int' => 349]);
        $this->assertEqualsWithDelta(35.0, $this->feed()['Item K']['set_rts'], 0.001);
    }

    public function test_S_376_a_row_without_a_price_has_no_set_rts(): void
    {
        // All prices summed (no price asked): no one price, so no Set RTS; the counts are as before.
        $rows = (new \App\Services\RtsProjection())->rows('2026-10-02', '2026-10-23');
        $c = collect($rows)->firstWhere('item', 'Item C');
        $this->assertSame(100, $c['matched']);
        $this->assertNull($c['set_rts']);
        $this->assertNull($c['gap']);
    }

    public function test_S_376_the_latest_price_comes_from_the_latest_complete_day_not_today(): void
    {
        // Today (Oct 23, the test clock) a morning of 2-piece orders at ₱1198: the latest complete day (Oct 20) still
        // says ₱599. Those orders are whole multiples of ₱599, so they still count (atPrice, unchanged).
        $this->orders(5, 'Page B', 'Item C', '2026-10-23 09:00:00', 'In Transit', [], '1198');
        $c = $this->feed()['Item C'];
        $this->assertEqualsWithDelta(30.0, $c['set_rts'], 0.001, 'Set RTS at ₱599, not at ₱1198');
        $this->assertSame(105, $c['orders']);

        // An item sold only today: today's price.
        $this->orders(40, 'Page B', 'Item N', '2026-10-23 09:00:00', 'Returned', [], '450');
        DB::table('page_item_settings')->insert(['page_name' => 'Page B', 'item_name' => 'Item N', 'rts_pct' => 25, 'effective_date' => '2026-10-10', 'mode_cod_int' => 450]);
        $this->assertEqualsWithDelta(25.0, $this->feed()['Item N']['set_rts'], 0.001);
    }
}

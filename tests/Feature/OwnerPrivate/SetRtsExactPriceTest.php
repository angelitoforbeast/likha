<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\ItemAliasResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 376: SET RTS% comes only from a page_item_settings row at the EXACT price (mode_cod_int = the rounded price).
 * No ±1 and no any-price fallback: a new price is a new offer, and until someone sets its RTS the value is null and
 * the Set-RTS profit columns are not shown. Per day, each day's own price picks the setting; back-fill only from a
 * setting of that same price. Saving one price never touches another price's row.
 */
class SetRtsExactPriceTest extends OwnerPrivateTestCase
{
    private const END  = '2026-10-09';
    private const PAGE = 'Pahina Alyssa';
    private const ITEM = '2 x Belleza Soap';

    // Fees on these dates: COD fee 1.5% + 12% VAT (seeded), shipping 33 (below). CEO viewer → cogs_ceo.
    private const COD_FEE = 0.015 * 1.12;
    private const SHIP    = 33.0;
    private const COGS    = 60.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Hand-made tables (their real migrations have MySQL-only parts): the columns these screens read.
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->string('ITEM_NAME')->nullable();
            $t->string('STATUS')->nullable();
            $t->string('COD')->nullable();
            $t->string('waybill')->nullable();
            $t->date('ts_date')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name')->nullable();
            $t->string('amount_spent_php')->nullable();
        });
        Schema::create('page_item_settings', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->string('item_name');
            $t->decimal('rts_pct', 6, 2)->nullable();
            $t->string('promo', 255)->default('NONE');
            $t->date('effective_date');
            $t->string('comment', 500)->nullable();
            $t->string('item_value_comment', 500)->nullable();
            $t->integer('mode_cod_int')->nullable();
            $t->timestamps();
        });
        Schema::create('cogs_ceo', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('item_name');
            $t->decimal('unit_cost', 12, 2)->nullable();
            $t->json('history_logs')->nullable();
            $t->timestamps();
            $t->unique(['item_name', 'date']);
        });
        Schema::create('supply_excluded_pages', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->timestamps();
        });
        Schema::table('page_item_settings_log', fn (Blueprint $t) => $t->string('scope')->nullable());
        $this->artisan('migrate', [
            '--path'  => ['database/migrations/2026_12_06_358000_add_rts_basis_to_page_item_settings.php'],
            '--force' => true,
        ]);

        DB::table('fee_settings')->insert([
            'setting_key' => 'shipping_fee_per_order', 'setting_value' => self::SHIP, 'effective_date' => '2025-01-01',
            'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cogs_ceo')->insert(['item_name' => self::ITEM, 'date' => '2026-09-01', 'unit_cost' => self::COGS]);
        DB::table('cogs')->insert(['item_name' => self::ITEM, 'date' => '2026-09-01', 'unit_cost' => self::COGS]);
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
            'database/migrations/2026_10_14_100000_seed_shipping_fee_per_order_m.php',
            'database/migrations/2026_05_04_000001_create_page_item_settings_log_table.php',
            'database/migrations/2026_05_15_140000_add_cogs_ceo_columns_to_page_item_settings_log.php',
            'database/migrations/2026_11_01_100000_add_source_to_page_item_settings_log.php',
        ]);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** One page selling one item; $days: date => price. 20 orders, all Proceed, ₱1,000 ads each day. */
    private function days(array $days): void
    {
        foreach ($days as $d => $price) {
            DB::table('daily_page_primary_item')->insert([
                'ts_date' => $d, 'page_label' => self::PAGE, 'page_key' => strtolower(self::PAGE),
                'primary_item' => self::ITEM, 'primary_item_key' => ItemAliasResolver::normalize(self::ITEM),
                'primary_orders' => 20, 'total_orders_all' => 20, 'primary_mode_cod' => $price,
            ]);
            DB::table('macro_output')->insert(array_map(fn ($i) => [
                'PAGE' => self::PAGE, 'ITEM_NAME' => self::ITEM, 'STATUS' => 'Proceed', 'COD' => (string) $price, 'ts_date' => $d,
            ], range(0, 19)));
            DB::table('ads_manager_reports')->insert(['day' => $d, 'page_name' => self::PAGE, 'amount_spent_php' => '1000']);
        }
    }

    private function setting(int $price, float $rts, string $eff, string $basis = 'updated', string $promo = 'NONE'): void
    {
        DB::table('page_item_settings')->insert([
            'page_name' => self::PAGE, 'item_name' => self::ITEM, 'rts_pct' => $rts, 'rts_basis' => $basis,
            'effective_date' => $eff, 'comment' => 'set', 'promo' => $promo, 'mode_cod_int' => $price,
        ]);
    }

    /** The profit of one day by the main view's formula (20 proceed, ₱1,000 ads). */
    private static function dayProfit(float $price, float $rts): float
    {
        $f = 1 - $rts / 100;

        return 20 * $price * $f - 20 * self::SHIP - 20 * $f * self::COGS - 1000 - 20 * $f * $price * self::COD_FEE;
    }

    private function as(): void
    {
        $this->actingAs(\App\Models\User::where('email', 'ceo@example.test')->first() ?? $this->user());
    }

    private function row(string $start = self::END, string $end = self::END, string $more = ''): array
    {
        $this->as();
        $rows = $this->getJson('/owner/private/item-summary?start_date=' . $start . '&end_date=' . $end . '&refresh=1' . $more)
            ->assertOk()->json('rows');

        return array_column($rows, null, 'page_key')[strtolower(self::PAGE)];
    }

    private function breakdown(string $start, string $end = self::END): array
    {
        $this->as();

        return collect($this->getJson('/owner/private/page-range-breakdown?page_key=' . urlencode(strtolower(self::PAGE))
            . '&start_date=' . $start . '&end_date=' . $end)->assertOk()->json('rows'))->keyBy('date')->all();
    }

    private function assertNoSetRtsProfit(array $row): void
    {
        foreach (['projected_profit', 'proj_profit_per_order', 'projected_profit_last_day', 'projected_profit_last_day_m',
                  'projected_profit_last_3d', 'projected_profit_last_7d', 'proj_pct_last_day'] as $k) {
            $this->assertNull($row[$k], $k);
        }
    }

    // ── the cell ───────────────────────────────────────────────────────────

    public function test_S_376_alyssa_a_298_setting_gives_a_139_row_no_set_rts_until_139_is_set(): void
    {
        $this->setting(298, 70, '2026-10-01');
        $this->days([self::END => 139]);

        $row = $this->row();
        $this->assertNull($row['rts_pct']);
        $this->assertNull($row['rts_basis'], 'no Updated tag from the 298 row');
        $this->assertNull($row['rts_set_by'], 'no Set by hover from the 298 row');
        $this->assertNull($row['settings_date']);
        $this->assertEmpty($row['rts_comment'], 'no remark from the 298 row');
        $this->assertEqualsWithDelta(139.0, $row['price'], 0.001, 'the cell names this price');
        $this->assertNoSetRtsProfit($row);

        // Someone sets 139's own RTS; the row then shows it and profit uses it.
        $this->postJson('/owner/private/item-setting', [
            'scope' => 'rts', 'page_name' => self::PAGE, 'item_name' => self::ITEM, 'effective_date' => self::END,
            'mode_cod_int' => 139, 'rts_pct' => 40, 'rts_basis' => 'placeholder', 'comment' => 'new price',
        ])->assertOk();

        $row = $this->row();
        $this->assertEqualsWithDelta(40.0, $row['rts_pct'], 0.001);
        $this->assertSame('placeholder', $row['rts_basis']);
        $this->assertSame(self::END, substr((string) $row['settings_date'], 0, 10));
        $this->assertEqualsWithDelta(self::dayProfit(139, 40), $row['projected_profit_last_day'], 0.001);
        $this->assertNotNull($row['projected_profit_last_day_m']);
        // The 298 row is untouched.
        $this->assertSame(70.0, (float) DB::table('page_item_settings')->where('mode_cod_int', 298)->value('rts_pct'));
    }

    public function test_S_376_a_299_row_with_only_a_298_setting_has_no_set_rts(): void
    {
        $this->setting(298, 70, '2026-10-01');
        $this->days([self::END => 299]);

        $row = $this->row();
        $this->assertNull($row['rts_pct']);
        $this->assertNull($row['rts_basis']);
        $this->assertNoSetRtsProfit($row);
    }

    public function test_S_376_an_exact_price_match_still_works(): void
    {
        $this->setting(298, 70, '2026-10-01');
        $this->days([self::END => 298]);

        $row = $this->row();
        $this->assertEqualsWithDelta(70.0, $row['rts_pct'], 0.001);
        $this->assertSame('updated', $row['rts_basis']);
        $this->assertEqualsWithDelta(self::dayProfit(298, 70), $row['projected_profit_last_day'], 0.001);
        $this->assertEqualsWithDelta(self::dayProfit(298, 70), $row['projected_profit'], 0.001);
        $this->assertFalse($row['has_backfill']);
    }

    public function test_S_376_the_cell_says_no_setting_for_the_price_and_keeps_the_edit_control(): void
    {
        $src = file_get_contents(base_path('resources/views/owner/private.blade.php'));
        $cell = substr($src, strpos($src, "<template x-if=\"col.id==='rts_set'\">"), 3000);

        $this->assertStringContainsString("'No setting for ₱' + Math.round(row.price)", $cell);
        $this->assertStringContainsString("@click=\"openEditModal(row, 'rts')\"", $cell);
    }

    // ── per day ────────────────────────────────────────────────────────────

    public function test_S_376b_a_range_across_a_price_change_keeps_only_the_rows_price(): void
    {
        // 299 set first (20%), then 298 later (50%). Oct 8 sells at 298, Oct 9 at 299 (the row's price).
        // 376b: ₱298 is another offer, so Oct 8 is not a day of the ₱299 row (before 376b it joined through ±1).
        $this->setting(299, 20, '2026-10-01');
        $this->setting(298, 50, '2026-10-05');
        $this->days(['2026-10-08' => 298, self::END => 299]);

        $row = $this->row('2026-10-08');
        $this->assertEqualsWithDelta(20.0, $row['rts_pct'], 0.001);
        $this->assertEqualsWithDelta(self::dayProfit(299, 20), $row['projected_profit_last_day'], 0.001);
        $this->assertEqualsWithDelta(self::dayProfit(299, 20), $row['projected_profit'], 0.001);
        $this->assertSame(20, $row['orders']);
        $this->assertSame('2026-10-09', $row['anchor_first_date']);
        $this->assertFalse($row['has_backfill']);
    }

    public function test_S_376_back_fill_only_from_a_setting_of_the_same_price(): void
    {
        // 298 set Oct 1 (70%); 299 set only on Oct 9 (20%). Both days sell at 299.
        $this->setting(298, 70, '2026-10-01');
        $this->setting(299, 20, self::END);
        $this->days(['2026-10-08' => 299, self::END => 299]);

        $row = $this->row('2026-10-08');
        // Oct 8 is before 299's first setting → back-filled from 299's own earliest, never 298's 70%.
        $this->assertTrue($row['has_backfill']);
        $this->assertSame(['2026-10-08'], $row['backfill_dates']);
        $this->assertSame(['rts'], $row['backfill_fields']);
        $this->assertEqualsWithDelta(2 * self::dayProfit(299, 20), $row['projected_profit'], 0.001);
    }

    public function test_S_376_no_back_fill_from_another_price(): void
    {
        $this->setting(298, 70, self::END);
        $this->days(['2026-10-08' => 139, self::END => 139]);

        $row = $this->row('2026-10-08');
        $this->assertNull($row['rts_pct']);
        $this->assertFalse($row['has_backfill']);
        $this->assertNoSetRtsProfit($row);
    }

    public function test_S_376_the_per_page_breakdown_gives_each_day_its_own_price_setting(): void
    {
        $this->setting(298, 70, '2026-10-05');
        $this->days(['2026-10-03' => 139, '2026-10-04' => 298, '2026-10-08' => 298, self::END => 139]);

        $days = $this->breakdown('2026-10-03');
        $this->assertEqualsWithDelta(70.0, $days['2026-10-08']['rts_pct'], 0.001);
        $this->assertNull($days[self::END]['rts_pct'], 'new price 139: no setting');
        $this->assertNull($days[self::END]['rts_basis']);
        // Before 298's first setting: 298 back-fills from its own row, 139 gets nothing.
        $this->assertEqualsWithDelta(70.0, $days['2026-10-04']['rts_pct'], 0.001);
        $this->assertTrue($days['2026-10-04']['rts_backfilled']);
        $this->assertNull($days['2026-10-03']['rts_pct']);
        $this->assertFalse($days['2026-10-03']['rts_backfilled']);
    }

    public function test_S_376_the_matrix_cell_at_a_new_price_has_no_set_rts(): void
    {
        $this->setting(298, 70, '2026-10-01');
        $this->days(['2026-10-08' => 298, self::END => 139]);
        $this->as();

        $res = $this->get('/owner/private/breakdown?start_date=2026-10-08&end_date=' . self::END)->assertOk();
        $cells = collect($res->viewData('pages'))->keyBy('page_key')[strtolower(self::PAGE)]['cells'];
        $this->assertEqualsWithDelta(70.0, $cells['2026-10-08']['rts_pct'], 0.001);
        $this->assertNull($cells[self::END]['rts_pct']);
        $this->assertNull($cells[self::END]['rts_basis']);
    }

    // ── save ───────────────────────────────────────────────────────────────

    public function test_S_376_saving_299_does_not_touch_or_shadow_the_298_row(): void
    {
        $this->setting(298, 70, self::END);
        $this->days([self::END => 298]);
        $this->as();

        $this->postJson('/owner/private/item-setting', [
            'scope' => 'rts', 'page_name' => self::PAGE, 'item_name' => self::ITEM, 'effective_date' => self::END,
            'mode_cod_int' => 299, 'rts_pct' => 40, 'rts_basis' => 'updated', 'comment' => 'other price',
        ])->assertOk();

        $byPrice = DB::table('page_item_settings')->pluck('rts_pct', 'mode_cod_int')->map(fn ($v) => (float) $v)->all();
        $this->assertSame([298 => 70.0, 299 => 40.0], $byPrice);
        // The 298 row still shows its own 70%, not the newer 299 save next to it.
        $this->assertEqualsWithDelta(70.0, $this->row()['rts_pct'], 0.001);
    }

    // ── 376b: a price is its own offer everywhere ──────────────────────────

    public function test_S_376b_days_at_a_neighbouring_price_are_not_days_of_the_row(): void
    {
        $this->setting(299, 20, '2026-10-01');
        $this->days(['2026-10-07' => 298, '2026-10-08' => 299, self::END => 299]);

        $row = $this->row('2026-10-07');
        $this->assertSame(40, $row['orders'], 'only the two ₱299 days');
        $this->assertSame('2026-10-08', $row['anchor_first_date'], 'the ₱298 day ends the streak');
        $this->assertSame(2, $row['days_running']);
        $this->assertEqualsWithDelta(2 * self::dayProfit(299, 20), $row['projected_profit'], 0.001);
        $this->assertEqualsWithDelta(2 * self::dayProfit(299, 20), $row['projected_profit_last_3d'], 0.001);
    }

    public function test_S_376b_the_matrix_and_the_breakdown_anchor_on_the_exact_price(): void
    {
        $this->setting(299, 20, '2026-10-01');
        $this->days(['2026-10-07' => 298, '2026-10-08' => 299, self::END => 299]);
        $this->as();

        $res = $this->get('/owner/private/breakdown?start_date=2026-10-07&end_date=' . self::END)->assertOk();
        $page = collect($res->viewData('pages'))->keyBy('page_key')[strtolower(self::PAGE)];
        $this->assertSame('2026-10-08', $page['anchor_first_date']);
        $this->assertSame(2, $page['anchor_included_days']);
        $this->assertSame('2026-10-08', $page['cells'][self::END]['anchor_first_date'], 'the cell\'s own anchor stops at the ₱298 day');

        $days = $this->breakdown('2026-10-07');
        $this->assertFalse($days['2026-10-07']['is_anchor']);
        $this->assertTrue($days['2026-10-08']['is_anchor']);
    }

    public function test_S_376b_promo_comes_only_from_the_exact_price(): void
    {
        $this->setting(298, 70, '2026-10-01', 'updated', 'B1T1');
        $this->days(['2026-10-08' => 298, self::END => 299]);

        $this->assertNull($this->row()['promo'], 'the ₱299 row has no promo of its own');

        $days = $this->breakdown('2026-10-08');
        $this->assertSame('B1T1', $days['2026-10-08']['promo']);
        $this->assertNull($days[self::END]['promo']);

        $res = $this->get('/owner/private/breakdown?start_date=2026-10-08&end_date=' . self::END)->assertOk();
        $cells = collect($res->viewData('pages'))->keyBy('page_key')[strtolower(self::PAGE)]['cells'];
        $this->assertSame('B1T1', $cells['2026-10-08']['promo']);
        $this->assertSame('', $cells[self::END]['promo']);
    }

    public function test_S_376b_the_exact_price_promo_still_shows(): void
    {
        $this->setting(298, 70, '2026-10-01', 'updated', 'B1T1');
        $this->days([self::END => 298]);

        $this->assertSame('B1T1', $this->row()['promo']);
    }

    public function test_S_376b_cost_back_fill_is_flagged_on_a_day_without_set_rts(): void
    {
        // Only a ₱298 RTS; the row sells at ₱139. Cost starts on Oct 9, so Oct 8's cost is back-filled.
        DB::table('cogs_ceo')->update(['date' => self::END]);
        $this->setting(298, 70, '2026-10-01');
        $this->days(['2026-10-08' => 139, self::END => 139]);

        $row = $this->row('2026-10-08');
        $this->assertNull($row['rts_pct']);
        $this->assertNoSetRtsProfit($row);
        $this->assertTrue($row['has_backfill']);
        $this->assertSame(['2026-10-08'], $row['backfill_dates']);
        $this->assertSame(['cost'], $row['backfill_fields']);
    }

    public function test_S_376b_a_setting_effective_on_the_partial_date_is_used_for_its_1d(): void
    {
        $this->setting(299, 30, '2026-10-01');
        $this->setting(299, 40, '2026-10-10');
        $this->days([self::END => 299, '2026-10-10' => 299]);

        $row = $this->row(self::END, self::END, '&partial_date=2026-10-10');
        $this->assertEqualsWithDelta(30.0, $row['rts_pct'], 0.001, 'the cell stays as of the end date');
        $this->assertEqualsWithDelta(self::dayProfit(299, 40), $row['projected_profit_last_day'], 0.001);
    }

    public function test_S_376_the_matrix_one_item_only_filter_hides_a_cell_one_peso_off(): void
    {
        $this->setting(299, 20, '2026-10-01');
        $this->days(['2026-10-08' => 298, self::END => 299]);
        $this->as();

        $html = $this->get('/owner/private/breakdown?start_date=2026-10-08&end_date=' . self::END)->assertOk()->getContent();
        // One cell per day: the ₱299 end day is the current offer, the ₱298 day is filtered out by "1 ITEM ONLY".
        $this->assertSame(1, substr_count($html, ":class=\"vis.one_item_only && !true ? 'cell-filtered' : ''\""));
        $this->assertSame(1, substr_count($html, ":class=\"vis.one_item_only && !false ? 'cell-filtered' : ''\""));
    }

    public function test_S_376_the_breakdown_promo_passes_over_an_empty_promo_row_at_the_price(): void
    {
        // ₱299: a promo on Oct 1, then an RTS-only save on Oct 5 with an empty promo. The day keeps the Oct 1 promo,
        // as the main view does.
        $this->setting(299, 20, '2026-10-01', 'updated', 'B1T1');
        $this->setting(299, 25, '2026-10-05', 'updated', '');
        $this->days([self::END => 299]);

        $this->assertSame('B1T1', $this->row()['promo']);
        $this->assertSame('B1T1', $this->breakdown(self::END)[self::END]['promo']);
    }
}

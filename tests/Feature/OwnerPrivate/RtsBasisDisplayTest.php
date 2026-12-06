<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\ItemAliasResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 358, RB2: anyone who can view /owner/private sees the basis next to each RTS% value
 * (main table, breakdown matrix, per-page breakdown). A value saved before 358 and the default
 * RTS (no setting) show no tag. The basis never changes a number. Also checks that every save
 * path in the views sends the picked basis (RB1, client side).
 */
class RtsBasisDisplayTest extends MacroOutputTestCase
{
    private const ITEM = '1 x Zorblat Lamp';

    /** page label => basis of its one RTS setting ('none' = no setting at all, so the default RTS). */
    private const PAGES = [
        'Pahina Updated'     => 'updated',
        'Pahina Placeholder' => 'placeholder',
        'Pahina Old'         => null,
        'Pahina Default'     => 'none',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->artisan('migrate', [
            '--path'  => [
                'database/migrations/2026_05_04_000001_create_page_item_settings_log_table.php',
                'database/migrations/2026_12_06_358000_add_rts_basis_to_page_item_settings.php',
            ],
            '--force' => true,
        ]);

        foreach (self::PAGES as $label => $basis) {
            DB::table('daily_page_primary_item')->insert([
                'ts_date' => self::DAY, 'page_label' => $label, 'page_key' => strtolower($label),
                'primary_item' => self::ITEM, 'primary_item_key' => ItemAliasResolver::normalize(self::ITEM),
                'primary_orders' => 10, 'total_orders_all' => 10, 'primary_mode_cod' => 599,
            ]);
            DB::table('macro_output')->insert(array_map(fn ($i) => [
                'PAGE' => $label, 'ITEM_NAME' => self::ITEM, 'STATUS' => 'Proceed', 'COD' => '599', 'ts_date' => self::DAY,
            ], range(0, 9)));
            DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'page_name' => $label, 'amount_spent_php' => '1000']);
            if ($basis !== 'none') {
                DB::table('page_item_settings')->insert([
                    'page_name' => $label, 'item_name' => self::ITEM, 'rts_pct' => 25, 'rts_basis' => $basis,
                    'effective_date' => '2026-10-05', 'comment' => 'set', 'promo' => '', 'mode_cod_int' => 599,
                ]);
            }
        }
        DB::table('cogs')->insert(['item_name' => self::ITEM, 'date' => '2026-10-01', 'unit_cost' => 170]);
    }

    private function summaryRows(string $role = 'CEO'): array
    {
        $email = strtolower(str_replace([' ', '-'], '', $role)) . '-viewer@example.test';
        $this->actingAs(\App\Models\User::where('email', $email)->first() ?? $this->user($role, $email));

        $rows = $this->getJson('/owner/private/item-summary?start_date=' . self::DAY . '&end_date=' . self::DAY . '&refresh=1')
            ->assertOk()->json('rows');

        return array_column($rows, null, 'page_key');
    }

    public function test_S_358_RB2_the_main_table_row_carries_the_basis_of_its_rts_setting(): void
    {
        foreach (['CEO', 'Marketing - OIC', 'Marketing'] as $role) {
            $rows = $this->summaryRows($role);

            $this->assertSame('updated', $rows['pahina updated']['rts_basis'], $role);
            $this->assertSame('placeholder', $rows['pahina placeholder']['rts_basis'], $role);
            // Saved before spec 358: no tag, never a guess.
            $this->assertSame(25.0, (float) $rows['pahina old']['rts_pct'], $role);
            $this->assertNull($rows['pahina old']['rts_basis'], $role);
            // No setting: the default RTS is not a saved setting, so no tag.
            $this->assertNull($rows['pahina default']['rts_pct'], $role);
            $this->assertNull($rows['pahina default']['rts_basis'], $role);
        }
    }

    public function test_S_358_RB2_the_basis_changes_no_number(): void
    {
        $before = $this->summaryRows();
        DB::table('page_item_settings')->update(['rts_basis' => 'placeholder']);
        $after = $this->summaryRows();
        DB::table('page_item_settings')->update(['rts_basis' => null]);
        $untagged = $this->summaryRows();

        $strip = function (array $rows): array {
            foreach ($rows as &$r) unset($r['rts_basis']);
            return $rows;
        };
        $this->assertNotSame($before['pahina updated']['rts_basis'], $after['pahina updated']['rts_basis']);
        $this->assertEquals($strip($before), $strip($after));
        $this->assertEquals($strip($before), $strip($untagged));
    }

    public function test_S_358_RB2_the_matrix_shows_short_pills_with_the_full_word_on_hover(): void
    {
        $this->actingAs($this->user('Marketing', 'mkt@example.test'));

        $res = $this->get('/owner/private/breakdown?start_date=' . self::DAY . '&end_date=' . self::DAY)->assertOk();
        $pages = collect($res->viewData('pages'))->keyBy('page_key');
        $this->assertSame('updated', $pages['pahina updated']['cells'][self::DAY]['rts_basis']);
        $this->assertSame('placeholder', $pages['pahina placeholder']['cells'][self::DAY]['rts_basis']);
        $this->assertNull($pages['pahina old']['cells'][self::DAY]['rts_basis']);

        $html = $res->getContent();
        $this->assertSame(1, substr_count($html, 'class="rts-basis rts-basis-updated" title="Updated: based on data">Upd</span>'));
        $this->assertSame(1, substr_count($html, 'class="rts-basis rts-basis-placeholder" title="Placeholder: no data yet, not real data">Plc</span>'));
    }

    public function test_S_358_RB2_the_per_page_breakdown_gives_each_day_the_basis_of_its_rts(): void
    {
        // A day before the first setting (Oct 5), so its RTS is back-filled.
        DB::table('daily_page_primary_item')->insert([
            'ts_date' => '2026-10-03', 'page_label' => 'Pahina Placeholder', 'page_key' => 'pahina placeholder',
            'primary_item' => self::ITEM, 'primary_item_key' => ItemAliasResolver::normalize(self::ITEM),
            'primary_orders' => 4, 'total_orders_all' => 4, 'primary_mode_cod' => 599,
        ]);
        $this->actingAs($this->user());
        $get = fn (string $page) => collect($this->getJson('/owner/private/page-range-breakdown?page_key=' . urlencode($page)
            . '&start_date=2026-10-03&end_date=' . self::DAY)->assertOk()->json('rows'))->keyBy('date');

        $days = $get('pahina placeholder');
        $this->assertSame('placeholder', $days[self::DAY]['rts_basis']);
        // Before the first setting the RTS is back-filled from it, so it shows that setting's basis.
        $this->assertTrue($days['2026-10-03']['rts_backfilled'] ?? false);
        $this->assertSame('placeholder', $days['2026-10-03']['rts_basis']);

        $this->assertSame('updated', $get('pahina updated')[self::DAY]['rts_basis']);
        $this->assertNull($get('pahina old')[self::DAY]['rts_basis']);
    }

    // ── The views: the tag markup and the picker on every save path ────────

    private static function viewSource(string $name): string
    {
        return file_get_contents(resource_path('views/owner/' . $name . '.blade.php'));
    }

    public function test_S_358_RB2_the_main_table_and_per_page_breakdown_draw_the_full_word_tags(): void
    {
        foreach (['private', 'private-breakdown'] as $view) {
            $src = self::viewSource($view);
            $this->assertStringContainsString("rts-basis-updated", $src, $view);
            $this->assertStringContainsString("rts-basis-placeholder", $src, $view);
            $this->assertStringContainsString('Placeholder: no data yet, not real data', $src, $view);
        }
    }

    public static function savePaths(): array
    {
        return [
            'RTS modal on /owner/private' => ['private'],
            'breakdown matrix modal'      => ['private-breakdown-matrix'],
            'per-page breakdown edit'     => ['private-breakdown'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('savePaths')]
    public function test_S_358_RB1_every_live_save_path_has_the_picker_checks_it_and_sends_it(string $view): void
    {
        $src = self::viewSource($view);

        // Two choices, nothing picked when the editor opens.
        $this->assertStringContainsString('value="updated"', $src);
        $this->assertStringContainsString('value="placeholder"', $src);
        $this->assertMatchesRegularExpression("#rts_basis:\s*''#", $src);
        // The client refuses a typed RTS without a basis, like a missing comment, and sends the pick.
        $this->assertStringContainsString('Pick a basis: Updated or Placeholder.', $src);
        $this->assertMatchesRegularExpression("#fd\.append\('rts_basis',#", $src);
    }
}

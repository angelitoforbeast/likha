<?php

namespace Tests\Feature\OwnerPrivate;

use App\Http\Controllers\OwnerColumnSettingsController;
use App\Services\ItemAliasResolver;
use App\Support\OwnerPrivateColumns;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 386: the Adspent (1D) column of the /owner/private Page Summary (`adspent_1d`, row field `adspent_last_day`):
 * the ad spend of the 1D day (the range's end date, or ?partial_date=), the same spend PROF(1D) subtracts.
 * Same sqlite setup as ItemSummaryProfitMTest (spec 024), whose brief values the PROF(1D) checks reuse.
 */
class AdspentOneDayTest extends OwnerPrivateTestCase
{
    private const START = '2026-10-08';
    private const END = '2026-10-09';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->string('ITEM_NAME')->nullable();
            $t->string('STATUS')->nullable();
            $t->string('COD')->nullable();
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
            $t->date('effective_date');
            $t->string('comment')->nullable();
            $t->string('item_value_comment')->nullable();
            $t->string('promo')->nullable();
            $t->integer('mode_cod_int')->nullable();
            $t->timestamps();
        });
        Schema::create('cogs_ceo', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('item_name');
            $t->decimal('unit_cost', 12, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('supply_excluded_pages', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        DB::table('fee_settings')->insert([
            'setting_key' => 'shipping_fee_per_order', 'setting_value' => 33, 'effective_date' => '2025-01-01',
            'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
            'database/migrations/2026_10_14_100000_seed_shipping_fee_per_order_m.php',
        ]);
    }

    /**
     * One page with one item. $days: date => [orders, proceed, price, ads]; ads null = no ad row that day.
     * RTS% and cogs effective from 2026-10-01 (as in ItemSummaryProfitMTest).
     */
    private function page(string $label, string $item, array $days, ?float $rts = 30, float $cogsCeo = 180, float $cogs = 170): void
    {
        foreach ($days as $d => [$orders, $proceed, $price, $ads]) {
            DB::table('daily_page_primary_item')->insert([
                'ts_date' => $d, 'page_label' => $label, 'page_key' => strtolower($label),
                'primary_item' => $item, 'primary_item_key' => ItemAliasResolver::normalize($item),
                'primary_orders' => $orders, 'total_orders_all' => $orders, 'primary_mode_cod' => $price,
            ]);
            DB::table('macro_output')->insert(array_map(fn ($i) => [
                'PAGE' => $label, 'ITEM_NAME' => $item, 'STATUS' => $i < $proceed ? 'Proceed' : 'Pending',
                'COD' => (string) $price, 'ts_date' => $d,
            ], range(0, $orders - 1)));
            if ($ads !== null) {
                DB::table('ads_manager_reports')->insert(['day' => $d, 'page_name' => $label, 'amount_spent_php' => (string) $ads]);
            }
        }
        if ($rts !== null) {
            DB::table('page_item_settings')->insert([
                'page_name' => $label, 'item_name' => $item, 'rts_pct' => $rts, 'effective_date' => '2026-10-01',
                'comment' => '', 'item_value_comment' => '', 'promo' => '', 'mode_cod_int' => (int) round(reset($days)[2]),
            ]);
        }
        DB::table('cogs_ceo')->insert(['item_name' => $item, 'date' => '2026-10-01', 'unit_cost' => $cogsCeo]);
        DB::table('cogs')->insert(['item_name' => $item, 'date' => '2026-10-01', 'unit_cost' => $cogs]);
    }

    /** The payload rows keyed by page_key. */
    private function rows(array $query = [], string $role = 'CEO'): array
    {
        $email = strtolower(str_replace([' ', '-'], '', $role)) . '@example.test';
        $this->actingAs(\App\Models\User::where('email', $email)->first() ?? $this->user($role, $email));
        $res = $this->getJson('/owner/private/item-summary?' . http_build_query($query + ['start_date' => self::START, 'end_date' => self::END]))->assertOk();

        return array_column($res->json('rows'), null, 'page_key');
    }

    private function saveCols(array $value): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'owner_private_cols'], ['value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }

    // ── A.1 the end date's spend ────────────────────────────────────────────

    public function test_S_386_A_1_adspent_1d_is_the_end_dates_spend_and_zero_without_spend_that_day(): void
    {
        // Pahina Alpha: the brief's page A on the end date (50 proceed × ₱599, RTS 30%, ads 4,000), and ₱1,000 the day before.
        $this->page('Pahina Alpha', '1 x Zorblat Lamp', [
            self::START => [10, 10, 599, 1000],
            self::END   => [50, 50, 599, 4000],
        ]);
        // Pahina Beta: orders both days, ad spend only on the first day.
        $this->page('Pahina Beta', '1 x Quillex Fan', [
            self::START => [5, 5, 799, 700],
            self::END   => [6, 6, 799, null],
        ], 0, 250, 240);

        $rows = $this->rows();
        $a = $rows['pahina alpha'];
        $b = $rows['pahina beta'];

        $this->assertEqualsWithDelta(5000.0, $a['adspent'], 0.001, 'Adspent is the whole range');
        $this->assertEqualsWithDelta(4000.0, $a['adspent_last_day'], 0.001, 'Adspent (1D) is the end date only');
        $this->assertSame(50, $a['orders_last_day']);
        // PROF(1D) of the brief (8,662.788) subtracts exactly this spend: before ads it is 12,662.788.
        $this->assertEqualsWithDelta(8662.788, $a['projected_profit_last_day'], 0.001);
        $this->assertEqualsWithDelta(12662.788, $a['projected_profit_last_day'] + $a['adspent_last_day'], 0.001);

        $this->assertEqualsWithDelta(700.0, $b['adspent'], 0.001);
        $this->assertSame(0.0, (float) $b['adspent_last_day'], 'no spend on the end date: 0, shown as ₱0.00 like Adspent');
        $this->assertSame(6, $b['orders_last_day']);

        // Marketing gets the same field (not a CEO-only figure).
        $this->assertEqualsWithDelta(4000.0, $this->rows([], 'Marketing Staff 1')['pahina alpha']['adspent_last_day'], 0.001);
    }

    public function test_S_386_A_1_the_page_cell_and_total_use_the_adspent_format(): void
    {
        $this->actingAs($this->user());
        $html = $this->get('/owner/private')->assertOk()->getContent();

        $this->assertStringContainsString("{ id:'adspent', label:'Adspent', sort:'adspent', align:'center', minw:90 },\n"
            . "          { id:'adspent_1d', label:'Adspent (1D)', sort:'adspent_last_day', align:'center', minw:90 },", $html);
        $this->assertStringContainsString("<template x-if=\"col.id==='adspent_1d'\">\n"
            . '                    <span style="color:#111;font-weight:500;" x-text="money(row.adspent_last_day)"></span>', $html);
        $this->assertStringContainsString('<span x-text="money(tot().adspent_last_day)"></span>', $html);
        $this->assertStringContainsString('t.adspent_last_day += Number(r.adspent_last_day ||0);', $html);
    }

    // ── A.2 the partial date ────────────────────────────────────────────────

    public function test_S_386_A_2_with_a_partial_date_it_is_the_partial_dates_spend_that_prof_1d_used(): void
    {
        // ItemSummaryProfitMTest's page D: PROF(1D) on the partial date 2026-10-10 is 9,156.27648 with ₱3,000 ads.
        $this->page('Pahina Delta', '1 x Zorblat Lamp', [
            self::END    => [50, 40, 599, 2000],
            '2026-10-10' => [60, 48, 599, 3000],
        ]);
        $rows = $this->rows(['start_date' => self::END, 'end_date' => self::END, 'partial_date' => '2026-10-10']);
        $d = $rows['pahina delta'];

        $this->assertEqualsWithDelta(3000.0, $d['adspent_last_day'], 0.001);
        $this->assertEqualsWithDelta(9156.27648, $d['projected_profit_last_day'], 0.001);
        $this->assertEqualsWithDelta(12156.27648, $d['projected_profit_last_day'] + $d['adspent_last_day'], 0.001, 'the spend PROF(1D) subtracted');

        // A partial date inside the range: that day's spend, not the end date's.
        $this->page('Pahina Foxtrot', '1 x Brindle Cup', [
            self::START => [4, 4, 399, 650],
            self::END   => [4, 4, 399, 800],
        ]);
        // A page with no slice on that partial date: its 1D is reset to 0, spend included.
        $this->page('Pahina Golf', '1 x Quillex Fan', [self::END => [8, 8, 799, 900]], 0, 250, 240);
        $rows = $this->rows(['partial_date' => self::START, 'refresh' => 1]);   // refresh: the days' ad spend is kept per day (SummaryDays)
        $this->assertEqualsWithDelta(650.0, $rows['pahina foxtrot']['adspent_last_day'], 0.001);
        $this->assertSame(4, $rows['pahina foxtrot']['orders_last_day']);
        $this->assertEqualsWithDelta(900.0, $rows['pahina golf']['adspent'], 0.001);
        $this->assertSame(0.0, (float) $rows['pahina golf']['adspent_last_day']);
        $this->assertSame(0, $rows['pahina golf']['orders_last_day']);
    }

    // ── A.3 sorting ─────────────────────────────────────────────────────────

    public function test_S_386_A_3_the_column_sorts_by_the_last_day_spend(): void
    {
        $col = collect(OwnerPrivateColumns::COLUMNS)->firstWhere('id', 'adspent_1d');
        $this->assertSame('adspent_last_day', $col['sort']);

        // Range spend and last-day spend order the pages differently.
        $this->page('Pahina One', '1 x Zorblat Lamp', [self::START => [3, 3, 599, 9000], self::END => [3, 3, 599, 100]]);
        $this->page('Pahina Two', '1 x Quillex Fan', [self::START => [3, 3, 799, 10], self::END => [3, 3, 799, 2500]]);
        $this->page('Pahina Three', '1 x Brindle Cup', [self::START => [3, 3, 399, 50], self::END => [3, 3, 399, 700]]);
        $this->actingAs($this->user());
        $res = $this->getJson('/owner/private/item-summary?' . http_build_query(['start_date' => self::START, 'end_date' => self::END]))->assertOk();
        $html = $this->get('/owner/private')->assertOk()->getContent();
        self::evidence($html, $res->getContent());

        // The page's own sortedRows() (from the rendered page) run in Node on these rows, as a header click does (sb(col.sort)).
        $this->assertSame(['pahina two', 'pahina three', 'pahina one'], $this->sortInPage($html, $res->json('rows'), 'adspent_last_day', 'desc'));
        $this->assertSame(['pahina one', 'pahina three', 'pahina two'], $this->sortInPage($html, $res->json('rows'), 'adspent_last_day', 'asc'));
        $this->assertSame(['pahina one', 'pahina two', 'pahina three'], $this->sortInPage($html, $res->json('rows'), 'adspent', 'desc'));
    }

    /** page_keys in the order the rendered page's sortedRows() gives for sortCol/sortDir. */
    private function sortInPage(string $html, array $rows, string $sortCol, string $sortDir): array
    {
        $node = (new \Symfony\Component\Process\ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $a = strpos($html, 'sortedRows(){');
        $b = strpos($html, "\n      },\n", (int) $a);
        $this->assertNotFalse($a);
        $this->assertNotFalse($b);
        $js = 'const o = { sortCol: ' . json_encode($sortCol) . ', sortDir: ' . json_encode($sortDir) . ",\n"
            . '  filteredRows(){ return ' . json_encode($rows, JSON_UNESCAPED_UNICODE) . "; },\n"
            . "  itemSortCmp(){ return 0; }, tcprFor(){ return null; }, breakevenCppFor(){ return null; },\n"
            . '  ' . substr($html, $a, $b - $a) . "\n  },\n};\n"
            . "console.log(JSON.stringify(o.sortedRows().map(r => r.page_key)));\n";
        $file = tempnam(sys_get_temp_dir(), 'spec386') . '.cjs';
        file_put_contents($file, $js);
        $p = new \Symfony\Component\Process\Process([$node, $file]);
        $p->run();
        @unlink($file);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true);
    }

    /** SPEC386_EVIDENCE=<dir>: writes the rendered page and its item-summary payload there (the result's evidence). */
    private static function evidence(string $html, string $json): void
    {
        $dir = getenv('SPEC386_EVIDENCE');
        if (!$dir) return;
        @mkdir($dir, 0777, true);
        file_put_contents($dir . '/owner-private.html', $html);
        file_put_contents($dir . '/item-summary.json', $json);
    }

    // ── A.4 settings ────────────────────────────────────────────────────────

    public function test_S_386_A_4_in_the_catalog_after_adspent_on_for_ceo_off_for_roles_until_ticked(): void
    {
        $ids = array_column(OwnerColumnSettingsController::CATALOG['owner_private'], 'id');
        $this->assertSame('adspent_1d', $ids[array_search('adspent', $ids, true) + 1]);
        $c = collect(OwnerPrivateColumns::COLUMNS);
        $this->assertSame([$c->firstWhere('id', 'adspent')['align'], $c->firstWhere('id', 'adspent')['minw']],
            [$c->firstWhere('id', 'adspent_1d')['align'], $c->firstWhere('id', 'adspent_1d')['minw']]);
        $this->assertSame('Adspent (1D)', $c->firstWhere('id', 'adspent_1d')['label']);

        $ctl = new OwnerColumnSettingsController();
        // Nothing saved: on for the CEO, off for the roles.
        $this->assertContains('adspent_1d', OwnerColumnSettingsController::DEFAULT_VISIBLE['owner_private']);
        $this->assertNotContains('adspent_1d', $ctl->loadConfig('owner_private', 'CEO')['hidden']);
        foreach (OwnerColumnSettingsController::NON_CEO_ROLES as $role) {
            $this->assertContains('adspent_1d', $ctl->loadConfig('owner_private', $role)['hidden'], $role);
            $this->assertNotContains('adspent_1d', $ctl->loadConfigMatrix('owner_private')['visible_by_role'][$role], $role);
        }

        // A config saved before the column (the live order is a saved one): right after adspent, not at the end;
        // the CEO sees it, the roles still opt in.
        $saved = ['order' => ['days_running', 'orders', 'adspent', 'orders_1d', 'cpp', 'claude_action'], 'hidden' => ['cpp'],
            'visible_by_role' => ['Marketing Staff 1' => ['adspent', 'orders'], 'Marketing - OIC' => ['adspent']]];
        $this->saveCols($saved);
        $order = $ctl->loadConfig('owner_private', 'CEO')['order'];
        $this->assertSame(['days_running', 'orders', 'adspent', 'adspent_1d', 'orders_1d', 'cpp'], array_slice($order, 0, 6));
        $this->assertSame($order, $ctl->loadConfigMatrix('owner_private')['order'], 'the settings page shows the same order');
        $this->assertNotContains('adspent_1d', $ctl->loadConfig('owner_private', 'CEO')['hidden']);
        $this->assertContains('adspent_1d', $ctl->loadConfig('owner_private', 'Marketing Staff 1')['hidden']);
        $this->assertContains('adspent_1d', $ctl->loadConfig('owner_private', 'Marketing - OIC')['hidden']);

        // Ticked for Marketing on the settings page: Marketing sees it, OIC still does not.
        $this->actingAs($this->user());
        $this->postJson('/owner/column-settings/save', ['table' => 'owner_private',
            'visible_by_role' => ['Marketing Staff 1' => ['adspent', 'adspent_1d', 'orders'], 'Marketing - OIC' => ['adspent']]])->assertOk();
        $this->assertNotContains('adspent_1d', $ctl->loadConfig('owner_private', 'Marketing Staff 1')['hidden']);
        $this->assertContains('adspent_1d', $ctl->loadConfig('owner_private', 'Marketing - OIC')['hidden']);
        $this->assertSame('adspent_1d', $ctl->loadConfig('owner_private', 'CEO')['order'][3], 'the order is kept on a role save');

        // The settings page lists it with its label and role checkboxes (catalog-driven).
        $html = $this->get('/owner/column-settings/owner-private')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/const COL_CATALOG\s*=\s*(\{.*\});/', $html, $m));
        $this->assertContains('adspent_1d', array_column(json_decode($m[1], true)['owner_private'], 'id'));
    }

    // ── A.5 conditional formatting ──────────────────────────────────────────

    public function test_S_386_A_5_a_conditional_format_rule_formats_and_references_adspent_1d(): void
    {
        $this->actingAs($this->user());
        $res = $this->postJson(route('owner.column-settings.col-format'), ['table' => 'owner_private', 'groups' => [
            // Formats the column itself against a number.
            ['cols' => ['adspent_1d'], 'rules' => [['op' => '>', 'value' => 5000, 'bg' => '#fee2e2']]],
            // Another column's rule referencing it.
            ['cols' => ['adspent'], 'rules' => [['op' => '>', 'value' => ['type' => 'ref', 'table' => 'owner_private', 'col' => 'adspent_1d'], 'bg' => '#dcfce7']]],
        ]])->assertOk();
        $this->assertSame(5000.0, (float) $res->json('byCol.adspent_1d.0.value'));
        $this->assertSame(['type' => 'ref', 'table' => 'owner_private', 'col' => 'adspent_1d'], $res->json('byCol.adspent.0.value'));

        $byCol = (new OwnerColumnSettingsController())->loadColFormat('owner_private')['byCol'];
        $this->assertSame(5000.0, (float) $byCol['adspent_1d'][0]['value']);
        $this->assertSame('adspent_1d', $byCol['adspent'][0]['value']['col']);

        // The page reads the cell's value (and a ref's value) through cellValueFor: the row's adspent_last_day.
        $html = $this->get('/owner/private')->assertOk()->getContent();
        $this->assertStringContainsString("case 'adspent_1d':    return row.adspent_last_day;", $html);
        $this->assertStringContainsString('"adspent_1d":[', $html, 'the rules reach the page');
    }
}

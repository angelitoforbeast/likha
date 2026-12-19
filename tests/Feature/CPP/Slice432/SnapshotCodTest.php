<?php

namespace Tests\Feature\CPP\Slice432;

use App\Models\User;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\SiteRead\Pages\MarketingPagesTestCase;

/**
 * Spec 432: the CPP Snapshot popup (/ads_manager/cpp/timeline/detail) shows each page's COD, saved with the snapshot
 * (cpp_snapshots.cods) or, for an old snapshot saved before the column, filled from that day's orders and marked; the
 * timeline has a "← Back to CPP" button at the top.
 *
 * The made-up world of MarketingPagesTestCase (clock 2026-12-05 10:00 Manila, so a save is Dec 5's 10AM snapshot):
 * Shop A orders COD 499 (Dec 4 one, Dec 5 two), Shop B one COD 899 order on Dec 4; an old Dec 4 10AM snapshot of Shop A.
 */
class SnapshotCodTest extends MarketingPagesTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_19_432000_add_cods_to_cpp_snapshots.php';
    private const STAFF_B = 520; // Marketing in team B (Shop B); MARKETING (502) is in team A (Shop A)
    private const MARK = "Not saved with this snapshot — the day's CODs from orders";

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [self::MIGRATION], '--force' => true]);
    }

    private function detail(string $date = '2026-12-04', string $bucket = '10AM', int $user = self::CEO): array
    {
        return $this->webJson("/ads_manager/cpp/timeline/detail?date={$date}&bucket={$bucket}", $user)->assertOk()->json();
    }

    /** @return array<string, array{0: ?string, 1: ?bool}> page => [cods, cods_from_orders] */
    private function cods(array $detail): array
    {
        $out = [];
        foreach ($detail['rows'] as $r) $out[$r['page_name']] = [$r['cods'] ?? null, $r['cods_from_orders'] ?? null];

        return $out;
    }

    /** The statements a request sent to a table ("from "macro_output""). */
    private function queriesOn(callable $work, string $table): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $n = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "' . $table . '"')));
        DB::disableQueryLog();

        return $n;
    }

    private function snapshotRow(string $day, string $bucket, string $page, float $spent, int $orders, ?string $cods): void
    {
        $this->snapshot($day, $bucket, $page, $spent, $orders, $day . ' 10:05:00');
        DB::table('cpp_snapshots')->where(['snapshot_date' => $day, 'snapshot_bucket' => $bucket, 'page_name' => $page])->update(['cods' => $cods]);
    }

    public function test_S_432_1_a_new_snapshot_saves_the_days_cods_like_the_item_names(): void
    {
        $this->order('Shop A', '2026-12-05', '09:50', 'a1', 'Gil Buyer', 'Tripod', '599');

        $this->actingAs(User::findOrFail(self::CEO))->postJson('/ads_manager/cpp/snapshot')->assertOk()
            ->assertJson(['snapshot_date' => '2026-12-05', 'snapshot_bucket' => '10AM']);
        $saved = DB::table('cpp_snapshots')->where(['snapshot_date' => '2026-12-05', 'snapshot_bucket' => '10AM'])->pluck('cods', 'page_name')->all();
        $this->assertSame(['Shop A' => '499, 599', 'Shop B' => ''], $saved, 'unique values in the order of the orders; no orders = an empty saved value');

        // A re-save of the same bucket (the update path) stores the new list.
        $this->order('Shop A', '2026-12-05', '09:55', 'a1', 'Hana Buyer', 'Tripod', '699');
        $this->postJson('/ads_manager/cpp/snapshot')->assertOk();
        $this->assertSame('499, 599, 699', DB::table('cpp_snapshots')->where(['snapshot_date' => '2026-12-05', 'snapshot_bucket' => '10AM', 'page_name' => 'Shop A'])->value('cods'));
        $this->assertSame('Tripod', DB::table('cpp_snapshots')->where(['snapshot_date' => '2026-12-05', 'snapshot_bucket' => '10AM', 'page_name' => 'Shop A'])->value('item_names'));
    }

    public function test_S_432_2_the_popup_shows_a_saved_cod_as_saved_and_reads_no_orders(): void
    {
        DB::table('cpp_snapshots')->where(['snapshot_date' => '2026-12-04', 'snapshot_bucket' => '10AM'])->update(['cods' => '399, 449']);

        $n = $this->queriesOn(fn () => $this->assertSame(['Shop A' => ['399, 449', false]], $this->cods($this->detail())), 'macro_output');
        $this->assertSame(0, $n, 'every row has its saved COD: no order read');
    }

    public function test_S_432_3_an_old_snapshot_gets_the_days_cods_from_orders_marked(): void
    {
        $this->order('Shop A', '2026-12-04', '09:00', null, 'Ivy Buyer', 'Tripod', '549');
        $this->order('Shop A', '2026-12-05', '09:00', null, 'Next Day', 'Tripod', '999'); // another day: not taken

        $n = $this->queriesOn(fn () => $this->assertSame(['Shop A' => ['499, 549', true]], $this->cods($this->detail())), 'macro_output');
        $this->assertSame(1, $n, 'one read of the day\'s orders per popup');
    }

    public function test_S_432_4_a_page_with_no_orders_that_day_has_no_cod(): void
    {
        $this->snapshotRow('2026-12-05', '10AM', 'Shop B', 0, 0, null);   // old row; Shop B has no Dec 5 order
        $this->snapshotRow('2026-12-05', '10AM', 'Shop Z', 10, 0, null);  // old row; no ads or orders at all that day
        $this->snapshotRow('2026-12-05', '10AM', 'Shop A', 170, 2, '');   // saved with no CODs

        $this->assertSame(['Shop A' => ['', false], 'Shop B' => ['', true], 'Shop Z' => ['', true]], $this->cods($this->detail('2026-12-05')));
    }

    public function test_S_432_5_saved_values_win_and_only_the_missing_ones_are_filled(): void
    {
        $this->snapshotRow('2026-12-04', '10AM', 'Shop B', 90, 1, null);
        DB::table('cpp_snapshots')->where(['snapshot_date' => '2026-12-04', 'page_name' => 'Shop A', 'snapshot_bucket' => '10AM'])->update(['cods' => '399']);

        $n = $this->queriesOn(fn () => $this->assertSame(['Shop A' => ['399', false], 'Shop B' => ['899', true]], $this->cods($this->detail())), 'macro_output');
        $this->assertSame(1, $n);
    }

    public function test_S_432_6_the_popup_table_has_cod_after_item_names_and_copy_takes_it(): void
    {
        $html = $this->web('/ads_manager/cpp/timeline')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<table class="tl-detail-table" id="tlDetailTable">(.*?)</table>#s', $html, $t));
        [$head, $body, $foot] = [$this->between($t[1], 'thead'), $this->between($t[1], 'tbody'), $this->between($t[1], 'tfoot')];

        preg_match_all('#<th\b[^>]*>([^<]*)</th>#', $head, $ths);
        $this->assertSame(['Page Name', 'Item Names', 'COD', 'Amount Spent', 'Orders', 'Proceed', 'CPP', 'CPI', 'CPM', 'TCPR%'], $ths[1]);
        $this->assertStringContainsString('@click="sortModal(9)"', $this->nth($head, 'th', 2), 'the COD header sorts like the others');
        $this->assertStringContainsString(':aria-sort="modalAria(9)"', $this->nth($head, 'th', 2));

        $cell = $this->nth($body, 'td', 2);
        $this->assertStringContainsString('x-text="r.cods || \'—\'"', $cell, 'no COD: a dash');
        $this->assertStringContainsString("r.cods_from_orders ? 'text-gray-400' : ''", $cell, 'a filled value is gray');
        $this->assertStringContainsString(str_replace("'", "\\'", self::MARK), $cell, 'and says where it came from (a JS string in the attribute)');
        $this->assertSame(10, substr_count($this->nth($body, 'tr', 0), '<td'), 'ten cells in a page row');
        $this->assertStringContainsString('colspan="10"', $body, 'the empty-table row spans the ten columns');
        $this->assertStringNotContainsString('colspan="9"', $body);

        preg_match_all('#<td\b[^>]*>(.*?)</td>#s', $foot, $tds);
        $this->assertCount(10, $tds[0]);
        $this->assertSame(['TOTAL', '', ''], array_map('trim', array_slice($tds[1], 0, 3)), 'the TOTAL row leaves Item Names and COD blank');

        // 📋 Copy takes every th and td of the table, so the COD column is in the copied text.
        $this->assertStringContainsString("Array.from(row.querySelectorAll('th, td'))", $html);
        $this->assertStringContainsString("copyDetail(id = 'tlDetailTable')", $html);
    }

    public function test_S_432_7_the_cod_column_sorts_a_to_z_then_reversed_with_empty_last(): void
    {
        $out = $this->js(<<<'JS'
            await c.openDetail('2026-12-04', '10AM');
            c.sortModal(9); out.asc = [names(), c.modalAria(9), c.modalAria(1)];
            c.sortModal(9); out.desc = [names(), c.modalAria(9)];
            c.sortModal(9); out.off = [names(), c.modalAria(9)];
            JS);

        $this->assertSame([['A', 'D', 'B', 'C'], 'ascending', null], $out['asc'], '499, 599 < 899 < 1299 as numbers in text; empty last');
        $this->assertSame([['B', 'D', 'A', 'C'], 'descending'], $out['desc'], 'reversed, the empty one still last');
        $this->assertSame([['A', 'B', 'C', 'D'], null], $out['off'], 'third click: the original order');
    }

    public function test_S_432_8_a_team_scoped_person_sees_only_their_pages_cods(): void
    {
        $this->teams();
        $this->snapshotRow('2026-12-04', '10AM', 'Shop B', 90, 1, null);

        $a = $this->webJson('/ads_manager/cpp/timeline/detail?date=2026-12-04&bucket=10AM', self::MARKETING)->assertOk();
        $this->assertSame(['Shop A' => ['499', true]], $this->cods($a->json()));
        $this->assertStringNotContainsString('899', $a->getContent(), 'no COD of another team\'s page');

        $b = $this->webJson('/ads_manager/cpp/timeline/detail?date=2026-12-04&bucket=10AM', self::STAFF_B)->assertOk();
        $this->assertSame(['Shop B' => ['899', true]], $this->cods($b->json()));

        $this->assertSame(['Shop A' => ['499', true], 'Shop B' => ['899', true]], $this->cods($this->detail()), 'the CEO sees every page');
    }

    public function test_S_432_10_the_back_button_is_at_the_top_and_goes_to_cpp(): void
    {
        $html = $this->web('/ads_manager/cpp/timeline')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<div class="flex items-center gap-2 mb-3" id="tl-view-toggle">(.*?)</div>#s', $html, $bar));
        $this->assertSame(1, preg_match('#<a href="([^"]+)"\s+class="([^"]+)"[^>]*>\s*← Back to CPP\s*</a>#u', $bar[1], $a), 'in the bar above every view');
        $this->assertSame(route('ads_manager.cpp'), $a[1]);
        $this->assertSame('bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium px-3 py-1.5 rounded shadow-sm transition whitespace-nowrap shrink-0', $a[2], '/cpp\'s View Timeline look, kept on one line on a phone');
        $this->assertLessThan(strpos($html, 'Preset</label>'), strpos($html, '← Back to CPP'), 'above the filters');
        $this->assertStringContainsString('Snapshots auto-save sa <a href="' . route('ads_manager.cpp') . '"', $html, 'the legend link stays');

        $this->web(parse_url($a[1], PHP_URL_PATH))->assertOk();
    }

    public function test_S_432_11_zero_adspent_rows_stay_hidden_from_the_totals_and_get_their_cod(): void
    {
        $this->snapshotRow('2026-12-04', '10AM', 'Shop B', 0, 1, null);

        $d = $this->detail();
        $this->assertSame(1, $d['zero_spent_count']);
        $this->assertEquals(50, $d['totals']['amount_spent'], 'the totals are the ad-spending rows only');
        $this->assertEquals(2, $d['totals']['orders']);
        $this->assertSame(['Shop A' => ['499', true], 'Shop B' => ['899', true]], $this->cods($d), 'the hidden row has its COD when shown');
        $this->assertArrayNotHasKey('cods', $d['totals'], 'no COD total');
    }

    public function test_S_432_12_a_bad_date_reads_no_orders_and_an_hourly_bucket_is_still_refused(): void
    {
        $n = $this->queriesOn(fn () => $this->assertSame([], $this->detail('not-a-date')['rows']), 'macro_output');
        $this->assertSame(0, $n);
        $this->webJson('/ads_manager/cpp/timeline/detail?date=2026-12-04&bucket=H09')->assertStatus(422);
        $this->webJson('/ads_manager/cpp/timeline/detail?date=2026-12-04', self::ENCODER)->assertNotFound();
    }

    public function test_S_432_13_the_migration_adds_a_nullable_last_column_once_and_rolls_back(): void
    {
        $cols = Schema::getColumns('cpp_snapshots');
        $last = end($cols);
        $this->assertSame('cods', $last['name'], 'appended last (no after()), for an instant add on MySQL 8');
        $this->assertTrue($last['nullable']);
        $this->assertNull($last['default']);
        $this->assertNull(DB::table('cpp_snapshots')->where('page_name', 'Shop A')->where('snapshot_bucket', '10AM')->value('cods'), 'old rows are NULL');

        $m = require base_path(self::MIGRATION);
        $m->up(); // a second run changes nothing
        $this->assertSame(1, count(array_filter(Schema::getColumns('cpp_snapshots'), fn ($c) => $c['name'] === 'cods')));
        $m->down();
        $this->assertFalse(Schema::hasColumn('cpp_snapshots', 'cods'));
        $m->down();
        $m->up();
        $this->assertTrue(Schema::hasColumn('cpp_snapshots', 'cods'));
    }

    public function test_S_432_14_without_the_column_the_save_and_the_popup_still_work(): void
    {
        (require base_path(self::MIGRATION))->down();

        $this->actingAs(User::findOrFail(self::CEO))->postJson('/ads_manager/cpp/snapshot')->assertOk()->assertJson(['pages_saved' => 2]);
        $this->assertSame(['Shop A' => ['499', true]], $this->cods($this->detail()), 'filled from the orders, as an old snapshot');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function between(string $html, string $tag): string
    {
        $this->assertSame(1, preg_match("#<{$tag}>(.*?)</{$tag}>#s", $html, $m), $tag);

        return $m[1];
    }

    private function nth(string $html, string $tag, int $i): string
    {
        preg_match_all("#<{$tag}\b.*?</{$tag}>#s", $html, $m);
        $this->assertArrayHasKey($i, $m[0], "{$tag} {$i}");

        return $m[0][$i];
    }

    /** Runs $script in Node with `c` (the page's own cppTimeline()), a fake fetch answering four rows, and `names()`. */
    private function js(string $script): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $page = $this->web('/ads_manager/cpp/timeline')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script>\s*(function cppTimeline\(\)[\s\S]*?)</script>#', $page, $m));
        $js = "require('vm').runInThisContext(require('fs').readFileSync(" . json_encode(public_path('js/cpp-sort.js')) . ", 'utf8'));\n"
            . "require('vm').runInThisContext(" . json_encode($m[1]) . ");\n"
            . <<<'JS'
            const row = (page_name, cods, from) => ({page_name, item_names: 'Tripod', cods, cods_from_orders: from, amount_spent: '10.00', orders: 1,
              proceed_orders: 1, cpp: '10.00', cpi: '1.00', cpm: '1.00', tcpr_pct: '0.0'});
            const rows = () => [row('A', '499, 599', false), row('B', '1299', true), row('C', '', true), row('D', '899', false)];
            globalThis.fetch = async () => ({ok: true, json: async () => ({ok: true, rows: rows(), totals: {amount_spent: 40, orders: 4, proceed_orders: 4, cpp: 10}, zero_spent_count: 0})});
            const c = cppTimeline();
            const names = () => c.modalVisibleRows().map(r => r.page_name);
            const out = {};
            JS
            . "\n(async () => {\n" . $script . "\n})().then(() => console.log(JSON.stringify(out)));\n";
        $file = tempnam(sys_get_temp_dir(), 'cpp432') . '.cjs';
        file_put_contents($file, $js);
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The chart of TeamPagesOnMarketingPagesTest, smaller: team A holds Shop A (MARKETING), team B Shop B (STAFF_B). */
    private function teams(): void
    {
        DB::table('users')->insert(['id' => self::STAFF_B, 'name' => 'Person B', 'email' => 'pb@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employee_profiles')->insert(['user_id' => self::STAFF_B, 'name' => 'Person B', 'role' => 'Marketing Staff 1', 'status' => 'Active']);
        $co = Company::current();
        $box = fn (int $n) => sprintf('b%011d', $n);
        $chart = [
            'v' => OrgChart::VERSION,
            'boxes' => [
                ['id' => $box(1), 'title' => 'CEO', 'parent_id' => null, 'user_id' => self::CEO],
                ['id' => $box(3), 'title' => 'Team A', 'parent_id' => $box(1), 'user_id' => null],
                ['id' => $box(4), 'title' => 'Staff A', 'parent_id' => $box(3), 'user_id' => self::MARKETING],
                ['id' => $box(5), 'title' => 'Team B', 'parent_id' => $box(1), 'user_id' => null],
                ['id' => $box(6), 'title' => 'Staff B', 'parent_id' => $box(5), 'user_id' => self::STAFF_B],
            ],
            'adds' => [],
            'org' => [
                'levels' => OrgChart::DEFAULT_LEVELS,
                'team_level' => OrgChart::DEFAULT_TEAM_LEVEL,
                'roles' => ['CEO' => 'ceo', 'Marketing Staff 1' => 'staff'],
                'boxes' => [
                    $box(3) => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => ['Shop A']]],
                    $box(5) => ['level' => 'team-leader', 'team' => ['name' => 'B', 'pages' => ['Shop B']]],
                ],
                'held' => [],
            ],
        ];
        foreach (["company.{$co}.org_chart" => json_encode($chart), "company.{$co}.org_chart_version" => '1', 'site_identity.enabled' => '1'] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}

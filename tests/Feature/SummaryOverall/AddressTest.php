<?php

namespace Tests\Feature\SummaryOverall;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Spec 461: the filters of /summary/overall live in its address, and the columns of the by-date views. The page's own script
 * runs in node (tests/js/overall-address.cjs) with a stand-in for the address bar, the history and the data requests.
 * Amendment 461-1: the markup and the style that keep the top, the column header and the Total row in view.
 */
class AddressTest extends SummaryOverallTestCase
{
    private const NOW = '2026-10-20T10:00:00';

    /** A page name with every character an address (or the page's own script) treats specially. */
    private const ODD = 'Niña\'s "A&B" #1 + 50% Shop/é';

    /** The data request of the default view: the last 30 days as of NOW. */
    private const LAST_30 = 'page_name=all&start_date=2026-09-21&end_date=2026-10-20';

    private const DEFAULTS = ['page' => 'all', 'view' => 'page', 'start' => '2026-09-21', 'end' => '2026-10-20', 'items' => [], 'allColumns' => false,
        'allRows' => true, 'sort' => '', 'dir' => 'asc'];

    /** The limited columns as saved before the change (no net_profit), in an order of the viewer's own. */
    private const OLD_ORDER = ['net_profit_pct', 'date', 'page', 'settlement', 'adspent', 'orders', 'proceed_cpp', 'shipped', 'avg_delay_days', 'hold', 'rts_pct',
        'actual_rts_pct', 'in_transit_pct', 'tcpr', 'items_with_costs', 'projected_net_profit_pct'];

    private ?string $html = null;

    private function html(): string
    {
        if ($this->html !== null) return $this->html;
        foreach (['Shop A', 'Shop B', self::ODD] as $page) {
            DB::table('ads_manager_reports')->insert(['day' => '2026-10-01', 'page_name' => $page, 'amount_spent_php' => '10']);
        }
        $this->actingAs($this->user());

        return $this->html = $this->get('/summary/overall')->assertOk()->getContent();
    }

    private function row(string $page, array $items, string $date = '2026-10-01 – 2026-10-20'): array
    {
        return ['date' => $date, 'page' => $page, 'is_total' => false, 'items_with_costs' => array_map(fn ($i) => ['label' => $i], $items)];
    }

    private function node(array $command, string $input): string
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('skipped: node not found');
        $process = new Process(['node', ...$command]);
        $process->setInput($input);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));

        return $process->getOutput();
    }

    /** The states after opening $search and after each step. */
    private function visit(string $search, array $steps = [], array $storage = []): array
    {
        $total = ['date' => 'Total', 'page' => 'TOTAL', 'is_total' => true];
        $file = tempnam(sys_get_temp_dir(), 'overall');
        file_put_contents($file, $this->html());
        try {
            $out = $this->node([dirname(__DIR__, 3) . '/tests/js/overall-address.cjs', $file], json_encode(['now' => self::NOW, 'search' => $search,
                'storage' => (object) $storage, 'steps' => $steps, 'rows' => [
                    'all' => [$this->row('Shop A', ['Soap & Co. #2(3)', 'Mug + Lid(1)']), $this->row('Shop B', ['Señor "Cup"']), $total],
                    'all|date' => [$this->row('All Pages', [], '2026-10-20'), $this->row('All Pages', [], '2026-10-19'), $total],
                    'Shop A' => [$this->row('Shop A', ['Mug + Lid(1)'], '2026-10-19'), $total],
                ]], JSON_THROW_ON_ERROR));
        } finally {
            @unlink($file);
        }

        return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertState(array $expected, array $state, string $what = ''): void
    {
        foreach ($expected as $k => $v) $this->assertSame($v, $state[$k], trim("$what $k"));
    }

    // ---- case 9: the address ----

    public function test_case_9_the_plain_address_is_the_default_view_read_once(): void
    {
        $this->assertStringNotContainsString('x-init=', $this->html(), 'Alpine calls init() itself: an x-init would load the data twice');

        [$s] = $this->visit('');
        $this->assertState(self::DEFAULTS + ['address' => '', 'entries' => 1, 'requests' => [self::LAST_30], 'loading' => false], $s);
    }

    public function test_case_9_each_filter_writes_the_address_and_its_default_leaves_it(): void
    {
        $s = $this->visit('', [
            ['setView', 'date'], ['setView', 'page'],
            ['pickPage', 'Shop A'], ['pickPage', 'all'],
            ['set', 'showAllColumns', true], ['set', 'showAllColumns', false],
            ['set', 'showAllRows', false], ['set', 'showAllRows', true],
            ['toggleItem', 'Mug + Lid'], ['toggleItem', 'Soap & Co. #2'], ['setItems', []],
            ['setItems', ['Mug + Lid', 'Señor "Cup"', 'Soap & Co. #2']], ['setItems', []],
            ['sortBy', 'adspent'], ['sortBy', 'adspent'],
        ]);
        $this->assertSame([
            '', '?view=date', '', '?page=Shop+A', '', '?columns=all', '', '?rows=total', '',
            '?item=Mug+%2B+Lid', '?item=Mug+%2B+Lid&item=Soap+%26+Co.+%232', '', '?items=all', '',
            '?sort=adspent', '?sort=adspent&dir=desc',
        ], array_column($s, 'address'));
        $this->assertSame(range(1, 16), array_column($s, 'entries'), 'one history entry per change');
        // Only a page, a range or the switch reads data.
        $this->assertSame([self::LAST_30 . '&view=date'], $s[1]['requests']);
        $this->assertSame([str_replace('all', 'Shop+A', self::LAST_30)], $s[3]['requests']);
        foreach (range(5, 15) as $i) $this->assertSame([], $s[$i]['requests'], "step $i");
    }

    public function test_case_9_a_picked_or_preset_range_is_written_as_dates(): void
    {
        $s = $this->visit('', [['setPreset', 'last_7_days'], ['setPreset', 'last_month'], ['pick', '2026-10-05', '2026-10-06'], ['pick', '2026-10-05', '2026-10-06'],
            ['pick', '2026-10-07']]);
        $this->assertSame(['', '?start=2026-10-14&end=2026-10-20', '?start=2026-09-01&end=2026-09-30', '?start=2026-10-05&end=2026-10-06',
            '?start=2026-10-05&end=2026-10-06', '?start=2026-10-07&end=2026-10-07'], array_column($s, 'address'));
        $this->assertSame(['', 'last_7_days', 'last_month', '', '', ''], array_column($s, 'preset'));
        $this->assertSame(['page_name=all&start_date=2026-09-01&end_date=2026-09-30'], $s[2]['requests']);
        $this->assertSame([], $s[4]['requests'], 'the picker closed without a change');
    }

    public function test_case_9_an_address_opens_its_view_with_one_request(): void
    {
        $address = '?page=Shop+A&start=2026-10-01&end=2026-10-20&item=Mug+%2B+Lid&columns=all&rows=total&sort=net_profit&dir=desc';
        [$s] = $this->visit($address);
        $this->assertState(['address' => $address, 'entries' => 1, 'requests' => ['page_name=Shop+A&start_date=2026-10-01&end_date=2026-10-20'], 'page' => 'Shop A',
            'start' => '2026-10-01', 'end' => '2026-10-20', 'items' => ['Mug + Lid'], 'allColumns' => true, 'allRows' => false, 'sort' => 'net_profit', 'dir' => 'desc',
            'preset' => 'this_month', 'picker' => '2026-10-01 to 2026-10-20', 'dateLabel' => "Oct 1, 2026 \u{2013} Oct 20, 2026"], $s);

        [$s] = $this->visit('?start=2026-10-19&end=2026-10-20&view=date');
        $this->assertState(['view' => 'date', 'entries' => 1, 'requests' => ['page_name=all&start_date=2026-10-19&end_date=2026-10-20&view=date'],
            'shown' => ['2026-10-20 All Pages', '2026-10-19 All Pages', 'Total TOTAL']], $s);

        [$s] = $this->visit('?items=all');
        $this->assertState(['address' => '?items=all', 'items' => ['Mug + Lid', 'Señor "Cup"', 'Soap & Co. #2']], $s);

        // The last 30 days given as dates stay in the address: opened tomorrow it shows the same dates.
        [$s] = $this->visit('?start=2026-09-21&end=2026-10-20');
        $this->assertState(['address' => '?start=2026-09-21&end=2026-10-20', 'requests' => [self::LAST_30]], $s);
    }

    public function test_case_9_back_and_forward_restore_the_view_and_reload(): void
    {
        $s = $this->visit('', [['setView', 'date'], ['setPreset', 'today'], ['pickPage', 'Shop A'], ['toggleItem', 'Mug + Lid'],
            ['back'], ['back'], ['back'], ['back'], ['forward'], ['forward'], ['open'], ['forward'], ['forward']]);
        $today = '&start_date=2026-10-20&end_date=2026-10-20';
        $this->assertState(['page' => 'Shop A', 'items' => [], 'requests' => ["page_name=Shop+A$today"]], $s[5], 'back from the item');
        $this->assertState(['page' => 'all', 'view' => 'date', 'preset' => 'today', 'requests' => ["page_name=all$today&view=date"]], $s[6], 'back from the page');
        $this->assertState(['page' => 'all', 'view' => 'date', 'start' => '2026-09-21', 'preset' => '', 'picker' => '2026-09-21 to 2026-10-20',
            'requests' => [self::LAST_30 . '&view=date']], $s[7], 'back from the preset');
        $this->assertState(self::DEFAULTS + ['address' => '', 'requests' => [self::LAST_30], 'entries' => 5], $s[8], 'back to the default');
        $this->assertState(['view' => 'date', 'start' => '2026-09-21', 'address' => '?view=date'], $s[9], 'forward');
        $this->assertState(['view' => 'date', 'start' => '2026-10-20', 'preset' => 'today', 'entries' => 5], $s[10], 'forward');
        $this->assertState(['view' => 'date', 'start' => '2026-10-20', 'requests' => ["page_name=all$today&view=date"]], $s[11], 'a browser refresh');
        $this->assertState(['page' => 'Shop A', 'items' => ['Mug + Lid'], 'entries' => 5], $s[13], 'forward to the item');
    }

    public static function wrong(): array
    {
        $all = ['?page=No+Such+Page', '?start=2026-02-31&end=2026-10-01', '?start=garbage', '?start=2026-10-05&end=2026-10-01', '?start=&end=', '?view=week', '?sort=password',
            '?dir=desc', '?columns=1&rows=9', '?item=Not+Sold', '?fresh=1', '?page=%', '?other=x'];

        return array_combine($all, array_map(fn ($a) => [$a], $all));
    }

    #[DataProvider('wrong')]
    public function test_case_9_a_wrong_value_falls_back_to_its_default(string $address): void
    {
        [$s] = $this->visit($address);
        $this->assertState(self::DEFAULTS + ['address' => '', 'entries' => 1, 'requests' => [self::LAST_30]], $s);
    }

    public function test_case_9_a_good_value_beside_a_wrong_one_stays(): void
    {
        // A single page has no switch: its view is left out.
        [$s] = $this->visit('?page=shop+a&view=date&start=2026-13-01&end=2026-10-01&item=Mug+%2B+Lid&item=Gone');
        $this->assertState(['page' => 'Shop A', 'items' => ['Mug + Lid'], 'address' => '?page=Shop+A&item=Mug+%2B+Lid'] + self::DEFAULTS, $s);
        // A day lists no items.
        [$s] = $this->visit('?view=date&item=Mug+%2B+Lid');
        $this->assertState(['view' => 'date', 'items' => [], 'address' => '?view=date'], $s);
    }

    public function test_case_9_odd_page_names_survive_the_list_and_the_address(): void
    {
        $s = $this->visit('', [['pickPage', self::ODD], ['open']]);
        foreach ([1, 2] as $i) {
            $this->assertSame(self::ODD, $s[$i]['page']);
            parse_str(ltrim($s[$i]['address'], '?'), $q);
            $this->assertSame(['page' => self::ODD], $q);
            $this->assertCount(1, $s[$i]['requests']);
            parse_str($s[$i]['requests'][0], $sent);
            $this->assertSame(['page_name' => self::ODD, 'start_date' => '2026-09-21', 'end_date' => '2026-10-20'], $sent);
        }

        // The list's own click carries the exact name (a quote in it broke the click before).
        preg_match_all('/@click="(open = false; pickPage\([^"]*\))"/', $this->html(), $m);
        $names = array_map(fn ($js) => $this->node(['-e', 'let open, out; const pickPage = (p) => { out = p; }; eval(require("fs").readFileSync(0, "utf8")); process.stdout.write(out);'],
            html_entity_decode($js, ENT_QUOTES | ENT_HTML5)), $m[1]);
        sort($names);
        $wanted = ['all', self::ODD, 'Shop A', 'Shop B'];
        sort($wanted);
        $this->assertSame($wanted, $names);
    }

    public function test_case_9_refresh_keeps_the_view_and_fresh_never_reaches_the_address(): void
    {
        $s = $this->visit('?view=date', [['reload', true], ['setView', 'page'], ['toggleItem', 'Mug + Lid'], ['reload', true]]);
        $this->assertState(['address' => '?view=date', 'requests' => [self::LAST_30 . '&view=date&fresh=1']], $s[1]);
        $this->assertState(['address' => '?item=Mug+%2B+Lid', 'items' => ['Mug + Lid'], 'requests' => [self::LAST_30 . '&fresh=1'], 'shown' => ["2026-10-01 – 2026-10-20 Shop A", 'Total TOTAL']], $s[4]);
    }

    public function test_an_answer_of_an_older_view_or_a_failed_request_never_shows_under_the_new_filters(): void
    {
        $s = $this->visit('', [['hold'], ['pickPage', 'Shop A'], ['pickPage', 'all'], ['setView', 'date'], ['release', 2, 0, 1]]);
        $this->assertTrue($s[4]['loading']);
        $this->assertState(['address' => '?view=date', 'loading' => false, 'shown' => ['2026-10-20 All Pages', '2026-10-19 All Pages', 'Total TOTAL']], end($s), 'the last request wins');

        $s = $this->visit('', [['fail', true], ['setView', 'date']]);
        $this->assertState(['address' => '?view=date', 'loading' => false, 'shown' => []], $s[2], 'no rows of the view before');
    }

    // ---- case 10: the columns ----

    public function test_case_10_a_column_order_saved_before_the_change_loads_and_shows_net_profit(): void
    {
        [$page, $date, $one] = $this->visit('', [['setView', 'date'], ['pickPage', 'Shop A']], ['likha_col_order_limited' => json_encode(self::OLD_ORDER)]);
        $this->assertSame(self::OLD_ORDER, $page['columns'], 'per page: as before');
        $this->assertSame(['net_profit', ...self::OLD_ORDER], $date['columns'], 'per date: Net Profit beside its rate, the rest where it was');
        $this->assertSame(['net_profit', ...self::OLD_ORDER], $one['columns'], 'a single page: the same');

        // Nothing saved: Net Profit, its rate, the projection and Realized → Expected stand together.
        [$page, $date] = $this->visit('', [['setView', 'date']]);
        $this->assertCount(16, $page['columns']);
        $this->assertNotContains('net_profit', $page['columns'], 'per page: as before');
        $this->assertSame(['net_profit', 'net_profit_pct', 'projected_net_profit_pct', 'settlement'], array_slice($date['columns'], -4));
    }

    public static function badOrders(): array
    {
        return [['not json'], ['{"a":1}'], ['[]'], ['["gone","gone"]'], ['7'], ['null']];
    }

    #[DataProvider('badOrders')]
    public function test_case_10_a_saved_order_that_cannot_be_read_gives_the_default_columns(string $saved): void
    {
        [, $date] = $this->visit('', [['setView', 'date']], ['likha_col_order_limited' => $saved]);
        $this->assertCount(17, $date['columns']);
        $this->assertSame(['date', 'page'], array_slice($date['columns'], 0, 2));
    }

    public function test_case_10_moving_a_column_in_the_list_moves_that_column_while_net_profit_is_left_out(): void
    {
        // Per page the list has no Net Profit: its 16th column (Realized → Expected) dropped on the 14th (Net Profit(%)).
        $s = $this->visit('', [['drag', 15, 13], ['setView', 'date']]);
        $this->assertSame(['tcpr', 'settlement', 'net_profit_pct', 'projected_net_profit_pct'], array_slice($s[1]['columns'], -4));
        $this->assertSame(['tcpr', 'net_profit', 'settlement', 'net_profit_pct', 'projected_net_profit_pct'], array_slice($s[2]['columns'], -5));
    }

    // ---- the page ----

    public function test_the_switch_and_the_note_are_on_the_page(): void
    {
        $html = $this->html();
        $this->assertStringContainsString('<div x-show="filters.page_name === \'all\'" role="group"', $html);
        $this->assertStringContainsString('@click="setView(\'page\')">Per page</button>', $html);
        $this->assertStringContainsString('@click="setView(\'date\')">Per date</button>', $html);
        $this->assertStringContainsString('<p x-show="isByDate()"', $html);
        $this->assertStringContainsString('Net Profit of recent dates is not final: their parcels are still in transit.', $html);
        $this->assertSame(2, substr_count($html, '@change="writeAddress()"'), 'both checkboxes');
    }

    // ---- amendment 461-1: what stays in view ----

    public function test_461_1_the_total_row_is_the_table_s_own_last_row_and_stays_at_the_bottom(): void
    {
        $html = $this->html();
        $this->assertSame(2, substr_count($html, ":class=\"row.is_total ? 'total-row bg-blue-50 font-bold border-t-2 border-blue-300' : 'hover:bg-gray-50'\""),
            'both tables: a class on the row the rows loop makes');
        $this->assertSame(2, substr_count($html, "'total-row "), 'no other Total row');
        $this->assertMatchesRegularExpression('/\.total-row > td \{ position: sticky; bottom: 0; z-index: 10; background-color: #eff6ff; \}/', $html, 'solid, and under the column header');
        $this->assertStringContainsString('.total-row > td::before {', $html, 'its top edge');
        $this->assertSame(2, substr_count($html, '<thead class="table-head bg-gray-50">'));
        $this->assertStringContainsString('.table-head { position: sticky; top: 0; z-index: 20; }', $html);
        $this->assertStringNotContainsString('sticky top-16', $html, 'no offset that has to match the height of the title bar');
        $this->assertStringNotContainsString('overflow-x: hidden', $html, 'it would cut the columns off where the whole page scrolls');
    }

    public function test_461_1_the_frozen_layout_scrolls_the_table_s_own_box_only(): void
    {
        $html = $this->html();
        $this->assertStringContainsString(':class="frozen() && \'frozen\'"', $html);
        $this->assertMatchesRegularExpression('/body\.frozen \{ display: flex; flex-direction: column; height: 100vh; height: 100dvh; overflow: hidden; \}/', $html);
        $this->assertMatchesRegularExpression('/body\.frozen > main > \.table-card \{ [^}]*min-height: 0;/', $html);
        $this->assertMatchesRegularExpression('/body\.frozen \.table-box \{ [^}]*min-height: 0; overflow: auto;/', $html);

        // Only the tables are in the box; the title, the note, the filters and a single page's cards are above it.
        $box = strpos($html, '<div class="table-box" x-ref="tableBox" tabindex="0"');
        $this->assertNotFalse($box);
        foreach (['class="title-bar ', 'class="card filters ', 'class="page-cards ', '>Page Summary</div>', '>Daily Ad Spend</div>', 'class="note '] as $above) {
            $at = strpos($html, $above);
            $this->assertNotFalse($at, $above);
            $this->assertLessThan($box, $at, $above);
        }
        $this->assertGreaterThan($box, strpos($html, '<thead class="table-head'));

        // Printing takes neither the frozen page nor the sticky rows: every one of these rules is for the screen.
        $style = substr($html, strpos($html, '<style>'), strpos($html, '</style>') - strpos($html, '<style>'));
        $rest = preg_replace('/@media screen \{(?:[^{}]*\{[^{}]*\})*\s*\}/', '', $style);
        $this->assertStringNotContainsString('body.frozen', $rest);
        $this->assertStringNotContainsString('position: sticky', $rest);
    }

    public static function sizes(): array
    {
        return [ // width, height, All Pages, a single page
            'a laptop screen' => [1366, 768, true, true],
            'the same in a browser window' => [1366, 650, true, false],
            'All Pages: the lowest' => [1366, 600, true, false],
            'All Pages: too low' => [1366, 599, false, false],
            'a single page: the lowest' => [1366, 720, true, true],
            'a single page: too low' => [1366, 719, true, false],
            'narrow: the buttons take two lines' => [1199, 660, true, false],
            'narrow and too low' => [1199, 659, false, false],
            'narrow, a single page' => [1024, 780, true, true],
            'narrower than that' => [1023, 1200, false, false],
            'a phone' => [390, 844, false, false],
        ];
    }

    #[DataProvider('sizes')]
    public function test_461_1_the_top_stays_only_where_rows_are_left(int $width, int $height, bool $all, bool $single): void
    {
        $s = $this->visit('?view=date', [['set', 'viewport', [$width, $height]], ['pickPage', 'Shop A']]);
        $this->assertSame([$all, $single], [$s[1]['frozen'], $s[2]['frozen']]);
    }
}

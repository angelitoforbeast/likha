<?php

namespace Tests\Feature\CPP;

use App\Services\Chatbot\AdGroups;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * /ads_manager/cpp: "Show other items" also shows each item's prices (spec 346). The page from the server and its own
 * whole script run in Node (tests/js/cpp-page.cjs). Node has no layout: the tests give the script the sizes, and the
 * real layout was measured in a browser (see the result of the spec).
 */
class CppOtherPricesTest extends ChatblastTestCase
{
    private const DAY = '2026-11-28';

    /** The made-up data. Nothing was spent on the 29th, so the main lines skip it, but it's a selected date. */
    private const DATA = <<<'JS'
        const DAYS = ['2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29'];
        const cell = (spent, ...pairs) => {
          const orders = pairs.reduce((sum, p) => sum + p[2], 0);
          return {cpp: spent && orders ? spent / orders : null, orders, cpm: spent ? 12.5 : null, cpi: spent ? 80 : null, spent,
            item_names: [...new Set(pairs.map(p => p[0]).filter(Boolean))], item_pairs: pairs.map(([i, c, n]) => ({i, c, n})),
            cods: [...new Set(pairs.map(p => p[1]))], tcpr_fail: orders ? 1 : 0, proceed: Math.max(0, orders - 1)};
        };
        const DATA = {
          allDates: DAYS,
          freshness: {Days: {'2026-11-28': {ads: '2026-11-28 09:00', order: '2026-11-28 12:30'}}},
          rawData: {
            Days: {
              '2026-11-26': cell(500, ['Tripod', '499', 5], ['Belt', '299', 2], ['Cap', '99', 2], ['Mat', '199', 1]),
              '2026-11-27': cell(400, ['Belt', '299', 4], ['Tripod', '450', 3], ['Cap', '120', 3], ['Lamp', '350', 1]),
              '2026-11-28': cell(300, ['Tripod', '499', 2]),
              '2026-11-29': cell(0, ['Cap', '99', 2], ['Hat', '150', 1]),
            },
            Tie: {'2026-11-28': cell(250, ['Aircon Cover', '599', 3], ['Bag', '450', 3], ['Cup', '150', 1])},
            Prices: {'2026-11-28': cell(700, ['Belt', '299', 9], ['Belt', '399', 4], ['Mat', '1000', 2], ['Mat', '249', 2], ['Mat', '1499.5', 3], ['Cup', '75', 1])},
            Solo: {'2026-11-28': cell(90, ['Zest', '199', 2], ['Zest', '249', 1])},
            'No orders': {'2026-11-28': cell(60)},
            Groups: {'2026-11-28': cell(800, ['Tripod', '499', 4], ['Belt', '299', 3], ['Mat', '199', 1], ['Mat', '249', 2])},
          },
          adGroupRows: {
            Groups: [
              {label: 'Group one', kind: 'group', cells: {'2026-11-28': cell(500, ['Tripod', '499', 4], ['Mat', '199', 1])}},
              {label: 'Group two', kind: 'group', cells: {'2026-11-28': cell(300, ['Belt', '299', 3], ['Mat', '249', 2])}},
              {label: 'Empty group', kind: 'rest', cells: []},
            ],
          },
        };
        const one = (...pairs) => ({'2026-11-28': cell(100, ...pairs)});
        const prices = p => Object.fromEntries(p.otherPrices());
        const firsts = p => p.rows().map(tr => tr.children[0].textContent);
        const filter = (p, item) => { p.document.getElementById('itemHidden').value = item; p.run('refreshAll()'); };
        // The page without the two lists. The test takes them out itself; the page doesn't help.
        const strip = html => html.replace(/<div class="cpp-other-items">(?:<div>[^<]*<\/div>)+<\/div>/g, '')
          .replace(/<div class="cpp-other-prices">(?:<div>(?: ?<span>[₱\d,.—]+<\/span>)+<\/div>)+<\/div>/g, '');
        const VIEWS = {
          all: {}, oneDay: {data: {...DATA, allDates: ['2026-11-28']}}, noSpendDay: {data: {...DATA, allDates: ['2026-11-29']}},
          onePage: {pages: ['Days']}, picked: {pages: ['Days', 'Tie', 'Groups']}, itemFilter: {item: 'Belt'},
        };
        JS;

    /** What every row shows with all the days selected. */
    private const ALL = [
        // Tripod and Belt are main on one day each, so Tripod's other price (450) isn't shown either. Cap: 99 (2 + 2) and
        // 120 (3). Hat and two of Cap's orders are from the selected date with no spend.
        ['Days', [['Cap', '₱99, ₱120'], ['Hat', '₱150'], ['Lamp', '₱350'], ['Mat', '₱199']]],
        ['Tie', [['Cup', '₱150']]],
        // 3 orders first; then 249 before 1000, the lower of the two prices with 2 orders.
        ['Prices', [['Mat', '₱1,499.5, ₱249, ₱1,000'], ['Cup', '₱75']]],
        ['Solo', []],
        ['No orders', []],
        ['Groups', [['Belt', '₱299'], ['Mat', '₱249, ₱199']]],
        ['Group one', [['Mat', '₱199']]],
        ['Group two', [['Mat', '₱249']]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('macro_output', function (Blueprint $t) {
            $t->string('TIMESTAMP')->nullable();
            $t->string('STATUS')->nullable();
            if (!Schema::hasColumn('macro_output', 'botcake_ad_id')) $t->string('botcake_ad_id', 64)->nullable();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name');
            $t->string('campaign_id')->nullable();
            $t->string('ad_set_id')->nullable();
            $t->string('ad_id')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->bigInteger('messaging_conversations_started')->nullable();
            $t->bigInteger('impressions')->nullable();
        });
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $this->actingAs($this->user());
    }

    private function cppPage(string $start = self::DAY, string $end = self::DAY): string
    {
        return $this->get("/ads_manager/cpp?start=$start&end=$end")->assertOk()->getContent();
    }

    /**
     * Runs $script in Node and returns what it puts in `out`. visit(opts, html) opens the page with DATA; with
     * {data: null} it keeps the server's own data. The pages are in HTML, under the keys of $pages.
     */
    private function js(string $script, array $pages = []): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $pages += ['page' => $this->cppPage('2026-11-26', '2026-11-29')];
        $json = tempnam(sys_get_temp_dir(), 'cppprices');
        $file = $json . '.cjs';
        file_put_contents($json, json_encode($pages, JSON_THROW_ON_ERROR));
        file_put_contents($file, 'const CPP = require(' . json_encode(base_path('tests/js/cpp-page.cjs')) . ");\n"
            . "const HTML = JSON.parse(require('fs').readFileSync(" . json_encode($json) . ", 'utf8'));\n" . self::DATA . "\n"
            . 'const visit = (opts = {}, html = HTML.page) => CPP.open(html, ' . json_encode(public_path('js/cpp-sort.js')) . ", {data: DATA, ...opts});\n"
            . "(async () => {\nconst out = {};\n" . $script . "\nprocess.stdout.write(JSON.stringify(out));\n})().catch(e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        @unlink($json);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_S_346_1_1_each_other_item_has_its_prices_below_the_main_prices(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit();
            const main = () => p.rows().map(tr => [7, 8].map(n => tr.children[n].childNodes.filter(c => c.nodeType === 3).map(c => c.textContent).join('')));
            const before = main();
            p.tick();
            out.rows = p.otherPrices();
            out.main = [before, main()];
            // In each of the two cells: the main text, then one list. No other cell has a list.
            const shape = (td, n) => n < 7 ? td.querySelectorAll('.cpp-other-items, .cpp-other-prices').length : td.childNodes.map(c => c.nodeType === 3 ? 'text' : c.className).join(' > ');
            out.shape = [...new Set(p.rows().flatMap(tr => tr.children.map(shape)))];
            // Each price is its own element, so the browser can keep its number in one piece (the styles are on them).
            out.html = p.rows()[2].children[8].innerHTML;
            out.css = /\.cpp-other-prices span \{[^}]*flex: none;/.test(HTML.page);
            JS);

        $this->assertSame(self::ALL, $out['rows']);
        $this->assertSame($out['main'][0], $out['main'][1]);
        $this->assertSame(["Tripod · Nov 28\nBelt · Nov 27", "₱499\n₱299"], $out['main'][1][0]);
        $this->assertSame(['Aircon Cover, Bag ⚖️ tie · Nov 28', '₱599, ₱450'], $out['main'][1][1]);
        // Since spec 363 the last cell is Days running: text in a page row, blank ('') in an ad group row.
        $this->assertSame([0, 'text > cpp-other-items', 'text > cpp-other-prices', 'text', ''], $out['shape']);
        $this->assertSame('₱299<div class="cpp-other-prices"><div><span>₱1,499.5,</span> <span>₱249,</span> <span>₱1,000</span></div><div><span>₱75</span></div></div>', $out['html']);
        $this->assertTrue($out['css']);
    }

    public function test_S_346_2_1_several_prices_on_one_day_and_on_different_days(): void
    {
        $out = $this->js(<<<'JS'
            const day = (...pairs) => cell(100, ['Main', '1', 99], ...pairs);
            const p = visit({data: {...DATA, adGroupRows: {}, rawData: {A: {
              // The orders of one price are added up over the days. 300 is the first one found, and 99 is before 1000 as a number.
              '2026-11-26': day(['Cap', '300', 3], ['Cap', '1000', 2], ['Bag', '20', 1]),
              '2026-11-27': day(['Cap', '99', 2], ['Cap', '250', 2], ['Cap ', '5', 1]),
              '2026-11-28': day(['Cap', '250', 2], ['Cap', '300', 1], ['cap', '7', 1], ['Bag', '20', 1]),
            }}}});
            p.tick();
            out.prices = prices(p).A;
            JS);

        // Cap and "Cap " are two names, as before.
        $this->assertEqualsCanonicalizing([['Cap', '₱250, ₱300, ₱99, ₱1,000'], ['Bag', '₱20'], ['cap', '₱7'], ['Cap ', '₱5']], $out['prices']);
    }

    public function test_S_346_2_2_prices_are_written_as_in_the_main_lines_and_each_shows_once(): void
    {
        $out = $this->js(<<<'JS'
            const CODS = ['499', '499.00', '1499.5', '1499.555', '0', '', '   ', null, undefined, '1.2.3', '.', 'abc', '1,499', '00250', '1234567', 350];
            out.same = CODS.map(c => {
              const main = visit({data: {...DATA, adGroupRows: {}, rawData: {A: one(['Cap', c, 2])}}});
              const other = visit({data: {...DATA, adGroupRows: {}, rawData: {A: one(['Main', '1', 3], ['Cap', c, 2])}}});
              other.tick();
              return [main.rows()[0].children[8].textContent, prices(other).A[0][1]];
            });
            const p = visit({data: {...DATA, adGroupRows: {}, rawData: {A: one(['Main', '1', 99],
              ['Same', '499', 2], ['Same', '450', 3], ['Same', '499.00', 2], ['Same', '499.0', 1],
              ['Blank', '', 2], ['Blank', '1.2.3', 2], ['Blank', '80', 3], ['Blank', null, 1],
              ['Even', '', 1], ['Even', '70', 1],
              ['Only blank', '', 1], ['None', '300', 0], ['Some', '300', 0], ['Some', '301', 1], ['Below', '5', -1])}}});
            p.tick();
            out.prices = Object.fromEntries(prices(p).A);
            JS);

        $this->assertSame(['₱499', '₱499', '₱1,499.5'], array_column(array_slice($out['same'], 0, 3), 1));
        $this->assertSame(['₱0', '—', '₱0', '—'], array_column(array_slice($out['same'], 4, 4), 1), 'as the main lines write 0, blank, spaces and null');
        foreach ($out['same'] as $i => [$main, $other]) $this->assertSame($main, $other, "COD $i");
        $this->assertEquals([
            'Same' => '₱499, ₱450', // 2 + 2 + 1 orders at one price, and 3 at the other
            'Blank' => '—, ₱80', // 2 + 2 + 1 orders with no usable COD, shown once, and 3 at 80
            'Even' => '₱70, —', // the same number of orders: the real price first
            'Only blank' => '—',
            'Some' => '₱301',
        ], $out['prices']);
    }

    public function test_S_346_2_3_the_prices_are_for_the_shown_names_and_the_selected_dates(): void
    {
        $out = $this->js(<<<'JS'
            for (const days of [['2026-11-26'], ['2026-11-27'], ['2026-11-28'], ['2026-11-28', '2026-11-29'], ['2026-11-26', '2026-11-27']]) {
              const p = visit({data: {...DATA, allDates: days}});
              p.tick();
              out[days.map(d => d.slice(8)).join('-')] = prices(p).Days;
            }
            JS);

        $this->assertSame([
            '26' => [['Belt', '₱299'], ['Cap', '₱99'], ['Mat', '₱199']],
            // Belt is the main item of the 27th, so Tripod is another item that day, at that day's price only.
            '27' => [['Cap', '₱120'], ['Tripod', '₱450'], ['Lamp', '₱350']],
            '28' => [],
            '28-29' => [['Cap', '₱99'], ['Hat', '₱150']],
            '26-27' => [['Cap', '₱120, ₱99'], ['Lamp', '₱350'], ['Mat', '₱199']],
        ], $out);
    }

    /** Through the server: two ad groups that sold the same item at different prices, and CODs as they come in. */
    public function test_S_346_2_4_the_servers_own_data_with_ad_groups(): void
    {
        $this->seedOrders();

        $out = $this->js('for (const k of ["two", "one"]) { const p = visit({data: null}, HTML[k]); p.tick(); out[k] = p.otherPrices(); }',
            ['two' => $this->cppPage('2026-11-28', '2026-11-29'), 'one' => $this->cppPage()]);

        foreach (['two' => '₱199, ₱249, ₱1,299.5', 'one' => '₱199, ₱249'] as $range => $mat) {
            $rows = array_column($out[$range], 1, 0);
            $group = fn ($name) => array_values(array_filter($rows, fn ($k) => str_contains($k, $name), ARRAY_FILTER_USE_KEY));
            $this->assertEquals(['Belt' => '₱299', 'Mat' => $mat, 'Cap' => '—'], array_column($rows['Page P'], 1, 0), $range);
            $this->assertSame([[['Mat', $range === 'two' ? '₱199, ₱1,299.5' : '₱199']]], $group('TRIPODS'), "$range: only its own orders");
            $this->assertEquals([['Mat' => '₱249', 'Cap' => '—']], array_map(fn ($r) => array_column($r, 1, 0), $group('BELTS')), "$range: only its own orders");
            $this->assertSame([['Rug', '₱300']], $rows['Page R'], $range);
        }
    }

    /** The sizes are made up here: 16 px for each line of text, and where each list would start without the script. */
    public function test_S_346_3_1_a_name_and_its_prices_get_the_same_height_and_the_lists_the_same_start(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit();
            p.tick();
            const sizes = {Cap: 1, '₱99, ₱120': 3, Hat: 2, '₱150': 1};
            const px = v => parseFloat(v || 0);
            const lay = (starts) => p.table().querySelectorAll('.cpp-other-items, .cpp-other-prices').forEach(list => {
              const prices = list.className === 'cpp-other-prices';
              list.getBoundingClientRect = () => ({top: 100 + starts[prices ? 1 : 0] + px(list.style.marginTop), height: 0});
              list.children.forEach(line => { line.getBoundingClientRect = () => ({top: 0, height: 16 * (sizes[line.textContent] || 1)}); });
            });
            const styles = () => ['items', 'prices'].map(t => { const {style: s = {}} = p.rows()[0].querySelector('.cpp-other-' + t) || {}; return [((s.gridTemplateRows || '').match(/[\d.]+(?=px)/g) || []).map(Number), px(s.marginTop)]; });
            // Two main lines in both cells.
            lay([40, 40]); p.resized(); out.even = styles();
            p.resized(); out.again = styles();
            // A main name with a line break: its cell has one more line than the price cell. Then back again.
            lay([60, 40]); p.resized(); out.longName = styles();
            p.resized(); out.longNameAgain = styles();
            lay([40, 60]); p.resized(); out.longPrice = styles();
            // The price list fits on one line again, and a name needs four lines.
            sizes['₱99, ₱120'] = 1; sizes.Hat = 4;
            lay([40, 40]); p.resized(); out.resized = styles();
            // Then every line fits on one line.
            sizes.Hat = 1; p.resized(); out.same = styles();
            // Every other row has one line for each name and its prices, so nothing is set there.
            out.rows = p.rows().slice(1).map(tr => ['items', 'prices'].map(t => tr.querySelector('.cpp-other-' + t)).map(l => l && l.style.gridTemplateRows))
              .map(([a, b]) => a === b && (a === null || a === ''));
            out.errors = p.calls.errors;
            JS);

        $this->assertSame([[[48, 32, 16, 16], 0], [[48, 32, 16, 16], 0]], $out['even']);
        $this->assertSame($out['even'], $out['again']);
        $this->assertSame([[[48, 32, 16, 16], 0], [[48, 32, 16, 16], 20]], $out['longName']);
        $this->assertSame($out['longName'], $out['longNameAgain'], 'the space it added before is not counted');
        $this->assertSame([[[48, 32, 16, 16], 20], [[48, 32, 16, 16], 0]], $out['longPrice']);
        $this->assertSame([[[16, 64, 16, 16], 0], [[16, 64, 16, 16], 0]], $out['resized']);
        $this->assertSame(array_fill(0, 7, true), $out['rows']);
        $this->assertSame([[[], 0], [[], 0]], $out['same'], 'the heights and the space it set before are taken off');
        $this->assertSame([], $out['errors']);
    }

    public function test_S_346_3_2_every_line_is_watched_only_while_the_checkbox_is_on(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit();
            const lines = () => p.table().querySelectorAll('.cpp-other-items, .cpp-other-prices').flatMap(l => l.children);
            // [the number of lines on the page, whether exactly those are watched]
            const state = () => { const now = lines(), seen = p.watched(); return [now.length, seen.length === now.length && now.every(l => seen.includes(l))]; };
            out.unticked = state();
            p.tick(); out.ticked = state();
            p.sort('Item Price'); out.sorted = state();
            filter(p, 'Belt'); out.filtered = state();
            filter(p, ''); out.allItems = state();
            await p.copy(true); out.copied = state();
            p.tick(); out.off = state();
            await p.copy(false); out.copiedOff = state();
            p.tick(); out.on = state();
            // The one-page view has no such lists. The lines that were replaced may still be watched until then.
            const q = visit({pages: ['Days']}); q.tick(); q.resized();
            out.onePage = [q.watched().length, q.calls.errors];
            const r = visit({data: {...DATA, allDates: ['2026-11-29']}}); r.tick(); r.resized();
            out.noData = [r.watched().length, r.calls.errors];
            out.errors = p.calls.errors;
            JS);

        $this->assertSame([
            'unticked' => [0, true], 'ticked' => [22, true], 'sorted' => [22, true], 'filtered' => [20, true], 'allItems' => [22, true],
            'copied' => [22, true], 'off' => [0, true], 'copiedOff' => [0, true], 'on' => [22, true],
            'onePage' => [0, []], 'noData' => [0, []], 'errors' => [],
        ], $out);
    }

    public function test_S_346_4_1_unticked_again_is_the_same_as_never_ticked(): void
    {
        $out = $this->js(<<<'JS'
            for (const [name, view] of Object.entries(VIEWS)) {
              const p = visit(view);
              if (view.item) filter(p, view.item);
              const never = p.right().innerHTML;
              p.tick(); const on = p.right().innerHTML;
              p.tick(); out[name] = [never === p.right().innerHTML, on.includes('cpp-other-prices'), never.includes('cpp-other-')];
            }
            JS);

        $with = [true, true, false];
        $this->assertSame(['all' => $with, 'oneDay' => $with, 'noSpendDay' => [true, false, false], 'onePage' => [true, false, false],
            'picked' => $with, 'itemFilter' => $with], $out);
    }

    public function test_S_346_4_2_only_the_names_and_prices_are_added(): void
    {
        $out = $this->js(<<<'JS'
            for (const [name, view] of Object.entries(VIEWS)) {
              const look = tick => {
                const p = visit(view);
                if (view.item) filter(p, view.item);
                if (tick) p.tick();
                return [strip(p.right().innerHTML), p.document.getElementById('itemDdList').innerHTML, p.document.getElementById('cppFreshness').textContent,
                  p.calls.charts, p.calls.destroyed, p.calls.fetch, p.calls.went, p.calls.errors];
              };
              out[name] = [look(false), look(true)];
            }
            const p = visit({pages: ['Days', 'Tie', 'Groups']}); p.tick();
            out.picked.push(p.otherPrices().pop(), p.rows()[0].children[1].getAttribute('title'));
            JS);

        foreach ($out as $view => [$off, $on]) $this->assertSame($off, $on, $view);
        $this->assertSame(['TOTAL (3 pages)', []], $out['picked'][2], 'the TOTAL row gets no prices');
        $this->assertSame('Ads spend updated Nov 28, 9:00 AM · Last order Nov 28, 12:30 PM', $out['picked'][3]);
    }

    public function test_S_346_4_3_every_sort_is_the_same_either_way_and_each_row_keeps_its_own_prices(): void
    {
        $out = $this->js(<<<'JS'
            const HEADS = visit().table().querySelectorAll('th').map(th => th.textContent);
            const own = p => Object.entries(prices(p)).sort((a, b) => a[0] < b[0] ? -1 : 1);
            out.heads = HEADS;
            out.seen = HEADS.map(h => {
              const run = when => {
                const p = visit(), seen = [];
                if (when === 'first') p.tick();
                for (let i = 0; i < 3; i++) {
                  p.sort(h);
                  if (when === 'each') p.tick();
                  seen.push(firsts(p));
                  p.run('refreshAll()');
                  seen.push(firsts(p));
                }
                return [seen, own(p)];
              };
              const [never, first, each] = ['never', 'first', 'each'].map(run);
              return [never[0], first[0], each[0], first[1], each[1]];
            });
            const p = visit(); p.tick(); out.own = own(p);
            JS);

        $this->assertSame(['Page Name', 'Amount Spent', 'Orders', 'CPP', 'CPI', 'CPM', 'TCPR', 'Item Names', 'Item Price', 'Days running'], $out['heads'], 'Days running since spec 363');
        foreach ($out['seen'] as $i => [$never, $first, $each, $ownFirst, $ownEach]) {
            $this->assertSame($never, $first, "{$out['heads'][$i]}, ticked before the sort");
            $this->assertSame($never, $each, "{$out['heads'][$i]}, ticked or unticked after each sort");
            $this->assertSame($out['own'], $ownFirst, $out['heads'][$i]);
            $this->assertSame($out['own'], $ownEach, $out['heads'][$i]);
        }
        $this->assertNotSame($out['seen'][8][0][0], $out['seen'][8][0][2], 'Item Price has another order after each click');
        $this->assertEqualsCanonicalizing(self::ALL, $out['own']);
    }

    public function test_S_346_4_4_both_copy_buttons_copy_the_same_text_and_the_prices_still_show(): void
    {
        $out = $this->js(<<<'JS'
            for (const groups of [false, true]) {
              const off = visit(), on = visit();
              on.tick();
              off.sort('Item Price'); on.sort('Item Price');
              const before = on.right().innerHTML;
              out[groups] = [await off.copy(groups), await on.copy(groups), before === on.right().innerHTML, on.otherPrices().length, prices(on).Prices,
                off.calls.fetch, on.calls.fetch];
            }
            JS);

        foreach ($out as $groups => [$off, $on, $kept, $rows, $prices, $askedOff, $askedOn]) {
            $this->assertSame($off, $on);
            foreach (['1,499.5', '350', 'Lamp'] as $other) $this->assertStringNotContainsString($other, $on);
            $this->assertSame($groups === 'true', str_contains($on, 'Group one'));
            $this->assertSame([true, 8, self::ALL[2][1]], [$kept, $rows, $prices]);
            $this->assertSame($askedOff, $askedOn);
            $this->assertSame([[route('ads_manager.cpp.snapshot'), 'POST', '{}']], $askedOn, 'one snapshot, as before');
        }
    }

    public function test_S_346_4_5_the_choice_still_applies_after_a_reload_and_a_date_change(): void
    {
        $this->seedOrders();

        $out = $this->js(<<<'JS'
            const browser = new Map(), open = html => visit({data: null, storage: browser}, html);
            const state = p => [p.box().checked, prices(p)['Page P'].find(([name]) => name === 'Mat') || null];
            let p = open(HTML.one);
            out.first = state(p);
            p.tick(); out.ticked = state(p);
            out.reload = state(open(HTML.one));
            p = open(HTML.one);
            const end = p.document.getElementById('endDate');
            end.value = '2026-11-29'; end.dispatch('change');
            out.went = p.calls.went.map(u => new URL(u).search);
            p = open(HTML.two); out.dates = state(p);
            p.tick(); out.off = state(open(HTML.two));
            out.saved = [...browser];
            out.asked = [p.calls.fetch, p.calls.errors];
            JS, ['two' => $this->cppPage('2026-11-28', '2026-11-29'), 'one' => $this->cppPage()]);

        $this->assertSame([[false, null], [true, ['Mat', '₱199, ₱249']], [true, ['Mat', '₱199, ₱249']]], [$out['first'], $out['ticked'], $out['reload']]);
        $this->assertSame(['?start=2026-11-28&end=2026-11-29'], $out['went']);
        $this->assertSame([[true, ['Mat', '₱199, ₱249, ₱1,299.5']], [false, null]], [$out['dates'], $out['off']]);
        $this->assertSame([[['likha.cpp.otherItems', '0']], [[], []]], [$out['saved'], $out['asked']]);
    }

    public function test_S_346_5_1_names_and_prices_are_always_plain_text(): void
    {
        $out = $this->js(<<<'JS'
            const bad = ['<img src=x onerror="ran=1">', '</div></td><td>moved', '<script>ran=1<\/script>', '&lt;b&gt; &amp;', '"><b>\'`${1}', 'Ñandú 🎒 "Café" & Co'];
            const day = one(['Main', '1', 99], ...bad.map((b, i) => [b, b, 8 - i]), ['Two', bad[0], 1], ['Two', '250', 1]);
            const p = visit({data: {...DATA, rawData: {Bad: day}, adGroupRows: {Bad: [{label: 'Bad group', kind: 'group', cells: day}]}}});
            const cells = () => p.rows().map(tr => tr.children.length);
            const before = cells();
            p.tick();
            out.names = p.otherPrices().map(([, rows]) => JSON.stringify(rows.map(r => r[0])) === JSON.stringify([...bad, 'Two']));
            out.prices = p.otherPrices().map(([, rows]) => rows.map(r => r[1]));
            // Even if the function that writes the prices let the COD through as it is, it would only be text. The CODs
            // are new ones, because the page remembers how it wrote the others.
            p.run('fmtPrice = c => String(c); Object.values(rawData.Bad).forEach(d => d.item_pairs.forEach(x => { x.c = x.i + "<br>"; x.i = "Name of " + x.i; }))');
            p.run('refreshAll()');
            out.raw = p.otherPrices().slice(0, 1).map(([, rows]) => rows.length === 7 && rows.every(([name, price]) => name + '<br>' === 'Name of ' + price));
            out.cells = [before, cells()];
            out.kinds = [...new Set(p.table().querySelectorAll('.cpp-other-prices').flatMap(b => b.querySelectorAll('span').flatMap(s => s.childNodes.map(n => n.nodeType))))];
            out.tags = [...new Set(p.table().querySelectorAll('.cpp-other-prices').flatMap(b => b.children.flatMap(d => [d, ...d.children]).map(n => n.tagName + Object.keys(n.attrs))))];
            JS);

        $this->assertSame([true, true], $out['names'], 'the exact names, in the page row and in the ad group row');
        $this->assertSame(array_fill(0, 2, ['—', '—', '—', '—', '—', '—', '₱250, —']), $out['prices']);
        $this->assertSame([true], $out['raw']);
        $this->assertSame([[10, 10], [10, 10]], $out['cells'], 'nine cells, and Days running since spec 363');
        $this->assertSame([3], $out['kinds'], 'only text in each price');
        $this->assertSame(['DIV', 'SPAN'], $out['tags'], 'no other elements, and no attributes');
    }

    /** Page P has two ad groups. Both sold Mat, at different prices. Nothing was spent on the 29th. Page R has no groups. */
    private function seedOrders(): void
    {
        $groups = app(AdGroups::class);
        $groups->setMode('Page P', true);
        $groups->save('Page P', null, 'TRIPODS', ['111'], []);
        $groups->save('Page P', null, 'BELTS', ['222'], []);
        foreach ([['Page P', '111'], ['Page P', '222'], ['Page R', null]] as [$page, $ad]) {
            DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => 500,
                'messaging_conversations_started' => 10, 'impressions' => 1000]);
        }
        foreach ([
            ['Page P', '111', 'Tripod', '499', 9], ['Page P', '111', 'Mat', '₱199', 3], ['Page P', '222', 'Belt', '299', 8],
            ['Page P', '222', 'Mat', 'PHP 249.00', 2], ['Page P', '222', 'Cap', '<b>none</b>', 1],
            ['Page P', '111', 'Mat', '1,299.50', 1, '2026-11-29'], ['Page R', null, 'Lamp', '800', 2], ['Page R', null, 'Rug', '300', 1],
        ] as $o) {
            $day = $o[5] ?? self::DAY;
            for ($i = 0; $i < $o[4]; $i++) {
                DB::table('macro_output')->insert(['PAGE' => $o[0], 'TIMESTAMP' => '10:00 ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day,
                    'STATUS' => 'PROCEED', 'ITEM_NAME' => $o[2], 'COD' => $o[3], 'botcake_ad_id' => $o[1]]);
            }
        }
    }
}

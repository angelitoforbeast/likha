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
 * /ads_manager/cpp: "Show other items" (spec 342). The page from the server and its own whole script run in Node
 * (tests/js/cpp-page.cjs). fixtures/342-base.json is what the page of e6a12a31, before this spec, drew, copied and
 * sorted with the same made-up data.
 */
class CppOtherItemsTest extends ChatblastTestCase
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
          allDates: DAYS, freshness: {},
          rawData: {
            Days: {
              '2026-11-26': cell(500, ['Tripod', '499', 5], ['Belt', '299', 2], ['Mat', '199', 2], ['Cap', '99', 1]),
              '2026-11-27': cell(400, ['Belt', '299', 4], ['Tripod', '499', 3], ['Cap', '99', 1], ['Lamp', '350', 1]),
              '2026-11-28': cell(300, ['Tripod', '499', 2]),
              '2026-11-29': cell(0, ['Hat', '120', 1]),
            },
            Tie: {'2026-11-28': cell(250, ['Aircon Cover', '599', 3], ['Bag', '450', 3], ['Cup', '150', 1])},
            Prices: {'2026-11-28': cell(700, ['Belt', '299', 5], ['Belt', '399', 4], ['Cap', '99', 3], ['Mat', '199', 2], ['Mat', '249', 2])},
            Solo: {'2026-11-28': cell(90, ['Zest', '199', 2])},
            'No orders': {'2026-11-28': cell(60)},
            'No spend': {'2026-11-28': cell(0, ['Fan', '800', 3], ['Rug', '300', 1])},
            Groups: {'2026-11-28': cell(800, ['Tripod', '499', 4], ['Belt', '299', 3], ['Mat', '199', 1])},
          },
          adGroupRows: {
            Groups: [
              {label: 'Group one', kind: 'group', cells: {'2026-11-28': cell(500, ['Tripod', '499', 4], ['Mat', '199', 1])}},
              {label: 'Group two', kind: 'group', cells: {'2026-11-28': cell(300, ['Belt', '299', 3])}},
              {label: 'Empty group', kind: 'rest', cells: []},
            ],
          },
        };
        JS;

    /**
     * Every view of the page: the HTML of the tables, both copied texts, and the sort by Item Names and by CPP. Spec 363
     * added the "Days running" column after this base was taken: it is taken out of the HTML and of the copies
     * (CPP.noDaysRunning), and DR keeps, per view, [cells taken out, rows of the table + its header], to check that
     * exactly that column was taken out.
     */
    private const VIEWS = <<<'JS'
        const DR = {};
        const days = list => ({data: {...DATA, allDates: list}});
        const VIEWS = {
          all: {}, oneDay: days(['2026-11-28']), noSpendDay: days(['2026-11-29']), onePage: {pages: ['Days']},
          picked: {pages: ['Days', 'Tie', 'Groups']}, itemFilter: {item: 'Belt'},
        };
        const look = async (name, after) => {
          const p = visit(VIEWS[name]), all = {};
          if (VIEWS[name].item) { p.document.getElementById('itemHidden').value = VIEWS[name].item; p.run('refreshAll()'); }
          if (after) after(p);
          DR[name] = [CPP.daysRunningCells(p.right().innerHTML), p.table() ? p.rows().length + 1 : 0];
          all.html = CPP.noDaysRunning(p.right().innerHTML);
          all.choices = p.document.getElementById('itemDdList').innerHTML;
          all.charts = p.calls.charts;
          if (p.table()) {
            all.copy = [await p.copy(false), await p.copy(true)].map(CPP.noDaysRunning);
            all.sorted = ['Item Names', 'Item Names', 'Item Names', 'CPP'].map(h => { p.sort(h); return p.rows().map(tr => tr.children[0].textContent); });
          }
          all.asked = [p.calls.fetch, p.calls.went, p.calls.errors];
          return all;
        };
        JS;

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

    private function cppPage(string $start = self::DAY, string $end = self::DAY, string $more = ''): string
    {
        return $this->get("/ads_manager/cpp?start=$start&end=$end$more")->assertOk()->getContent();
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
        $json = tempnam(sys_get_temp_dir(), 'cppitems');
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

    public function test_S_342_1_1_the_checkbox_is_by_the_item_filter_and_off_at_first(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit(), box = p.box();
            out.found = !!box;
            out.checked = box && box.checked;
            out.none = p.items().every(r => r[2].length === 0);
            // In the same row of filters, right after the one with the Item Name filter.
            const filter = p.document.getElementById('itemDd').parentNode, bar = filter.parentNode;
            out.next = !!box && bar.children[bar.children.indexOf(filter) + 1].contains(box);
            JS);

        $this->assertSame(['found' => true, 'checked' => false, 'none' => true, 'next' => true], $out);
    }

    public function test_S_342_1_2_off_is_the_same_as_the_base(): void
    {
        $out = $this->js(self::VIEWS . "\nfor (const name of Object.keys(VIEWS)) out[name] = await look(name);\nout.dr = DR;");

        // Spec 363: exactly one "Days running" cell per row and one in the header was taken out, nothing else.
        foreach ($out['dr'] as $view => [$cells, $rows]) $this->assertSame($rows, $cells, "$view: Days running cells");
        $this->assertSame(9, $out['dr']['all'][0]);
        unset($out['dr']);
        $base = json_decode(file_get_contents(__DIR__ . '/fixtures/342-base.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($base), array_keys($out));
        foreach ($base as $view => $was) $this->assertSame($was, $out[$view], $view);
    }

    public function test_S_342_1_2_unticked_again_is_the_same_as_never_ticked(): void
    {
        $out = $this->js(self::VIEWS . "\nfor (const name of Object.keys(VIEWS)) out[name] = [await look(name), await look(name, p => { p.tick(); p.tick(); })];");

        foreach ($out as $view => [$never, $again]) $this->assertSame($never, $again, $view);
    }

    public function test_S_342_2_1_and_2_2_several_days_ties_prices_and_a_main_item_of_another_day(): void
    {
        $out = $this->js('const p = visit(); p.tick(); out.others = p.others(); out.main = p.items().map(r => [r[0], r[1]]);');

        $this->assertSame([
            // Tripod and Belt are main on one day each. Cap (1 + 1) and Mat (2) are equal, so by name. Hat is from a
            // selected date with no spend.
            'Days' => ['Cap', 'Mat', 'Hat', 'Lamp'],
            'Tie' => ['Cup'],
            // Belt is main at one price, so it isn't shown for its other price. Mat has 2 + 2, more than the 3 of Cap.
            'Prices' => ['Mat', 'Cap'],
            'Solo' => [],
            'No orders' => [],
            'Groups' => ['Belt', 'Mat'],
            'Group one' => ['Mat'],
            'Group two' => [],
        ], $out['others']);
        $this->assertSame([
            ['Days', "Tripod · Nov 28\nBelt · Nov 27"], ['Tie', 'Aircon Cover, Bag ⚖️ tie · Nov 28'], ['Prices', 'Belt · Nov 28'], ['Solo', 'Zest · Nov 28'],
            ['No orders', '—'], ['Groups', 'Tripod · Nov 28'], ['Group one', 'Tripod · Nov 28'], ['Group two', 'Belt · Nov 28'],
        ], $out['main']);
    }

    public function test_S_342_2_1_one_day_shows_only_that_days_items(): void
    {
        $out = $this->js("for (const d of DAYS.slice(0, 3)) { const p = visit({data: {...DATA, allDates: [d]}}); p.tick(); out[d] = p.others().Days; }");

        $this->assertSame(['2026-11-26' => ['Belt', 'Mat', 'Cap'], '2026-11-27' => ['Tripod', 'Cap', 'Lamp'], '2026-11-28' => []], $out);
    }

    public function test_S_342_2_3_blank_names_no_orders_and_other_spellings(): void
    {
        $out = $this->js(<<<'JS'
            const day = (...pairs) => ({'2026-11-28': cell(100, ...pairs)});
            const p = visit({data: {...DATA, adGroupRows: {}, rawData: {
              Blank: day(['Tripod', '499', 3], ['', '499', 2], ['   ', '499', 2], [null, '499', 2], ['Zero', '1', 0], ['tripod', '499', 1], ['Tri pod', '499', 1], ['Tri  pod', '499', 1]),
              'Blank on top': day(['', '499', 3], ['Mat', '199', 1]),
              Odd: day(['Mat', '199', 3], ['__proto__', '1', 1], ['10', '1', 1], ['2', '1', 2]),
            }}});
            p.tick();
            out.blank = [...p.others().Blank].sort();
            out.top = p.others()['Blank on top'];
            out.odd = p.others().Odd;
            out.boxes = p.table().querySelectorAll('.cpp-other-items').length;
            JS);

        $this->assertSame(['Tri  pod', 'Tri pod', 'tripod'], $out['blank'], 'no blank names and no names without orders; each spelling is its own name');
        $this->assertSame(['Mat'], $out['top']);
        $this->assertSame('2', $out['odd'][0], 'a name that looks like a number keeps its place by orders');
        $this->assertEqualsCanonicalizing(['2', '10', '__proto__'], $out['odd']);
        $this->assertSame(3, $out['boxes']);
    }

    /** Through the server: the orders of two ad groups, and an order on a selected date with no spend. */
    public function test_S_342_2_4_and_2_5_the_servers_own_data_with_ad_groups_and_a_date_with_no_spend(): void
    {
        $this->seedOrders();
        $pages = ['two' => $this->cppPage('2026-11-28', '2026-11-29'), 'one' => $this->cppPage()];

        $out = $this->js("for (const k of ['two', 'one']) { const p = visit({data: null}, HTML[k]); p.tick(); out[k] = p.others(); }", $pages);

        foreach (['two' => ['Belt', '<i>Cap</i>', 'Hat', 'Mat'], 'one' => ['Belt', '<i>Cap</i>', 'Mat']] as $range => $pageP) {
            $this->assertEqualsCanonicalizing($pageP, $out[$range]['Page P'], $range);
            $this->assertSame('Belt', $out[$range]['Page P'][0], 'Belt has the most orders');
            $group = fn ($name) => array_values(array_filter($out[$range], fn ($k) => str_contains($k, $name), ARRAY_FILTER_USE_KEY));
            $this->assertEqualsCanonicalizing([$range === 'two' ? ['Hat', 'Mat'] : ['Mat']], $group('TRIPODS'), "$range: only its own orders");
            $this->assertSame([['<i>Cap</i>']], $group('BELTS'), "$range: only its own orders");
        }
    }

    public function test_S_342_3_1_and_3_2_only_the_names_are_added(): void
    {
        $out = $this->js(self::VIEWS . <<<'JS'

            // The test takes the names out itself (the page doesn't): what is left must be the whole page as it was.
            // Since spec 346, the Item Price cell also ends with a list of prices, and only prices.
            const strip = html => html.replace(/<div class="cpp-other-items">(?:<div>[^<]*<\/div>)+<\/div>/g, '')
              .replace(/<div class="cpp-other-prices">(?:<div>(?: ?<span>[₱\d,.—]+<\/span>)+<\/div>)+<\/div>(?=<\/td>\s*<\/tr>)/g, '');
            for (const name of Object.keys(VIEWS)) {
              const off = await look(name), on = await look(name, p => p.tick());
              out[name] = {added: on.html !== off.html, off: off.html, on: strip(on.html), rest: [[off.choices, off.charts, off.asked], [on.choices, on.charts, on.asked]]};
            }
            const p = visit({pages: ['Days', 'Tie', 'Groups']}); p.tick();
            out.boxes = p.table().querySelectorAll('.cpp-other-items').map(b => b.innerHTML);
            out.total = [p.items().pop()[2], p.rows().pop().hasAttribute('data-sort-fixed')];
            out.lines = p.items().map(r => r[1].split('\n').length);
            out.prices = p.rows().map(tr => tr.children[8].textContent.split('\n').length);
            JS);

        foreach (['all' => true, 'oneDay' => true, 'noSpendDay' => false, 'onePage' => false, 'picked' => true, 'itemFilter' => true] as $view => $added) {
            $this->assertSame($added, $out[$view]['added'], $view);
            $this->assertSame($out[$view]['off'], $out[$view]['on'], $view);
            $this->assertSame($out[$view]['rest'][0], $out[$view]['rest'][1], "$view: item choices, charts and requests");
        }
        $this->assertStringContainsString('No data with ad spend &gt; 0', $out['noSpendDay']['on']);
        $this->assertSame(['<div>Cap</div><div>Mat</div><div>Hat</div><div>Lamp</div>', '<div>Cup</div>', '<div>Belt</div><div>Mat</div>', '<div>Mat</div>'], $out['boxes'], 'names only');
        $this->assertSame([[], true], $out['total'], 'the TOTAL row gets no names');
        $this->assertSame($out['lines'], $out['prices'], 'one price line for each main line');
    }

    public function test_S_342_4_1_the_sort_by_item_names_is_the_same_either_way(): void
    {
        $out = $this->js(<<<'JS'
            // Main names that are the same, look like a number or have markup: the other names must never change the order.
            const day = (...pairs) => ({'2026-11-28': cell(100, ...pairs)});
            const data = {...DATA, adGroupRows: {Same1: DATA.adGroupRows.Groups}, rawData: {
              Same1: day(['Mat', '199', 5], ['Zzz', '1', 1]), Same2: day(['Mat', '199', 5], ['Aaa', '1', 1]), Same3: day(['Mat', '199', 5]),
              None: {'2026-11-28': cell(50), '2026-11-29': cell(0, ['Aaa', '1', 1])},
              Markup: day(['<b>Fan</b> & "Rug"', '1', 5], ['Aaa', '1', 1]), Open: day(['<b>Bag', '1', 5], ['Aaa', '1', 1]), Price: day(['500', '1', 5], ['Aaa', '1', 1]),
            }};
            const names = p => p.rows().map(tr => tr.children[0].textContent);
            const run = when => {
              const p = visit({data}), seen = [names(p)];
              if (when === 'first') p.tick();
              for (let i = 0; i < 4; i++) {
                p.sort('Item Names');
                if (when === 'each') p.tick();
                seen.push(names(p));
                p.run('refreshAll()');
                seen.push(names(p));
              }
              return seen;
            };
            for (const when of ['never', 'first', 'each']) out[when] = run(when);
            const p = visit({data}); p.tick();
            out.boxes = p.table().querySelectorAll('.cpp-other-items').length;
            // Drawn again while it's sorted: each row still has its own names.
            const own = q => Object.entries(q.others()).sort();
            const q = visit(); q.tick(); out.own = [own(q)];
            for (const h of ['CPP', 'Item Names', 'Item Names']) { q.sort(h); q.run('refreshAll()'); out.own.push(own(q)); }
            JS);

        $this->assertSame([$out['own'][0], $out['own'][0], $out['own'][0]], array_slice($out['own'], 1), 'each row has its own names when the sorted table is drawn again');
        $this->assertSame($out['never'], $out['first'], 'ticked before the sort');
        $this->assertSame($out['never'], $out['each'], 'ticked or unticked after each sort');
        $this->assertCount(3, array_unique(array_map('json_encode', $out['never'])), 'A to Z, Z to A and the drawn order');
        $this->assertSame(['Same1', 'Group one', 'Group two', 'Same2', 'Same3', 'None', 'Markup', 'Open', 'Price'], $out['never'][0]);
        $this->assertSame(7, $out['boxes'], 'every row but Same3 and Group two has other names');
    }

    public function test_S_342_4_2_both_copy_buttons_copy_the_same_text_and_save_one_snapshot(): void
    {
        $out = $this->js(<<<'JS'
            const data = {...DATA, rawData: {...DATA.rawData,
              Markup: {'2026-11-28': cell(100, ['<b>Fan</b><!-- x --> & "Rug"', '1', 5], ['Extra <b>one</b>', '1', 1])},
              Open: {'2026-11-28': cell(100, ['<b>Bag', '1', 5], ['₱ Extra', '1', 1])}}};
            for (const groups of [false, true]) {
              const off = visit({data}), on = visit({data});
              on.tick();
              off.sort('Item Names'); on.sort('Item Names');
              const before = on.right().innerHTML;
              out[groups] = {off: await off.copy(groups), on: await on.copy(groups), kept: before === on.right().innerHTML, names: on.others().Days,
                requests: [off.calls.fetch, on.calls.fetch]};
            }
            JS);

        $this->assertSame(['false', 'true'], array_keys($out));
        foreach ($out as $groups => $o) {
            $this->assertSame($o['off'], $o['on']);
            $this->assertStringNotContainsString('Lamp', $o['on']);
            $this->assertStringNotContainsString('Extra', $o['on']);
            $this->assertSame($groups === 'true', str_contains($o['on'], 'Group one'));
            $this->assertSame([true, ['Cap', 'Mat', 'Hat', 'Lamp']], [$o['kept'], $o['names']], 'the names still show after the copy');
            $this->assertSame($o['requests'][0], $o['requests'][1]);
            $this->assertSame([[route('ads_manager.cpp.snapshot'), 'POST', '{}']], $o['requests'][1], 'one snapshot, as before');
        }
    }

    public function test_S_342_5_1_a_tick_asks_for_nothing_and_keeps_the_filter_the_sort_and_the_charts(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit();
            p.document.getElementById('itemHidden').value = 'Belt'; p.run('refreshAll()');
            p.sort('CPP');
            const state = () => [p.document.getElementById('itemHidden').value, p.rows().map(tr => tr.children[0].textContent),
              p.table().querySelectorAll('th').map(h => h.getAttribute('aria-sort')), p.calls.charts.length, p.calls.destroyed];
            out.states = [state()];
            for (let i = 0; i < 2; i++) { p.tick(); out.states.push(state()); out['names' + i] = p.others().Days; }
            p.tick();
            p.run('refreshAll()');
            out.redrawn = [state().slice(0, 3), p.others().Days];
            out.left = [p.calls.fetch, p.calls.went, p.calls.errors];
            JS);

        $this->assertSame($out['states'][0], $out['states'][1]);
        $this->assertSame($out['states'][0], $out['states'][2]);
        $this->assertSame([['Cap', 'Mat', 'Hat', 'Lamp'], []], [$out['names0'], $out['names1']]);
        $this->assertSame([array_slice($out['states'][0], 0, 3), ['Cap', 'Mat', 'Hat', 'Lamp']], $out['redrawn'], 'a filter that draws the table again keeps the names');
        $this->assertSame([[], [], []], $out['left']);
    }

    public function test_S_342_5_2_the_choice_is_kept_after_a_reload_a_date_change_and_the_page_picker(): void
    {
        $this->seedOrders();
        $pages = ['page' => $this->cppPage(), 'picked' => $this->cppPage(self::DAY, self::DAY, '&pages=Page+P,Page+R')];

        $out = $this->js(<<<'JS'
            const browser = new Map(), open = html => visit({data: null, storage: browser}, html);
            const state = p => [p.box() && p.box().checked, p.others()['Page R']];
            let p = open(HTML.page);
            out.first = state(p);
            p.tick();
            p = open(HTML.page); out.reload = state(p);

            // Each of these leaves the page for a new address, as before. The next visit opens it.
            const start = p.document.getElementById('startDate');
            start.value = '2026-11-28'; start.dispatch('change');
            out.dates = [p.calls.went.map(u => new URL(u).search), state(open(HTML.page))];
            p = open(HTML.page); p.run("setQuickDate('last_7_days')");
            out.quick = [p.calls.went.length, [...new URL(p.calls.went[0]).searchParams.keys()], state(open(HTML.page))];
            p = open(HTML.page);
            p.document.querySelectorAll('#pageDdList .page-dd-item').forEach(i => { if (i.dataset.value === 'Page Q') i.querySelector('input').checked = false; });
            p.document.getElementById('pageDdBtnApply').click();
            out.apply = [p.calls.went.map(u => new URL(u).searchParams.get('pages')), state(open(HTML.picked))];

            p = open(HTML.picked); p.tick();
            p = open(HTML.page); out.off = state(p);
            out.otherBrowser = state(visit({data: null}));
            JS, $pages);

        $on = [true, ['Rug']];
        $this->assertSame([[false, []], $on], [$out['first'], $out['reload']]);
        $this->assertSame([['?start=2026-11-28&end=2026-11-28'], $on], $out['dates']);
        $this->assertSame([1, ['start', 'end'], $on], $out['quick']);
        $this->assertSame([['Page P,Page R'], $on], $out['apply']);
        $this->assertSame([[false, []], [false, []]], [$out['off'], $out['otherBrowser']]);
    }

    public function test_S_342_5_3_with_blocked_storage_it_works_for_that_visit(): void
    {
        $out = $this->js(<<<'JS'
            for (const storage of ['blocked', 'missing', 'full', 'readonly', new Map([['likha.cpp.otherItems', '{odd']])]) {
              const p = visit({storage}), seen = [[p.box() && p.box().checked, p.others().Days.length]];
              for (let i = 0; i < 3; i++) { p.tick(); seen.push([p.box().checked, p.others().Days.length]); }
              p.run('refreshAll()');
              seen.push([p.box().checked, p.others().Days.length]);
              out[typeof storage === 'string' ? storage : 'odd'] = [seen, p.calls.errors];
            }
            JS);

        $this->assertSame(['blocked', 'missing', 'full', 'readonly', 'odd'], array_keys($out));
        foreach ($out as $storage => $seen) $this->assertSame([[[false, 0], [true, 4], [false, 0], [true, 4], [true, 4]], []], $seen, $storage);
    }

    public function test_S_342_6_1_names_are_always_plain_text(): void
    {
        $out = $this->js(<<<'JS'
            const bad = ['<img src=x onerror="alert(1)">', '</div></td><td>moved', '<script>alert(1)<\/script>', '&lt;b&gt; &amp;', '"><b>\'`${1}', 'Line one\nline two'];
            const day = {'2026-11-28': cell(100, ['Mat', '199', 9], ...bad.map((b, i) => [b, '1', 8 - i]))};
            const p = visit({data: {...DATA, rawData: {Bad: day}, adGroupRows: {Bad: [{label: 'Bad group', kind: 'group', cells: day}]}}});
            const cells = () => p.rows().map(tr => tr.children.length);
            const before = cells();
            p.tick();
            out.same = [p.others().Bad, p.others()['Bad group']].map(x => JSON.stringify(x) === JSON.stringify(bad));
            out.cells = [before, cells()];
            const boxes = p.table().querySelectorAll('.cpp-other-items');
            out.kinds = [...new Set(boxes.flatMap(b => b.children.flatMap(d => d.childNodes.map(n => n.nodeType))))];
            out.html = boxes.length ? boxes[0].innerHTML : '';
            JS);

        $this->assertSame([true, true], $out['same'], 'the exact names, in the page row and in the ad group row');
        $this->assertSame([[10, 10], [10, 10]], $out['cells'], 'nine cells, and Days running since spec 363');
        $this->assertSame([3], $out['kinds'], 'only text, no elements');
        $this->assertStringContainsString('<div>&lt;img src=x onerror="alert(1)"&gt;</div>', $out['html']);
    }

    /** Page P has two ad groups. Page Q has one item, and Page R has two. Nothing was spent on the 29th. */
    private function seedOrders(): void
    {
        $groups = app(AdGroups::class);
        $groups->setMode('Page P', true);
        $groups->save('Page P', null, 'TRIPODS', ['111'], []);
        $groups->save('Page P', null, 'BELTS', ['222'], []);
        foreach ([['Page P', '111'], ['Page P', '222'], ['Page Q', null], ['Page R', null]] as [$page, $ad]) {
            DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => 500,
                'messaging_conversations_started' => 10, 'impressions' => 1000]);
        }
        foreach ([
            ['Page P', '111', 'Tripod', 4], ['Page P', '111', 'Mat', 1], ['Page P', '222', 'Belt', 3], ['Page P', '222', '<i>Cap</i>', 1],
            ['Page P', '111', 'Hat', 1, '2026-11-29'], ['Page Q', null, 'Lamp', 2], ['Page R', null, 'Lamp', 2], ['Page R', null, 'Rug', 1],
        ] as $o) {
            $day = $o[4] ?? self::DAY;
            for ($i = 0; $i < $o[3]; $i++) {
                DB::table('macro_output')->insert(['PAGE' => $o[0], 'TIMESTAMP' => '10:00 ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day,
                    'STATUS' => 'PROCEED', 'ITEM_NAME' => $o[2], 'COD' => '499', 'botcake_ad_id' => $o[1]]);
            }
        }
    }
}

<?php

namespace Tests\Feature\CPP;

use App\Services\Chatbot\AdGroups;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * /ads_manager/cpp: text from data is always plain text, never HTML or script (spec 345). The page from the server and
 * its own whole script run in Node (tests/js/cpp-page.cjs). fixtures/345-base.json is what the page of e93c7d86, before
 * this spec, drew, copied and sorted with the same ordinary names.
 */
class CppSafeTextTest extends ChatblastTestCase
{
    private const DAY = '2026-11-28';

    /** Names from outside. If one is ever read as code, it only sets a flag on its own page. */
    private const UNSAFE = [
        'a tag with an event' => '<img src="" onerror="ran=1">',
        'the end of the script' => '</script><script>ran=1</script>',
        'the end of an attribute' => '" onmouseover="ran=1" x="',
        'the end of an attribute with single quotes' => "' onmouseover='ran=1' x='",
        'the end of a cell' => "</div></td><td class='x'>A & B</td>",
        'an open comment and script' => '<!--<script>',
        'text that looks escaped' => '&lt;b&gt; &amp; &quot;Fan&quot; &#39;',
    ];

    /** Names that must stay exactly as they are when they're shown, chosen, copied and sorted. */
    private const SPECIAL = ['Salt & Pepper', 'Salt &amp; Pepper', '12" Pan', "O'Neil `Cap`", 'A < B > C', '<b>Bold</b> Bag', 'Ñandú Café', '🎒 Bag 👨‍👩‍👧', 'two  spaces', 'back\\slash ${1}'];

    private const DATA = <<<'JS'
        const DAYS = ['2026-11-27', '2026-11-28'], LAST = '2026-11-28';
        const cell = (spent, ...pairs) => {
          const orders = pairs.reduce((sum, p) => sum + p[2], 0);
          return {cpp: spent && orders ? spent / orders : null, orders, cpm: spent ? 12.5 : null, cpi: spent ? 80 : null, spent,
            item_names: [...new Set(pairs.map(p => p[0]))], item_pairs: pairs.map(([i, c, n]) => ({i, c, n})),
            cods: [...new Set(pairs.map(p => p[1]))], tcpr_fail: orders ? 1 : 0, proceed: Math.max(0, orders - 1)};
        };
        // One page's data for the 28th: an ordinary item, with the given parts in place of its own.
        const day = (parts = {}) => ({[LAST]: {...cell(100, ['Mat', '199', 3]), ...parts}});
        const pairs = (...list) => list.map(([i, n]) => ({i, c: '199', n}));
        const data = (rawData, adGroupRows = {}) => ({allDates: [LAST], freshness: {}, adGroupRows, rawData});

        const choices = p => p.document.getElementById('itemDdList').children;
        const chosen = p => [p.document.getElementById('itemHidden').value, p.document.getElementById('itemDdLabel').textContent];
        const marked = p => choices(p).filter(c => c.classList.contains('selected')).map(c => c.getAttribute('data-value'));
        const body = (p, id) => p.document.getElementById(id).querySelector('tbody').children;
        const firsts = (p, id = 'summaryOfAdsTable') => body(p, id).map(tr => tr.children[0].textContent);

        // Everything that isn't from the page's own HTML. The script draws only these tags and attributes, so any other
        // one came out of a name. It also looks for a name's code anywhere on the page, for the parts from the server.
        const TAGS = 'DIV H2 BUTTON TABLE THEAD TBODY TR TH TD SPAN'.split(' ');
        // data-days-running (spec 363) marks the Days running cells; it never has a value.
        const ATTRS = 'class id title onclick colspan style tabindex aria-sort data-sort data-sort-fixed data-other-items data-ag-kind data-value data-days-running'.split(' ');
        const CLICKS = ['copySummaryOfAds()', 'copySummaryOfAds(true)', 'copySinglePageTable()'];
        // Spec 375: the page name of a page row is the script's own link (class cpp-page-link, title, href to this screen),
        // the only A it draws and the only href.
        const pageLink = e => e.tagName === 'A' && e.getAttribute('class') === 'cpp-page-link' && e.getAttribute('title') === 'Show only this page, last 7 days'
          && /^http:\/\/localhost\/ads_manager\/cpp\?pages=[^&]*&start=\d{4}-\d{2}-\d{2}&end=\d{4}-\d{2}-\d{2}$/.test(e.getAttribute('href') || '');
        const odd = p => [
          ...p.drawn().filter(e => !TAGS.includes(e.tagName) && !pageLink(e)).map(e => 'tag ' + e.tagName),
          ...p.drawn().flatMap(e => Object.keys(e.attrs).filter(a => !ATTRS.includes(a) && !(a === 'href' && pageLink(e))).map(a => 'attribute ' + a)),
          ...p.drawn().filter(e => e.hasAttribute('onclick') && !CLICKS.includes(e.getAttribute('onclick'))).map(() => 'another onclick'),
          ...p.all().filter(e => Object.entries(e.attrs).some(([k, v]) => k.startsWith('on') && v.includes('ran'))).map(e => 'event on ' + e.tagName),
          ...p.all().filter(e => e.tagName === 'SCRIPT' && e.textContent.trim() === 'ran=1').map(() => 'a script'),
        ];
        JS;

    /**
     * Each place that put outside text into the page without escaping it: the data with the text t only there, the
     * picked pages, where it's shown, and what it must show.
     */
    private const PLACES = <<<'JS'
        const PLACES = {
          'item filter': {data: t => data({A: day({item_names: [t]})}), at: p => choices(p)[1], text: t => t, attrs: t => ({class: 'page-dd-item ', 'data-value': t})},
          'page row: page name': {data: t => data({[t]: day()}), at: p => body(p, 'summaryOfAdsTable')[0].children[0], text: t => t},
          'page row: main items': {data: t => data({A: day({item_pairs: pairs([t, 3])})}), at: p => body(p, 'summaryOfAdsTable')[0].children[7], text: t => `${t} · Nov 28`},
          // The main item of both pages together, but of neither page alone.
          'TOTAL: main items': {data: t => data({A: day({item_pairs: pairs(['Mat', 3], [t, 2])}), B: day({item_pairs: pairs(['Cap', 3], [t, 2])})}),
            pages: () => ['A', 'B'], at: p => body(p, 'summaryOfAdsTable')[2].children[7], text: t => `${t} · Nov 28`},
          'table title: chosen item': {data: t => data({A: day({item_names: [t]})}), choose: true, at: p => p.right().querySelector('h2'), text: t => `SUMMARY OF ADS - Nov 28, 2026 · ${t}`},
          'one page: title': {data: t => data({[t]: day()}), pages: t => [t], at: p => p.right().querySelector('h2'), text: t => `${t} – Performance by Date (Nov 28, 2026 to Nov 28, 2026)`},
          'one page: items': {data: t => data({A: day({item_names: [t, 'Mat']})}), pages: () => ['A'], at: p => body(p, 'singlePageTable')[0].children[6], text: t => `${t}\nMat`},
          'one page: CODs': {data: t => data({A: day({cods: [t, '499']})}), pages: () => ['A'], at: p => body(p, 'singlePageTable')[0].children[7], text: t => `${t}, 499`},
          'one page: CODs tooltip': {data: t => data({A: day({cods: [t, '499']})}), pages: () => ['A'], at: p => body(p, 'singlePageTable')[0].children[7],
            attrs: t => ({class: 'border px-2 py-1 text-left whitespace-nowrap overflow-hidden text-ellipsis max-w-[300px]', title: `${t}, 499`})},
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

    private function cppPage(array $query = []): string
    {
        return $this->get('/ads_manager/cpp?' . http_build_query($query + ['start' => self::DAY, 'end' => self::DAY]))->assertOk()->getContent();
    }

    private function spend(string $page, ?string $ad = null): void
    {
        DB::table('ads_manager_reports')->insert(['day' => self::DAY, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => 500,
            'messaging_conversations_started' => 10, 'impressions' => 1000]);
    }

    private function sale(string $page, string $item, string $cod = '499', ?string $ad = null): void
    {
        DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => '10:00 28-11-2026', 'ts_date' => self::DAY,
            'STATUS' => 'PROCEED', 'ITEM_NAME' => $item, 'COD' => $cod, 'botcake_ad_id' => $ad]);
    }

    /**
     * Runs $script in Node and returns what it puts in `out`. visit(opts, html) opens a page; without opts.data it keeps
     * the server's own. HTML has the pages of $pages, and IN has $in.
     */
    private function js(string $script, array $pages = [], mixed $in = null): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $pages += ['page' => $this->cppPage()];
        $json = tempnam(sys_get_temp_dir(), 'cppsafe');
        $file = $json . '.cjs';
        file_put_contents($json, json_encode([$pages, $in], JSON_THROW_ON_ERROR));
        file_put_contents($file, 'const CPP = require(' . json_encode(base_path('tests/js/cpp-page.cjs')) . ");\n"
            . "const [HTML, IN] = JSON.parse(require('fs').readFileSync(" . json_encode($json) . ", 'utf8'));\n" . self::DATA . "\n" . self::PLACES . "\n"
            . 'const visit = (opts = {}, html = HTML.page) => CPP.open(html, ' . json_encode(public_path('js/cpp-sort.js')) . ", opts);\n"
            . "(async () => {\nconst out = {};\n" . $script . "\nprocess.stdout.write(JSON.stringify(out));\n})().catch(e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        @unlink($json);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function places(): array
    {
        $places = [];
        foreach (['item filter', 'page row: page name', 'page row: main items', 'TOTAL: main items', 'table title: chosen item',
            'one page: title', 'one page: items', 'one page: CODs', 'one page: CODs tooltip'] as $place) $places[$place] = [$place];

        return $places;
    }

    #[DataProvider('places')]
    public function test_S_345_1_1_to_1_4_each_place_shows_outside_text_as_text(string $place): void
    {
        $out = $this->js(<<<'JS'
            const {place, texts} = IN, it = PLACES[place];
            for (const [kind, t] of Object.entries(texts)) {
              const p = visit({data: it.data(t), pages: it.pages && it.pages(t)});
              if (it.choose) { p.document.getElementById('itemHidden').value = t; p.run('refreshAll()'); }
              const el = it.at(p), seen = {want: {}, now: {}};
              if (it.text) { seen.want.text = it.text(t); seen.now.text = el && el.textContent; }
              if (it.attrs) { seen.want.attrs = it.attrs(t); seen.now.attrs = el && el.attrs; }
              seen.want.elements = 0; seen.now.elements = el && el.children.length;
              seen.want.odd = []; seen.now.odd = odd(p);
              out[kind] = seen;
            }
            JS, [], ['place' => $place, 'texts' => self::UNSAFE]);

        $this->assertSame(array_keys(self::UNSAFE), array_keys($out));
        foreach ($out as $kind => ['want' => $want, 'now' => $now]) $this->assertSame($want, $now, "$place, $kind");
    }

    /** Through the server: the same text as every page, item, ad group and COD at once, in every view and every action. */
    public function test_S_345_1_2_the_servers_own_data_in_every_view(): void
    {
        $groups = app(AdGroups::class);
        $i = 100;
        foreach (self::UNSAFE as $text) {
            $ad = (string) ++$i;
            $groups->setMode($text, true);
            $this->assertTrue($groups->save($text, null, $text, [$ad], [])['ok']);
            $this->spend($text, $ad);
            for ($n = 0; $n < 2; $n++) $this->sale($text, $text, $text . ' 499', $ad);
            $this->sale($text, 'Other ' . $text, $text, $ad);
        }
        $texts = array_values(self::UNSAFE);
        $pages = ['page' => $this->cppPage(), 'picked' => $this->cppPage(['pages' => implode(',', $texts)])];
        foreach ($texts as $n => $text) $pages["one$n"] = $this->cppPage(['pages' => $text]);

        $out = $this->js(<<<'JS'
            for (const view of ['page', 'picked']) {
              const p = visit({}, HTML[view]);
              p.tick();
              out[view] = {rows: p.items(), picker: p.document.querySelectorAll('#pageDdList .page-dd-item').map(i => i.getAttribute('data-value')),
                choices: choices(p).map(c => [c.getAttribute('data-value'), c.textContent])};
              for (const button of ['pageDdBtn', 'itemDdBtn']) { p.document.getElementById(button).click(); p.document.getElementById(button).click(); }
              for (const id of ['pageDdSearch', 'itemDdSearch']) { const box = p.document.getElementById(id); box.value = 'ran'; box.dispatch('input'); }
              await p.copy(false); await p.copy(true);
              for (const h of ['Page Name', 'Item Names', 'Item Names']) p.sort(h);
              for (const t of IN) { p.choose(t); await p.copy(true); }
              out[view].odd = odd(p); out[view].errors = p.calls.errors;
            }
            IN.forEach((t, n) => {
              const p = visit({}, HTML['one' + n]);
              p.copyOnePage();
              p.document.getElementById('singlePageTable').querySelectorAll('th').forEach(th => th.click());
              p.choose(t);
              const row = body(p, 'singlePageTable')[0];
              out['one' + n] = [p.right().querySelector('h2').textContent, row.children.map(c => c.textContent), row.children[7].getAttribute('title'), odd(p), p.calls.errors];
            });
            JS, $pages, $texts);

        foreach (['page', 'picked'] as $view) {
            $rows = [];
            foreach ($out[$view]['rows'] as [$name, $main, $others]) $rows[$name] = [$main, $others];
            $want = [];
            foreach ($texts as $text) $want[$text] = $want['Ad group: ' . $text] = ["$text · Nov 28", ['Other ' . $text]];
            if ($view === 'picked') {
                foreach ($texts as $text) $this->assertStringContainsString($text, $rows['TOTAL (7 pages)'][0], 'TOTAL has every main item');
                unset($rows['TOTAL (7 pages)']);
            }
            ksort($want);
            ksort($rows);
            $this->assertSame($want, $rows, $view);
            $this->assertEqualsCanonicalizing(['all', ...$texts], $out[$view]['picker'], $view);
            $items = array_merge([''], $texts, array_map(fn ($t) => 'Other ' . $t, $texts));
            $this->assertEqualsCanonicalizing($items, array_column($out[$view]['choices'], 0), $view);
            foreach ($out[$view]['choices'] as [$value, $shown]) $this->assertSame($value === '' ? 'All Items' : $value, $shown, $view);
            $this->assertSame([[], []], [$out[$view]['odd'], $out[$view]['errors']], $view);
        }
        foreach ($texts as $n => $text) {
            [$title, $cells, $tip, $odd, $errors] = $out["one$n"];
            $this->assertSame([$text . ' – Performance by Date (Nov 28, 2026 to Nov 28, 2026)', "$text\nOther $text", "$text 499, $text", "$text 499, $text", [], []],
                [$title, $cells[6], $cells[7], $tip, $odd, $errors]);
        }
    }

    public function test_S_345_1_5_text_in_the_address_is_text(): void
    {
        $this->spend('Page P');
        $texts = array_values(self::UNSAFE);
        $pages = ['several' => $this->cppPage(['pages' => implode(',', $texts)])];
        foreach ($texts as $n => $text) {
            $pages["pages$n"] = $this->cppPage(['pages' => $text]);
            $pages["ui_page$n"] = $this->cppPage(['ui_page' => $text]);
        }

        $out = $this->js(<<<'JS'
            for (const [name, html] of Object.entries(HTML)) {
              const p = visit({}, html);
              p.document.getElementById('endDate').dispatch('change');
              out[name] = [p.document.getElementById('pageHidden').value, p.document.getElementById('pageDdLabel').textContent,
                p.calls.went.map(u => new URL(u).searchParams.get('pages')), p.right().textContent.includes('No data with ad spend > 0'), odd(p)];
            }
            JS, $pages);

        foreach ($texts as $n => $text) {
            $this->assertSame([$text, $text, [$text], true, []], $out["pages$n"]);
            $this->assertSame([$text, $text, [$text], true, []], $out["ui_page$n"]);
        }
        $all = implode(',', $texts);
        $this->assertSame([$all, '7 pages selected', [$all], true, []], $out['several']);
    }

    /** The server only sends fixed kinds today, but any text must stay in the attribute. */
    public function test_S_345_1_6_the_ad_group_kind_stays_in_its_attribute(): void
    {
        $kinds = ['quotes and a tag' => '"><i class="x">kind</i>'] + self::UNSAFE;
        $out = $this->js(<<<'JS'
            for (const [name, kind] of Object.entries(IN)) {
              const p = visit({data: data({A: day()}, {A: [{label: 'Group', kind, cells: day()}]})});
              const row = p.table().querySelectorAll('tr').find(tr => tr.classList.contains('cpp-ag-row'));
              out[name] = [row.attrs, row.children.map(c => c.tagName), firsts(p), odd(p)];
            }
            JS, [], $kinds);

        $this->assertSame(array_keys($kinds), array_keys($out));
        foreach ($kinds as $name => $kind) {
            $this->assertSame([['class' => 'cpp-ag-row text-xs', 'data-ag-kind' => $kind], array_fill(0, 10, 'TD'), ['A', 'Group'], []], $out[$name], $name);
        }
    }

    public function test_S_345_2_1_the_item_filter_uses_the_exact_name(): void
    {
        $out = $this->js(<<<'JS'
            const rows = Object.fromEntries(IN.map((t, n) => ['Page ' + n, day({item_names: [t], item_pairs: pairs([t, 2])})]));
            const p = visit({data: data(rows)});
            out.choices = choices(p).map(c => [c.getAttribute('data-value'), c.textContent]);
            out.chosen = IN.map(t => {
              p.document.getElementById('itemDdBtn').click();
              p.choose(t);
              const seen = () => [...chosen(p), marked(p), firsts(p), body(p, 'cppDateTable').map(tr => tr.children[1].textContent)];
              const first = seen();
              p.run('refreshAll()'); // drawn again: the same choice
              return [first, seen()];
            });
            out.left = [p.calls.went, p.calls.fetch, p.calls.errors];
            JS, [], self::SPECIAL);

        $this->assertSame([['', 'All Items'], ...array_map(fn ($t) => [$t, $t], self::SPECIAL)], $out['choices'], 'in the same order as before');
        foreach (self::SPECIAL as $n => $name) {
            $want = [$name, $name, [$name], ["Page $n"], ['₱100.00']];
            $this->assertSame([$want, $want], $out['chosen'][$n], $name);
        }
        $this->assertSame([[], [], []], $out['left']);
    }

    public function test_S_345_2_2_search_and_all_items(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit({data: data({A: day({item_names: IN}), B: day()})});
            const box = p.document.getElementById('itemDdSearch');
            for (const q of ['nandu cafe', '& pepper', '<b>', 'CAP', '🎒', '']) {
              box.value = q; box.dispatch('input');
              out[q || 'empty'] = choices(p).filter(c => c.style.display === 'block').map(c => c.textContent);
            }
            p.choose('A < B > C');
            out.one = [...chosen(p), firsts(p)];
            p.choose('');
            out.all = [...chosen(p), marked(p), firsts(p), p.right().querySelector('h2').textContent];
            // The chosen item isn't in the data any more: back to All Items, as before.
            p.document.getElementById('itemHidden').value = 'Gone <b>';
            p.run('refreshAll()');
            out.gone = [...chosen(p), firsts(p)];
            JS, [], self::SPECIAL);

        $this->assertSame([
            'nandu cafe' => ['Ñandú Café'], '& pepper' => ['Salt & Pepper'], '<b>' => ['<b>Bold</b> Bag'], 'CAP' => ["O'Neil `Cap`"], '🎒' => ['🎒 Bag 👨‍👩‍👧'],
            'empty' => ['All Items', ...self::SPECIAL, 'Mat'],
            'one' => ['A < B > C', 'A < B > C', ['A']],
            'all' => ['', 'All Items', [''], ['A', 'B'], 'SUMMARY OF ADS - Nov 28, 2026'],
            'gone' => ['', 'All Items', ['A', 'B']],
        ], $out);
    }

    /** Through the server: the pages are picked, the address opens, and they're still the ones picked. */
    public function test_S_345_2_3_the_page_picker_and_the_address_use_the_exact_names(): void
    {
        foreach ([...self::SPECIAL, 'Not picked'] as $page) {
            $this->spend($page);
            $this->sale($page, 'Mat');
        }
        $pages = ['several' => $this->cppPage(['pages' => implode(',', self::SPECIAL)])];
        foreach (self::SPECIAL as $n => $page) $pages["one$n"] = $this->cppPage(['pages' => $page]);

        $out = $this->js(<<<'JS'
            const picker = p => p.document.querySelectorAll('#pageDdList .page-dd-item').filter(i => i.getAttribute('data-value') !== 'all');
            const ticked = p => picker(p).filter(i => i.querySelector('input').checked).map(i => i.getAttribute('data-value')).sort();
            const label = p => p.document.getElementById('pageDdLabel').textContent;
            const went = p => p.calls.went.map(u => [...new URL(u).searchParams]);
            const pick = names => {
              const p = visit();
              picker(p).forEach(i => { i.querySelector('input').checked = names.includes(i.getAttribute('data-value')); });
              p.document.getElementById('pageDdBtn').click();
              const count = p.document.getElementById('pageDdCount').textContent;
              p.document.getElementById('pageDdBtnApply').click();
              return [count, label(p), went(p)];
            };
            const open = html => {
              const p = visit({}, html), start = p.document.getElementById('startDate');
              start.value = '2026-11-27'; start.dispatch('change');
              return {ticked: ticked(p), label: label(p), went: went(p), rows: p.table() ? firsts(p).sort() : p.right().querySelector('h2').textContent};
            };
            out.one = IN.map((t, n) => [pick([t]), open(HTML['one' + n])]);
            out.several = [pick(IN), open(HTML.several)];
            const q = visit(), search = q.document.getElementById('pageDdSearch');
            search.value = 'nandu'; search.dispatch('input');
            out.found = picker(q).filter(i => i.style.display === 'flex').map(i => i.getAttribute('data-value'));
            JS, $pages, self::SPECIAL);

        $address = fn (string $start, string $pages) => [[['start', $start], ['end', self::DAY], ['pages', $pages]]];
        foreach (self::SPECIAL as $n => $page) {
            [$picked, $open] = $out['one'][$n];
            $this->assertSame(["1 page selected · $page", $page, $address(self::DAY, $page)], $picked);
            $this->assertSame(['ticked' => [$page], 'label' => $page, 'went' => $address('2026-11-27', $page),
                'rows' => "$page – Performance by Date (Nov 28, 2026 to Nov 28, 2026)"], $open);
        }
        [$picked, $open] = $out['several'];
        $this->assertSame(['10 of 11 pages selected', '10 pages selected'], array_slice($picked, 0, 2));
        $this->assertEqualsCanonicalizing(self::SPECIAL, explode(',', $picked[2][0][2][1]));
        $this->assertEqualsCanonicalizing(self::SPECIAL, $open['ticked']);
        $this->assertSame($address('2026-11-27', implode(',', self::SPECIAL)), $open['went']);
        $this->assertEqualsCanonicalizing([...self::SPECIAL, 'TOTAL (10 pages)'], $open['rows']);
        $this->assertSame(['Ñandú Café'], $out['found']);
    }

    /** As on the base: the choice has the exact name, but the filter takes off the spaces around it and finds no item. */
    public function test_S_345_2_4_spaces_around_an_item_name_work_as_before(): void
    {
        $out = $this->js(<<<'JS'
            const p = visit({data: data({A: day({item_names: ['  Fan ']}), B: day()})});
            out.choices = choices(p).map(c => c.getAttribute('data-value'));
            p.choose('  Fan ');
            out.after = [...chosen(p), firsts(p)];
            JS);

        $this->assertSame(['choices' => ['', '  Fan ', 'Mat'], 'after' => ['', 'All Items', ['A', 'B']]], $out);
    }

    /** With ordinary names, the finished page is the same as the base's, in every view and after every action. */
    public function test_S_345_3_1_ordinary_text_is_the_same_as_the_base(): void
    {
        $out = $this->js(<<<'JS'
            const DATA = {
              allDates: DAYS,
              freshness: {'Café Niño': {[LAST]: {ads: '2026-11-28 09:00', order: '2026-11-28 12:30'}}},
              rawData: {
                'Café Niño': {'2026-11-27': cell(400, ["O'Neil Cap", '299', 4], ['Mat (2 pcs), blue', '199', 1]), [LAST]: cell(300, ['Salt & Pepper', '1,499', 2], ['12" Pan 🍳', '350', 2])},
                'Tools & More': {[LAST]: cell(700, ['Salt & Pepper', '1,499', 5], ['Café Mug', '99', 1])},
                "Nena's 24/7 Shop": {'2026-11-27': cell(90, ['10', '199', 2], ['2', '199', 1])},
              },
              adGroupRows: {'Tools & More': [{label: 'Ad group: Mugs & Pans', kind: 'group', cells: {[LAST]: cell(700, ['Salt & Pepper', '1,499', 5], ['Café Mug', '99', 1])}}]},
            };
            const VIEWS = {all: {}, onePage: {pages: ['Café Niño']}, picked: {pages: ['Tools & More', 'Café Niño']}, item: {item: 'Salt & Pepper'}, quotes: {item: '12" Pan 🍳'}};
            // Spec 363 added the "Days running" column after this base was taken: it is taken out of the HTML and of
            // the copies (CPP.noDaysRunning) and its header isn't clicked; dr counts the cells taken out per view.
            out.dr = {};
            for (const [name, view] of Object.entries(VIEWS)) {
              const p = visit({data: DATA, pages: view.pages}), seen = out[name] = {};
              if (view.item) p.choose(view.item);
              out.dr[name] = [CPP.daysRunningCells(p.right().innerHTML), p.table() ? p.rows().length + 1 : 0];
              const look = () => [CPP.noDaysRunning(p.right().innerHTML), p.document.getElementById('itemDdList').innerHTML, p.document.getElementById('cppFreshness').textContent, ...chosen(p)];
              seen.look = look();
              // Since spec 346, the last cell of a row can also end with a list of prices, and only prices.
              p.tick(); seen.others = CPP.noDaysRunning(p.right().innerHTML).replace(/<div class="cpp-other-prices">(?:<div>(?: ?<span>[₱\d,.—]+<\/span>)+<\/div>)+<\/div>(?=<\/td>\s*<\/tr>)/g, ''); p.tick();
              seen.same = JSON.stringify(look()) === JSON.stringify(seen.look);
              seen.copied = (p.table() ? [await p.copy(false), await p.copy(true)] : [p.copyOnePage()]).map(CPP.noDaysRunning);
              seen.sorted = (p.table() ? ['summaryOfAdsTable', 'cppDateTable'] : ['singlePageTable']).map(id =>
                p.document.getElementById(id).querySelectorAll('th').filter(th => !th.hasAttribute('data-days-running'))
                  .map(th => { th.click(); const order = firsts(p, id); th.click(); return [th.textContent, order, firsts(p, id)]; }));
              seen.charts = p.calls.charts;
              seen.asked = [p.calls.fetch, p.calls.went, p.calls.errors];
            }
            JS);

        // Spec 363: exactly one "Days running" cell per row and one in the header was taken out, nothing else.
        foreach ($out['dr'] as $view => [$cells, $rows]) $this->assertSame($rows, $cells, "$view: Days running cells");
        $this->assertSame([4, 0], [$out['dr']['all'][0], $out['dr']['onePage'][0]], 'the header and three rows; none on one page');
        unset($out['dr']);
        $base = json_decode(file_get_contents(__DIR__ . '/fixtures/345-base.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($base), array_keys($out));
        foreach ($base as $view => $was) $this->assertSame($was, $out[$view], $view);
    }

    public function test_S_345_3_2_copies_have_the_original_names_and_the_sort_goes_by_them(): void
    {
        $names = [...self::SPECIAL, ...array_values(self::UNSAFE)];
        $out = $this->js(<<<'JS'
            const rows = Object.fromEntries(IN.map(t => [t, day({item_names: [t, 'Mat'], item_pairs: pairs([t, 2]), cods: [t, '499']})]));
            const groups = Object.fromEntries(IN.map(t => [t, [{label: 'Ad group: ' + t, kind: 'group', cells: rows[t]}]]));
            const p = visit({data: data(rows, groups)});
            const column = (text, n) => text.split('\n').slice(1).map(line => line.split('\t')[n]);
            const copies = [await p.copy(false), await p.copy(true)];
            out.pages = column(copies[0], 0); out.items = column(copies[0], 7);
            out.groupPages = column(copies[1], 0); out.groupItems = column(copies[1], 7);
            out.onePage = IN.map(t => { const q = visit({data: data(rows), pages: [t]}); return q.copyOnePage().split('\n')[1].split('\t').slice(6, 8); });
            const order = h => { p.sort(h); return firsts(p).filter(x => IN.includes(x)); };
            out.sorted = [order('Page Name'), order('Page Name'), order('Item Names'), order('Item Names')];
            const compare = (a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'});
            const item = t => `${t} · Nov 28`;
            out.want = [[...IN].sort(compare), [...IN].sort((a, b) => compare(b, a)),
              [...IN].sort((a, b) => compare(item(a), item(b))), [...IN].sort((a, b) => compare(item(b), item(a)))];
            JS, [], $names);

        $items = array_map(fn ($t) => "$t · Nov 28", $names);
        $this->assertSame([$names, $items], [$out['pages'], $out['items']], 'Copy Table');
        $this->assertSame(array_merge(...array_map(fn ($t) => [$t, "Ad group: $t"], $names)), $out['groupPages'], 'Copy with ad groups');
        $this->assertSame(array_merge(...array_map(fn ($t) => [$t, $t], $items)), $out['groupItems'], 'Copy with ad groups');
        $this->assertSame(array_map(fn ($t) => ["$t, Mat", "$t, 499"], $names), $out['onePage'], 'Copy Table of one page');
        $this->assertSame($out['want'], $out['sorted']);
    }

    public function test_S_345_4_1_the_data_in_the_script_cant_end_it_and_reads_back_the_same(): void
    {
        $texts = [...array_values(self::UNSAFE), ...self::SPECIAL, '</ScRiPt >', '<!-- --> ]]>', "line\u{2028}and\u{2029}paragraph", "new\r\nline\ttab", '*/ // \\', "\u{0}"];
        $cells = [self::DAY => ['cpp' => 1.5, 'orders' => 1, 'cpm' => null, 'cpi' => 0.1, 'spent' => 1500.25, 'item_names' => $texts,
            'item_pairs' => array_map(fn ($t) => ['i' => $t, 'c' => $t, 'n' => 1], $texts), 'cods' => $texts, 'tcpr_fail' => 0, 'proceed' => 1]];
        $sent = [];
        foreach ($texts as $text) {
            $sent['matrix'][$text] = $cells;
            $sent['adGroupRows'][$text] = [['label' => $text, 'kind' => $text, 'cells' => $cells]];
            $sent['freshness'][$text] = [$text => ['ads' => $text, 'order' => $text]];
        }
        $sent['allDates'] = [self::DAY, ...$texts];
        $bad = implode('', array_slice($texts, 0, -1));
        $html = view('ads_manager.cpp', $sent + ['start' => $bad, 'end' => $bad, 'selectedPages' => $texts])->render();

        $this->assertSame(1, preg_match('~<script>\s*// --- Data from server ---(.*?)</script~is', $html, $script));
        $this->assertStringContainsString('function tcprBadge(pct)', $script[1], 'the script goes on to its own end');
        $this->assertSame(6, preg_match_all('~^\s*const (?:rawData|allDates|srvStart|srvEnd|adGroupRows|freshness)\s*= (.*?);~m', $script[1], $values));
        foreach ($values[1] as $value) $this->assertSame(0, preg_match('/[<>&\x{2028}\x{2029}\x00]/u', $value), 'none of these in the data');

        $out = $this->js(<<<'JS'
            const p = visit({}, HTML.bad);
            const read = JSON.parse(p.run('JSON.stringify({matrix: rawData, adGroupRows, freshness, allDates, start: srvStart, end: srvEnd})'));
            out.same = Object.keys(IN).filter(k => JSON.stringify(read[k]) !== JSON.stringify(IN[k]));
            out.keys = Object.keys(read);
            out.dates = ['startDate', 'endDate'].map(id => p.document.getElementById(id).getAttribute('value') === IN.start);
            out.odd = odd(p);
            JS, ['bad' => $html], $sent + ['start' => $bad, 'end' => $bad]);

        $this->assertSame(['same' => [], 'keys' => ['matrix', 'adGroupRows', 'freshness', 'allDates', 'start', 'end'], 'dates' => [true, true], 'odd' => []], $out);
    }

    public function test_S_345_4_2_the_addresses_in_the_script_read_back_the_same(): void
    {
        URL::forceRootUrl('http://localhost/a&b');
        $html = view('ads_manager.cpp', ['matrix' => [], 'allDates' => [self::DAY], 'start' => self::DAY, 'end' => self::DAY])->render();
        URL::forceRootUrl(null);

        $out = $this->js(<<<'JS'
            const p = visit({}, HTML.address);
            p.run('saveCppSnapshot()');
            p.document.getElementById('startDate').dispatch('change');
            out.went = p.calls.went.map(u => u.split('?')[0]);
            out.asked = p.calls.fetch.map(f => f[0]);
            JS, ['address' => $html]);

        $this->assertSame(['went' => ['http://localhost/a&b/ads_manager/cpp'], 'asked' => ['http://localhost/a&b/ads_manager/cpp/snapshot']], $out);
    }
}

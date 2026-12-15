<?php

namespace Tests\Feature\CPP;

use App\Services\SiteRead\CppRead;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\SiteRead\CppRows;

require_once __DIR__ . '/../SiteRead/CppRows.php';

/**
 * Spec 388 S-388.A.1 ("equal to CPPController's numbers"): the signed read's CPP table is the table the page itself draws.
 * The page of /ads_manager/cpp runs in Node (tests/js/cpp-page.cjs) on the server's own data, and its Summary by Page,
 * TOTAL row and Performance by Date are read cell by cell; the read's answer, written with the page's own formatting
 * (toFixed(2), tcprBadge, modeItemsText, modePriceText, fmtISO), must give the same text in every cell: for every page,
 * with the item filter, and with a selection of pages against the same pages as a Page list.
 */
class CppReadSameNumbersTest extends ChatblastTestCase
{
    use CppRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cppTables();
        $this->travelTo(Carbon::parse('2026-12-07 15:00:00', 'Asia/Manila'));
        $this->actingAs($this->user('CEO', 'ceo@example.test'));
        foreach (['Shop A' => '1001', 'Shop B' => '1002', 'Shop C' => '1003'] as $page => $id) {
            DB::table('page_settings')->insert(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::forget(\App\Models\BotcakeChat::PAGE_MAP_CACHE);

        foreach ([
            ['Shop A', '2026-12-01', 120.5, 12, 3400], ['Shop A', '2026-12-02', 80, 0, 0], ['Shop A', '2026-12-05', 0, 4, 900],
            ['shop  b', '2026-12-02', 300.25, 30, 12000], ['Shop B', '2026-12-03', 99.99, 9, 4500], ['Shop B', '2026-12-06', 33.33, 7, 1234],
            ['Shop D', '2026-12-04', 75, 6, 2000], ['Shop A', '2026-11-20', 999, 99, 9999],
        ] as [$page, $day, $php, $msgs, $imps]) {
            $this->spend($page, $day, $php, $msgs, $imps);
        }
        foreach ([
            ['Shop A', '2026-12-01', 'PROCEED', 'Tripod', '499'], ['Shop A', '2026-12-01', 'CANNOT PROCEED', 'Tripod', '499'],
            ['Shop A', '2026-12-01', 'PROCEED', 'Ring Light', '₱699.00'], ['Shop A', '2026-12-02', 'PROCEED', 'Ring Light', '699'],
            ['Shop A', '2026-12-06', 'PROCEED', 'Tripod', '499'], ['Shop B', '2026-12-02', 'PROCEED', 'Lamp', '350'],
            ['Shop B', '2026-12-02', 'PROCEED', 'Lamp', '350'], ['Shop B', '2026-12-03', 'CANNOT PROCEED', 'Fan', '899'],
            ['Shop B', '2026-12-03', 'PROCEED', 'Tripod', '459'], ['Shop B', '2026-12-06', 'CANNOT PROCEED', 'Fan', '899'],
            ['Shop D', '2026-12-04', 'PROCEED', 'Tripod', '499'], ['Shop D', '2026-12-04', 'PROCEED', 'Mug', '199'],
            ['Shop C', '2026-12-03', 'PROCEED', 'Mug', '199'],
        ] as [$page, $day, $status, $item, $cod]) {
            $this->sale($page, $day, $status, $item, $cod);
        }
    }

    private function api(?array $pages = null, ?string $item = null): array
    {
        return json_decode(json_encode(app(CppRead::class)->read('2026-12-01', '2026-12-07', $pages, $item)), true);
    }

    /** The page's cells and the read's, both as the page writes them, from one visit per case. */
    private function both(array $cases): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $html = $this->get('/ads_manager/cpp?start=2026-12-01&end=2026-12-07')->assertOk()->getContent();
        $json = tempnam(sys_get_temp_dir(), 'cpp388');
        $file = $json . '.cjs';
        file_put_contents($json, json_encode(['html' => $html, 'cases' => $cases], JSON_THROW_ON_ERROR));
        file_put_contents($file, 'const CPP = require(' . json_encode(base_path('tests/js/cpp-page.cjs')) . ");\n"
            . 'const IN = JSON.parse(require("fs").readFileSync(' . json_encode($json) . ", 'utf8'));\n"
            . 'const SORT = ' . json_encode(public_path('js/cpp-sort.js')) . ";\n" . <<<'JS'
            const out = {};
            const text = (cell, extra) => cell.childNodes.filter(n => !(n.className || '').split(/\s+/).includes(extra)).map(n => n.textContent).join('').trim();
            const cells = tr => tr.children.slice(0, 9).map((td, i) => i === 7 ? text(td, 'cpp-other-items') : i === 8 ? text(td, 'cpp-other-prices') : td.textContent.trim());
            for (const [name, c] of Object.entries(IN.cases)) {
              const p = CPP.open(IN.html, SORT, c.pages ? {pages: c.pages} : {});
              if (c.item) p.choose(c.item);
              const rows = p.rows();
              const dateRows = p.document.getElementById('cppDateTable').querySelector('tbody').children;
              const money = v => v === null ? '—' : `₱${v.toFixed(2)}`;
              const pct = v => v === null ? '—' : `${v.toFixed(2)}%`;
              const lines = m => JSON.stringify(m.map(l => ({items: l.items, cods: l.prices, isTie: l.tie, date: l.date})));
              const items = m => [p.run(`modeItemsText(${lines(m)})`), p.run(`modePriceText(${lines(m)})`)];
              const a = c.api;
              out[name] = {
                page: {
                  rows: rows.filter(tr => (tr.className || '').includes('cpp-page-row')).map(cells),
                  total: rows.filter(tr => tr.children[0].textContent.startsWith('TOTAL (')).map(cells),
                  dates: dateRows.map(tr => tr.children.map(td => td.textContent.trim())),
                },
                api: {
                  rows: a.rows.map(r => [r.page, money(r.spent), String(r.orders), money(r.cpp), money(r.cpi), money(r.cpm), pct(r.tcpr_pct), ...items(r.main_items)]),
                  total: c.pages && a.total.pages >= 2 ? [[`TOTAL (${a.total.pages} pages)`, money(a.total.spent), String(a.total.orders), money(a.total.cpp), money(a.total.cpi), money(a.total.cpm), pct(a.total.tcpr_pct), ...items(a.total.main_items)]] : [],
                  dates: a.by_date.map(d => [p.run(`fmtISO(${JSON.stringify(d.date)})`), money(d.spent), String(d.orders), money(d.cpp), money(d.cpi), money(d.cpm), pct(d.tcpr_pct)]),
                },
              };
            }
            process.stdout.write(JSON.stringify(out));
            JS);
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        @unlink($json);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_S_388_A_1_every_cell_of_the_read_is_the_pages_own_cell(): void
    {
        $all = ['Shop A', 'Shop B', 'Shop C', 'Shop D', 'shop  b'];
        $out = $this->both([
            'every page' => ['api' => $this->api(), 'pages' => null],
            'every page, picked (TOTAL row)' => ['api' => $this->api(), 'pages' => $all],
            'item Tripod' => ['api' => $this->api(null, 'Tripod'), 'pages' => $all, 'item' => 'Tripod'],
            'item Lamp' => ['api' => $this->api(null, 'Lamp'), 'pages' => null, 'item' => 'Lamp'],
            // Page 1002 is Shop B; "shop  b" is the same page to the CPP table (spaces and case aside).
            'Pages 1001 and 1002' => ['api' => $this->api(['1001', '1002']), 'pages' => ['Shop A', 'Shop B', 'shop  b']],
        ]);

        $this->assertCount(4, $out['every page']['page']['rows'], 'Shop C has orders and no spend: not a row');
        $this->assertCount(1, $out['every page, picked (TOTAL row)']['page']['total']);
        foreach ($out as $case => $both) {
            $this->assertNotEmpty($both['page']['rows'], $case);
            $this->assertSame($both['page'], $both['api'], $case);
        }
    }
}

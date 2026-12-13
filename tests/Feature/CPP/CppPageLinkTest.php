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
 * /ads_manager/cpp: the page name of each page row in the by-page table is a link to the same screen, filtered to that
 * page, for the 7 days ending on the End date shown (spec 375). The server builds each page's address (pageLinks); the
 * page and its whole script also run in Node (tests/js/cpp-page.cjs) to check the drawn link. Every name is made up.
 */
class CppPageLinkTest extends ChatblastTestCase
{
    private const END = '2026-12-13';

    /** Names with a space and &, a quote, non-ASCII letters, and a plain one. */
    private const PAGES = ['Salt & Pepper Shop', "O'Neil Bags", 'Ñandú Café', 'Plain'];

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

    private function spend(string $page, string $day = self::END, ?string $ad = null): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => 500,
            'messaging_conversations_started' => 10, 'impressions' => 1000]);
    }

    private function sale(string $page, string $day = self::END, ?string $ad = null): void
    {
        DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => '10:00 ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day,
            'STATUS' => 'PROCEED', 'ITEM_NAME' => 'Mat', 'COD' => '499', 'botcake_ad_id' => $ad]);
    }

    private function seedPages(string $day = self::END): void
    {
        foreach (self::PAGES as $page) {
            $this->spend($page, $day);
            $this->sale($page, $day);
        }
    }

    private function cppUrl(array $query): string
    {
        return '/ads_manager/cpp?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** The address the page name of $page must open. */
    private static function link(string $page, string $start, string $end): string
    {
        return 'http://localhost/ads_manager/cpp?pages=' . rawurlencode($page) . "&start=$start&end=$end";
    }

    /** Runs $script in Node on the page in HTML and returns what it puts in `out`. */
    private function js(string $html, string $script): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $json = tempnam(sys_get_temp_dir(), 'cpplink');
        $file = $json . '.cjs';
        file_put_contents($json, json_encode($html, JSON_THROW_ON_ERROR));
        file_put_contents($file, 'const CPP = require(' . json_encode(base_path('tests/js/cpp-page.cjs')) . ");\n"
            . "const HTML = JSON.parse(require('fs').readFileSync(" . json_encode($json) . ", 'utf8'));\n"
            . 'const p = CPP.open(HTML, ' . json_encode(public_path('js/cpp-sort.js')) . ");\n"
            . "const cells = () => p.rows().map(tr => { const td = tr.children[0], a = td.children[0];\n"
            . "  return [tr.className, td.textContent, td.children.length, a ? [a.tagName, a.getAttribute('href'), a.getAttribute('title'), a.attrs.onclick ?? null] : null]; });\n"
            . "(async () => {\nconst out = {};\n" . $script . "\nprocess.stdout.write(JSON.stringify(out));\n})().catch(e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        @unlink($json);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_S_375_L1_the_server_gives_each_page_its_last_7_days_address(): void
    {
        $this->seedPages();
        $res = $this->get($this->cppUrl(['start' => self::END, 'end' => self::END]))->assertOk();

        $want = [];
        foreach (self::PAGES as $page) $want[$page] = self::link($page, '2026-12-07', self::END);
        $links = $res->viewData('pageLinks');
        ksort($want);
        ksort($links);
        $this->assertSame($want, $links);

        // Encoded: the address reads back to the exact name and dates.
        $this->assertStringContainsString('pages=Salt%20%26%20Pepper%20Shop&start=2026-12-07&end=2026-12-13', $links['Salt & Pepper Shop']);
        foreach ($links as $page => $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $this->assertSame(['pages' => (string) $page, 'start' => '2026-12-07', 'end' => self::END], $q, $page);
        }
    }

    public function test_S_375_L1_the_7_days_end_on_the_end_date_shown_across_a_month(): void
    {
        $this->seedPages('2026-12-03');
        // A range that isn't 7 days, ending Dec 3: the link is Nov 27 to Dec 3, whatever the start was.
        $links = $this->get($this->cppUrl(['start' => '2026-11-01', 'end' => '2026-12-03']))->assertOk()->viewData('pageLinks');
        $this->assertSame(self::link('Plain', '2026-11-27', '2026-12-03'), $links['Plain']);

        // Reversed dates are swapped first, as the screen already does: End is the later one.
        $links = $this->get($this->cppUrl(['start' => '2026-12-03', 'end' => '2026-11-30']))->assertOk()->viewData('pageLinks');
        $this->assertSame(self::link('Plain', '2026-11-27', '2026-12-03'), $links['Plain']);
    }

    public function test_S_375_L1_L2_the_drawn_name_is_a_plain_link_on_page_rows_only(): void
    {
        $groups = app(AdGroups::class);
        $groups->setMode('Plain', true);
        $this->assertTrue($groups->save('Plain', null, 'Group One', ['101'], [])['ok']);
        foreach (self::PAGES as $page) {
            $ad = $page === 'Plain' ? '101' : null;
            $this->spend($page, self::END, $ad);
            $this->sale($page, self::END, $ad);
        }
        $all = $this->get($this->cppUrl(['start' => self::END, 'end' => self::END]))->assertOk()->getContent();
        $two = $this->get($this->cppUrl(['pages' => 'Salt & Pepper Shop,Plain', 'start' => self::END, 'end' => self::END]))->assertOk()->getContent();

        $out = $this->js($all, <<<'JS'
            out.rows = cells();
            p.sort('Page Name');
            out.sorted = p.rows().map(tr => tr.children[0].textContent);
            out.copied = await p.copy(true);
            out.left = [p.calls.went, p.calls.errors];
            JS);
        $title = 'Show only this page, last 7 days';
        $link = fn (string $page) => ['A', self::link($page, '2026-12-07', self::END), $title, null];
        $rows = [];
        foreach ($out['rows'] as [$class, $text, $children, $a]) $rows[$text] = [$class, $children, $a];
        ksort($rows);
        $this->assertSame([
            'Ad group: Group One' => ['cpp-ag-row text-xs', 0, null],
            "O'Neil Bags" => ['cpp-page-row', 1, $link("O'Neil Bags")],
            'Plain' => ['cpp-page-row', 1, $link('Plain')],
            'Salt & Pepper Shop' => ['cpp-page-row', 1, $link('Salt & Pepper Shop')],
            'Ñandú Café' => ['cpp-page-row', 1, $link('Ñandú Café')],
        ], $rows);
        // Sorting by Page Name still sorts by the name (the group stays under its page), and the copy has the names as text.
        $this->assertSame(['Ñandú Café', "O'Neil Bags", 'Plain', 'Ad group: Group One', 'Salt & Pepper Shop'], $out['sorted']);
        foreach (self::PAGES as $page) $this->assertStringContainsString("\n$page\t", $out['copied']);
        $this->assertStringNotContainsString('http', $out['copied']);
        $this->assertSame([[], []], $out['left']);

        // Two picked pages: the TOTAL row has no link.
        $out = $this->js($two, 'out.rows = cells();');
        $total = array_values(array_filter($out['rows'], fn ($r) => str_starts_with($r[1], 'TOTAL')));
        $this->assertSame([['bg-blue-50 font-bold border-t-2 border-blue-300', 'TOTAL (2 pages)', 0, null]], $total);
        $this->assertCount(2, array_filter($out['rows'], fn ($r) => $r[0] === 'cpp-page-row' && $r[3][0] === 'A'));
    }

    public function test_S_375_L3_the_link_opens_with_that_page_picked(): void
    {
        $this->seedPages();
        $this->seedPages('2026-12-07');

        // The link's address as the first test pins it. Opening it with the page picked already worked before spec 375.
        foreach (self::PAGES as $page) {
            $res = $this->get(substr(self::link($page, '2026-12-07', self::END), strlen('http://localhost')))->assertOk();
            $this->assertSame([$page], $res->viewData('selectedPages'), $page);
            $this->assertSame(['2026-12-07', self::END], [$res->viewData('start'), $res->viewData('end')], $page);
            $out = $this->js($res->getContent(), <<<'JS'
                const picker = p.document.querySelectorAll('#pageDdList .page-dd-item');
                out.ticked = picker.filter(i => i.querySelector('input').checked).map(i => i.getAttribute('data-value'));
                out.hidden = p.document.getElementById('pageHidden').value;
                out.label = p.document.getElementById('pageDdLabel').textContent;
                out.dates = [p.document.getElementById('startDate').value, p.document.getElementById('endDate').value];
                out.title = p.right().querySelector('h2').textContent;
                JS);
            $this->assertSame(['ticked' => [$page], 'hidden' => $page, 'label' => $page, 'dates' => ['2026-12-07', self::END],
                'title' => "$page – Performance by Date (Dec 7, 2026 to Dec 13, 2026)"], $out, $page);
        }
    }
}

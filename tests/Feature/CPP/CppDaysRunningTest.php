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
 * /ads_manager/cpp: "Days running" of each page's main item (spec 363). The number comes from daily_page_primary_item:
 * the consecutive days, ending at the anchor day (End, or the page's latest row before it), that the anchor's
 * primary_item_key was the page's main item. The page and its whole script also run in Node (tests/js/cpp-page.cjs).
 * Every page and item name here is made up.
 */
class CppDaysRunningTest extends ChatblastTestCase
{
    private const END = '2026-12-08';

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
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_10_16_000001_add_is_tie_to_daily_page_primary_item.php',
        ]]);
        $this->actingAs($this->user());
    }

    private static function day(int $back, string $from = self::END): string
    {
        return date('Y-m-d', strtotime("$from -$back days"));
    }

    private function spend(string $page, string $day = self::END, ?string $ad = null, float $php = 500): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => $php,
            'messaging_conversations_started' => 10, 'impressions' => 1000]);
    }

    private function sale(string $page, string $item, string $day = self::END, ?string $ad = null): void
    {
        DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => '10:00 ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day,
            'STATUS' => 'PROCEED', 'ITEM_NAME' => $item, 'COD' => '499', 'botcake_ad_id' => $ad]);
    }

    /** One daily_page_primary_item row per day from $from to $to, as DailyPrimaryItemService writes them. */
    private function main(string $label, string $item, string $from, string $to, bool $tie = false, ?float $price = null): void
    {
        for ($d = $from; $d <= $to; $d = self::day(-1, $d)) {
            DB::table('daily_page_primary_item')->insert([
                'ts_date' => $d, 'page_label' => $label, 'page_key' => mb_strtolower(trim($label)),
                'primary_item' => $item, 'primary_item_key' => str_replace([' ', '-', '_'], '', mb_strtolower(trim($item))),
                'primary_orders' => 5, 'total_orders_all' => 8, 'is_tie' => $tie, 'primary_mode_cod' => $price, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function running(string $start = '2026-12-01', string $end = self::END): array
    {
        return $this->get("/ads_manager/cpp?start=$start&end=$end")->assertOk()->viewData('daysRunning');
    }

    /** The H case of DR1: Item A on Dec 1 to Dec 8, Item B on Nov 30. */
    private function happy(string $page = 'Sunny Page'): void
    {
        $this->spend($page);
        $this->main($page, 'Item B', '2026-11-30', '2026-11-30');
        $this->main($page, 'Item A', '2026-12-01', self::END);
    }

    // ── DR1: the number ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_DR1_H_eight_days_of_item_a_after_a_day_of_item_b(): void
    {
        $this->happy();

        $this->assertSame(['Sunny Page' => [
            'days' => 8, 'plus' => false, 'text' => '8', 'item' => 'Item A', 'key' => 'itema', 'since' => '2026-12-01', 'anchor' => self::END, 'price' => null,
        ]], $this->running());
    }

    public function test_DR1_the_start_date_does_not_limit_the_count(): void
    {
        $this->happy();

        $this->assertSame(8, $this->running(self::END, self::END)['Sunny Page']['days'], 'a one-day range of Dec 8 still shows 8');
        $this->assertSame(8, $this->running('2026-12-07', self::END)['Sunny Page']['days']);
    }

    public function test_DR1_the_anchor_is_the_latest_row_on_or_before_end_when_end_has_none(): void
    {
        $this->spend('Late Page');
        $this->main('Late Page', 'Item B', '2026-11-30', '2026-11-30');
        $this->main('Late Page', 'Item A', '2026-12-01', '2026-12-06'); // Dec 7 and 8 not imported yet
        $this->main('Late Page', 'Item C', '2026-12-09', '2026-12-09'); // after End: never read

        $r = $this->running()['Late Page'];
        $this->assertSame([6, '6', 'Item A', '2026-12-01', '2026-12-06'], [$r['days'], $r['text'], $r['item'], $r['since'], $r['anchor']]);
    }

    public function test_DR1_a_day_without_a_row_ends_the_streak(): void
    {
        $this->spend('Gap Page');
        $this->main('Gap Page', 'Item A', '2026-12-01', '2026-12-03');
        $this->main('Gap Page', 'Item A', '2026-12-05', self::END); // no orders on Dec 4

        $r = $this->running()['Gap Page'];
        $this->assertSame([4, '2026-12-05'], [$r['days'], $r['since']]);
    }

    public function test_DR1_a_tie_day_still_counts_as_the_items_day(): void
    {
        $this->spend('Tie Page');
        $this->main('Tie Page', 'Item B', '2026-11-30', '2026-11-30');
        $this->main('Tie Page', 'Item A', '2026-12-01', '2026-12-03');
        $this->main('Tie Page', 'Item A', '2026-12-04', '2026-12-04', true);
        $this->main('Tie Page', 'Item A', '2026-12-05', self::END);

        $this->assertSame(8, $this->running()['Tie Page']['days']);
    }

    public function test_DR1_the_same_item_family_under_another_spelling_counts(): void
    {
        $this->spend('Family Page');
        $this->main('Family Page', 'Item A', '2026-12-01', '2026-12-04');
        $this->main('Family Page', 'item-a', '2026-12-05', self::END); // same primary_item_key "itema"

        $r = $this->running()['Family Page'];
        $this->assertSame([8, 'item-a'], [$r['days'], $r['item']], 'the label is the anchor day\'s');
    }

    public function test_DR1_no_row_in_the_look_back_window_shows_a_dash(): void
    {
        $this->spend('Old Page');
        $this->main('Old Page', 'Item A', self::day(140), self::day(121)); // all before End − 120

        $this->assertArrayNotHasKey('Old Page', $this->running());
        $this->assertSame(['Old Page' => '—'], $this->cells()['text']);
    }

    public function test_DR1_a_streak_longer_than_the_window_shows_120_plus(): void
    {
        $this->spend('Long Page');
        $this->main('Long Page', 'Item A', self::day(130), self::END);
        $this->spend('Exact Page');
        $this->main('Exact Page', 'Item B', self::day(120), self::day(120));
        $this->main('Exact Page', 'Item A', self::day(119), self::END);

        $run = $this->running();
        $this->assertSame([121, true, '120+', self::day(120)], [$run['Long Page']['days'], $run['Long Page']['plus'], $run['Long Page']['text'], $run['Long Page']['since']]);
        $this->assertSame([120, false, '120'], [$run['Exact Page']['days'], $run['Exact Page']['plus'], $run['Exact Page']['text']], 'exactly 120 is known: End − 120 was another item');
    }

    public function test_DR1_a_streak_reaching_the_window_from_an_earlier_anchor_says_at_least(): void
    {
        $this->spend('Quiet Page');
        $this->main('Quiet Page', 'Item A', self::day(130), self::day(5)); // nothing in the last 5 days

        $r = $this->running()['Quiet Page'];
        $this->assertSame([116, true, '116+'], [$r['days'], $r['plus'], $r['text']], 'only End − 120 to End − 5 is read: at least 116');
    }

    public function test_DR1_page_names_match_with_inner_spaces_and_mixed_case(): void
    {
        // The CPP rows are keyed with all whitespace removed; page_key is LOWER(TRIM(label)).
        $this->spend('Cozy  Home   STORE');          // two and three inner spaces on the ads side
        $this->main('cozy home store', 'Item A', '2026-12-03', self::END);
        $this->spend('Mixed Case Shop');
        $this->main('  mixed CASE shop ', 'Item B', '2026-12-06', self::END);
        $this->spend('Cozy Home');                    // a shorter name is another page
        $this->spend('Two Spaces');                   // two keys that differ only in spaces: the exact one wins
        $this->main('two spaces', 'Item C', '2026-12-07', self::END);
        $this->main('twospaces', 'Item D', '2026-12-08', self::END);

        $run = $this->running();
        $this->assertSame(6, $run['Cozy  Home   STORE']['days']);
        $this->assertSame(3, $run['Mixed Case Shop']['days']);
        $this->assertArrayNotHasKey('Cozy Home', $run);
        $this->assertSame(['Item C', 2], [$run['Two Spaces']['item'], $run['Two Spaces']['days']]);
    }

    public function test_DR1_one_bounded_query_with_only_the_needed_columns(): void
    {
        foreach (range(1, 12) as $i) { $this->spend("Page $i"); $this->main("Page $i", 'Item A', '2026-12-01', self::END); }
        $this->main('Far Page', 'Item A', self::day(200), self::day(121));

        DB::enableQueryLog();
        $run = $this->running();
        $queries = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'daily_page_primary_item')));
        DB::disableQueryLog();

        // The other statement naming the table is Schema::hasTable's look in sqlite_master, which reads no rows.
        $reads = array_values(array_filter($queries, fn ($q) => str_contains($q['query'], 'from "daily_page_primary_item"')));

        $this->assertCount(12, $run);
        $this->assertCount(1, $reads, 'one query for all pages');
        $this->assertStringContainsString('select "ts_date", "page_key", "primary_item", "primary_item_key", "primary_mode_cod" from "daily_page_primary_item" where "ts_date" between ? and ?', $reads[0]['query']);
        $this->assertSame([self::day(120), self::END], $reads[0]['bindings']);
    }

    public function test_DR1_a_bad_end_or_no_table_leaves_the_column_empty(): void
    {
        $this->happy();
        $map = new \ReflectionMethod(\App\Http\Controllers\CPPController::class, 'daysRunning');
        $controller = app(\App\Http\Controllers\CPPController::class);
        foreach (['2026-13-45', '2026-02-30', 'not-a-date', "2026-12-08' OR 1=1", '', '2026-12-8'] as $bad) {
            $this->assertSame([], $map->invoke($controller, ['Sunny Page'], $bad), $bad);
        }
        $this->assertSame(8, $map->invoke($controller, ['Sunny Page'], self::END)['Sunny Page']['days']);

        // The page itself: an odd `pages` value is only pre-fill (as before), and the start date only narrows the CPP
        // numbers. A bad start or end date fails in buildData() before this column is read, as on the base.
        $res = $this->get('/ads_manager/cpp?start=2026-12-01&end=' . self::END . '&pages=' . urlencode('<b>x</b>,Sunny Page'))->assertOk();
        $this->assertSame(8, $res->viewData('daysRunning')['Sunny Page']['days']);

        Schema::drop('daily_page_primary_item');
        $this->assertSame([], $this->running());
        $this->assertStringContainsString('const daysRunning = {};', $this->get('/ads_manager/cpp?start=2026-12-01&end=' . self::END)->getContent());
    }

    // ── The page in Node: DR1 cells, DR2 titles, DR3 sort, copy, ad groups, TOTAL ─────────────────────────────────

    /** Runs $script in Node with the page; visit(opts) opens it (opts.data replaces the server's data). */
    private function js(string $script, ?string $html = null): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $html ??= $this->get('/ads_manager/cpp?start=2026-12-01&end=' . self::END)->assertOk()->getContent();
        $json = tempnam(sys_get_temp_dir(), 'cppdays');
        $file = $json . '.cjs';
        file_put_contents($json, json_encode($html, JSON_THROW_ON_ERROR));
        file_put_contents($file, 'const CPP = require(' . json_encode(base_path('tests/js/cpp-page.cjs')) . ");\n"
            . "const HTML = JSON.parse(require('fs').readFileSync(" . json_encode($json) . ", 'utf8'));\n"
            . 'const visit = (opts = {}) => CPP.open(HTML, ' . json_encode(public_path('js/cpp-sort.js')) . ", opts);\n"
            . "const col = p => p.table().querySelectorAll('th').map(th => th.textContent).indexOf('Days running');\n"
            . "const firsts = p => p.rows().map(tr => tr.children[0].textContent);\n"
            . "const cell = (p, name) => { const tr = p.rows().find(r => r.children[0].textContent === name); return tr && tr.children[col(p)]; };\n"
            . "(async () => {\nconst out = {};\n" . $script . "\nprocess.stdout.write(JSON.stringify(out));\n})().catch(e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $file]);
        $p->run();
        @unlink($file);
        @unlink($json);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The Days running cell of every page row: its text, its title and its data-sort. */
    private function cells(string $more = ''): array
    {
        return $this->js("const p = visit(); out.text = {}; out.title = {}; out.sort = {};\n"
            . "p.rows().filter(tr => tr.classList.contains('cpp-page-row')).forEach(tr => { const c = tr.children[col(p)], n = tr.children[0].textContent;\n"
            . "  out.text[n] = c.textContent; out.title[n] = c.getAttribute('title'); out.sort[n] = c.getAttribute('data-sort'); });\n" . $more);
    }

    public function test_DR1_and_DR2_the_cell_shows_the_days_and_explains_itself(): void
    {
        $this->happy();
        $this->sale('Sunny Page', 'Item A');

        $out = $this->cells("out.heads = p.table().querySelectorAll('th').map(th => th.textContent);");

        $this->assertSame(['Page Name', 'Amount Spent', 'Orders', 'CPP', 'CPI', 'CPM', 'TCPR', 'Item Names', 'Item Price', 'Days running'], $out['heads'], 'the new column is last');
        $this->assertSame(['Sunny Page' => '8'], $out['text']);
        $this->assertSame(['Sunny Page' => 'Item A · main item since Dec 1 (8 days)'], $out['title']);
        $this->assertSame(['Sunny Page' => '8'], $out['sort']);
    }

    public function test_DR2_an_item_not_in_the_item_names_lines_is_said_so(): void
    {
        $this->happy();
        $this->sale('Sunny Page', 'Item C');   // the CPP lines show Item C; the table says Item A
        $this->spend('Late Page');
        $this->main('Late Page', 'Item A', '2026-12-05', '2026-12-06');
        $this->sale('Late Page', 'Item A', '2026-12-06');
        $this->spend('Late Page', '2026-12-06');
        $this->spend('Long Page');
        $this->main('Long Page', 'Item A', self::day(130), self::END);
        $this->sale('Long Page', 'item a');    // another spelling of the same family is in the lines
        $this->spend('One Page');
        $this->main('One Page', 'Item A', self::END, self::END);
        $this->sale('One Page', 'Item A');

        $out = $this->cells();

        $this->assertSame([
            'Late Page' => 'Item A · main item since Dec 5 (2 days, up to Dec 6)',
            'Long Page' => 'Item A · main item since Aug 10 or earlier (120+ days)',
            'One Page' => 'Item A · main item since Dec 8 (1 day)',
            'Sunny Page' => 'main item by orders: Item A (not in Item Names) · since Dec 1 (8 days)',
        ], $out['title']);
        $this->assertSame(['Late Page' => '2', 'Long Page' => '120+', 'One Page' => '1', 'Sunny Page' => '8'], $out['text'], 'the number still comes from the table');
        $this->assertSame('121', $out['sort']['Long Page']);
    }

    public function test_DR1_a_page_without_a_row_shows_a_dash_without_a_sort_value(): void
    {
        $this->happy();
        $this->spend('New Page');

        $out = $this->cells();
        $this->assertSame('—', $out['text']['New Page']);
        $this->assertNull($out['sort']['New Page']);
        $this->assertSame('No main item in the 120 days up to Dec 8', $out['title']['New Page']);
    }

    public function test_DR3_sorts_as_a_number_and_the_dash_sorts_last(): void
    {
        $this->happy('Sunny Page');                          // 8
        $this->spend('Fresh Page'); $this->main('Fresh Page', 'Item A', '2026-12-07', self::END); // 2
        $this->spend('Long Page'); $this->main('Long Page', 'Item A', self::day(130), self::END); // 120+
        $this->spend('Ad Free Page');                         // —
        $this->spend('Ten Page'); $this->main('Ten Page', 'Item A', '2026-11-29', self::END);    // 10

        $out = $this->js(<<<'JS'
            const p = visit();
            out.start = firsts(p);
            p.sort('Days running'); out.desc = firsts(p);
            p.sort('Days running'); out.asc = firsts(p);
            p.sort('Days running'); out.back = firsts(p);
            JS);

        $this->assertSame(['Ad Free Page', 'Fresh Page', 'Long Page', 'Sunny Page', 'Ten Page'], $out['start']);
        $this->assertSame(['Long Page', 'Ten Page', 'Sunny Page', 'Fresh Page', 'Ad Free Page'], $out['desc'], '120+ (121) first, "—" last');
        $this->assertSame(['Fresh Page', 'Sunny Page', 'Ten Page', 'Long Page', 'Ad Free Page'], $out['asc'], '"—" still last');
        $this->assertSame($out['start'], $out['back']);
    }

    public function test_DR3_copy_table_has_the_column_ad_groups_and_total_leave_it_blank(): void
    {
        $g = app(AdGroups::class);
        $g->setMode('Group Page', true);
        $g->save('Group Page', null, 'Tripods', ['111'], []);
        $this->spend('Group Page', self::END, '111');
        $this->sale('Group Page', 'Item A', self::END, '111');
        $this->main('Group Page', 'Item A', '2026-12-04', self::END);
        $this->happy();
        $this->sale('Sunny Page', 'Item A');

        $out = $this->js(<<<'JS'
            const p = visit({pages: ['Group Page', 'Sunny Page']});
            out.rows = p.rows().map(tr => [tr.children[0].textContent, tr.children[col(p)].textContent, tr.children[col(p)].getAttribute('title')]);
            out.copy = await p.copy(false);
            out.groups = await p.copy(true);
            JS);

        $this->assertSame([
            ['Group Page', '5', 'Item A · main item since Dec 4 (5 days)'],
            ['Ad group: Tripods', '', null],
            ['Sunny Page', '8', 'Item A · main item since Dec 1 (8 days)'],
            ['TOTAL (2 pages)', '', null],
        ], $out['rows']);
        $last = fn (string $text) => array_map(fn ($line) => substr($line, strrpos($line, "\t") + 1), explode("\n", $text));
        $this->assertSame(['Days running', '5', '8', ''], $last($out['copy']));
        $this->assertSame(['Days running', '5', '', '8', ''], $last($out['groups']));
    }

    public function test_DR3_show_other_items_and_the_one_page_view_behave_as_before(): void
    {
        $this->happy();
        $this->sale('Sunny Page', 'Item A');
        $this->sale('Sunny Page', 'Item A');
        $this->sale('Sunny Page', 'Item Z');
        $this->spend('Other Page');

        $out = $this->js(<<<'JS'
            const p = visit();
            const look = () => p.rows().map(tr => [tr.children.length, tr.children[col(p)].textContent, tr.children[col(p)].getAttribute('title')]);
            out.before = look();
            p.tick(); out.on = look(); out.others = p.others();
            p.tick(); out.off = look();
            const one = visit({pages: ['Sunny Page']});
            out.onePage = [one.table(), one.document.getElementById('singlePageTable').querySelectorAll('th').map(th => th.textContent)];
            JS);

        $this->assertSame($out['before'], $out['on']);
        $this->assertSame($out['before'], $out['off']);
        $this->assertSame(['Other Page' => [], 'Sunny Page' => ['Item Z']], $out['others']);
        $this->assertSame([10, '8', 'Item A · main item since Dec 1 (8 days)'], $out['before'][1]);
        $this->assertNull($out['onePage'][0], 'one picked page keeps its own per-date table');
        $this->assertNotContains('Days running', $out['onePage'][1]);
    }

    public function test_DR2_text_from_the_table_is_only_text(): void
    {
        $bad = '<img src=x onerror="ran=1"> & "Co"';
        $this->spend('Bad Page');
        $this->main('Bad Page', $bad, '2026-12-07', self::END);
        $this->sale('Bad Page', $bad);

        $out = $this->js(<<<'JS'
            const p = visit(), c = cell(p, 'Bad Page');
            out.title = c.getAttribute('title');
            out.kids = c.children.length;
            out.imgs = p.all().filter(n => n.tagName === 'IMG').length;
            JS);

        $this->assertSame($bad . ' · main item since Dec 7 (2 days)', $out['title']);
        $this->assertSame([0, 0], [$out['kids'], $out['imgs']]);
        $html = $this->get('/ads_manager/cpp?start=2026-12-01&end=' . self::END)->getContent();
        $this->assertSame(1, preg_match('~^\s*const daysRunning = (.*);$~m', $html, $line));
        $this->assertSame(0, preg_match('/[<>&]/', $line[1]), 'the data in the script has none of these');
        $this->assertSame($bad, json_decode($line[1], true)['Bad Page']['item']);
    }

    // ── DR4 (spec 376b): a price is its own offer, so a price change restarts the streak ─────────────────────────

    public function test_DR4_a_price_change_restarts_the_streak_at_1(): void
    {
        $this->spend('Sunny Page');
        $this->main('Sunny Page', 'Item A', '2026-12-01', '2026-12-05', false, 149);
        $this->main('Sunny Page', 'Item A', '2026-12-06', self::END, false, 139.4);   // rounds to 139

        $run = $this->running()['Sunny Page'];
        $this->assertSame([3, '2026-12-06', 139], [$run['days'], $run['since'], $run['price']]);
    }

    public function test_DR4_the_same_rounded_price_keeps_the_streak(): void
    {
        $this->spend('Sunny Page');
        $this->main('Sunny Page', 'Item A', '2026-12-01', '2026-12-05', false, 139.2);
        $this->main('Sunny Page', 'Item A', '2026-12-06', self::END, false, 138.8);

        $this->assertSame(8, $this->running()['Sunny Page']['days']);
    }

    public function test_DR4_the_title_and_the_header_name_the_price(): void
    {
        $this->spend('Sunny Page');
        $this->main('Sunny Page', 'Item A', '2026-12-01', '2026-12-05', false, 149);
        $this->main('Sunny Page', 'Item A', '2026-12-06', self::END, false, 139);
        $this->sale('Sunny Page', 'Item A');

        $out = $this->cells("out.head = p.table().querySelectorAll('th').find(th => th.textContent === 'Days running').getAttribute('title');");

        $this->assertSame(['Sunny Page' => '3'], $out['text']);
        $this->assertSame(['Sunny Page' => 'Item A at ₱139 · main item since Dec 6 (3 days)'], $out['title']);
        $this->assertStringContainsString('at the same price', $out['head']);
    }
}

<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Amendment 421-4, the browser side, run in node (tests/js/call-global.cjs): Paste's "Starting at field" Auto (old Copy
 * rows, Sheets rows with the page columns, Sheets rows starting at PRICE), Insert at 20 of 20 steps, the bulk calls two at
 * a time under the calls-a-minute limit, and a Generate result link put in its own page only. Without node every test is
 * "skipped: node not found" (not a pass).
 */
class PageSettings4214ScriptTest extends TestCase
{
    private const COLUMNS = [
        ['key' => '_page', 'label' => 'Page name', 'kind' => 'meta'], ['key' => '_page_id', 'label' => 'Page ID', 'kind' => 'meta'],
        ['key' => '_active', 'label' => 'Bot', 'kind' => 'meta'], ['key' => 'flow', 'label' => 'Flow', 'kind' => 'meta'],
        ['key' => 'price', 'label' => 'PRICE', 'kind' => 'text'], ['key' => 'quantity', 'label' => 'QUANTITY', 'kind' => 'text'],
        ['key' => 'main_flow', 'label' => 'Main Flow', 'kind' => 'long'],
    ];

    private const FIELDS = [
        ['key' => 'price', 'label' => 'PRICE', 'kind' => 'text'], ['key' => 'quantity', 'label' => 'QUANTITY', 'kind' => 'text'],
        ['key' => 'main_flow', 'label' => 'Main Flow', 'kind' => 'long'],
    ];

    private const PAGES = [['page' => 'Page Uno', 'page_id' => '1001'], ['page' => 'Page Dos', 'page_id' => '2002']];

    private static ?bool $node = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$node === null) {
            try {
                $probe = new Process(['node', '--version']);
                $probe->run();
                self::$node = $probe->isSuccessful();
            } catch (\Throwable $e) {
                self::$node = false;
            }
        }
        if (! self::$node) {
            $this->markTestSkipped('skipped: node not found');
        }
    }

    /** @param array<int, string> $scripts */
    private function call(string $name, array $scripts, string $fn, mixed ...$args): mixed
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root.'/tests/js/call-global.cjs', $name, ...array_map(fn ($s) => $root.'/public/js/'.$s, $scripts)]);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: '.trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn.': '.($out['error'] ?? ''));

        return $out['value'];
    }

    private function paste(string $fn, mixed ...$args): mixed
    {
        return $this->call('ChatbotPaste', ['chatbot-paste.js'], $fn, ...$args);
    }

    /** "key=value" of each change of a one-row plan into Page Uno, from the start Auto picks. */
    private function autoPlan(string $text): array
    {
        $start = $this->paste('autoStart', $text, [self::PAGES[0]], self::COLUMNS);
        $plan = $this->paste('plan', ['text' => $text, 'columns' => self::COLUMNS, 'targets' => [['page' => 'Page Uno', 'cells' => []]],
            'startKey' => $start, 'firstRowOnly' => true]);
        $out = [];
        foreach ($plan['changes'] as $c) {
            if (! str_starts_with($c['key'], '_') && $c['key'] !== 'flow') {
                $out[] = $c['key'].'='.$c['value'];
            }
        }

        return $out;
    }

    public function test_421_4_2_auto_starts_an_old_copy_row_at_price_and_a_sheets_row_at_its_page_columns(): void
    {
        $want = ['price=1 box - 499', 'quantity=2', 'main_flow=Hi po'];
        // The old grid's Copy row (and the new Copy values): the bot fields only, from PRICE.
        $this->assertSame('price', $this->paste('autoStart', "1 box - 499\t2\tHi po", [self::PAGES[0]], self::COLUMNS));
        $this->assertSame($want, $this->autoPlan("1 box - 499\t2\tHi po"));
        // A Sheets row with the page columns in front: by the page's name, or by its page ID.
        $this->assertSame('_page', $this->paste('autoStart', "Page Uno\t1001\tON\tMain\t1 box - 499\t2\tHi po", [self::PAGES[0]], self::COLUMNS));
        $this->assertSame($want, $this->autoPlan("Page Uno\t1001\tON\tMain\t1 box - 499\t2\tHi po"));
        $this->assertSame($want, $this->autoPlan("page uno\t1001\tON\tMain\t1 box - 499\t2\tHi po"));
        $this->assertSame('_page_id', $this->paste('autoStart', "1001\tON\tMain\t1 box - 499\t2\tHi po", [self::PAGES[0]], self::COLUMNS));
        $this->assertSame($want, $this->autoPlan("1001\tON\tMain\t1 box - 499\t2\tHi po"));

        // The old grid's Table view (bot fields only): the page columns are cut off, and it starts at PRICE.
        $cut = $this->paste('autoRows', "Page Uno\t1001\tON\tMain\t1 box - 499\t2\tHi po", [self::PAGES[0]], self::FIELDS);
        $this->assertSame(['text' => "1 box - 499\t2\tHi po", 'startKey' => 'price', 'cut' => 4], $cut);
        $this->assertSame(['text' => "1 box - 499\t2\tHi po", 'startKey' => 'price', 'cut' => 0], $this->paste('autoRows', "1 box - 499\t2\tHi po", [self::PAGES[0]], self::FIELDS));
        $this->assertSame(3, $this->paste('autoRows', "1001\tON\tMain\t1 box\t2\tHi", [self::PAGES[0]], self::FIELDS)['cut']);
    }

    public function test_421_4_6_the_bulk_paste_draws_its_preview_after_the_reads_and_never_saves_before_it(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3).'/public/js/chatbot-pages-list.js');
        $at = strpos($src, 'function pasteInto(');
        $body = substr($src, $at, strpos($src, '// ---- Events ----') - $at);
        // redo is a function declaration (there before the reads start), the reads go through the pool and redo after.
        $this->assertStringContainsString('function redo()', $body);
        $this->assertStringNotContainsString('.then(redo)', $body);
        $this->assertStringNotContainsString('Promise.all(', $body);
        $this->assertStringContainsString('U.pool(pages', $body);
        // Save waits for every page's values (ready) and the plan of the preview.
        $this->assertStringContainsString('if (!ready || !plan || !plan.length) return;', $body);
    }

    public function test_421_4_7_insert_at_20_of_20_steps_is_refused_with_a_message(): void
    {
        $full = array_map(fn ($i) => ['Step '.$i, ''], range(1, 20));
        $res = $this->call('CbUi', ['chatbot-pages-ui.js'], 'insertStep', $full, 3, 20);
        $this->assertSame('All 20 steps are used, so nothing was inserted. Delete a step first, then insert.', $res['error']);

        $res = $this->call('CbUi', ['chatbot-pages-ui.js'], 'insertStep', array_slice($full, 0, 19), 3, 20);
        $this->assertCount(20, $res['list']);
        $this->assertSame([['Step 1', ''], ['Step 2', ''], ['', ''], ['Step 3', '']], array_slice($res['list'], 0, 4));
        $this->assertSame(['Step 19', ''], $res['list'][19]);
        // 20 rows whose last is empty: that empty one makes room.
        $res = $this->call('CbUi', ['chatbot-pages-ui.js'], 'insertStep', [...array_slice($full, 0, 19), ['', '']], 1, 20);
        $this->assertSame([['', ''], ['Step 1', '']], array_slice($res['list'], 0, 2));
        $this->assertCount(20, $res['list']);
    }

    public function test_421_4_5_bulk_calls_run_two_at_a_time_under_100_a_minute_with_progress_and_in_order(): void
    {
        // The real clock (5 calls take about 2.4 s). The work keeps the most at once and each start time.
        $work = ['$fn' => 'function (item) { var L = window.__log = window.__log || {running: 0, most: 0, starts: [], progress: []}; L.running++; L.most = Math.max(L.most, L.running); L.starts.push(Date.now()); return new Promise(function (r) { setTimeout(function () { L.running--; r(item * 10); }, 5); }); }'];
        $progress = ['$fn' => 'function (done, all) { (window.__log = window.__log || {running: 0, most: 0, starts: [], progress: []}).progress.push(done + "/" + all); }'];
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root.'/tests/js/call-global.cjs', 'CbUi', $root.'/public/js/chatbot-pages-ui.js']);
        $process->setInput(json_encode([['fn' => 'pool', 'args' => [[1, 2, 3, 4, 5], $work, ['concurrency' => 5, 'perMinute' => 1000, 'progress' => $progress]]]]));
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $out = json_decode($process->getOutput(), true)[0];
        $this->assertSame([10, 20, 30, 40, 50], $out['value']);
        // Two at a time at most, whatever was asked, and 600 ms apart at least (100 a minute), whatever was asked.
        $this->assertLessThanOrEqual(2, $out['log']['most']);
        $starts = $out['log']['starts'];
        for ($i = 1; $i < count($starts); $i++) {
            $this->assertGreaterThanOrEqual(590, $starts[$i] - $starts[$i - 1], json_encode($starts));
        }
        $this->assertSame(['1/5', '2/5', '3/5', '4/5', '5/5'], $out['log']['progress']);
    }

    public function test_421_4_8_a_generate_result_link_is_put_in_its_own_page_only(): void
    {
        $same = fn (array $result, array $page) => $this->call('CbGenerate', ['chatbot-pages-ui.js', 'chatbot-page-generate.js'], 'samePage', $result, $page);
        $this->assertTrue($same(['page' => 'Page Uno', 'page_id' => '1001'], ['page' => 'Page Uno', 'page_id' => '1001']));
        $this->assertFalse($same(['page' => 'Page Uno', 'page_id' => '1001'], ['page' => 'Page Dos', 'page_id' => '2002']));
        $this->assertFalse($same(['page' => 'Page Uno', 'page_id' => '1001'], ['page' => 'Page Uno', 'page_id' => '9999']));
        $this->assertTrue($same(['page' => ' page  uno ', 'page_id' => null], ['page' => 'Page Uno', 'page_id' => null]));
        $this->assertFalse($same(['page' => '', 'page_id' => null], ['page' => 'Page Uno', 'page_id' => '1001']));
    }
}

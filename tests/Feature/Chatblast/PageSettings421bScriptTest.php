<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 421b, the browser side in node (tests/js/call-global.cjs): a click inside the editor or the list opens only the
 * control it is on (bug 4: the editor's own box carries data-generate, so every click that no earlier control took
 * opened Generate), the text boxes' height, and the list's column filters in the address. The whole screen with every
 * control is checked in Chrome by tests/browser/page-settings-controls-421b.mjs. Without node: skipped.
 */
class PageSettings421bScriptTest extends TestCase
{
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
        if (!self::$node) $this->markTestSkipped('skipped: node not found');
    }

    private function call(string $name, array $scripts, string $fn, mixed ...$args): mixed
    {
        $root = dirname(__DIR__, 3);
        $process = new Process(['node', $root . '/tests/js/call-global.cjs', $name, ...array_map(fn ($s) => $root . '/public/js/' . $s, $scripts)]);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn . ': ' . ($out['error'] ?? ''));

        return $out['value'];
    }

    public function test_421b_4_a_click_takes_only_a_control_inside_the_screen_never_the_screens_own_box(): void
    {
        // A tree: the screen's box (with the data-generate setting, as the site and the bot render it) > card > select.
        // hitPath(path, root index, selector) = the index of the element hit, or null.
        $path = [['tag' => 'select', 'attrs' => ['data-via']], ['tag' => 'div', 'attrs' => []], ['tag' => 'div', 'attrs' => ['id', 'data-generate', 'data-page']],
            ['tag' => 'main', 'attrs' => []]];
        $this->assertNull($this->call('CbUi', ['chatbot-pages-ui.js'], 'hitPath', $path, 2, '[data-generate]'), 'the box itself is no Generate button');
        $this->assertSame(0, $this->call('CbUi', ['chatbot-pages-ui.js'], 'hitPath', $path, 2, '[data-via]'));
        $button = [['tag' => 'span', 'attrs' => []], ['tag' => 'button', 'attrs' => ['data-generate']], ['tag' => 'div', 'attrs' => ['id', 'data-generate']]];
        $this->assertSame(1, $this->call('CbUi', ['chatbot-pages-ui.js'], 'hitPath', $button, 2, '[data-generate]'));
        // Outside the screen: nothing.
        $this->assertNull($this->call('CbUi', ['chatbot-pages-ui.js'], 'hitPath', [['tag' => 'button', 'attrs' => ['data-generate']], ['tag' => 'body', 'attrs' => []]], null, '[data-generate]'));
    }

    public function test_421b_4_the_editor_and_the_list_never_match_their_own_box(): void
    {
        $root = dirname(__DIR__, 3) . '/public/js/';
        foreach (['chatbot-page-editor.js', 'chatbot-pages-list.js'] as $file) {
            $src = (string) file_get_contents($root . $file);
            $at = strpos($src, "root.addEventListener('click'");
            $this->assertNotFalse($at, $file);
            $end = strpos($src, "\n  });", $at);
            $handler = substr($src, $at, $end - $at);
            // Every control of the root click handler is found with hit(), which never answers the root itself.
            $this->assertStringContainsString('U.hit(root, ', $handler, $file);
            $this->assertDoesNotMatchRegularExpression('/\bt\.closest\(/', $handler, $file . ': a raw closest() can match the screen\'s own box');
        }
    }

    public function test_421b_3_text_boxes_grow_with_their_text_and_keep_at_least_three_lines(): void
    {
        // fit(scrollHeight, lineHeight, padding, minLines) = the height to set (no inner scroll bar).
        $this->assertSame(80, $this->call('CbUi', ['chatbot-pages-ui.js'], 'fitHeight', 40, 20, 10, 3), 'short text: 3 lines and the padding');
        $this->assertSame(612, $this->call('CbUi', ['chatbot-pages-ui.js'], 'fitHeight', 612, 20, 10, 3), 'long text: all of it');
    }

    public function test_421b_b_the_column_filters_live_in_the_address_and_come_back_from_it(): void
    {
        $f = ['active' => 'on', 'type' => ['Botcake', 'incepxionbot'], 'flow' => ['Main Flow (from Copy)'], 'status' => 'problem', 'product' => 'kape', 'team' => ['Alpha'],
            'today_min' => '5', 'today_max' => '', 'by' => 'Ana Reyes', 'since' => '2026-12-01'];
        $query = $this->call('CbUi', ['chatbot-pages-ui.js'], 'filterQuery', $f);
        $this->assertStringNotContainsString('today_max', $query, 'empty filters are left out');
        $this->assertSame(array_filter($f, fn ($v) => $v !== ''), $this->call('CbUi', ['chatbot-pages-ui.js'], 'filterRead', '?' . $query));
        $this->assertSame([], $this->call('CbUi', ['chatbot-pages-ui.js'], 'filterRead', '?generate=x&f_unknown=1'));
    }
    public function test_421b_3_follow_ups_have_no_add_step_and_every_editor_text_box_fits_its_text(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/chatbot-page-editor.js');
        // The owner: "alisin yung add step". Delete, Regenerate and drag stay; the "n of 20 used" text stays.
        foreach (['data-step-add="', 'data-step-insert="', 'Add step', 'Insert step here'] as $gone) $this->assertStringNotContainsString($gone, $src);
        foreach (['data-step-delete="', 'data-drag="', ' used</span>'] as $kept) $this->assertStringContainsString($kept, $src);
        // Every text box of the editor grows with its text: data-fit, no inner scroll bar, no drag handle.
        preg_match_all('/<textarea (?:id="[^"]*" )?data-key=[^>]*>/', str_replace("' + ", '', $src), $boxes);
        $this->assertGreaterThanOrEqual(3, count($boxes[0]));
        foreach ($boxes[0] as $box) {
            $this->assertStringContainsString('data-fit', $box);
            $this->assertStringContainsString('overflow-hidden', $box);
            $this->assertStringNotContainsString('resize-y', $box);
        }
        // Fitted after every paint, on typing and when the window changes size (a phone turned, a window made smaller).
        $this->assertStringContainsString('U.fit(root)', $src);
        $this->assertStringContainsString('U.fit(e.target)', $src);
        $this->assertMatchesRegularExpression("/on\\(window, 'resize'/", $src);
    }

    /** Amendment 421b-2 (4): a broken % code in the address drops that filter; the list still opens. */
    public function test_421b_2_a_broken_percent_code_in_the_address_drops_only_that_filter(): void
    {
        $this->assertSame(['active' => 'on', 'team' => ['Team A']],
            $this->call('CbUi', ['chatbot-pages-ui.js'], 'filterRead', '?f_type=Bot%ZZ,Ok&f_product=%E0%A4%A&f_active=on&f_team=Team%20A'));
    }

    /** Amendment 421b-2 (3, 5, 6, 2): measured in a hidden copy, stale list answers dropped, no Add step code, own fields unticked. */
    public function test_421b_2_text_boxes_are_measured_without_shrinking_and_the_rest_of_the_review(): void
    {
        $root = dirname(__DIR__, 3) . '/public/js/';
        $ui = (string) file_get_contents($root . 'chatbot-pages-ui.js');
        preg_match('/function fit\(box\) \{.*?\n  \}/s', $ui, $fit);
        $this->assertNotEmpty($fit);
        $this->assertStringNotContainsString("style.height = 'auto'", $fit[0], 'the box is never shrunk to measure it');
        $this->assertStringContainsString('measure(t, cs)', $fit[0]);
        $this->assertStringContainsString('data-fit-mirror', $ui);
        $this->assertStringNotContainsString('insertStep', $ui);

        $list = (string) file_get_contents($root . 'chatbot-pages-list.js');
        preg_match('/function load\(\) \{.*?\n  \}/s', $list, $load);
        $this->assertStringContainsString('var mine = ++loads;', $load[0]);
        $this->assertStringContainsString('if (mine !== loads) return;', $load[0]);

        $editor = (string) file_get_contents($root . 'chatbot-page-editor.js');
        foreach (['stepsLen', 'focusStep', 'origUsed'] as $dead) $this->assertStringNotContainsString($dead, $editor);

        $this->assertStringContainsString('if (f.ticked === false) off[f.key] = true;', (string) file_get_contents($root . 'chatbot-page-generate.js'));
    }
}

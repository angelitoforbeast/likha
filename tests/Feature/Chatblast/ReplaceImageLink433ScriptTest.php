<?php

namespace Tests\Feature\Chatblast;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Spec 433, the browser side in node (tests/js/call-global.cjs): Replace in Page settings asks "Upload a file" or
 * "Use a link"; a link is taken only by paste's image rule (ChatbotPaste.isImageValue), the choice works by keyboard,
 * and a taken link goes into the draft like an uploaded one. Without node every test is "skipped: node not found".
 */
class ReplaceImageLink433ScriptTest extends TestCase
{
    private const SCRIPTS = ['chatbot-pages-ui.js', 'chatbot-paste.js', 'chatbot-page-editor.js'];

    private const ERROR = 'Use an image link that starts with http:// or https:// and ends in .jpg, .png, .webp or .gif.';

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
        $files = array_map(fn ($s) => str_contains($s, DIRECTORY_SEPARATOR) || str_contains($s, '/') ? $s : $root.'/public/js/'.$s, $scripts);
        $process = new Process(['node', $root.'/tests/js/call-global.cjs', $name, ...$files]);
        $process->setInput(json_encode([['fn' => $fn, 'args' => $args]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: '.trim($process->getErrorOutput()));
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertArrayNotHasKey('error', $out, $fn.': '.($out['error'] ?? ''));

        return $out['value'];
    }

    private function editor(string $fn, mixed ...$args): mixed
    {
        return $this->call('CbPageEditor', self::SCRIPTS, $fn, ...$args);
    }

    private function src(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/public/js/'.$file);
    }

    public function test_433_2_and_433_3_a_link_is_taken_only_by_pastes_image_rule(): void
    {
        $good = ['https://botcake.pro/i/abc123.png', 'https://botcake.pro/i/abc123', 'http://img.example/a/b.JPG', 'https://img.example/x.jpeg?v=2',
            'https://img.example/x.webp#top', 'https://img.example/x.gif', '  https://img.example/padded.png  '];
        $bad = ['https://shop.example/product-page', 'https://img.example/picture', 'https://img.example/x.jpg.html', 'just some text', '',
            'javascript:alert(1)//.png', 'data:image/png;base64,iVBORw0KGgo=', 'ftp://img.example/x.png', 'https://img.example/a b.png', 'www.example.com/x.png'];
        foreach ($good as $v) {
            $this->assertNull($this->editor('imageLinkError', $v), $v);
        }
        foreach ($bad as $v) {
            $this->assertSame(self::ERROR, $this->editor('imageLinkError', $v), $v);
        }
        // The same rule as paste, not a new one: the editor asks ChatbotPaste.isImageValue (shared with 427's Seq rule).
        foreach (array_merge($good, $bad) as $v) {
            $this->assertSame($this->editor('imageLinkError', $v) === null, $this->call('ChatbotPaste', ['chatbot-paste.js'], 'isImageValue', trim($v)), $v);
        }
        $this->assertStringContainsString('window.ChatbotPaste.isImageValue(', $this->src('chatbot-page-editor.js'));
        $this->assertSame(self::ERROR, $this->editor('imageLinkError', null));
    }

    public function test_433_1_and_433_5_the_choice_has_upload_and_a_labelled_link_box_that_enter_submits(): void
    {
        $html = $this->editor('imageChoiceHtml', 'Seq Img <3>');
        // English labels, the field's name escaped in the title, and the dialog's own Close button.
        $this->assertStringContainsString('Replace: Seq Img &lt;3&gt;', $html);
        $this->assertStringContainsString('aria-label="Close"', $html);
        $this->assertMatchesRegularExpression('~<button type="button" data-img-upload [^>]*>.*Upload a file</button>~', $html);
        $this->assertStringContainsString('<label for="cbp-img-link" class="block text-[13px] font-medium text-gray-700">Use a link</label>', $html);
        $this->assertMatchesRegularExpression('~<input id="cbp-img-link" data-img-link type="url"[^>]*aria-describedby="cbp-img-link-error"~', $html);
        // Enter submits: the box and Use are in one form, Use is its submit button.
        $this->assertMatchesRegularExpression('~<form data-img-link-form [^>]*>.*<input [^>]*>.*<button type="submit" [^>]*>Use</button>.*</form>~s', $html);
        // The message is read out when it shows, and nothing is taken out of the Tab order.
        $this->assertStringContainsString('<p id="cbp-img-link-error" data-img-link-error role="alert" class="text-xs text-red-600" hidden></p>', $html);
        $this->assertStringNotContainsString('tabindex="-1"', $html);
        // Esc and the backdrop close it: U.dialog's own keys.
        $ui = $this->src('chatbot-pages-ui.js');
        $this->assertStringContainsString("var key = function (e) { if (e.key === 'Escape') close(); };", $ui);
        $this->assertStringContainsString("window.CbUi.dialog(imageChoiceHtml(label), {width: 'max-w-[520px]'})", $this->src('chatbot-page-editor.js'));
    }

    /** A stand-in for U.dialog that keeps the elements imageChoice wires, so a test can press them. */
    private function driver(): string
    {
        $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'driver-433-'.getmypid().'.js';
        file_put_contents($file, <<<'JS'
(function () {
  var log = [];
  var el = function (name) {
    var on = {};
    return {name: name, value: '', hidden: true, textContent: '', attrs: {}, on: on,
      addEventListener: function (t, f) { on[t] = f; }, setAttribute: function (k, v) { this.attrs[k] = v; }, removeAttribute: function (k) { delete this.attrs[k]; },
      focus: function () { log.push('focus ' + name); }};
  };
  window.T433 = {run: function (steps) {
    log = [];
    var parts = {'[data-img-link]': el('link'), '[data-img-link-error]': el('note'), '[data-img-upload]': el('upload'), '[data-img-link-form]': el('form')};
    var open = true;
    window.CbUi.dialog = function (html) { log.push('dialog ' + /data-img-upload/.test(html)); return {box: {querySelector: function (s) { return parts[s]; }}, close: function () { open = false; log.push('close'); }}; };
    window.CbPageEditor.imageChoice('Picture', function () { log.push('upload'); }, function (url) { log.push('use ' + url); });
    steps.forEach(function (s) {
      if (s[0] === 'type') { parts['[data-img-link]'].value = s[1]; parts['[data-img-link]'].on.input(); }
      if (s[0] === 'enter') { var prevented = false; parts['[data-img-link-form]'].on.submit({preventDefault: function () { prevented = true; }}); log.push('prevented ' + prevented); }
      if (s[0] === 'upload') parts['[data-img-upload]'].on.click();
    });
    var note = parts['[data-img-link-error]'];
    return {log: log, open: open, note: note.hidden ? null : note.textContent, invalid: parts['[data-img-link]'].attrs['aria-invalid'] || null};
  }};
})();
JS);

        return $file;
    }

    public function test_433_2_and_433_3_use_takes_an_image_link_and_shows_the_message_for_anything_else(): void
    {
        $scripts = [...self::SCRIPTS, $this->driver()];
        // Not an image link: the message shows in the box, the dialog stays and nothing is used.
        $r = $this->call('T433', $scripts, 'run', [['type', 'https://shop.example/page'], ['enter']]);
        $this->assertSame(['dialog true', 'focus link', 'prevented true'], $r['log']);
        $this->assertSame([true, self::ERROR, 'true'], [$r['open'], $r['note'], $r['invalid']]);
        // Typing again clears the message; an image link (spaces trimmed) is used once and the dialog closes.
        $r = $this->call('T433', $scripts, 'run', [['type', 'javascript:x'], ['enter'], ['type', ' https://botcake.pro/i/abc123.png '], ['enter']]);
        $this->assertSame(['dialog true', 'focus link', 'prevented true', 'close', 'use https://botcake.pro/i/abc123.png', 'prevented true'], $r['log']);
        $this->assertSame([false, null, null], [$r['open'], $r['note'], $r['invalid']]);
        // An empty box is not a link either.
        $this->assertSame(self::ERROR, $this->call('T433', $scripts, 'run', [['enter']])['note']);
        // Upload a file: the dialog closes and today's picker runs.
        $r = $this->call('T433', $scripts, 'run', [['upload']]);
        $this->assertSame(['dialog true', 'close', 'upload'], $r['log']);
    }

    public function test_433_1_and_433_6_every_replace_asks_and_the_link_goes_into_the_draft_like_an_upload(): void
    {
        $src = $this->src('chatbot-page-editor.js');
        // The main picture, a step's image (Replace over it) and the empty "Add an image" box all carry data-replace.
        $this->assertStringContainsString('data-replace="picture"', $src);
        $this->assertSame(2, substr_count($src, '<button type="button" data-replace="\' + ik + \'"'));
        $this->assertStringContainsString("if ((x = U.hit(root, t, '[data-replace]'))) { replaceImage(x.dataset.replace); return; }", $src);
        $at = strpos($src, 'function replaceImage(');
        $body = substr($src, $at, strpos($src, 'function fieldHistory(') - $at);
        // Upload is today's flow unchanged; a link is set in the draft (Save, History and Undo as for any change).
        $this->assertStringContainsString('imageChoice((F(key) || {label: key}).label, function () { pickPicture(key, function (url) { set(key, url); }); }', $body);
        $this->assertStringContainsString('set(key, url);', $body);
        $this->assertStringContainsString('render();', $body);
        $this->assertStringContainsString("U.toast('Image link set. Press Save to keep it.');", $body);
        $this->assertStringNotContainsString('api(', $body);
    }
}

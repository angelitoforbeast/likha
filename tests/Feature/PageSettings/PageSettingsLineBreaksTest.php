<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use App\Services\ChatblastSetupCheck;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spec 349: multi-line values keep their line breaks on /chatblast/page-settings. The screen tests run the whole page script
 * in Node (tests/js/pages-screen.cjs) on the real server HTML, with the real answers of the values request, as spec 348's do.
 * The Node stub keeps every value as it is set, so start() gives it the browser's rules for form values: an <input> drops
 * \r and \n from a value that is set, and a textarea gives \n for \r\n and \r.
 */
class PageSettingsLineBreaksTest extends PageSettingsValuesCase
{
    private const PAGE_NAME = 'Page Linya';
    private const PK = 'page linya';

    private const PRELUDE = <<<'JS'
        const {open} = require(HARNESS);
        const out = v => console.log(JSON.stringify(v));
        const BASE = '/chatblast/page-settings', COUNTS = BASE + '/customer-counts', GRID = BASE + '/grid', CELL = BASE + '/cell', VALUES = BASE + '/values', HIST = BASE + '/history';
        const PK = 'page linya';
        const cell = (value, extra = {}) => ({id: 9000, value, secret: false, by: 'Ana', at: '2026-10-20 10:20', ts: '2026-10-20 10:20:00', ...extra});
        const lf = s => s.replace(/\r\n?/g, '\n');
        // The browser's rules for the value of a form field (HTML: "strip newlines" for a text input; a textarea's API value).
        const browserValues = S => {
            const P = Object.getPrototypeOf(S.document), d = Object.getOwnPropertyDescriptor(P, 'value');
            Object.defineProperty(P, 'value', {configurable: true,
                get() { const v = d.get.call(this); return this.tagName === 'TEXTAREA' ? lf(v) : v; },
                set(v) { v = String(v ?? ''); if (this.tagName === 'INPUT' && !['checkbox', 'radio'].includes(this.attrs.type)) v = v.replace(/[\r\n]/g, ''); d.set.call(this, v); }});
        };
        const start = async (opts = {}) => {
            const S = open(opts.html || HTML, {marker: 'const POLL_MS', libs: [], path: BASE, intervals: true, ...opts});
            browserValues(S);
            await S.settle();
            await S.one(COUNTS).answer({counts: {}});
            S.tr = pk => S.q('#grid-table tr[data-pk="' + pk + '"]');
            S.toggle = async pk => { S.tr(pk).querySelector('.toggle').click(); await S.settle(); };
            S.c = (pk, key) => S.q('.cell[data-pk="' + pk + '"][data-key="' + key + '"]');
            S.input = (pk, key) => S.c(pk, key)?.querySelector('textarea, input, select') ?? null;
            S.saves = () => S.sent.filter(s => s.path === CELL);
            S.type = (i, text) => { i.value = text; S.fire(i, 'input'); };
            S.key = (e, key, extra = {}) => S.fire(e, 'keydown', {key, ...extra});
            S.pollOf = (cells, extra = {}) => ({cells, info: {}, now: '2026-10-20 10:20:05', sync_lock: null, sync_all: null, ...extra});
            S.poll = async (cells = []) => { await S.advance(5000); for (const s of S.open(GRID)) await s.answer(S.pollOf(cells)); for (const s of S.open(COUNTS)) await s.answer({counts: {}}); };
            S.loaded = async () => { for (const s of S.open(VALUES)) await s.answer(V[s.page.toLowerCase().trim()]); };
            S.bad = () => S.clock.errors.map(String).concat(S.rejections);
            if (opts.open !== false) { await S.toggle(PK); await S.loaded(); }
            return S;
        };
        JS;

    /** The made-up values: key => value, stored as they are (no trim), as another path could store them. */
    private function values(): array
    {
        return [
            'chatbot.v_lf'     => "First line\nSecond line\nThird line",
            'chatbot.v_crlf'   => "Windows one\r\nWindows two\r\nWindows three",
            'chatbot.v_cr'     => "Old Mac one\rOld Mac two",
            'chatbot.v_blank'  => "Paragraph one\n\n\nParagraph two\n\nParagraph three",
            'chatbot.v_spaces' => '   spaces around a line   ',
            'chatbot.v_outer'  => "\n\n  outer breaks \n inside \r\n\n",
            'chatbot.v_tabs'   => "col1\tcol2\n\tindented\t",
            'chatbot.v_intl'   => "Salamat po 😊\nÑoño 日本語\r\nภาษาไทย عربى 👍🏽",
            'chatbot.v_plain'  => 'one plain line',
            'chatbot.v_long'   => $this->long,
            'my_own.note'      => "A custom key\nwith two lines",
        ];
    }

    private function linya(): void
    {
        $this->page(self::PAGE_NAME, '1001');
        foreach ($this->values() as $full => $value) {
            [$provider, $key] = explode('.', $full, 2);
            $this->raw(self::PAGE_NAME, $key, $value, ['provider' => $provider]);
        }
        $this->settings()->set(self::PAGE_NAME, 'chatbot', 'secret_code', 'code-1234', true, auth()->id());
        $this->travel(5)->minutes();
    }

    /** The JSON that $script prints, from the page's real HTML ($html: another page, e.g. with a line changed). */
    private function screen(string $script, ?string $html = null): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $real = [$this->settings()->pageKey(self::PAGE_NAME) => $this->getJson(self::URL . '?' . http_build_query(['page_name' => self::PAGE_NAME]))->assertOk()->json()];
        $html ??= $this->get(self::PAGE)->assertOk()->getContent();
        $base = sys_get_temp_dir() . '/screen349-' . bin2hex(random_bytes(8));
        file_put_contents($base . '.html', $html);
        $head = 'const HARNESS = ' . json_encode(base_path('tests/js/pages-screen.cjs')) . ', HTML = ' . json_encode($base . '.html')
            . ', V = ' . json_encode((object) $real) . ', VALS = ' . json_encode((object) $this->values()) . ";\n";
        file_put_contents($base . '.cjs', $head . self::PRELUDE . "\n(async () => {\n" . $script . "\n})().then(() => process.exit(0), e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $base . '.cjs']);
        $p->setTimeout(240);
        $p->run();
        @unlink($base . '.html');
        @unlink($base . '.cjs');
        $this->assertTrue($p->isSuccessful(), substr($p->getErrorOutput() . $p->getOutput(), 0, 3000));

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function stored(string $full): ?string
    {
        [$provider, $key] = explode('.', $full, 2);
        $s = PageSetting::where('page_name', self::PAGE_NAME)->where('provider', $provider)->where('key', $key)->where('active', true)->sole();

        return $s->plainValue();
    }

    // ---- S-349.1 ----

    public function test_S1_1_the_browser_rules_of_the_test_are_the_ones_that_flatten_an_input(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const S = await start({open: false});
            const i = S.document.createElement('input'), t = S.document.createElement('textarea'), box = S.document.createElement('input');
            box.setAttribute('type', 'checkbox');
            i.value = 'a\r\nb\nc'; t.value = 'a\r\nb\rc\n'; box.value = 'x\ny';
            out([i.value, t.value, box.value]);
            JS);
        $this->assertSame(['abc', "a\nb\nc\n", "x\ny"], $r);
    }

    public function test_S1_2_enter_on_an_unchanged_multi_line_value_sends_nothing(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const res = {};
            for (const key of Object.keys(VALS)) {
                const before = S.c(PK, key).textContent;
                S.c(PK, key).click();
                const i = S.input(PK, key);
                const opened = [i.tagName, i.value === lf(VALS[key])];
                S.key(i, 'Enter');
                await S.settle();
                res[key] = [...opened, S.saves().map(s => s.body), S.c(PK, key).textContent === before, S.document.activeElement === S.c(PK, key)];
            }
            out({res, bad: S.bad()});
            JS);
        foreach ($this->values() as $key => $v) $this->assertSame(['TEXTAREA', true, [], true, true], $r['res'][$key], $key);
        $this->assertSame([], $r['bad']);
    }

    public function test_S1_3_every_way_of_leaving_an_unchanged_value_sends_nothing(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const other = key => key === 'chatbot.v_plain' ? 'chatbot.v_lf' : 'chatbot.v_plain';
            const LEAVE = {
                Enter: async (S, i) => S.key(i, 'Enter'),
                Escape: async (S, i) => S.key(i, 'Escape'),
                'Shift+Enter, then Enter': async (S, i) => { if (S.key(i, 'Enter', {shiftKey: true}).defaultPrevented) throw new Error('Shift+Enter was stopped'); S.key(i, 'Enter'); },
                // The browser's Tab: the keydown isn't stopped, and the focus moves to the next cell.
                Tab: async (S, i, key) => { if (S.key(i, 'Tab').defaultPrevented) throw new Error('Tab was stopped'); S.c(PK, other(key)).focus(); },
                'click away': async S => S.press(S.$('notice')).release(),
                'click another cell': async (S, i, key) => { S.press(S.c(PK, other(key))).release(); await S.settle(); const o = S.input(PK, other(key)); if (o) S.key(o, 'Escape'); },
                'the row closes': async S => { S.press(S.tr(PK).querySelector('.toggle')).release(); await S.settle(); await S.toggle(PK); await S.loaded(); },
                'a poll with a new row, then Enter': async (S, i) => { await S.poll([{page: 'page bago', name: 'Page Bago', key: 'sms.sender', cell: cell('NEW')}]); S.key(i, 'Enter'); },
                'a poll with another value of the row, then click away': async (S, i, key) => { await S.poll([{page: PK, name: 'Page Linya', key: 'chatbot.from_poll_' + key.replace(/\W/g, '_'), cell: cell('from a poll\nline 2')}]); S.press(S.$('notice')).release(); },
                'the pause, the same text typed again, then Enter': async (S, i, key) => { await S.advance(3000); S.type(i, VALS[key]); await S.advance(3000); S.type(i, i.value); await S.advance(3000); S.key(i, 'Enter'); },
                'opened with F2, left with Enter': null,
            };
            const res = {};
            for (const [how, leave] of Object.entries(LEAVE)) {
                const S = await start();
                const keys = {};
                for (const key of Object.keys(VALS)) {
                    const before = S.c(PK, key).textContent;
                    if (leave) S.c(PK, key).click(); else { S.c(PK, key).focus(); S.key(S.c(PK, key), 'F2'); }
                    const i = S.input(PK, key);
                    const was = [i.tagName, i.value === lf(VALS[key])];
                    if (leave) await leave(S, i, key); else S.key(i, 'Enter');
                    await S.advance(2000);
                    keys[key] = [...was, !S.input(PK, key), S.c(PK, key).textContent === before];
                }
                res[how] = {keys, saves: S.saves().map(s => s.body), bad: S.bad()};
            }
            out(res);
            JS);
        $this->assertCount(11, $r);
        foreach ($r as $how => $x) {
            $this->assertSame([], $x['saves'], $how);
            $this->assertSame([], $x['bad'], $how);
            foreach ($this->values() as $key => $v) $this->assertSame(['TEXTAREA', true, true, true], $x['keys'][$key], $how . ' ' . $key);
        }
    }

    public function test_S1_4_a_poll_that_changes_the_open_cell_shows_its_value_and_sends_nothing(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const how of ['Enter', 'Escape', 'click away']) {
                const S = await start();
                S.c(PK, 'chatbot.v_crlf').click();
                const i = S.input(PK, 'chatbot.v_crlf');
                await S.poll([{page: PK, name: 'Page Linya', key: 'chatbot.v_crlf', cell: cell('Changed by Ana\r\nin two lines')}]);
                const during = [S.input(PK, 'chatbot.v_crlf') === i, i.value === lf(VALS['chatbot.v_crlf'])];
                if (how === 'click away') S.press(S.$('notice')).release(); else S.key(i, how);
                await S.advance(3000);
                res[how] = [...during, S.c(PK, 'chatbot.v_crlf').textContent.includes('Changed by Ana'), S.saves().length, S.bad()];
            }
            out(res);
            JS);
        foreach (['Enter', 'Escape', 'click away'] as $how) $this->assertSame([true, true, true, 0, []], $r[$how], $how);
    }

    // ---- S-349.2 and S-349.4: an edit keeps its lines, on the page and on the server ----

    public function test_S2_1_the_editor_is_a_textarea_one_line_tall_for_a_one_line_value_and_grows(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const look = key => { S.c(PK, key).click(); const i = S.input(PK, key); const x = [i.tagName, i.getAttribute('rows'), i.style.height, i.className.includes('resize-none'), i.className.includes('overflow-hidden'), S.document.activeElement === i]; return [i, x]; };
            const [one, a] = look('chatbot.v_plain');
            // The stub has no layout: its scrollHeight is 20. The height follows scrollHeight each time the text changes.
            Object.defineProperty(one, 'scrollHeight', {get: () => 20 * one.value.split('\n').length});
            S.type(one, 'one plain line\nand a second\nand a third');
            const grown = one.style.height;
            S.key(one, 'Escape');
            const [many, b] = look('chatbot.v_blank');
            S.key(many, 'Escape');
            out({a, grown, b, saves: S.saves().length});
            JS);
        $this->assertSame(['TEXTAREA', '1', '20px', true, true, true], $r['a']);
        $this->assertSame('60px', $r['grown']);
        $this->assertSame(['TEXTAREA', '1', '20px', true, true, true], $r['b']);
        $this->assertSame(0, $r['saves']);
    }

    public function test_S2_2_shift_enter_adds_a_line_enter_saves_every_line_and_the_server_stores_it(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const res = {};
            const edit = async (key, text) => {
                S.c(PK, key).click();
                const i = S.input(PK, key), had = S.saves().length;
                const shift = S.key(i, 'Enter', {shiftKey: true});
                await S.advance(3000);
                const stays = [shift.defaultPrevented, S.input(PK, key) === i, S.document.activeElement === i, S.saves().length - had];
                S.type(i, text(i.value));
                S.key(i, 'Enter');
                await S.settle();
                const s = S.sent.filter(x => x.path === CELL && x.open);
                res[key] = {stays, sent: s.map(x => x.body)};
                for (const x of s) await x.answer({status: 'replaced', cell: cell(x.body.value)});
                res[key].shown = S.c(PK, key).textContent;
            };
            await edit('chatbot.v_lf', v => v + '\nA fourth line');
            await edit('chatbot.v_crlf', v => v.replace('Windows two', 'Windows 2'));
            await edit('chatbot.v_blank', v => v + '\n\n\nParagraph four');
            await edit('chatbot.v_outer', v => '\n\n  ' + v + ' edited \n\n\n');
            await edit('chatbot.v_intl', v => v + '\n🙏 Maraming salamat');
            await edit('chatbot.v_long', v => v.replace('PROMPT END', 'PROMPT END\nEDITED'));
            await edit('my_own.note', v => v + '\nthird line');
            out({res, bad: S.bad()});
            JS);
        $this->assertSame([], $r['bad']);
        $want = [
            'chatbot.v_lf'    => "First line\nSecond line\nThird line\nA fourth line",
            'chatbot.v_crlf'  => "Windows one\nWindows 2\nWindows three",
            'chatbot.v_blank' => "Paragraph one\n\n\nParagraph two\n\nParagraph three\n\n\nParagraph four",
            'chatbot.v_outer' => "outer breaks \n inside \n\n edited",
            'chatbot.v_intl'  => "Salamat po 😊\nÑoño 日本語\nภาษาไทย عربى 👍🏽\n🙏 Maraming salamat",
            'chatbot.v_long'  => str_replace('PROMPT END', "PROMPT END\nEDITED", $this->long),
            'my_own.note'     => "A custom key\nwith two lines\nthird line",
        ];
        foreach ($want as $full => $value) {
            $x = $r['res'][$full];
            $this->assertSame([false, true, true, 0], $x['stays'], $full);
            $this->assertCount(1, $x['sent'], $full);
            $body = $x['sent'][0];
            [$provider, $key] = explode('.', $full, 2);
            $this->assertSame(['page_name' => self::PAGE_NAME, 'provider' => $provider, 'key' => $key, 'value' => $value, 'is_secret' => false], $body, $full);
            $this->assertStringContainsString(explode("\n", $value)[0], $x['shown'], $full);
            // The real server, with the body the page sent.
            $res = $this->postJson('/chatblast/page-settings/cell', $body)->assertOk();
            $this->assertSame('replaced', $res->json('status'), $full);
            $this->assertSame($value, $res->json('cell.value'), $full);
            $this->assertSame($value, $this->stored($full), $full);
        }
        $this->assertSame(substr_count($this->long, "\n") + 1, substr_count($this->stored('chatbot.v_long'), "\n"));
    }

    public function test_S4_1_the_server_keeps_inner_line_breaks_and_returns_them_unchanged(): void
    {
        $this->linya();
        $cases = [
            "One\nTwo\n\n\nFive"            => "One\nTwo\n\n\nFive",
            "Win\r\nDows\r\n\r\nend"         => "Win\r\nDows\r\n\r\nend", // \r\n is stored as it was sent
            "\n\n \t outer trimmed \n x \n\n" => "outer trimmed \n x",       // only the outer trim, as before
            "Tabs\tand 😊 ñ 日本語\nline 2"   => "Tabs\tand 😊 ñ 日本語\nline 2",
        ];
        foreach ($cases as $sent => $kept) {
            $res = $this->postJson('/chatblast/page-settings/cell', ['page_name' => self::PAGE_NAME, 'provider' => 'chatbot', 'key' => 'v_lf', 'value' => $sent, 'is_secret' => false])->assertOk();
            $this->assertSame($kept, $res->json('cell.value'));
            $this->assertSame($kept, $this->stored('chatbot.v_lf'));
            // What the page reads back: the values request (an opened row) and the full grid.
            $values = $this->getJson(self::URL . '?' . http_build_query(['page_name' => self::PAGE_NAME]))->assertOk()->json('cells');
            $this->assertSame($kept, $values['chatbot.v_lf']['value']);
            $row = collect($this->getJson('/chatblast/page-settings/grid')->assertOk()->json('rows'))->firstWhere('key', self::PK);
            $this->assertSame($kept, $row['cells']['chatbot.v_lf']['value']);
            // The same text again is "unchanged": nothing new is stored.
            $again = $this->postJson('/chatblast/page-settings/cell', ['page_name' => self::PAGE_NAME, 'provider' => 'chatbot', 'key' => 'v_lf', 'value' => $sent, 'is_secret' => false])->assertOk();
            $this->assertSame('unchanged', $again->json('status'));
        }
        // A secret with lines is stored encrypted and read back with its lines.
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => self::PAGE_NAME, 'provider' => 'chatbot', 'key' => 'secret_code', 'value' => "sec\nret", 'is_secret' => true])->assertOk();
        $this->assertSame("sec\nret", $this->stored('chatbot.secret_code'));
    }

    // ---- S-349.3: the save after a typing pause ----

    public function test_S3_1_the_pause_save_keeps_the_lines_and_never_sends_an_unchanged_value(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const log = [];
            S.c(PK, 'chatbot.v_blank').click();
            let i = S.input(PK, 'chatbot.v_blank');
            await S.advance(5000); log.push(['opened, no typing', S.saves().length]);
            S.type(i, i.value); await S.advance(3000); log.push(['the same text typed', S.saves().length]);
            S.type(i, i.value + '\nOne more'); await S.advance(1400); log.push(['before the pause', S.saves().length]);
            await S.advance(200); log.push(['after the pause', S.saves().map(s => s.body.value)]);
            await S.one(CELL).answer({status: 'replaced', cell: cell(i.value)});
            await S.advance(5000); log.push(['no new typing', S.saves().length]);
            S.key(i, 'Enter'); await S.settle(); log.push(['Enter after the pause save', S.saves().length]);
            // \r\n typed back is the same text: no pause save.
            S.c(PK, 'chatbot.v_crlf').click();
            i = S.input(PK, 'chatbot.v_crlf');
            S.type(i, VALS['chatbot.v_crlf']); await S.advance(3000); log.push(['the \\r\\n text typed back', S.saves().length]);
            S.key(i, 'Escape');
            out({log, bad: S.bad()});
            JS);
        $this->assertSame([
            ['opened, no typing', 0],
            ['the same text typed', 0],
            ['before the pause', 0],
            ['after the pause', ["Paragraph one\n\n\nParagraph two\n\nParagraph three\nOne more"]],
            ['no new typing', 1],
            ['Enter after the pause save', 1],
            ['the \r\n text typed back', 1],
        ], $r['log']);
        $this->assertSame([], $r['bad']);
    }

    // ---- S-349.5: everything else stays ----

    public function test_S5_1_a_secret_keeps_its_input_blank_means_no_change_and_it_never_saves_on_a_pause(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const log = [];
            const key = 'chatbot.secret_code';
            S.c(PK, key).click();
            let i = S.input(PK, key);
            log.push([i.tagName, i.value, i.getAttribute('placeholder')]);
            S.key(i, 'Enter'); await S.settle(); log.push(['blank, Enter', S.saves().length]);
            S.c(PK, key).click(); i = S.input(PK, key);
            S.press(S.$('notice')).release(); await S.settle(); log.push(['blank, click away', S.saves().length]);
            S.c(PK, key).click(); i = S.input(PK, key);
            S.type(i, 'new-code-5678'); await S.advance(5000); log.push(['typed, pause', S.saves().length]);
            S.key(i, 'Enter', {shiftKey: true}); await S.settle(); log.push(['Shift+Enter saves it, as Enter did', S.saves().map(s => s.body)]);
            for (const s of S.open(CELL)) await s.answer({status: 'replaced', cell: cell('••••5678', {secret: true})});
            // A secret cell in a column that isn't secret (a poll gives one page's v_plain as a secret): the cell decides.
            const mixed = 'chatbot.v_plain';
            await S.poll([{page: PK, name: 'Page Linya', key: mixed, cell: cell('••••4321', {secret: true})}]);
            const had = S.saves().length;
            S.c(PK, mixed).click(); i = S.input(PK, mixed);
            log.push(['secret cell, plain column', i.tagName, i.value, i.getAttribute('placeholder')]);
            S.key(i, 'Enter'); await S.settle();
            S.c(PK, mixed).click(); i = S.input(PK, mixed);
            S.type(i, 'mixed-code-9999'); await S.advance(5000); log.push(['secret cell, plain column: blank Enter, then typed and a pause', S.saves().length - had]);
            S.key(i, 'Enter'); await S.settle(); log.push(['secret cell, plain column: Enter', S.saves().slice(had).map(s => s.body)]);
            out({log, bad: S.bad()});
            JS);
        $this->assertSame([
            ['INPUT', '', 'new value (blank = no change)'],
            ['blank, Enter', 0],
            ['blank, click away', 0],
            ['typed, pause', 0],
            ['Shift+Enter saves it, as Enter did', [['page_name' => self::PAGE_NAME, 'provider' => 'chatbot', 'key' => 'secret_code', 'value' => 'new-code-5678', 'is_secret' => true]]],
            ['secret cell, plain column', 'INPUT', '', 'new value (blank = no change)'],
            ['secret cell, plain column: blank Enter, then typed and a pause', 0],
            ['secret cell, plain column: Enter', [['page_name' => self::PAGE_NAME, 'provider' => 'chatbot', 'key' => 'v_plain', 'value' => 'mixed-code-9999', 'is_secret' => true]]],
        ], $r['log']);
        $this->assertSame([], $r['bad']);
    }

    public function test_S5_2_the_clear_question_pick_lists_the_not_loaded_guard_and_the_keyboard_stay(): void
    {
        $this->linya();
        $r = $this->screen(<<<'JS'
            const log = [], asked = [];
            let answer = false;
            const S = await start({confirm: q => { asked.push(q); return answer; }});
            // An important cell emptied: no pause save, the question on Enter, Cancel sends nothing, OK clears.
            S.c(PK, 'botcake.page_id').click();
            let i = S.input(PK, 'botcake.page_id');
            log.push([i.tagName, i.value]);
            S.type(i, ''); await S.advance(3000); log.push(['blank, pause', S.saves().length, asked.length]);
            S.key(i, 'Enter'); await S.settle(); log.push(['Enter, Cancel', S.saves().length, asked.length, S.c(PK, 'botcake.page_id').textContent.includes('1001')]);
            answer = true;
            S.c(PK, 'botcake.page_id').click(); i = S.input(PK, 'botcake.page_id');
            S.type(i, '   '); S.key(i, 'Enter'); await S.settle(); log.push(['Enter, OK', S.saves().map(s => [s.body.value, s.body.clear])]);
            for (const s of S.open(CELL)) await s.answer({status: 'cleared', cell: null});
            // Pick lists: a select, and "Type an ID…" opens the text editor.
            S.c(PK, 'botcake.flow.shipping').click();
            const pick = S.input(PK, 'botcake.flow.shipping');
            log.push(['pick', pick.tagName]);
            pick.value = '__type__'; S.fire(pick, 'change'); await S.settle();
            const typed = S.input(PK, 'botcake.flow.shipping');
            log.push(['Type an ID', typed.tagName, typed.value]);
            S.key(typed, 'Enter'); await S.settle();
            log.push(['unchanged ID, Enter', S.saves().length]);
            // The keyboard: Enter opens, Escape gives the focus back to the cell.
            const c = S.c(PK, 'chatbot.v_lf');
            c.focus(); S.key(c, 'Enter');
            i = S.input(PK, 'chatbot.v_lf');
            log.push(['keyboard', S.document.activeElement === i]);
            S.key(i, 'Escape'); await S.settle();
            log.push(['Escape', S.document.activeElement === S.c(PK, 'chatbot.v_lf'), S.saves().length]);
            // A cell that isn't loaded can't be opened.
            const T = await start({open: false});
            await T.toggle(PK);
            T.c(PK, 'chatbot.v_lf').click();
            log.push(['not loaded', !!T.input(PK, 'chatbot.v_lf'), T.$('notice').textContent]);
            T.c(PK, 'chatbot.v_lf').focus(); T.key(T.c(PK, 'chatbot.v_lf'), 'F2');
            log.push(['not loaded, F2', !!T.input(PK, 'chatbot.v_lf'), T.saves().length]);
            out({log, asked: asked.length, bad: S.bad().concat(T.bad())});
            JS);
        $this->assertSame([
            ['TEXTAREA', '1001'],
            ['blank, pause', 0, 0],
            ['Enter, Cancel', 0, 1, true],
            ['Enter, OK', [['', true]]],
            ['pick', 'SELECT'],
            ['Type an ID', 'TEXTAREA', '5501'],
            ['unchanged ID, Enter', 1],
            ['keyboard', true],
            ['Escape', true, 1],
            ['not loaded', false, 'chatbot.v_lf isn\'t loaded yet.'],
            ['not loaded, F2', false, 0],
        ], $r['log']);
        $this->assertSame(2, $r['asked']);
        $this->assertSame([], $r['bad']);
    }

    // ---- S-349.6: the other places that edit or restore a value ----

    public function test_S6_1_no_other_single_line_field_on_the_page_edits_or_restores_a_cell_value(): void
    {
        $this->linya();
        $html = $this->get(self::PAGE)->assertOk()->getContent();
        // The server's HTML: the Setup names, the send_flow tries (spec 359, a number), the search, + Page and + Column.
        // None of them holds a cell value.
        preg_match_all('/<input\b[^>]*>/', $html, $m);
        $names = array_map(fn ($tag) => preg_match('/\b(?:name|id)="([^"]+)"/', $tag, $n) ? $n[1] : $tag, $m[0]);
        $this->assertSame(['flow', 'field', 'template', 'utility-tries', 'filter', 'page_name', 'provider', 'key', 'is_secret'], $names);
        $this->assertStringNotContainsString('<textarea', $html);
        // The script makes one input, the secret editor, and one textarea, the cell editor.
        $from = strpos($html, 'const POLL_MS');
        $script = substr($html, $from, strpos($html, '</script>', $from) - $from);
        $this->assertSame(1, substr_count($script, "el('input'"));
        $this->assertSame(1, substr_count($script, "el('textarea'"));
        $this->assertSame(0, preg_match('/createElement\([\'"](input|textarea)/', $script));
        $this->assertSame(0, preg_match('/\b(restore|undo)\b/i', $script));

        $r = $this->screen(<<<'JS'
            const S = await start();
            S.qa('.hist-link').find(b => b.attrs['data-pk'] === PK && b.attrs['data-key'] === 'chatbot.v_lf').click();
            await S.settle();
            await S.one(HIST).answer({history: [{value: 'Before\nin two lines', by: 'Ana', at: 'x', replaced_at: 'y', replaced_by: null}]});
            const h = S.$('history');
            out({fields: S.qa('input, textarea, select', h).length, buttons: S.qa('button', h).map(b => b.textContent), now: S.$('history-current').textContent.includes('First line\nSecond line'), saves: S.saves().length});
            JS);
        $this->assertSame(['fields' => 0, 'buttons' => ['✕', 'Clear the value'], 'now' => true, 'saves' => 0], $r);

        // The Setup names become one line on the server, so a line break can't be kept or lost there.
        $this->postJson('/chatblast/page-settings/setup', ['flow' => "Flow\nname", 'field' => 'Field', 'template' => 'Template'])->assertOk();
        $this->assertSame('Flow name', PageSetting::where('page_name', ChatblastSetupCheck::ALL_PAGE)->where('active', true)->where('key', ChatblastSetupCheck::NAME_KEYS['flow'])->value('value'));
    }
}

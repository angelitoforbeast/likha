<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spec 348, amendment 1 (page): the whole script of /chatblast/page-settings in Node (tests/js/pages-screen.cjs), on the HTML
 * of the real server, with the real answers of the new request (V). The test answers each request and moves the clock. Where
 * a test takes out a save guard, only that line of the script is changed.
 */
class PageSettingsValuesScreenTest extends PageSettingsValuesCase
{
    private const PRELUDE = <<<'JS'
        const {open} = require(HARNESS);
        const out = v => console.log(JSON.stringify(v));
        const BASE = '/chatblast/page-settings', COUNTS = BASE + '/customer-counts', GRID = BASE + '/grid', CELL = BASE + '/cell', VALUES = BASE + '/values', HIST = BASE + '/history';
        const cell = (value, extra = {}) => ({id: 9000, value, secret: false, by: 'Ana', at: '2026-10-20 10:20', ts: '2026-10-20 10:20:00', ...extra});
        const start = async (opts = {}) => {
            const S = open(opts.html || HTML, {marker: 'const POLL_MS', libs: [], path: BASE, intervals: true, ...opts});
            await S.settle();
            await S.one(COUNTS).answer({counts: {}});
            S.tr = pk => S.q('#grid-table tr[data-pk="' + pk + '"]');
            S.detail = pk => S.q('#grid-table tr[data-detail="' + pk + '"]');
            S.toggle = async pk => { S.tr(pk).querySelector('.toggle').click(); await S.settle(); };
            S.c = (pk, key) => S.q('.cell[data-pk="' + pk + '"][data-key="' + key + '"]');
            S.text = (pk, key) => S.c(pk, key)?.querySelector('span')?.textContent ?? null;
            S.input = (pk, key) => S.c(pk, key)?.querySelector('textarea, input') ?? null; // spec 349: a textarea, or an input for a secret
            S.line = pk => { const b = S.detail(pk)?.querySelector('[data-values]'); return b ? b.querySelector('span').textContent + (b.querySelector('button').classList.contains('hidden') ? '' : ' [Retry]') : null; };
            S.retry = pk => S.detail(pk).querySelector('[data-values] button');
            S.values = () => S.sent.filter(s => s.path === VALUES);
            S.saves = () => S.sent.filter(s => s.path === CELL);
            S.type = (i, text) => { i.value = text; S.fire(i, 'input'); };
            S.key = (e, key) => S.fire(e, 'keydown', {key});
            S.pollOf = (cells, extra = {}) => ({cells, info: {}, now: '2026-10-20 10:20:05', sync_lock: null, sync_all: null, ...extra});
            S.poll = async (cells = []) => { await S.advance(5000); for (const s of S.open(GRID)) await s.answer(S.pollOf(cells)); };
            S.history = async (pk, key) => { S.qa('.hist-link').find(b => b.attrs['data-pk'] === pk && b.attrs['data-key'] === key).click(); await S.settle(); };
            S.now = () => S.$('history-current').textContent;
            S.order = () => S.qa('#grid-table tbody tr[data-pk]').map(tr => tr.attrs['data-pk']);
            S.bad = () => S.clock.errors.map(String).concat(S.rejections);
            S.addColumn = async full => {
                const f = S.$('add-column'), dot = full.indexOf('.');
                for (const n of ['provider', 'key', 'is_secret']) f[n] = f.querySelector('input[name="' + n + '"]');
                f.provider.value = full.slice(0, dot);
                f.key.value = full.slice(dot + 1);
                S.fire(f, 'submit');
                await S.settle();
            };
            return S;
        };
        // Spec 349: the cell editor is a textarea (an input for a secret) on the new page and an input on the old one, so the
        // comparison shows only what staff see in it: its placeholder and its value.
        const dump = n => n.nodeType === 3 ? n.data : /^(INPUT|TEXTAREA)$/.test(n.tagName) && n.parentNode?.classList?.contains('cell') ? '<editor PLACEHOLDER ' + (n.attrs.placeholder || '') + ' VALUE ' + n.value + '></>'
            : '<' + n.tagName.toLowerCase() + Object.entries(n.attrs).sort().map(([k, v]) => ' ' + k + '="' + v + '"').join('')
            + (n.title ? ' TITLE ' + n.title : '') + (/^(INPUT|SELECT)$/.test(n.tagName) ? ' VALUE ' + n.value : '') + '>' + n.childNodes.map(dump).join('') + '</>';
        JS;

    /** The pages that the script may open. */
    private const ASK = ['Page Uno', 'Page Dos', 'Página Ñ', '2026', 'constructor', 'Page Bot Lang', 'page tres', 'Page Blanko', 'Page Walang Bot'];

    /** @var array<string, string> other pages for the script: the name there => HTML */
    private array $html = [];

    /**
     * The JSON that $script prints. $guards: the save guards to take out, so the test shows what the guards that are left still stop.
     */
    private function screen(string $script, array $guards = [], ?string $html = null): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $real = [];
        foreach (self::ASK as $name) $real[$this->settings()->pageKey($name)] = $this->getJson(self::URL . '?' . http_build_query(['page_name' => $name]))->json();
        $html ??= $this->get(self::PAGE)->assertOk()->getContent();
        foreach ($guards as $g) {
            $html = preg_replace('~^.*// save guard ' . $g . '$~m', '', $html, -1, $n);
            $this->assertSame(1, $n, 'guard ' . $g . ' is one line of the page');
        }
        $base = sys_get_temp_dir() . '/screen348-' . bin2hex(random_bytes(8));
        $files = [];
        $head = 'const HARNESS = ' . json_encode(base_path('tests/js/pages-screen.cjs')) . ', V = ' . json_encode((object) $real) . ";\n";
        foreach (['HTML' => $html] + $this->html as $name => $text) {
            $files[] = $file = $base . '-' . $name . '.html';
            file_put_contents($file, $text);
            $head .= "const $name = " . json_encode($file) . ";\n";
        }
        $files[] = $js = $base . '.cjs';
        file_put_contents($js, $head . self::PRELUDE . "\n(async () => {\n" . $script . "\n})().then(() => process.exit(0), e => { console.error(e); process.exit(1); });\n");
        $p = new Process([$node, $js]);
        $p->setTimeout(240);
        $p->run();
        foreach ($files as $f) @unlink($f);
        $this->assertTrue($p->isSuccessful(), substr($p->getErrorOutput() . $p->getOutput(), 0, 3000));

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- item 5 and item 7: the old page is the standard ----

    public function test_A5_1_after_a_row_is_opened_every_value_and_action_is_the_same_as_on_the_old_page(): void
    {
        $this->pages();
        $this->html = ['OLD' => $this->oldPage()];
        $r = $this->screen(<<<'JS'
            const run = async (html, search) => {
                const log = [], isOld = html === OLD;
                const S = await start({html, search, confirm: q => { log.push('confirm: ' + q); return true; }});
                const table = what => log.push(what + ': ' + dump(S.$('grid-table')) + dump(S.$('summary-bar')) + S.$('notice').textContent);
                const loaded = async () => { for (const s of S.open(VALUES)) await s.answer(V[s.page.toLowerCase().trim()]); };
                const saved = async (status, c) => { const s = S.one(CELL); log.push(s.body); await s.answer({status, cell: c}); };
                await loaded();
                table('first');
                for (const pk of S.order()) if (!S.detail(pk) && pk in V) { await S.toggle(pk); await loaded(); }
                table('every row open');
                if (search === '?q=wala') { log.push(S.bad()); return log; }
                S.$('filter').value = ''; S.fire(S.$('filter'), 'input');
                for (const pk of S.order()) if (!S.detail(pk) && pk in V) { await S.toggle(pk); await loaded(); }
                table('every row open, no search');
                for (const b of S.qa('[data-chip]').map(b => b.attrs['data-chip'])) { S.q('[data-chip="' + b + '"]').click(); table('chip ' + b); }
                S.q('[data-chip="all"]').click();
                for (const q of ['uno', 'PROMPT START', 'página', '']) { S.$('filter').value = q; S.fire(S.$('filter'), 'input'); table('search ' + q); }
                for (const b of S.qa('.hist-link').filter(b => b.attrs['data-pk'] === 'page uno')) {
                    b.click();
                    await S.settle();
                    const h = S.open(HIST)[0];
                    log.push(h.url + ' ' + dump(S.$('history')));
                    await h.answer({history: [{value: 'before', by: 'Ana', at: 'x', replaced_at: 'y', replaced_by: null}]});
                    log.push(dump(S.$('history')));
                    S.$('history-close').click();
                }
                S.c('page uno', 'chatbot.seq_1').querySelector('.hist').click();
                await S.settle();
                log.push(dump(S.$('history-current')));
                S.$('history-close').click();
                await S.poll();
                // Each way to open and leave an editor.
                for (const [how, pk, key] of [['click', 'page uno', 'chatbot.prompt_1'], ['Enter', 'page uno', 'chatbot.seq_1'], ['F2', 'page uno', 'chatbot.hidden_code'], ['click', 'page uno', 'sms.sender'],
                    ['click', 'page dos', 'chatbot.active'], ['click', 'page blanko', 'chatbot.seq_1'], ['click', 'page walang bot', 'chatbot.seq_1']]) {
                    const c = S.c(pk, key);
                    if (how === 'click') c.click(); else S.key(c, how);
                    table('editing ' + key);
                    const i = S.input(pk, key);
                    if (i) { S.type(i, 'not kept'); S.key(i, 'Escape'); }
                    table('after Escape ' + key);
                    log.push(S.saves().length);
                }
                let i;
                const edit = key => { S.c('page uno', key).click(); return S.input('page uno', key); };
                i = edit('chatbot.prompt_1'); S.key(i, 'Enter'); await S.settle(); log.push('unchanged: ' + S.saves().length);
                i = edit('chatbot.prompt_1'); S.type(i, i.value + ' more'); S.key(i, 'Enter'); await S.settle();
                table('saving');
                await saved('replaced', cell('the new prompt'));
                table('saved');
                i = edit('chatbot.seq_1'); S.type(i, 'typed'); await S.advance(1500);
                await saved('replaced', cell('typed'));
                S.type(i, ''); await S.advance(1500);
                await saved('cleared', null);
                S.key(i, 'Escape');
                table('autosaved, then cleared');
                i = edit('chatbot.hidden_code'); log.push('a secret starts as "' + i.value + '"'); S.type(i, 'new-code'); await S.advance(2000); log.push(S.saves().length); S.key(i, 'Enter'); await S.settle();
                await saved('replaced', cell('••••code', {secret: true}));
                i = edit('chatbot.seq_1'); S.type(i, 'again after the clear'); S.key(i, 'Enter'); await S.settle();
                await saved('created', cell('again after the clear'));
                i = edit('chatbot.seq_2'); S.type(i, 'x'); S.key(i, 'Enter'); await S.settle();
                { const s = S.one(CELL); log.push(s.body); await s.answer({error: 'Refused'}, 422); }
                table('refused');
                await S.advance(3000);
                await S.poll();
                await S.history('page uno', 'chatbot.prompt_1');
                S.$('history-clear').click(); await S.settle();
                await saved('cleared', null);
                log.push(dump(S.$('history')));
                S.$('history-close').click();
                table('cleared in History');
                for (const full of ['chatbot.auto_switch', 'chatbot.brand_new', 'forbeast.webhook_secret', 'botcake.flow.shipping.options']) { await S.addColumn(full); table('+ Column ' + full); }
                await S.poll();
                // Another person's changes: a new value, a clear, a new key, a new page.
                await S.poll([{page: 'page dos', name: 'Page Dos', key: 'chatbot.prompt_1', cell: cell('changed by Ana')}, {page: 'constructor', name: 'constructor', key: 'chatbot.seq_1', cell: null}]);
                table('poll: a value and a clear');
                await S.poll([{page: 'page dos', name: 'Page Dos', key: 'chatbot.from_poll', cell: cell('new key')}, {page: 'page bago', name: 'Page Bago', key: 'chatbot.seq_1', cell: cell('new page')}]);
                for (const s of S.open(COUNTS)) await s.answer({counts: {}});
                await S.toggle('page bago');
                await loaded();
                table('poll: a new key and a new page');
                await S.poll();
                i = edit('chatbot.seq_2');
                await S.poll([{page: 'page uno', name: 'Page Uno', key: 'chatbot.seq_2', cell: cell('changed while typing')}]);
                table('poll while typing');
                S.key(i, 'Escape');
                table('after the poll while typing');
                await S.toggle('page uno'); await S.toggle('page uno'); await loaded();
                table('closed and opened');
                log.push(S.sent.filter(s => s.path !== VALUES).map(s => s.method + ' ' + s.url));
                log.push(S.bad());
                return log;
            };
            const res = {};
            for (const search of ['', '?q=Page Uno', '?q=page%20dos', '?q=wala']) {
                const a = await run(OLD, search), b = await run(HTML, search);
                const at = a.findIndex((x, i) => JSON.stringify(x) !== JSON.stringify(b[i]));
                let differ = null;
                if (at >= 0) {
                    const p = JSON.stringify(a[at]), q = JSON.stringify(b[at]) ?? '';
                    let k = 0;
                    while (p[k] === q[k] && k < p.length) k++;
                    differ = [p.slice(0, 40), p.slice(Math.max(0, k - 150), k + 150), q.slice(Math.max(0, k - 150), k + 150)];
                }
                res[search] = {steps: a.length, same: a.length === b.length, differ, errors: a.at(-1)};
            }
            out(res);
            JS);
        $this->assertCount(4, $r);
        foreach ($r as $search => $x) {
            $this->assertSame([null, true, []], [$x['differ'], $x['same'], $x['errors']], (string) $search);
            $this->assertGreaterThan($search === '?q=wala' ? 2 : 100, $x['steps']);
        }
    }

    public function test_A5_2_a_column_added_before_or_after_a_row_is_open_never_says_set_for_a_left_out_value(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = [];
            for (const how of ['before', 'loading', 'failed', 'after']) for (const by of ['+ Column', 'poll']) {
                const S = await start(), key = 'chatbot.auto_switch';
                const add = async () => { if (by === 'poll') await S.poll([{page: 'página ñ', name: 'Página Ñ', key, cell: cell('X')}]); else await S.addColumn(key); };
                if (how === 'before') await add();
                await S.toggle('page uno');
                if (how === 'failed') await S.one(VALUES).fail();
                if (how === 'after') await S.one(VALUES).answer(V['page uno']);
                if (how !== 'before') await add();
                const first = S.text('page uno', key);
                if (how !== 'after') S.c('page uno', key).click(); // its value isn't loaded
                const editor = !!S.input('page uno', key);
                if (how === 'failed') { S.retry('page uno').click(); await S.settle(); }
                if (how !== 'after') await S.one(VALUES).answer(V['page uno']);
                res.push([how, by, first, editor, S.text('page uno', key), S.values().length, S.text('constructor', key), S.saves().length, S.bad().length]);
            }
            out(res);
            JS);
        $this->assertCount(8, $r);
        foreach ($r as [$how, $by, $first, $editor, $text, $asked, $closed, $saves, $errors]) {
            $this->assertSame(['before' => 'loading…', 'loading' => 'loading…', 'failed' => 'couldn\'t load', 'after' => 'AUTO text of Page Uno'][$how], $first, "$how $by");
            $this->assertSame([false, 'AUTO text of Page Uno', $how === 'failed' ? 2 : 1, null, 0, 0], [$editor, $text, $asked, $closed, $saves, $errors], "$how $by");
        }
    }

    public function test_A5_3_the_link_with_q_opens_the_row_and_asks_once(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const S = await start({search: '?q= PAGE UNO '});
            const first = [!!S.detail('page uno'), S.text('page uno', 'chatbot.prompt_1'), S.values().map(s => [s.method, s.page])];
            await S.one(VALUES).answer(V['page uno']);
            out([first, S.text('page uno', 'chatbot.prompt_1'), S.values().length, S.$('filter').value]);
            JS);
        $this->assertSame([[true, 'loading…', [['GET', 'Page Uno']]], $this->long . ' of Page Uno', 1, ' PAGE UNO '], $r);
    }

    // ---- item 3: not loaded ----

    public function test_A3_1_until_the_answer_every_left_out_cell_says_loading_and_the_rest_works(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const before = S.values().length;
            await S.toggle('page uno');
            const later = Object.keys(V['page uno'].cells);
            const texts = () => Object.fromEntries(later.map(k => [k, S.c('page uno', k) ? [...S.c('page uno', k).children].filter(x => !x.classList.contains('hist')).map(x => x.textContent).join('|') : null]));
            const loading = texts(), line = S.line('page uno'), title = S.c('page uno', 'chatbot.prompt_1').title, empty = S.c('page uno', 'chatbot.prompt_1').classList.contains('empty');
            await S.advance(30000); // slow
            const slow = texts(), others = [S.text('page uno', 'sms.sender'), S.text('page uno', 'my_own.secret_key'), S.text('page uno', 'chatbot.seq_3')];
            const edit = async (key, text, answer) => {
                S.c('page uno', key).click();
                const i = S.input('page uno', key);
                S.type(i, text); S.key(i, 'Enter');
                await S.settle();
                const s = S.one(CELL);
                await s.answer(answer);
                return s.body;
            };
            const sms = await edit('sms.sender', 'NEW', {status: 'replaced', cell: cell('NEW')});
            const seq3 = await edit('chatbot.seq_3', 'first text', {status: 'created', cell: cell('first text')}); // the page has no such key: it's really blank
            await S.one(VALUES).answer(V['page uno']);
            out({before, loading, slow, line, title, empty, others, sms, seq3, text3: S.text('page uno', 'chatbot.seq_3'), sender: S.text('page uno', 'sms.sender'),
                after: texts(), gone: S.line('page uno'), asked: S.values().map(s => [s.method, s.page]), bad: S.bad()});
            JS);
        $this->assertSame(0, $r['before'], 'nothing is asked for before a row is open');
        $later = ['chatbot.prompt_1', 'chatbot.seq_1', 'chatbot.hidden_code', 'chatbot.seq_2'];
        foreach (['loading', 'slow'] as $when) foreach ($later as $k) $this->assertSame('loading…', $r[$when][$k], "$when $k");
        $this->assertNull($r['loading']['chatbot.auto_switch'], 'no column');
        $this->assertSame(['Chatbot values: loading…', 'CEO User · 2026-10-20 10:00', false], [$r['line'], $r['title'], $r['empty']]);
        $this->assertSame(['UNO', '••••5555', '+ set'], $r['others']);
        $this->assertSame(['sms', 'sender', 'NEW'], [$r['sms']['provider'], $r['sms']['key'], $r['sms']['value']]);
        $this->assertSame(['chatbot', 'seq_3', 'first text'], [$r['seq3']['provider'], $r['seq3']['key'], $r['seq3']['value']]);
        $this->assertSame(['first text', 'NEW'], [$r['text3'], $r['sender']]);
        $this->assertSame([$this->long . ' of Page Uno', 'Seq 1 text of Page Uno', '••••9876', 'Seq 2 text of Page Uno'], array_map(fn ($k) => $r['after'][$k], $later));
        $this->assertSame([null, [['GET', 'Page Uno']], []], [$r['gone'], $r['asked'], $r['bad']]);
    }

    public function test_A3_2_every_kind_of_failure_says_couldnt_load_with_retry_and_nothing_can_be_saved(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const good = V['page uno'], k1 = 'chatbot.seq_1';
            const changed = f => { const v = structuredClone(good); f(v); return v; };
            const kinds = {
                '401': s => s.answer({message: 'Unauthenticated.'}, 401), '403': s => s.answer({message: 'Forbidden'}, 403), '404 of the page': s => s.answer({error: 'This page isn\'t in the grid. Reload the page.'}, 404),
                '404 of the route': s => s.answer({message: 'The route could not be found.'}, 404), '419': s => s.answer({message: 'Page Expired'}, 419), '422': s => s.answer({error: 'The page is required.'}, 422),
                '429': s => s.answer({message: 'Too Many Attempts.'}, 429), '500': s => s.answer({message: 'Server Error'}, 500), '500 without JSON': s => s.answer(undefined, 500), '504': s => s.answer(undefined, 504),
                '202': s => s.answer(good, 202), 'the sign-in page': s => s.answer(undefined), 'no connection': s => s.fail(), 'null': s => s.answer(null), 'a list': s => s.answer([good]), 'no cells': s => s.answer({page: 'page uno'}),
                'cells null': s => s.answer({page: 'page uno', cells: null}), 'cells a list': s => s.answer({page: 'page uno', cells: [good.cells[k1]]}), 'cells empty': s => s.answer({page: 'page uno', cells: {}}),
                'another page': s => s.answer(changed(v => { v.page = 'page dos'; })), 'no page': s => s.answer(changed(v => { delete v.page; })),
                'a cell null': s => s.answer(changed(v => { v.cells[k1] = null; })), 'a value missing': s => s.answer(changed(v => { delete v.cells[k1].value; })), 'a value null': s => s.answer(changed(v => { v.cells[k1].value = null; })),
                'a value a number': s => s.answer(changed(v => { v.cells[k1].value = 5; })), 'still marked': s => s.answer(changed(v => { v.cells[k1].unloaded = true; })), 'a cell text': s => s.answer(changed(v => { v.cells[k1] = 'x'; })),
            };
            const res = {};
            for (const [name, fail] of Object.entries(kinds)) {
                const S = await start();
                await S.toggle('page uno');
                await fail(S.one(VALUES));
                const texts = ['chatbot.prompt_1', k1, 'chatbot.seq_2', 'chatbot.hidden_code'].map(k => S.text('page uno', k));
                const line = S.line('page uno');
                await S.advance(120000); // not asked again by itself
                for (const s of S.open(GRID)) await s.answer(S.pollOf([]));
                const alone = S.values().length;
                for (const k of ['chatbot.prompt_1', k1]) { S.c('page uno', k).click(); S.key(S.c('page uno', k), 'Enter'); S.key(S.c('page uno', k), 'F2'); }
                const editors = S.qa('#grid-table .cell input').length;
                await S.history('page uno', k1);
                const now = [S.now(), !!S.$('history-clear')];
                S.$('history-close').click();
                const b = S.retry('page uno');
                b.focus();
                b.click();
                b.click(); // a double click sends one request
                await S.settle();
                const again = [S.text('page uno', k1), S.line('page uno'), S.values().length, S.open(VALUES).length, S.document.activeElement === b];
                await S.one(VALUES).answer(good);
                const kept = S.document.activeElement === b;
                b.blur();
                await S.advance(500);
                res['x ' + name] = {texts, line, alone, editors, now, again, kept, after: S.text('page uno', k1), gone: S.line('page uno'), saves: S.saves().length, bad: S.bad()};
            }
            out(res);
            JS);
        $this->assertCount(27, $r);
        foreach ($r as $name => $x) {
            $this->assertSame(array_fill(0, 4, 'couldn\'t load'), $x['texts'], $name);
            $this->assertMatchesRegularExpression('/^Chatbot values: couldn\'t load \(.+\) \[Retry\]$/u', $x['line'], $name);
            $this->assertSame([1, 0, ['Nowcouldn\'t load', false], 0, []], [$x['alone'], $x['editors'], $x['now'], $x['saves'], $x['bad']], $name);
            $this->assertSame(['loading…', 'Chatbot values: loading… [Retry]', 2, 1, true], $x['again'], $name);
            $this->assertSame([true, 'Seq 1 text of Page Uno', null], [$x['kept'], $x['after'], $x['gone']], $name);
        }
        $this->assertStringContainsString('This page isn\'t in the grid', $r['x 404 of the page']['line']);
        $this->assertStringContainsString('HTTP 429', $r['x 429']['line']);
    }

    public function test_A3_3_a_request_without_an_answer_fails_after_a_minute_and_its_late_answer_is_dropped(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const old = structuredClone(V['page uno']);
            for (const c of Object.values(old.cells)) c.value = 'OLD ' + c.value;
            const S = await start({ignoreAbort: true});
            await S.toggle('page uno');
            const first = S.one(VALUES);
            await S.advance(59000);
            const before = S.text('page uno', 'chatbot.seq_1');
            await S.advance(2000);
            const failed = [S.text('page uno', 'chatbot.seq_1'), S.line('page uno'), first.aborted];
            S.retry('page uno').click();
            await S.settle();
            await first.answer(old); // late, while the second request is open
            const late = S.text('page uno', 'chatbot.seq_1');
            await S.open(VALUES)[0].answer(V['page uno']);
            const good = S.text('page uno', 'chatbot.seq_1');
            // The other way around: the second answer first, then the late first one.
            const T = await start({ignoreAbort: true});
            await T.toggle('page uno');
            const a = T.one(VALUES);
            await T.advance(61000);
            T.retry('page uno').click();
            await T.settle();
            await T.open(VALUES).find(s => s !== a).answer(V['page uno']);
            await a.answer(old);
            // And a late answer after a failure, with no Retry.
            const U = await start({ignoreAbort: true});
            await U.toggle('page uno');
            await U.advance(61000);
            await U.one(VALUES).answer(old);
            out({before, failed, late, good, other: [T.text('page uno', 'chatbot.seq_1'), T.line('page uno')], alone: U.text('page uno', 'chatbot.seq_1'), bad: [...S.bad(), ...T.bad(), ...U.bad()]});
            JS);
        $this->assertSame('loading…', $r['before']);
        $this->assertSame(['couldn\'t load', 'Chatbot values: couldn\'t load (No answer) [Retry]', true], $r['failed']);
        $this->assertSame(['loading…', 'Seq 1 text of Page Uno', ['Seq 1 text of Page Uno', null], 'couldn\'t load', []], [$r['late'], $r['good'], $r['other'], $r['alone'], $r['bad']]);
    }

    public function test_A3_4_a_cell_that_is_not_loaded_cannot_be_opened_cleared_or_saved_in_any_way(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const state of ['loading', 'failed']) {
                const asked = [];
                const S = await start({confirm: q => { asked.push(q); return true; }});
                await S.toggle('page uno');
                if (state === 'failed') await S.one(VALUES).answer({message: 'Server Error'}, 500);
                const tries = {};
                for (const k of ['chatbot.prompt_1', 'chatbot.seq_1', 'chatbot.seq_2', 'chatbot.hidden_code']) {
                    const c = S.c('page uno', k);
                    c.click(); c.querySelector('span').click();
                    c.focus(); S.key(c, 'Enter'); S.key(c, 'F2'); S.key(c, 'x'); S.fire(c, 'paste'); S.fire(c, 'drop');
                    tries[k] = [!!S.input('page uno', k), S.text('page uno', k), S.$('notice').textContent];
                    await S.history('page uno', k);
                    tries[k].push(S.now(), !!S.$('history-clear'), S.$('history-list').textContent);
                    S.$('history-close').click();
                    c.querySelector('.hist').click();
                    tries[k].push(!!S.$('history-clear'));
                    S.$('history-close').click();
                }
                await S.addColumn('chatbot.seq_1');
                await S.addColumn('chatbot.auto_switch');
                S.c('page uno', 'chatbot.auto_switch').click();
                // Another cell is open when a cell that isn't loaded is clicked: the first one is saved as always, the second doesn't open.
                S.c('page uno', 'sms.sender').click();
                const i = S.input('page uno', 'sms.sender');
                S.type(i, 'NEW');
                S.c('page uno', 'chatbot.seq_1').click();
                const still = !!S.input('page uno', 'chatbot.seq_1');
                i.blur();
                await S.settle();
                await S.advance(5000);
                res[state] = {tries, still, saves: S.saves().map(s => s.body.provider + '.' + s.body.key), asked, editors: S.qa('#grid-table .cell input').length, auto: S.text('page uno', 'chatbot.auto_switch'), bad: S.bad()};
            }
            out(res);
            JS);
        foreach (['loading' => ['loading…', 'isn\'t loaded yet'], 'failed' => ['couldn\'t load', 'Use Retry']] as $state => [$text, $say]) {
            $x = $r[$state];
            $this->assertCount(4, $x['tries']);
            foreach ($x['tries'] as $k => $t) {
                $this->assertSame([false, $text], [$t[0], $t[1]], "$state $k");
                $this->assertStringContainsString($say, $t[2]);
                $this->assertSame(['Now' . $text, false, 'Loading…', false], array_slice($t, 3), "$state $k");
            }
            $this->assertSame([false, ['sms.sender'], [], 0, $text, []], [$x['still'], $x['saves'], $x['asked'], $x['editors'], $x['auto'], $x['bad']], $state);
        }
    }

    public static function guards(): array
    {
        // 1: the editor. 2: save(). 3: History doesn't show Clear. 4: sendCell(). 5: the click on Clear.
        return [
            'without the editor guard' => [[1]],
            'without the editor and save() guards, sendCell() is left' => [[1, 2]],
            'without the editor and sendCell() guards, save() is left' => [[1, 4]],
            'a check of this test: without all three, the saves are seen' => [[1, 2, 4], true],
        ];
    }

    /** The editor is open on a cell that isn't loaded, which the page never does by itself: still nothing is sent. */
    #[DataProvider('guards')]
    public function test_A3_5_no_edit_is_sent_while_guard_2_or_guard_4_is_left(array $missing, bool $sent = false): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = [];
            for (const how of ['Enter', 'blur', 'autosave', 'empty']) for (const answer of ['never', 'before the save', 'failed', 'poll']) for (const key of ['chatbot.prompt_1', 'chatbot.hidden_code']) {
                const S = await start();
                await S.toggle('page uno');
                S.c('page uno', key).click();
                const i = S.input('page uno', key);
                if (!i) throw new Error('the editor guard is still there');
                S.type(i, 'half a text');
                if (answer === 'before the save') await S.one(VALUES).answer(V['page uno']);
                if (answer === 'failed') await S.one(VALUES).fail();
                if (answer === 'poll') for (const s of (await S.advance(1400), await S.advance(0), S.open(GRID))) await s.answer(S.pollOf([{page: 'page uno', name: 'Page Uno', key, cell: cell('from a poll')}]));
                const same = S.input('page uno', key) === i && i.value === 'half a text' && S.document.activeElement === i;
                if (how === 'Enter') S.key(i, 'Enter');
                if (how === 'blur') i.blur();
                if (how === 'autosave') { S.type(i, 'half a text again'); await S.advance(2000); }
                if (how === 'empty') { S.type(i, 'x'); S.type(i, ''); S.key(i, 'Enter'); }
                await S.settle();
                await S.advance(3000);
                res.push([how + ', ' + answer + ', ' + key, same, S.saves().length, S.bad()]);
            }
            out(res);
            JS, $missing);
        $this->assertCount(32, $r);
        // An editor that's only emptied has nothing to save, because it started empty. A secret has no autosave.
        foreach ($r as [$case, $same, $saves, $bad]) {
            $seen = $sent && !str_starts_with($case, 'empty') && !(str_starts_with($case, 'autosave') && str_ends_with($case, 'hidden_code'));
            $this->assertSame([true, $seen, []], [$same, $saves > 0, $bad], $case);
        }
    }

    public static function clearGuards(): array
    {
        return [
            'Clear is shown' => [[3]],
            'Clear is shown, and sendCell() is left' => [[3, 5]],
            'Clear is shown, and the click guard is left' => [[3, 4]],
            'a check of this test: without all three, the clears are seen' => [[3, 4, 5], 1],
        ];
    }

    #[DataProvider('clearGuards')]
    public function test_A3_6_no_clear_is_sent_while_guard_4_or_guard_5_is_left(array $missing, int $sent = 0): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const answer of ['never', 'before the click', 'failed']) {
                const S = await start();
                await S.toggle('page uno');
                if (answer === 'failed') await S.one(VALUES).fail();
                await S.history('page uno', 'chatbot.prompt_1');
                const b = S.$('history-clear'); // as it was drawn before the answer
                if (!b) throw new Error('the guard is still there');
                if (answer === 'before the click') await S.one(VALUES).answer(V['page uno']);
                b.click();
                await S.settle();
                res[answer] = S.saves().length;
            }
            out(res);
            JS, $missing);
        $this->assertSame(['never' => $sent, 'before the click' => $sent, 'failed' => $sent], $r);
    }

    public static function marks(): array
    {
        return ['a false mark' => ['"unloaded":true', '"unloaded":false'], 'no mark' => [',"unloaded":true', ''], 'no mark and a null value' => ['"unloaded":true', '"value":null']];
    }

    /** A cell whose mark got lost still isn't blank and can't be saved. */
    #[DataProvider('marks')]
    public function test_A3_7_a_cell_without_its_mark_or_its_text_is_still_not_loaded(string $from, string $to): void
    {
        $this->pages();
        $html = str_replace($from, $to, $this->get(self::PAGE)->assertOk()->getContent(), $n);
        $this->assertGreaterThan(20, $n);
        $r = $this->screen(<<<'JS'
            const S = await start();
            await S.toggle('page uno');
            const first = S.text('page uno', 'chatbot.seq_1');
            S.c('page uno', 'chatbot.seq_1').click();
            const editor = !!S.input('page uno', 'chatbot.seq_1');
            await S.one(VALUES).answer(V['page uno']);
            out([first, editor, S.text('page uno', 'chatbot.seq_1'), S.saves().length]);
            JS, [], $html);
        $this->assertSame(['loading…', false, 'Seq 1 text of Page Uno', 0], $r);
    }

    public function test_A3_8_history_updates_when_the_value_arrives(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const by of ['answer', 'poll', 'failed', 'another cell']) {
                const S = await start();
                await S.toggle('page uno');
                const key = by === 'another cell' ? 'sms.sender' : 'chatbot.seq_1';
                await S.history('page uno', key);
                await S.one(HIST).answer({history: [{value: 'an earlier text', by: 'Ana', at: 'x', replaced_at: 'y'}]});
                const before = [S.now(), !!S.$('history-clear')], list = S.$('history-list').textContent, button = S.$('history-clear');
                if (by === 'poll') await S.poll([{page: 'page uno', name: 'Page Uno', key, cell: cell('from a poll')}]);
                else if (by === 'failed') await S.one(VALUES).fail();
                else await S.one(VALUES).answer(V['page uno']);
                const after = [S.now(), !!S.$('history-clear')], same = S.$('history-list').textContent === list, sameButton = S.$('history-clear') === button;
                const saves = S.saves().length;
                let cleared = null;
                if (by === 'answer') {
                    S.$('history-clear').click();
                    await S.settle();
                    const body = S.one(CELL).body;
                    await S.one(CELL).answer({status: 'cleared', cell: null});
                    cleared = [body, S.text('page uno', key), S.now()];
                }
                res[by] = {before, after, same, sameButton, cleared, saves, bad: S.bad()};
            }
            out(res);
            JS);
        $this->assertSame([['Nowloading…', false], ['NowSeq 1 text of Page UnoCEO User · 2026-10-20 10:00Clear the value', true], true], [$r['answer']['before'], $r['answer']['after'], $r['answer']['same']]);
        $this->assertSame([['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'seq_1', 'clear' => true], '+ set', 'Now(empty)'], $r['answer']['cleared']);
        $this->assertSame([['Nowloading…', false], ['Nowfrom a pollAna · 2026-10-20 10:20Clear the value', true], true], [$r['poll']['before'], $r['poll']['after'], $r['poll']['same']]);
        $this->assertSame([['Nowloading…', false], ['Nowcouldn\'t load', false], true], [$r['failed']['before'], $r['failed']['after'], $r['failed']['same']]);
        $this->assertSame([$r['another cell']['before'], true, true], [$r['another cell']['after'], $r['another cell']['same'], $r['another cell']['sameButton']], 'nothing else in History changes');
        foreach ($r as $x) $this->assertSame([0, []], [$x['saves'], $x['bad']]);
    }

    /** Every edit and Clear goes through sendCell(), where the last guard is. */
    public function test_A3_9_the_script_sends_cell_saves_from_one_place_only(): void
    {
        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'cellUrl'));
        $this->assertSame(1, preg_match('~function sendCell\(row, was, body\) \{\n[^\n]*// save guard 4\n\s+return fetch\(url\.cellUrl, ~', $html), 'right after its guard');
        $this->assertSame(3, substr_count($html, 'sendCell('), 'the function, the edit and the Clear');
    }

    // ---- item 4: the newest change wins ----

    public function test_A4_1_a_late_answer_never_replaces_a_poll_a_save_or_a_clear(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const S = await start();
            await S.toggle('page uno');
            const late = structuredClone(V['page uno']);
            late.cells['chatbot.seq_3'] = cell('OLD seq 3');
            late.cells['chatbot.seq_4'] = cell('OLD seq 4');
            late.cells['sms.sender'] = cell('OLD sender');
            // Another person changes one value (also what a Restore on another page does) and clears another.
            await S.poll([{page: 'page uno', name: 'Page Uno', key: 'chatbot.prompt_1', cell: cell('NEWER prompt')}, {page: 'page uno', name: 'Page Uno', key: 'chatbot.seq_1', cell: null}]);
            const polled = [S.text('page uno', 'chatbot.prompt_1'), S.text('page uno', 'chatbot.seq_1'), S.text('page uno', 'chatbot.seq_2')];
            const edit = async (key, text, answer) => {
                S.c('page uno', key).click();
                const i = S.input('page uno', key);
                S.type(i, text); S.key(i, 'Enter');
                await S.settle();
                const s = S.one(CELL);
                await s.answer(answer);
                return s.body.value;
            };
            // A save of a blank key, a save that's then cleared, a save of a value from the poll, and another key.
            const bodies = [await edit('chatbot.seq_3', 'my seq 3', {status: 'created', cell: cell('my seq 3')}), await edit('chatbot.seq_4', 'my seq 4', {status: 'created', cell: cell('my seq 4')}),
                await edit('chatbot.seq_4', '', {status: 'cleared', cell: null}), await edit('chatbot.prompt_1', 'my prompt', {status: 'replaced', cell: cell('my prompt')}), await edit('sms.sender', 'MINE', {status: 'replaced', cell: cell('MINE')})];
            await S.advance(3000);
            await S.one(VALUES).answer(late);
            out({polled, bodies, after: ['prompt_1', 'seq_1', 'seq_2', 'seq_3', 'seq_4'].map(k => S.text('page uno', 'chatbot.' + k)).concat(S.text('page uno', 'sms.sender')), line: S.line('page uno'), bad: S.bad()});
            JS);
        $this->assertSame(['NEWER prompt', '+ set', 'loading…'], $r['polled']);
        $this->assertSame(['my seq 3', 'my seq 4', '', 'my prompt', 'MINE'], $r['bodies']);
        $this->assertSame(['my prompt', '+ set', 'Seq 2 text of Page Uno', 'my seq 3', '+ set', 'MINE'], $r['after']);
        $this->assertSame([null, []], [$r['line'], $r['bad']]);
    }

    public function test_A4_2_a_poll_that_started_before_a_newer_change_never_wins_and_nothing_is_lost(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const since = s => new URL(s.url, 'http://x').searchParams.get('since');
            const res = {};
            for (const newer of ['answer', 'save', 'clear', 'Clear in History', 'poll']) for (const old of ['value', 'null']) {
                const S = await start(), key = 'chatbot.seq_1', edits = ['save', 'clear', 'Clear in History'].includes(newer);
                const change = c => [{page: 'page uno', name: 'Page Uno', key, cell: c}, {page: 'page uno', name: 'Page Uno', key: 'sms.sender', cell: cell('FROM POLL')}];
                await S.toggle('page uno');
                if (edits) await S.one(VALUES).answer(V['page uno']);
                await S.advance(5000);
                const slow = S.one(GRID);
                let held = since(slow);
                if (newer === 'answer') await S.one(VALUES).answer(V['page uno']);
                if (newer === 'save' || newer === 'clear') {
                    S.c('page uno', key).click();
                    const i = S.input('page uno', key);
                    S.type(i, newer === 'save' ? 'NEWER' : '');
                    S.key(i, 'Enter');
                }
                if (newer === 'Clear in History') { await S.history('page uno', key); S.$('history-clear').click(); }
                await S.settle();
                if (edits) await S.one(CELL).answer(newer === 'save' ? {status: 'replaced', cell: cell('NEWER')} : {status: 'cleared', cell: null});
                if (newer === 'poll') {
                    await S.advance(5000);
                    held = '2026-10-20 10:20:05';
                    await S.open(GRID).find(s => s !== slow).answer(S.pollOf(change(cell('NEWER'))));
                }
                const before = S.text('page uno', key);
                await slow.answer(S.pollOf(change(old === 'value' ? cell('OLDER') : null), {now: '2026-10-20 10:19:00'}));
                const kept = [before, S.text('page uno', key), S.text('page uno', 'sms.sender')];
                await S.advance(5000);
                const next = S.open(GRID).at(-1), again = since(next) === held;
                await next.answer(S.pollOf(change(cell('FINAL')), {now: '2026-10-20 10:30:00'}));
                const final = S.text('page uno', key);
                await S.advance(5000);
                res[newer + '/' + old] = {kept, again, final, on: since(S.open(GRID).at(-1)), bad: S.bad()};
            }
            out(res);
            JS);
        $this->assertCount(10, $r);
        foreach ($r as $case => $x) {
            $now = ['answer' => 'Seq 1 text of Page Uno', 'save' => 'NEWER', 'clear' => '+ set', 'Clear in History' => '+ set', 'poll' => 'NEWER'][strtok($case, '/')];
            $this->assertSame([$now, $now, 'FROM POLL'], $x['kept'], $case);
            $this->assertTrue($x['again'], $case . ': the same time is asked for again, so nothing is lost');
            $this->assertSame(['FINAL', '2026-10-20 10:30:00', []], [$x['final'], $x['on'], $x['bad']], $case);
        }
    }

    public function test_A4_3_one_request_for_each_page_however_often_its_row_is_opened(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const S = await start();
            for (const pk of ['page uno', 'page dos', 'page uno', 'page uno', 'página ñ', 'page dos', 'page dos']) await S.toggle(pk);
            for (const q of ['uno', '']) { S.$('filter').value = q; S.fire(S.$('filter'), 'input'); }
            await S.settle();
            const asked = S.values().map(s => s.page);
            const all = () => ['page uno', 'page dos', 'página ñ'].map(pk => [S.text(pk, 'chatbot.seq_1'), S.line(pk)]);
            const steps = [all()];
            const of = page => S.open(VALUES).find(s => s.page === page);
            await of('Página Ñ').answer(V['página ñ']); // the last one first
            steps.push(all());
            await S.toggle('page uno'); // closed while it loads
            await of('Page Uno').answer(V['page uno']);
            await S.toggle('page uno');
            steps.push(all());
            await of('Page Dos').fail();
            steps.push(all());
            await S.toggle('page dos'); // closed, then opened again after the failure: asked again
            const closed = S.values().length;
            await S.toggle('page dos');
            const reopened = S.values().length;
            await S.one(VALUES).answer(V['page dos']);
            steps.push(all());
            for (const pk of ['page uno', 'page dos', 'página ñ']) { await S.toggle(pk); await S.toggle(pk); }
            await S.toggle('page walang bot');
            out({asked, steps, closed, reopened, end: S.values().length, none: S.line('page walang bot'), bad: S.bad()});
            JS);
        $this->assertSame(['Page Uno', 'Page Dos', 'Página Ñ'], $r['asked']);
        $wait = ['loading…', 'Chatbot values: loading…'];
        $ok = fn (string $p) => ['Seq 1 text of ' . $p, null];
        $this->assertSame([$wait, $wait, $wait], $r['steps'][0]);
        $this->assertSame([$wait, $wait, $ok('Página Ñ')], $r['steps'][1]);
        $this->assertSame([$ok('Page Uno'), $wait, $ok('Página Ñ')], $r['steps'][2]);
        $this->assertSame('couldn\'t load', $r['steps'][3][1][0]);
        $this->assertSame([$ok('Page Uno'), $ok('Page Dos'), $ok('Página Ñ')], $r['steps'][4]);
        $this->assertSame([3, 4, 4, null, []], [$r['closed'], $r['reopened'], $r['end'], $r['none'], $r['bad']], 'what is loaded, or a page without chatbot values, isn\'t asked for');
    }

    public function test_A4_4_an_answer_changes_only_the_texts_of_its_cells(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const end of ['answer', 'failed']) for (const where of ['a cell of the same row', 'a cell of another row', 'the search', '⋯ of a loading cell', 'a loading cell']) {
                const S = await start();
                await S.toggle('page uno'); await S.toggle('page dos');
                await S.open(VALUES).find(s => s.page === 'Page Dos').answer(V['page dos']);
                S.$('filter').value = 'page'; S.fire(S.$('filter'), 'input');
                S.q('[data-chip="orders"]').click();
                S.$('grid').scrollTop = 123;
                let el = null;
                if (where.startsWith('a cell of')) {
                    const [pk, key] = where === 'a cell of the same row' ? ['page uno', 'sms.sender'] : ['page dos', 'chatbot.prompt_1'];
                    S.c(pk, key).click();
                    el = S.input(pk, key);
                    S.type(el, 'typing…');
                } else if (where === 'the search') { el = S.$('filter'); el.focus(); }
                else { el = S.c('page uno', 'chatbot.seq_1'); if (where.startsWith('⋯')) el = el.querySelector('.hist'); el.focus(); }
                if (S.document.activeElement !== el) throw new Error('no focus: ' + where);
                const trs = S.qa('#grid-table tr'), cells = S.qa('#grid-table .cell'), value = el.value;
                let blurs = 0;
                el.addEventListener('blur', () => blurs++);
                if (end === 'answer') await S.one(VALUES).answer(V['page uno']); else await S.one(VALUES).fail();
                const same = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);
                res[end + ': ' + where] = [S.document.activeElement === el && el.isConnected, blurs, el.value === value, same(trs, S.qa('#grid-table tr')), same(cells, S.qa('#grid-table .cell')), S.$('grid').scrollTop, S.$('filter').value,
                    S.q('[data-chip="orders"]').attrs['aria-pressed'], S.text('page uno', 'chatbot.seq_1'), S.saves().length, S.bad().length];
            }
            out(res);
            JS);
        $this->assertCount(10, $r);
        foreach ($r as $case => $x) {
            $this->assertSame([true, 0, true, true, true, 123, 'page', 'true', str_starts_with($case, 'answer') ? 'Seq 1 text of Page Uno' : 'couldn\'t load', 0, 0], $x, $case);
        }
    }

    /** The row above grows when its values arrive: what has the focus on the screen must not move. Chrome checks it for real. */
    public function test_A4_7_what_has_the_focus_on_the_screen_stays_where_it_is(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const [where, top, grows] of [['on the screen', 300, 2000], ['below the screen', 900, 2000], ['above the screen', -50, 2000], ['not moved', 300, 0]]) {
                let el = null, S = null;
                const box = t => ({top: t, bottom: t + 20, left: 0, right: 100, width: 100, height: 20});
                const rectOf = e => e.id === 'grid' ? {...box(100), bottom: 600, height: 500}
                    : e === el ? box(top + (S.text('page uno', 'chatbot.seq_1') === 'loading…' ? 0 : grows) - (S.$('grid').scrollTop - 1000)) : null;
                S = await start({rectOf});
                await S.toggle('page uno');
                S.c('page dos', 'botcake.test_psid').click();
                el = S.input('page dos', 'botcake.test_psid');
                S.$('grid').scrollTop = 1000;
                await S.one(VALUES).answer(V['page uno']);
                res[where] = [S.$('grid').scrollTop, S.document.activeElement === el];
            }
            out(res);
            JS);
        $this->assertSame(['on the screen' => [3000, true], 'below the screen' => [1000, true], 'above the screen' => [1000, true], 'not moved' => [1000, true]], $r);
    }

    public function test_A4_5_a_poll_gives_the_value_to_a_cell_that_is_not_loaded_and_the_rest_still_waits(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const res = {};
            for (const state of ['closed', 'loading', 'failed', 'all from polls']) {
                const S = await start(), key = 'chatbot.seq_1';
                const at = (k, c) => ({page: 'page uno', name: 'Page Uno', key: k, cell: c});
                if (state !== 'closed') await S.toggle('page uno');
                if (state === 'failed' || state === 'all from polls') await S.one(VALUES).fail();
                await S.poll([at(key, cell('from a poll'))]);
                if (state === 'closed') await S.toggle('page uno');
                const now = [S.text('page uno', key), S.text('page uno', 'chatbot.seq_2')];
                S.c('page uno', key).click();
                const starts = S.input('page uno', key)?.value;
                S.key(S.input('page uno', key), 'Escape');
                if (state === 'all from polls') await S.poll(Object.keys(V['page uno'].cells).filter(k => k !== 'chatbot.auto_switch').map(k => at(k, cell('poll ' + k))).concat(at('chatbot.auto_switch', null)));
                if (state === 'failed') { S.retry('page uno').click(); await S.settle(); }
                if (state !== 'all from polls') await S.one(VALUES).answer(V['page uno']);
                res[state] = [now, starts, S.text('page uno', key), S.text('page uno', 'chatbot.seq_2'), S.line('page uno'), S.bad().length];
            }
            out(res);
            JS);
        foreach (['closed' => 'loading…', 'loading' => 'loading…', 'failed' => 'couldn\'t load'] as $state => $rest) {
            $this->assertSame([['from a poll', $rest], 'from a poll', 'from a poll', 'Seq 2 text of Page Uno', null, 0], $r[$state], $state);
        }
        $this->assertSame([['from a poll', 'couldn\'t load'], 'from a poll', 'poll chatbot.seq_1', 'poll chatbot.seq_2', null, 0], $r['all from polls'], 'nothing is left to load, so Retry goes away');
    }

    /** A key that the answer doesn't have is never shown as blank: only a poll says that it was cleared. */
    public function test_A4_6_a_key_that_is_missing_from_the_answer_stays_not_loaded_until_a_poll_says_so(): void
    {
        $this->pages();
        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->settings()->deactivate($this->settings()->pageQuery('Page Uno')->where('key', 'seq_1')->where('active', true)->first());
        $poll = $this->getJson(self::PAGE . '/grid?since=' . urlencode(self::firstData($html)['now']))->json();
        $this->assertContains(['page uno', 'chatbot.seq_1', null], array_map(fn ($c) => [$c['page'], $c['key'], $c['cell']], $poll['cells']), 'the real poll has the clear');
        $r = $this->screen('const POLL = ' . json_encode($poll) . ";\n" . <<<'JS'
            const S = await start();
            await S.toggle('page uno');
            await S.one(VALUES).answer(V['page uno']);
            const first = [S.text('page uno', 'chatbot.seq_1'), S.text('page uno', 'chatbot.seq_2'), S.line('page uno')];
            S.c('page uno', 'chatbot.seq_1').click();
            const editor = !!S.input('page uno', 'chatbot.seq_1');
            await S.advance(5000);
            for (const s of S.open(GRID)) await s.answer(POLL);
            out({first, editor, after: [S.text('page uno', 'chatbot.seq_1'), S.text('page uno', 'chatbot.seq_2'), S.line('page uno')], bad: S.bad()});
            JS, [], $html);
        $this->assertSame([['couldn\'t load', 'Seq 2 text of Page Uno', 'Chatbot values: couldn\'t load (Some values are missing from the answer) [Retry]'], false], [$r['first'], $r['editor']]);
        $this->assertSame([['+ set', 'Seq 2 text of Page Uno', null], []], [$r['after'], $r['bad']]);
    }

    // ---- items 6 and 7: open tabs, real answers, real saves ----

    public static function gone(): array
    {
        return ['renamed' => ['Page Bagong Pangalan'], 'removed' => [null]];
    }

    #[DataProvider('gone')]
    public function test_A7_2_a_page_renamed_or_removed_while_its_row_is_open_is_never_blank_or_saved(?string $name): void
    {
        $this->pages();
        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $rows = DB::table('page_settings')->where('page_name', 'Page Bot Lang');
        $name === null ? $rows->delete() : $rows->update(['page_name' => $name]);
        $real = $this->getJson(self::URL . '?page_name=Page+Bot+Lang')->assertNotFound();
        $r = $this->screen('const GONE = ' . $real->getContent() . ";\n" . <<<'JS'
            const S = await start();
            await S.toggle('page bot lang');
            await S.one(VALUES).answer(GONE, 404);
            await S.poll();
            const first = [S.text('page bot lang', 'chatbot.seq_1'), S.line('page bot lang')];
            S.c('page bot lang', 'chatbot.seq_1').click();
            out([first, !!S.input('page bot lang', 'chatbot.seq_1'), S.saves().length, S.bad()]);
            JS, [], $html);
        $this->assertSame([['couldn\'t load', 'Chatbot values: couldn\'t load (HTTP 404: This page isn\'t in the grid. Reload the page.) [Retry]'], false, 0, []], $r);
    }

    public function test_A7_3_the_edit_starts_from_the_full_value_and_the_real_server_saves_the_whole_text(): void
    {
        $this->pages();
        $body = $this->screen(<<<'JS'
            const S = await start();
            await S.toggle('page uno');
            await S.one(VALUES).answer(V['page uno']);
            S.c('page uno', 'chatbot.prompt_1').click();
            const i = S.input('page uno', 'chatbot.prompt_1');
            S.type(i, i.value + ' more');
            S.key(i, 'Enter');
            await S.settle();
            out(S.one(CELL).body);
            JS);
        $this->postJson(self::PAGE . '/cell', $body)->assertOk()->assertJsonPath('status', 'replaced');
        $this->assertSame($this->long . ' of Page Uno more', $this->settings()->get('Page Uno', 'chatbot', 'prompt_1'));
        $this->assertSame(1, PageSetting::where('page_name', 'Page Uno')->where('key', 'prompt_1')->where('active', true)->count());
    }

    /** A name that the request can't carry: the page has all its values from the start, and its row opens as on the old page. */
    public function test_A7_4_a_page_that_cannot_be_asked_for_opens_with_its_values_and_asks_for_nothing(): void
    {
        $this->pages();
        $r = $this->screen(<<<'JS'
            const S = await start();
            const pk = S.order().find(p => p.endsWith('page dos') && p !== 'page dos');
            await S.toggle(pk);
            out([S.text(pk, 'chatbot.seq_1'), S.line(pk), S.values().length]);
            JS);
        $this->assertSame(['Starts with an invisible character', null, 0], $r);
    }

    /** The old page (a tab that stays open) with today's polls: it has every value, before and after. */
    public function test_A6_4_an_old_tab_works_with_the_new_server(): void
    {
        $this->pages();
        $old = $this->oldPage();
        $this->settings()->set('Page Uno', 'chatbot', 'seq_1', 'changed later', false, Auth::id());
        $poll = $this->getJson(self::PAGE . '/grid?since=2026-10-20+10:09:59')->assertOk()->json();
        $r = $this->screen('const POLL = ' . json_encode($poll) . ";\n" . <<<'JS'
            const S = await start();
            await S.toggle('page uno');
            const first = [S.text('page uno', 'chatbot.seq_1'), S.text('page uno', 'chatbot.prompt_1')];
            await S.advance(5000);
            for (const s of S.open(GRID)) await s.answer(POLL);
            out([first, S.text('page uno', 'chatbot.seq_1'), S.values().length, S.bad()]);
            JS, [], $old);
        $this->assertSame([['Seq 1 text of Page Uno', $this->long . ' of Page Uno'], 'changed later', 0, []], $r);
    }
}

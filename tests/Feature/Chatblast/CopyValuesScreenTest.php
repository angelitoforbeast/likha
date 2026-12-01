<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\AdGroups;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 343 (screen): ang Copy ng mga value ng page o ad group at ang paste nito sa Edit, sa buong script ng page
 * (tests/js/pages-screen.cjs), sa totoong HTML, totoong listahan at totoong sagot ng ad groups. Ang test ang clipboard.
 */
class CopyValuesScreenTest extends PagesScreenTestCase
{
    private const LONG = "Linya 1\nLinya 2\r\n\t\"quote\" 'isa' \\ back \u{1F600} Ñandú \u{2028} <b>hindi HTML</b> {{Item}}";

    /** Ang Page Uno ay Page-based; ang Page Dos ay Ad-based, may dalawang group (G1: kaunting value, G2: isa lang). */
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2025_07_15_232022_create_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_222429_add_headline_and_body_to_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_224216_rename_body_to_body_ad_settings_in_ads_manager_reports_table.php']]);
        $s = app(PageSettings::class);
        $this->postJson('/chatbot/column', ['name' => 'Promo Text'])->assertOk(); // custom column ng site na ito
        foreach (['item_name_in_jnt_dashboard' => 'Glow Serum', 'quantity' => '2', 'main_flow' => self::LONG, 'prompt_1' => str_repeat('Ñ', 14000),
            'picture' => 'https://img.example.test/1.jpg', 'promo_text' => 'Uno promo'] as $k => $v) $s->set('Page Uno', 'chatbot', $k, $v);
        foreach (['item_name_in_jnt_dashboard' => 'Glow Soap', 'quantity' => '9', 'main_flow' => 'Dos hello', 'seq_1' => 'Dos seq', 'promo_text' => 'Dos promo'] as $k => $v) $s->set('Page Dos', 'chatbot', $k, $v);
        $s->set('Page Uno', 'chatbot', 'restricted_until', '2026-12-31 00:00:00', false, null, true);
        $g = app(AdGroups::class);
        $flow = \App\Models\ChatbotFlow::create(['name' => 'Flow A', 'graph' => ['nodes' => [], 'edges' => []]]);
        foreach ([['G1', '111', ['price' => '55', 'main_flow' => 'G1 hello', 'flow_id' => (string) $flow->id, 'ai_provider' => 'openai']], ['G2', '222', ['quantity' => '4']]] as [$name, $ad, $values]) {
            $r = $g->save('Page Dos', null, $name, [$ad], $values, 1);
            $this->assertTrue($r['ok'], $r['error'] ?? '');
        }
    }

    /** Ang $script na may mga tulong sa Copy at paste. GROUPS: ang totoong sagot ng /chatbot/ad-groups ng Page Dos. */
    private function copyScreen(string $script): mixed
    {
        $groups = $this->getJson('/chatbot/ad-groups?page=Page%20Dos')->assertOk()->getContent();

        return $this->screen('const GROUPS = ' . $groups . ";\n" . <<<'JS'
            const MARK = '[[CHATBOT-VALUES-COPY]]';
            const btn = (S, label) => S.qa('button').find(b => b.getAttribute('aria-label') === label) || null;
            const msg = S => S.$('copy-msg').classList.contains('hidden') ? '' : S.$('copy-msg-text').textContent;
            const bad = S => S.$('copy-msg').classList.contains('border-red-300');
            const clip = (S, write) => { const got = []; S.window.navigator.clipboard = {writeText: write || (async t => { got.push(t); })}; return got; };
            const rowOf = p => structuredClone(first.rows.find(r => r.page === p));
            /** The list with these rows (the server's own, or changed copies), and Page Dos opened to its ad groups. */
            async function begin(S, {rows = [rowOf('Page Uno'), rowOf('Page Dos')], groups = GROUPS, data = {}} = {}) {
                await S.settle();
                await S.one('/chatbot/data').answer({...first, ...data, rows});
                await S.advance(50);
                for (const s of S.open('/chatbot/data/extra')) await s.answer({}, 403);
                await S.advance(50);
                if (groups) {
                    S.q('[data-ag-toggle]', S.row('Page Dos')).click();
                    await S.advance(50);
                    await S.one('/chatbot/ad-groups').answer(groups);
                    await S.advance(50);
                }
            }
            const field = (S, key) => S.q('#pe-fields [data-key="' + key + '"] .pe-in');
            const was = (S, key) => S.q('#pe-fields [data-key="' + key + '"] .pe-was').textContent;
            const all = S => Object.fromEntries(S.qa('#pe-fields .pe-field').filter(d => S.q('.pe-in', d)).map(d => [d.attrs['data-key'], S.q('.pe-in', d).value]));
            const notes = S => S.qa('#pe-notes li').map(l => l.textContent);
            const EDIT = {uno: 'Edit Page Uno', dos: 'Edit Page Dos', g1: 'Edit G1 of Page Dos', g2: 'Edit G2 of Page Dos'};
            const COPY = {uno: 'Copy the values of Page Uno', dos: 'Copy the values of Page Dos', g1: 'Copy the values of G1 of Page Dos', g2: 'Copy the values of G2 of Page Dos'};
            async function copy(S, who) { const got = clip(S); btn(S, COPY[who]).click(); await S.settle(); return got[0] ?? null; }
            const read = t => JSON.parse(t.slice(MARK.length));
            const asCopy = (values, v = 1) => MARK + JSON.stringify({v, values});
            async function edit(S, who) { btn(S, EDIT[who]).click(); await S.advance(50); for (const s of S.open('/chatbot/ad-groups')) await s.answer(GROUPS); await S.advance(10); }
            /** Ctrl+V in the Edit paste box. The harness does not type the text by itself, so an event nobody stopped is typed. */
            async function pasteBox(S, text) {
                const e = S.paste(S.$('pe-paste'), text);
                if (!e.defaultPrevented) S.type(S.$('pe-paste'), text);
                await S.advance(1000);
            }
            const asked = S => S.sent.filter(s => /paste-map|column/.test(s.path)).length;
            const posts = S => S.sent.filter(s => s.method === 'POST').map(s => [s.path, s.body]);
            /** What the test page does not have of a form. */
            function forms(S) {
                for (const id of ['col-form', 'page-form']) if (S.$(id)) S.$(id).reset = () => {};
                S.window.FormData = class { constructor(form) { this.form = form; } get(name) { return S.q('[name="' + name + '"]', this.form).value; } };
            }
            /** + Column, which loads the list again. */
            async function addColumn(S) {
                forms(S);
                S.$('add-column').click();
                S.q('#col-form input[name="name"]').value = 'Z';
                S.fire(S.$('col-form'), 'submit'); await S.settle();
                await S.one('/chatbot/column').answer({key: 'z', label: 'Z'});
            }
            /** The answer of a list that the page asked for. */
            async function reload(S, rows) {
                await S.one('/chatbot/data').answer({...first, rows});
                await S.advance(50);
                for (const s of S.open('/chatbot/data/extra')) await s.answer({}, 403);
                await S.advance(50);
            }
            JS . "\n" . $script);
    }

    // S-343.1 at S-343.2: Copy

    public function test_S_343_1_copy_takes_the_saved_values_of_a_page_and_of_a_group_with_no_request_and_confirms(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const before = S.sent.length, out1 = {};
            for (const who of ['uno', 'dos', 'g1', 'g2']) { const text = await copy(S, who); out1[who] = {text, data: read(text), msg: msg(S), bad: bad(S), focus: 1}; }
            out({out1, requests: S.sent.length - before, fields: first.copy_fields, errors: [...S.clock.errors, ...S.rejections].map(String)});
            JS);

        $fields = $got['fields'];
        $this->assertSame([0, []], [$got['requests'], $got['errors']]);
        $own = [
            'uno' => ['price' => '100', 'item_name_in_jnt_dashboard' => 'Glow Serum', 'quantity' => '2', 'main_flow' => self::LONG, 'prompt_1' => str_repeat('Ñ', 14000),
                'picture' => 'https://img.example.test/1.jpg', 'promo_text' => 'Uno promo'],
            'dos' => ['price' => '100', 'item_name_in_jnt_dashboard' => 'Glow Soap', 'quantity' => '9', 'main_flow' => 'Dos hello', 'seq_1' => 'Dos seq', 'promo_text' => 'Dos promo'],
            'g1' => ['price' => '55', 'main_flow' => 'G1 hello'],
            'g2' => ['quantity' => '4'],
        ];
        foreach ($own as $who => $values) {
            ['text' => $text, 'data' => $data, 'msg' => $msg, 'bad' => $bad] = $got['out1'][$who];
            $this->assertSame(1, $data['v']);
            $this->assertSame($fields, array_keys($data['values']), $who . ': every copyable field, and only those, in the order of the list');
            $this->assertSame($values + array_fill_keys($fields, ''), array_merge($values, $data['values']), $who . ': its own values; the rest blank, not the page value');
            foreach ($fields as $f) $this->assertSame($values[$f] ?? '', $data['values'][$f], $who . '.' . $f);
            $this->assertStringStartsWith(ChatbotFields::COPY_MARKER, $text);
            $this->assertDoesNotMatchRegularExpression('/[\r\n\t]/', $text, 'one line, so no program changes a line break');
            $this->assertStringStartsWith('Copied ' . count($fields) . ' fields of ', $msg);
            $this->assertStringContainsString('(' . count($values) . ' with text, ' . (count($fields) - count($values)) . ' blank)', $msg);
            $this->assertFalse($bad);
        }
    }

    public function test_S_343_3_nothing_else_of_the_row_or_group_is_ever_in_a_copy(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            const uno = {...rowOf('Page Uno'), page_id: 'XPAGEIDX', token: 'XTOKENX', from_forbeast: {price: 'XFROMX'}, flow_text: 'XFLOWTEXTX', flow_code: 'XCODEX', gateway: 'forbeast', check: {status: 'x', reasons: ['XCHECKX']}};
            Object.assign(uno.cells, {token: 'XCELLTOKENX', page_id: 'XCELLIDX', flow: 'XFLOWX', shop_details: 'XSHOPX', restricted_until: 'XRESTRICTEDX', ai_provider: 'XAIX', 'chat.key': 'XCHATKEYX', not_a_column: 'XOTHERX'});
            const groups = structuredClone(GROUPS);
            Object.assign(groups.groups.find(g => g.name === 'G1').values, {flow_id: 'XGFLOWX', ai_provider: 'XGAIX', name: 'XGNAMEX', ads: 'XGADSX', token: 'XGTOKENX', mode: 'XGMODEX'});
            await begin(S, {rows: [uno, rowOf('Page Dos')], groups});
            const texts = [await copy(S, 'uno'), await copy(S, 'g1')];
            out({texts, names: [texts[0].includes('Page Uno'), texts[1].includes('G1"')], ads: texts[1].includes('111')});
            JS);
        foreach ($got['texts'] as $text) $this->assertDoesNotMatchRegularExpression('/X[A-Z]+X/', $text);
        $this->assertSame([[false, false], false], [$got['names'], $got['ads']]);
    }

    public function test_S_343_1_unsaved_changes_of_that_row_stop_the_copy_and_others_do_not(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const seen = {};
            const check = async (name, work, who = 'uno', other = 'dos') => {
                const S = start();
                await begin(S);
                await work(S);
                const text = await copy(S, who), say = msg(S);
                seen[name] = [text, say, other ? (await copy(S, other)) !== null : true];
            };
            await check('pasted in the grid', async S => { S.cell('Page Uno', 'price').click(); S.paste(S.cell('Page Uno', 'price'), '7'); await S.advance(20); });
            await check('a cell being saved', async S => { S.q('.cb-edit', S.cell('Page Uno', 'picture')).click(); S.type(S.q('input', S.cell('Page Uno', 'picture')), 'https://a.example.test/2.jpg'); await S.advance(900); });
            await check('an open link editor', async S => { S.q('.cb-edit', S.cell('Page Uno', 'picture')).click(); S.type(S.q('input', S.cell('Page Uno', 'picture')), 'https://a.example.test/2.jpg'); });
            await check('an open long text', async S => { S.q('.cb-edit', S.cell('Page Uno', 'main_flow')).click(); S.type(S.$('long-text'), 'new'); });
            await check('the open Edit of the page', async S => { await edit(S, 'uno'); S.type(field(S, 'price'), '8'); });
            await check('the open Edit of the group', async S => { await edit(S, 'g1'); S.type(field(S, 'price'), '8'); }, 'g1', 'g2');
            await check('the open value of the group', async S => { btn(S, 'Edit PRICE of G1').click(); S.type(S.q('[role="dialog"][aria-label="G1 · PRICE"] textarea'), '8'); }, 'g1', 'g2');
            // Opened but not changed is not "unsaved".
            const T = start();
            await begin(T);
            await edit(T, 'uno');
            out({seen, opened: (await copy(T, 'uno')) !== null});
            JS);
        foreach ($got['seen'] as $name => [$text, $say, $other]) {
            $this->assertNull($text, $name);
            $this->assertMatchesRegularExpression('/^Nothing was copied: ("G1" of Page Dos|Page Uno) has unsaved changes\. Save or cancel them first\.$/', $say, $name);
            $this->assertTrue($other, $name . ': another row is not affected');
        }
        $this->assertTrue($got['opened']);
    }

    public function test_S_343_1_a_blocked_or_missing_clipboard_is_said_and_only_the_last_copy_speaks(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            clip(S, () => Promise.reject(new Error('NotAllowedError')));
            btn(S, COPY.uno).click(); await S.settle();
            const blocked = [msg(S), bad(S)];
            S.window.navigator.clipboard = undefined;
            btn(S, COPY.uno).click(); await S.settle();
            const missing = [msg(S), bad(S)];
            // A slow first Copy that fails after a second one that worked.
            let fail; clip(S, () => new Promise((ok, no) => { fail = no; }));
            btn(S, COPY.uno).click();
            clip(S);
            btn(S, COPY.dos).click(); await S.settle();
            fail(new Error('late')); await S.settle();
            const last = msg(S);
            S.row('Page Uno').click();
            out({blocked, missing, last, gone: msg(S), rejections: S.rejections});
            JS);
        $say = 'Nothing was copied: the browser blocked the clipboard. Allow clipboard access for this site, then press Copy again.';
        $this->assertSame([[$say, true], [$say, true]], [$got['blocked'], $got['missing']]);
        $this->assertStringContainsString('fields of Page Dos (', $got['last']);
        $this->assertSame(['', []], [$got['gone'], $got['rejections']], 'the next click hides it');
    }

    // S-343.4 at S-343.5: ang paste sa apat na direksiyon

    /** @return array<string, array{0: string, 1: string}> */
    public static function directions(): array
    {
        return ['page to page' => ['uno', 'dos'], 'page to group' => ['uno', 'g1'], 'group to page' => ['g1', 'uno'], 'group to group' => ['g1', 'g2'], 'sparse group to page' => ['g2', 'dos'], 'group to its own page' => ['g1', 'dos']];
    }

    #[DataProvider('directions')]
    public function test_S_343_4_each_value_goes_to_the_same_field_blanks_clear_and_nothing_is_asked_or_saved_before_save(string $from, string $to): void
    {
        $got = $this->copyScreen(strtr(<<<'JS'
            const S = start();
            await begin(S);
            const text = await copy(S, 'FROM');
            await edit(S, 'TO');
            const before = all(S), sent = S.sent.length;
            const boxes = {};
            for (const on of [false, true]) {
                if (S.$('pe-blanks').checked !== on) S.$('pe-blanks').click();
                await pasteBox(S, text);
                boxes[on] = all(S);
            }
            // The other controls of the box do nothing to a copy.
            S.$('pe-start').value = 'quantity'; S.fire(S.$('pe-start'), 'change'); await S.advance(1000);
            const after = all(S), shown = Object.fromEntries(Object.keys(after).map(k => [k, was(S, k)]));
            const said = [notes(S), S.$('pe-copy-count').textContent, S.$('pe-save').textContent, S.$('pe-map').classList.contains('hidden')];
            const quiet = S.sent.length - sent;
            S.$('pe-save').click(); await S.settle();
            out({values: read(text).values, before, boxes, after, shown, said, quiet, asked: asked(S), post: posts(S)});
            JS, ['FROM' => $from, 'TO' => $to]));

        $want = $got['before'];
        foreach ($got['values'] as $k => $v) $want[$k] = $v;
        foreach ([$got['boxes']['false'], $got['boxes']['true'], $got['after']] as $now) {
            foreach ($want as $k => $v) $this->assertSame($v, $now[$k], $k);
        }
        $changed = array_filter($want, fn ($v, $k) => trim($v) !== trim($got['before'][$k]), ARRAY_FILTER_USE_BOTH);
        $cleared = count(array_filter($changed, fn ($v) => $v === ''));
        $this->assertNotEmpty($changed);
        foreach ($want as $k => $v) {
            $this->assertSame(isset($changed[$k]) ? 'Was: ' . ($got['before'][$k] === '' ? '(empty)' : $got['before'][$k]) : '', $got['shown'][$k], $k);
        }
        $n = count($changed);
        $this->assertSame('Save will change ' . $n . ' field' . ($n === 1 ? '' : 's') . ', and ' . $cleared . ' of them will be cleared.', $got['said'][1]);
        $this->assertSame(['Save ' . $n . ' change' . ($n === 1 ? '' : 's'), true], [$got['said'][2], $got['said'][3]]);
        $this->assertSame([0, 0], [$got['quiet'], $got['asked']], 'nothing was asked or saved before Save, no AI and no column');

        $this->assertCount(1, $got['post']);
        [$path, $body] = $got['post'][0];
        $trimmed = array_map('trim', $changed);
        if (in_array($to, ['g1', 'g2'], true)) {
            $this->assertSame('/chatbot/ad-groups/value', $path);
            $this->assertEquals($trimmed, $body['values']);
        } else {
            $this->assertSame('/chatbot/cells', $path);
            $this->assertEquals($trimmed, array_column($body['changes'], 'value', 'key'));
            $this->assertTrue($body['blanks_empty']);
            $this->assertSame([$to === 'uno' ? 'Page Uno' : 'Page Dos'], array_values(array_unique(array_column($body['changes'], 'page_name'))));
        }
        // The real server takes it, and the target keeps everything that is not content.
        $keep = fn () => \App\Models\PageSetting::where('active', true)->orderBy('id')->get()->reject(fn ($s) => in_array(preg_replace('/^g\d+\./', '', $s->key), array_keys($got['values']), true))
            ->mapWithKeys(fn ($s) => [$s->page_name . '|' . $s->fullKey() => $s->plainValue()])->all();
        $kept = $keep();
        $this->postJson($path, $body)->assertOk();
        $this->assertSame($kept, $keep());
    }

    public function test_S_343_5_cancel_close_or_an_emptied_box_leaves_everything_and_a_new_paste_replaces_the_old_one(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const uno = await copy(S, 'uno'), g1 = await copy(S, 'g1');
            await edit(S, 'dos');
            const before = all(S);
            S.type(field(S, 'seq_2'), 'typed first');
            await pasteBox(S, uno);
            const first1 = [field(S, 'quantity').value, field(S, 'seq_2').value];
            await pasteBox(S, g1);
            const second = [field(S, 'quantity').value, field(S, 'price').value, S.$('pe-paste').value === g1];
            await pasteBox(S, '');
            const empty = [all(S).quantity === before.quantity, field(S, 'seq_2').value, S.$('pe-copy-count').textContent];
            await pasteBox(S, uno);
            S.$('pe-cancel').click(); await S.settle();
            await edit(S, 'dos');
            out({first1, second, empty, reopened: JSON.stringify(all(S)) === JSON.stringify(before), count: S.$('pe-copy-count').textContent, posts: posts(S).length});
            JS);
        $this->assertSame([['2', ''], ['', '55', true]], [$got['first1'], $got['second']]);
        $this->assertSame([true, 'typed first', ''], $got['empty']);
        $this->assertSame([true, '', 0], [$got['reopened'], $got['count'], $got['posts']]);
    }

    public function test_S_343_4_fields_the_target_does_not_have_are_skipped_and_listed_and_no_column_is_made(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            await edit(S, 'uno');
            const keys = S.qa('#pe-fields .pe-field').length;
            const text = asCopy({price: '7', only_on_the_other_site: 'x', __proto__x: 'y', constructor: 'z', restricted_until: 'never', flow_id: '9', token: 'secret-made-up'});
            await pasteBox(S, text);
            const a = [notes(S), field(S, 'price').value, S.$('pe-save').textContent, S.qa('#pe-fields .pe-field').length === keys];
            const proto = S.window.ChatbotPaste.readCopy(MARK + '{"v":1,"values":{"__proto__":"bad","price":"1"}}');
            await pasteBox(S, asCopy({only_on_the_other_site: 'x'}));
            out({a, none: [notes(S), field(S, 'price').value], own: Object.keys(proto.values), polluted: [({}).bad === undefined, Object.getPrototypeOf(proto.values) === null], asked: asked(S), posts: posts(S).length});
            JS);
        [$notes, $price, $save, $same] = $got['a'];
        $this->assertContains('Skipped, not in this window: only_on_the_other_site, __proto__x, constructor, Restricted Until, flow_id, token.', $notes);
        $this->assertSame(['7', 'Save 1 change', true], [$price, $save, $same]);
        $this->assertStringStartsWith('Not in the copy, left as they are: QUANTITY, ITEM NAME IN JNT DASHBOARD, ', collect($notes)->first(fn ($n) => str_starts_with($n, 'Not in the copy')));
        $this->assertSame([['Nothing was pasted. None of its fields are in this window. Skipped: only_on_the_other_site.'], '7'], $got['none'], 'the earlier paste stays');
        $this->assertSame([['__proto__', 'price'], [true, true]], [$got['own'], $got['polluted']]);
        $this->assertSame([0, 0], [$got['asked'], $got['posts']]);
    }

    public function test_S_343_4_a_custom_field_of_only_one_site_is_copied_there_and_skipped_on_the_other(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const text = await copy(S, 'uno');
            // The other site: the same page, without this site's custom column and with its own.
            const T = start();
            const columns = first.columns.filter(c => c.key !== 'promo_text').concat([{key: 'bundle_note', label: 'Bundle Note', kind: 'text'}]);
            const fields = first.copy_fields.filter(k => k !== 'promo_text').concat(['bundle_note']);
            const dos = rowOf('Page Dos'); delete dos.cells.promo_text; dos.cells.bundle_note = 'stays';
            await begin(T, {rows: [rowOf('Page Uno'), dos], groups: null, data: {columns, copy_fields: fields}});
            await edit(T, 'dos');
            await pasteBox(T, text);
            out({copied: read(text).values.promo_text, notes: notes(T), stays: field(T, 'bundle_note').value, quantity: field(T, 'quantity').value, asked: asked(T)});
            JS);
        $this->assertSame(['Uno promo', 'stays', '2', 0], [$got['copied'], $got['stays'], $got['quantity'], $got['asked']]);
        $this->assertContains('Skipped, not in this window: promo_text.', $got['notes']);
        $this->assertContains('Not in the copy, left as they are: Bundle Note.', $got['notes']);
    }

    // S-343.6

    public function test_S_343_6_another_item_is_flagged_and_a_value_that_is_not_a_link_is_not_saved(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            await edit(S, 'uno');
            const item = async v => { await pasteBox(S, asCopy({item_name_in_jnt_dashboard: v, price: '7'})); return S.$('pe-copy-item').textContent; };
            const items = [await item('Glow Serum Bundle'), await item('Rice Cooker <b>'), await item('')];
            await pasteBox(S, asCopy({picture: 'not a link', price: '8'}));
            const link = [was(S, 'picture'), S.$('pe-copy-count').textContent, S.$('pe-copy-item').textContent];
            S.$('pe-save').click(); await S.settle();
            const saved = posts(S).map(p => p[1].changes);
            // A group with no item of its own is compared with the item of its page.
            const T = start();
            await begin(T);
            await edit(T, 'g1');
            await pasteBox(T, asCopy({item_name_in_jnt_dashboard: 'Rice Cooker'}));
            out({items, link, saved, group: T.$('pe-copy-item').textContent, html: S.qa('#pe-copy-item b').length});
            JS);
        $this->assertSame(['', "The pasted texts mention Rice Cooker <b>; this page's item is Glow Serum. Check you copied the right row.", ''], $got['items']);
        $this->assertSame(['Not a link (http:// or https://): will not be saved.', 'Save will change 1 field, and 0 of them will be cleared. 1 field cannot be saved: see the red notes.', ''], $got['link']);
        $this->assertSame([[['page_name' => 'Page Uno', 'key' => 'price', 'value' => '8']]], $got['saved']);
        $this->assertSame(["The pasted texts mention Rice Cooker; this page's item is Glow Soap. Check you copied the right row.", 0], [$got['group'], $got['html']]);
    }

    // S-343.7

    public function test_S_343_7_a_broken_copy_changes_nothing_and_is_never_sent_or_mapped(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const good = await copy(S, 'uno');
            await edit(S, 'dos');
            const before = JSON.stringify(all(S));
            const v = (o) => MARK + JSON.stringify(o);
            const texts = {
                'cut in the middle': good.slice(0, 500), 'cut at the end': good.slice(0, -1), 'marker only': MARK, 'text after it': good + ' x', 'two copies': good + good,
                'on two lines': good + '\n' + good, 'a header line after it': MARK + '\nPRICE\tQUANTITY\n1\t2', 'not JSON': MARK + 'price=1', 'an array': MARK + '[1]', 'null': MARK + 'null',
                'no version': v({values: {price: '1'}}), 'text version': v({v: '1', values: {price: '1'}}), 'no values': v({v: 1}), 'empty values': v({v: 1, values: {}}), 'values list': v({v: 1, values: ['1']}),
                'an extra part': v({v: 1, values: {price: '1'}, page: 'x'}), 'a number value': v({v: 1, values: {price: 1}}), 'a null value': v({v: 1, values: {price: null}}), 'an object value': v({v: 1, values: {price: {a: 1}}}),
                'a bad key': v({v: 1, values: {'<img src=x>': '1', price: '1'}}), 'a key with a dot': v({v: 1, values: {'problem_ack.x': '1'}}), 'the same key twice': MARK + '{"v":1,"values":{"price":"1","price":"2"}}',
                'proto as the values': MARK + '{"v":1,"__proto__":{"values":{"price":"1"}}}', 'other text before it': 'Hello ' + good, 'in a later cell': 'Hello\t' + good, 'in a later row': 'PRICE\n' + good,
                'in quotes': '1\t"' + MARK + '"', 'newer version': v({v: 2, values: {price: '1'}}), 'too large': MARK + JSON.stringify({v: 1, values: {price: 'x'.repeat(5000001)}}),
            };
            const seen = {};
            for (const [name, text] of Object.entries(texts)) {
                // Typed or dropped in without a paste event, and pasted.
                S.type(S.$('pe-paste'), text); await S.advance(1000);
                const typed = [notes(S), JSON.stringify(all(S)) === before];
                S.type(S.$('pe-paste'), ''); await S.advance(1000);
                await pasteBox(S, text);
                S.$('pe-blanks').click(); S.fire(S.$('pe-start'), 'change'); await S.advance(1000);
                seen[name] = [typed[0], typed[1] && JSON.stringify(all(S)) === before, S.$('pe-save').disabled, S.$('pe-map').classList.contains('hidden'), JSON.stringify(notes(S)) === JSON.stringify(typed[0])];
                S.type(S.$('pe-paste'), ''); await S.advance(1000);
            }
            out({seen, asked: asked(S), posts: posts(S).length, html: S.qa('#pe-notes img').length});
            JS);
        $mixed = 'Nothing was pasted. There is a copy of page or ad group values mixed with other text. Empty the box, then paste only the copy.';
        $say = ['other text before it' => $mixed, 'in a later cell' => $mixed, 'in a later row' => $mixed, 'in quotes' => $mixed, 'too large' => 'Nothing was pasted. This copy is too large.',
            'newer version' => 'Nothing was pasted. This copy was made by a different version of this page. Reload both pages, press Copy again, then paste.'];
        $say['text version'] = $say['newer version'];
        foreach ($got['seen'] as $name => $seen) {
            $want = $say[$name] ?? 'Nothing was pasted. This copy is broken or cut off. Press Copy again, then paste all of it.';
            $this->assertSame([[$want], true, true, true, true], $seen, $name);
        }
        $this->assertSame([0, 0, 0], [$got['asked'], $got['posts'], $got['html']]);
    }

    public function test_S_343_4_a_copy_replaces_what_is_in_the_box_and_ends_an_ai_mapping_that_is_still_running(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const good = await copy(S, 'uno');
            await edit(S, 'dos');
            // Waiting to ask, and already asked.
            S.type(S.$('pe-paste'), '1\t2'); await S.advance(100);
            S.paste(S.$('pe-paste'), good); await S.advance(1000);
            const waiting = asked(S);
            S.type(S.$('pe-paste'), '5\t6'); await S.advance(500);
            const ai = S.one('/chatbot/paste-map');
            S.paste(S.$('pe-paste'), good); await S.advance(10);
            const now = JSON.stringify(all(S));
            await ai.answer({mapping: [{cell: 0, key: 'price', confidence: 'high'}, {cell: 1, key: 'quantity', confidence: 'high'}], missing: []});
            await S.advance(40000);
            const drop = S.fire(S.$('pe-paste'), 'drop', {dataTransfer: {getData: () => good}});
            out({waiting, asked: asked(S), box: S.$('pe-paste').value === good, map: S.$('pe-map').classList.contains('hidden'), same: JSON.stringify(all(S)) === now, quantity: field(S, 'quantity').value, drop: drop.defaultPrevented, errors: [...S.rejections, ...S.clock.errors.map(String)]});
            JS);
        $this->assertSame(['waiting' => 0, 'asked' => 1, 'box' => true, 'map' => true, 'same' => true, 'quantity' => '2', 'drop' => true, 'errors' => []], $got);
    }

    // S-343.8

    public function test_S_343_8_a_copy_cannot_get_into_any_other_place_of_the_page(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const good = await copy(S, 'uno'), seen = {};
            const place = (name, target, type = 'paste') => {
                if (!target) { seen[name] = 'not found'; return; }
                S.$('copy-msg-close').click();
                const was = target.value;
                const e = type === 'beforeinput' ? S.fire(target, type, {data: '  ' + good}) : S.fire(target, type, type === 'drop' ? {dataTransfer: {getData: () => '\n' + good}} : {clipboardData: {getData: () => good}});
                seen[name] = [e.defaultPrevented, msg(S), target.value === was];
            };
            S.cell('Page Uno', 'price').click();
            for (const type of ['paste', 'drop', 'beforeinput']) place('grid ' + type, S.cell('Page Uno', 'price'), type);
            seen.cells = [S.pending().length, S.$('bar').classList.contains('hidden')];
            place('search', S.$('f-q'));
            S.q('.cb-edit', S.cell('Page Uno', 'picture')).click();
            place('link editor', S.q('input', S.cell('Page Uno', 'picture')));
            S.key(S.q('input', S.cell('Page Uno', 'picture')), 'Escape'); await S.settle();
            S.q('.cb-edit', S.cell('Page Uno', 'main_flow')).click();
            for (const type of ['paste', 'drop', 'beforeinput']) place('long text ' + type, S.$('long-text'), type);
            S.$('long-close').click(); await S.settle();
            btn(S, 'Edit PRICE of G1').click();
            place('group value', S.q('[role="dialog"][aria-label="G1 · PRICE"] textarea'));
            S.button('Cancel', S.q('[role="dialog"][aria-label="G1 · PRICE"]')).click();
            btn(S, 'Edit PICTURE of G1').click();
            place('group link', S.q('[role="dialog"][aria-label="G1 · PICTURE"] input'));
            S.button('Cancel', S.q('[role="dialog"][aria-label="G1 · PICTURE"]')).click();
            await edit(S, 'dos');
            for (const key of ['price', 'picture', 'promo_text']) place('Edit field ' + key, field(S, key));
            S.button('+ Add ad group').click(); await S.advance(10);
            place('new group name', S.qa('input').find(i => i.getAttribute('aria-label') === 'New group name'));
            place('IDs of a new group', S.qa('textarea').find(i => i.getAttribute('aria-label') === 'IDs of the new group'));
            place('IDs of a group', S.qa('textarea').find(i => i.getAttribute('aria-label') === 'IDs to add to G1'));
            place('search of ads', S.q('input[data-ag-search="Page Dos"]'));
            S.$('pe-cancel').click(); await S.settle();
            await edit(S, 'g1');
            place('Edit field of a group', field(S, 'price'));
            S.$('pe-cancel').click(); await S.settle();
            forms(S);
            S.$('add-column').click();
            place('new column', S.q('#col-form input[name="name"]'));
            for (const name of ['page_name', 'page_id', 'token']) place('new page ' + name, S.q('#page-form input[name="' + name + '"]'));
            out({seen, asked: asked(S), posts: posts(S).length});
            JS);
        $cells = $got['seen']['cells'];
        unset($got['seen']['cells']);
        $this->assertSame([0, true], $cells, 'no cell was filled');
        $this->assertGreaterThan(20, count($got['seen']));
        foreach ($got['seen'] as $name => $seen) $this->assertSame([true, ChatbotFields::COPY_ERROR, true], $seen, $name);
        $this->assertSame([0, 0], [$got['asked'], $got['posts']]);
    }

    public function test_S_343_8_a_copy_that_got_into_an_editor_another_way_is_not_sent(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const good = await copy(S, 'uno'), text = '\n ' + good;
            // Typed in by a tool that sends no paste, drop or beforeinput event.
            S.q('.cb-edit', S.cell('Page Uno', 'picture')).click();
            S.type(S.q('input', S.cell('Page Uno', 'picture')), text); await S.advance(1000);
            const link = msg(S);
            S.key(S.q('input', S.cell('Page Uno', 'picture')) || S.document.body, 'Enter'); await S.advance(1000);
            S.q('.cb-edit', S.cell('Page Uno', 'main_flow')).click();
            S.type(S.$('long-text'), text); await S.advance(1000);
            const long = [msg(S), S.$('long-mark').textContent];
            S.$('long-close').click(); await S.settle();
            btn(S, 'Edit PRICE of G1').click();
            const box = S.q('[role="dialog"][aria-label="G1 · PRICE"]');
            S.type(S.q('textarea', box), text);
            S.button('Save', box).click(); await S.settle();
            const group = box.textContent.includes(S.window.ChatbotPaste.COPY_ONLY);
            S.button('Cancel', box).click();
            await edit(S, 'dos');
            S.type(field(S, 'price'), text); S.type(field(S, 'quantity'), '10');
            const inEdit = [was(S, 'price'), S.$('pe-save').textContent];
            const quiet = posts(S).length;
            S.$('pe-save').click(); await S.settle();
            const saved = posts(S).at(-1)[1].changes;
            // A block of cells with a copy in one of them fills nothing.
            const T = start();
            await begin(T);
            T.cell('Page Uno', 'price').click();
            T.paste(T.cell('Page Uno', 'price'), '1\t2\n3\t ' + MARK + 'x'); await T.advance(10);
            const block = [T.pending().length, msg(T)];
            // Text that only mentions it later is ordinary text.
            T.paste(T.cell('Page Uno', 'price'), 'see ' + MARK + ' later'); await T.advance(10);
            out({link, long, group, inEdit, quiet, saved, block, ordinary: T.pending(), message: S.window.ChatbotPaste.COPY_ONLY});
            JS);
        $error = ChatbotFields::COPY_ERROR;
        $this->assertSame($error, $got['message'], 'the page and the server say the same');
        $this->assertSame([$error, [$error, 'Not saved'], true], [$got['link'], $got['long'], $got['group']]);
        $this->assertSame([[$error, 'Save 1 change'], 0], [$got['inEdit'], $got['quiet']]);
        $this->assertSame([['page_name' => 'Page Dos', 'key' => 'quantity', 'value' => '10']], $got['saved']);
        $this->assertSame([[0, $error], ['Page Uno.price']], [$got['block'], $got['ordinary']]);
    }

    public function test_S_343_8_the_page_and_the_server_agree_on_what_is_a_copy(): void
    {
        $mark = ChatbotFields::COPY_MARKER;
        $texts = [$mark, $mark . '{}', ' ' . $mark, "\n\t\r " . $mark, "\u{00A0}\u{3000}\u{2028}\u{1680}" . $mark, "\u{FEFF}\u{200B}\u{200F}\u{2060}\u{00AD}\u{180E}\u{0085}\0" . $mark, 'x' . $mark, '"' . $mark, strtolower($mark),
            substr($mark, 1), "\u{1F600}" . $mark, '', ' ', $mark . $mark, 'a ' . $mark . ' b'];
        $got = $this->screen('const S = start(); out({mark: S.window.ChatbotPaste.COPY_MARK, list: S.window.ChatbotPaste.INVISIBLE, is: ' . json_encode($texts) . '.map(t => S.window.ChatbotPaste.isCopy(t))});');
        $this->assertSame($mark, $got['mark']);
        $this->assertSame(array_map(ChatbotFields::isCopy(...), $texts), $got['is']);
        $this->assertSame(7, count(array_filter($got['is'])));
        $this->assertSame(ChatbotFields::INVISIBLE, $got['list'], 'the same fixed list');
    }

    public function test_S_343_8_the_page_and_the_server_agree_for_every_code_point_in_front_and_in_between(): void
    {
        $mark = ChatbotFields::COPY_MARKER;
        $chr = fn (int $cp) => $cp >= 0xD800 && $cp <= 0xDFFF ? chr(0xE0 | $cp >> 12) . chr(0x80 | $cp >> 6 & 63) . chr(0x80 | $cp & 63) : mb_chr($cp, 'UTF-8'); // half a pair: invalid bytes
        $server = ['front' => [], 'between' => []];
        $visible = $hidden = 0;
        for ($cp = 0; $cp <= 0x10FFFF; $cp++) {
            $c = $chr($cp);
            [$front, $between] = [ChatbotFields::isCopy($c . $mark), ChatbotFields::isCopy('x' . $mark . $c . '{')];
            if ($front) $server['front'][] = $cp;
            if ($between) $server['between'][] = $cp;
            // Against PHP's own (older) Unicode: what it knows as unseen is on the list, and what it knows as a letter, number, sign or symbol is not.
            $blank = in_array($cp, [0x115F, 0x1160, 0x3164, 0xFFA0], true);
            if ($blank || preg_match('/^[\s\p{Z}\p{Cc}\p{Cf}\p{M}]$/Du', $c) === 1) { $hidden++; if (!$front || !$between) $this->fail(sprintf('U+%04X is not on the list', $cp)); }
            elseif ($cp !== 0x7B && preg_match('/^[\p{L}\p{N}\p{P}\p{S}]$/Du', $c) === 1) { $visible++; if ($front || $between) $this->fail(sprintf('U+%04X can be seen', $cp)); }
        }
        $this->assertSame([...array_filter($server['between'], fn ($cp) => $cp !== 0x7B)], [...$server['front']], 'the same characters in both places ("{" itself ends the second one)');
        $this->assertGreaterThan(2000, $hidden);
        $this->assertGreaterThan(100000, $visible);

        $got = $this->screen(<<<'JS'
            const S = start(), P = S.window.ChatbotPaste, front = [], between = [], wrong = [];
            const latest = /^[\s\p{Z}\p{Cc}\p{Cf}\p{M}\u115F\u1160\u3164\uFFA0]$/u;
            for (let cp = 0; cp <= 0x10FFFF; cp++) {
                const c = String.fromCodePoint(cp), half = cp >= 0xD800 && cp <= 0xDFFF;
                if (P.isCopy(c + P.COPY_MARK)) front.push(cp);
                if (P.isCopy('x' + P.COPY_MARK + c + '{')) between.push(cp);
                if (!half && latest.test(c) !== P.isCopy(c + P.COPY_MARK)) wrong.push(cp);
            }
            out({front, between, wrong: process.versions.unicode === '17.0' ? wrong : []});
            JS);
        $this->assertSame([$server, []], [['front' => $got['front'], 'between' => $got['between']], $got['wrong']]);
        $this->assertGreaterThan(4000, count($got['front']));
    }

    public function test_S_343_8_the_page_and_the_server_agree_on_a_shared_list_of_mixed_texts_and_long_ones_are_fast(): void
    {
        mt_srand(3433);
        $mark = ChatbotFields::COPY_MARKER;
        $bits = [$mark, $mark, '{', '{', ' ', "\n", "\t", "\u{202A}", "\u{2066}", "\u{FE0F}", "\u{E0041}", "\u{1}", "\u{0301}", "\u{115F}", "\u{1160}", "\u{3164}", "\u{FFA0}", "\u{2800}", 'a', 'Ñ', "\u{1F600}", '[[', ']]', '"'];
        $texts = [...array_column(CopyValuesServerTest::copies(), 0), ...array_column(CopyValuesServerTest::ordinary(), 0)];
        for ($i = 0; $i < 4000; $i++) {
            $v = '';
            for ($n = mt_rand(1, 8); $n > 0; $n--) $v .= $bits[mt_rand(0, count($bits) - 1)];
            $texts[] = $v;
        }
        $got = $this->screen('const S = start(), P = S.window.ChatbotPaste; const is = ' . json_encode($texts) . '.map(t => P.isCopy(t));' . <<<'JS'
            const n = 1000000, M = P.COPY_MARK, slow = [], right = [];
            for (const [text, want] of [['\u200B'.repeat(n) + M, true], ['\u0301'.repeat(n) + 'x' + M, false], ['x' + M + '\u202A'.repeat(n) + '{', true], ['x' + M + '\u202A'.repeat(n) + 'y{', false],
                ['x' + M.repeat(100000) + 'y{', false], ['x' + (M + '\u200B\uFE0F ').repeat(60000), false], ['x' + (M + '\u200By{').repeat(60000), false], ['x' + (M + 'y'.repeat(500)).repeat(4000) + '{', false]]) {
                const t0 = Date.now();
                right.push(P.isCopy(text) === want && P.hasCopy(text) === want);
                slow.push(Date.now() - t0);
            }
            out({is, right, slowest: Math.max(...slow)});
            JS);
        $this->assertSame(array_map(ChatbotFields::isCopy(...), $texts), $got['is']);
        $this->assertGreaterThan(500, count(array_filter($got['is'])));
        $this->assertGreaterThan(500, count($got['is']) - count(array_filter($got['is'])));
        $this->assertSame(array_fill(0, 8, true), $got['right']);
        $this->assertLessThan(3000, $got['slowest']);
    }

    /** @return array<string, array{0: string}> */
    public static function hiddenCopies(): array
    {
        $mark = ChatbotFields::COPY_MARKER;

        return ['U+202A in front' => ["\u{202A}" . $mark], 'U+2066 in front' => ["\u{2066}" . $mark . '{"v":1}'], 'U+FE0F in front' => ["\u{FE0F}" . $mark], 'U+E0041 in front' => ["\u{E0041}" . $mark], 'U+0001 in front' => ["\u{1}" . $mark],
            'in the middle' => ['Hello ' . $mark . '{"v":1}'], 'invisible before the bracket' => ['Hello ' . $mark . " \u{202A}\u{FE0F}{"]];
    }

    #[DataProvider('hiddenCopies')]
    public function test_S_343_8_a_hidden_copy_is_stopped_everywhere_on_the_page(string $text): void
    {
        $got = $this->copyScreen('const TEXT = ' . json_encode($text) . ";\n" . <<<'JS'
            const S = start();
            await begin(S);
            const seen = {};
            // The paste box: no AI and no mapping by position, typed or pasted.
            await edit(S, 'uno');
            const before = JSON.stringify(all(S));
            S.type(S.$('pe-paste'), TEXT); await S.advance(1000);
            S.$('pe-start').value = 'quantity'; S.fire(S.$('pe-start'), 'change'); S.$('pe-blanks').click(); await S.advance(1000);
            seen.box = [asked(S), JSON.stringify(all(S)) === before, notes(S)[0].startsWith('Nothing was pasted. ')];
            S.type(S.$('pe-paste'), '1\t' + TEXT); await S.advance(1000);
            seen.cell = [asked(S), JSON.stringify(all(S)) === before];
            S.type(S.$('pe-paste'), ''); await S.advance(1000);
            // An Edit field, where it got in without a paste event.
            S.type(field(S, 'price'), TEXT);
            seen.field = [was(S, 'price'), S.$('pe-save').disabled];
            S.type(field(S, 'price'), '100');
            S.$('pe-cancel').click(); await S.settle();
            // Paste events, the grid, the two cell editors (which save by themselves) and a group value.
            S.cell('Page Uno', 'price').click();
            seen.grid = [S.paste(S.cell('Page Uno', 'price'), TEXT).defaultPrevented, msg(S)];
            S.paste(S.cell('Page Uno', 'price'), '1\t' + TEXT); await S.advance(10);
            seen.block = S.pending().length;
            S.q('.cb-edit', S.cell('Page Uno', 'picture')).click();
            S.type(S.q('input', S.cell('Page Uno', 'picture')), TEXT); await S.advance(1000);
            S.q('.cb-edit', S.cell('Page Uno', 'main_flow')).click();
            S.type(S.$('long-text'), TEXT); await S.advance(1000);
            seen.long = S.$('long-mark').textContent;
            S.$('long-close').click(); await S.settle();
            btn(S, 'Edit PRICE of G1').click();
            const box = S.q('[role="dialog"][aria-label="G1 · PRICE"]');
            S.type(S.q('textarea', box), TEXT);
            S.button('Save', box).click(); await S.settle();
            seen.group = box.textContent.includes(S.window.ChatbotPaste.COPY_ONLY);
            out({seen, posts: posts(S)});
            JS);
        $error = ChatbotFields::COPY_ERROR;
        $this->assertSame(['box' => [0, true, true], 'cell' => [0, true], 'field' => [$error, true], 'grid' => [true, $error], 'block' => 0, 'long' => 'Not saved', 'group' => true], $got['seen']);
        $this->assertSame([], $got['posts']);
    }

    // Amendment 1 item 1, at amendment 2: secret at luma

    public function test_S_343_3_a_secret_is_left_out_and_named_on_its_own_page_and_for_the_groups_of_its_page(): void
    {
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'prompt_1', 'made-up-uno', true);
        app(PageSettings::class)->set('Page Dos', 'chatbot', 'main_flow', 'made-up-dos', true);
        app(PageSettings::class)->set('Page Dos', 'chatbot', 'promo_text', 'made-up-dos', true);
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const seen = {};
            for (const who of ['uno', 'dos', 'g1', 'g2']) { const t = await copy(S, who); seen[who] = [Object.keys(read(t).values), msg(S), t.includes('made-up') || t.includes('G1 hello')]; }
            out({seen, fields: first.copy_fields});
            JS);
        foreach (['uno' => ['prompt_1'], 'dos' => ['main_flow', 'promo_text'], 'g1' => ['main_flow', 'promo_text'], 'g2' => ['main_flow', 'promo_text']] as $who => $secret) {
            [$keys, $msg, $leaked] = $got['seen'][$who];
            $this->assertSame(array_values(array_diff($got['fields'], $secret)), $keys, $who . ': left out, not blank');
            $this->assertStringEndsWith(' Not copied because they are secret: ' . ($secret === ['prompt_1'] ? 'Prompt 1' : 'Main Flow, Promo Text') . '.', $msg);
            $this->assertFalse($leaked, $who);
        }
    }

    public function test_S_343_3_every_secret_field_is_named_however_many_and_unknown_names_have_a_limit(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            const uno = rowOf('Page Uno'); uno.secret = first.copy_fields.slice(5, 45);
            await begin(S, {rows: [uno, rowOf('Page Dos')], groups: null});
            await copy(S, 'uno');
            const said = msg(S);
            await edit(S, 'uno');
            await pasteBox(S, asCopy(Object.fromEntries([['price', '7'], ...Array.from({length: 250}, (_, i) => ['unknown_' + i, 'x'])])));
            out({said, labels: uno.secret.map(k => first.columns.find(c => c.key === k).label), skipped: notes(S).find(n => n.startsWith('Skipped'))});
            JS);
        $this->assertCount(40, $got['labels']);
        $this->assertStringEndsWith(' Not copied because they are secret: ' . implode(', ', $got['labels']) . '.', $got['said']);
        $this->assertStringEndsWith('unknown_199 and 50 more.', $got['skipped']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function targets(): array
    {
        return ['page' => ['uno', 'Page Uno'], 'group' => ['g1', 'Page Dos']];
    }

    /** Mga tulong sa mga test ng nilaktawan: WHO ang target, PAGE ang page nito. */
    private const SKIP = <<<'JS'
        // On older code there is no such line: nothing is named.
        const skip = S => S.$('pe-copy-skip')?.textContent ?? '', count = S => S.$('pe-copy-count').textContent;
        const lockRow = (row, keys) => { row.secret = [...keys].sort(); return row; };
        const sent = S => S.sent.filter(s => s.method === 'POST' && /cells$|ad-groups\/value$/.test(s.path)).map(s => s.body.values || Object.fromEntries(s.body.changes.map(c => [c.key, c.value])));
        const rowsWith = (page, keys) => [rowOf('Page Uno'), rowOf('Page Dos')].map(r => r.page === page ? lockRow(r, keys) : r);
        /** The list is loaded again while the window is open, with these secret fields. */
        async function nowSecret(S, page, keys) { await addColumn(S); await reload(S, rowsWith(page, keys)); }
        async function openGroups(S) { S.q('[data-ag-toggle]', S.row('Page Dos')).click(); await S.advance(50); for (const s of S.open('/chatbot/ad-groups')) await s.answer(S.groups || GROUPS); await S.advance(50); }
        /** A save of these fields got no answer, so nobody knows what they are now. */
        async function unsure(S, page, keys) {
            for (const k of keys) { S.cell(page, k).click(); S.paste(S.cell(page, k), 'https://unsure.example.test/x.jpg'); await S.advance(1); }
            S.$('bar-save').click(); await S.settle();
            const save = S.one('/chatbot/cells'); await save.fail();
            S.$('bar-cancel').click(); await S.advance(20);
            return save.body.changes.map(c => c.key);
        }
        const said = S => [notes(S).join(' '), skip(S), count(S), S.$('pe-copy-item').textContent, S.$('pe-error').textContent, S.$('pe-save').textContent, msg(S)].join(' | ');
        JS;

    /** @return array<string, array{0: string, 1: string, 2: ?array, 3: string}> */
    public static function skips(): array
    {
        $out = [];
        foreach (['page to page' => ['uno', 'dos'], 'page to group' => ['uno', 'g1'], 'group to page' => ['g1', 'uno'], 'group to group' => ['g1', 'g2']] as $name => [$from, $to]) {
            foreach (['a different value' => ['price'], 'a blank' => ['quantity'], 'the same value' => ['main_flow'], 'several' => ['price', 'quantity', 'main_flow', 'seq_1'], 'every field' => null] as $what => $keys) {
                foreach (['secret', 'unsure'] as $why) $out["$name, $what, $why"] = [$from, $to, $keys, $why];
            }
        }

        return $out;
    }

    #[DataProvider('skips')]
    public function test_S_343_5_secret_and_uncertain_fields_are_skipped_named_and_never_changed(string $from, string $to, ?array $keys, string $why): void
    {
        $page = $to === 'uno' ? 'Page Uno' : 'Page Dos';
        $source = ['price' => '11', 'main_flow' => 'the same', 'promo_text' => 'new promo'];
        $target = ['price' => 'HIDDENprice', 'quantity' => 'HIDDENquantity', 'main_flow' => 'the same', 'seq_1' => 'HIDDENseq', 'promo_text' => 'old promo'];
        $got = $this->copyScreen('const FROM = ' . json_encode($from) . ', TO = ' . json_encode($to) . ', PAGE = ' . json_encode($page) . ', WHY = ' . json_encode($why)
            . ', SOURCE = ' . json_encode($source) . ', TARGET = ' . json_encode($target) . ', KEYS = ' . json_encode($keys) . " || first.copy_fields;\n" . self::SKIP . "\n" . <<<'JS'
            // Only these values: in a page, in a group, or in both.
            const world = (who, values) => {
                const rows = [rowOf('Page Uno'), rowOf('Page Dos')], groups = structuredClone(GROUPS);
                if (who === 'uno' || who === 'dos') { const r = rows[who === 'uno' ? 0 : 1]; for (const k of first.copy_fields) delete r.cells[k]; Object.assign(r.cells, values); }
                else groups.groups.find(g => g.name === who.toUpperCase()).values = {...values};
                return {rows, groups};
            };
            const S = start();
            await begin(S, world(FROM, SOURCE));
            const text = await copy(S, FROM);
            const T = start(), there = world(TO, TARGET);
            if (WHY === 'secret') lockRow(there.rows.find(r => r.page === PAGE), KEYS);
            await begin(T, {rows: there.rows, groups: null});
            T.groups = there.groups;
            const locked = WHY === 'unsure' ? (await unsure(T, PAGE, KEYS)).filter(k => first.copy_fields.includes(k)) : KEYS;
            await openGroups(T);
            btn(T, EDIT[TO]).click(); await T.advance(50); for (const s of T.open('/chatbot/ad-groups')) await s.answer(T.groups); await T.advance(10);
            const before = all(T);
            await pasteBox(T, text);
            const after = all(T), result = {before, after, locked, notes: notes(T), skip: skip(T), count: count(T), save: T.$('pe-save').textContent, off: T.$('pe-save').disabled, said: said(T), asked: asked(T)};
            const was0 = sent(T).length;
            T.$('pe-save').click(); await T.settle();
            out({...result, sent: sent(T).slice(was0), values: read(text).values, labels: Object.fromEntries(first.columns.map(c => [c.key, c.label])), fields: first.copy_fields});
            JS);

        $locked = $keys ?? $got['fields'];
        $this->assertEqualsCanonicalizing($locked, $got['locked']);
        $want = $got['before'];
        foreach ($got['values'] as $k => $value) if (!in_array($k, $locked, true)) $want[$k] = $value;
        $this->assertSame($want, $got['after'], 'only the fields of the copy that are not skipped are changed');
        $changed = array_filter($want, fn ($value, $k) => $value !== $got['before'][$k], ARRAY_FILTER_USE_BOTH);
        $names = implode(', ', array_map(fn ($k) => $got['labels'][$k], array_values(array_filter($got['fields'], fn ($k) => in_array($k, $locked, true)))));
        $this->assertSame('Skipped fields stay as they are. ' . ($why === 'secret' ? "Secret on $page: $names." : "May be out of date, so may be secret: $names."), $got['skip']);
        $this->assertStringNotContainsString('HIDDEN', $got['said'], 'no value of a skipped field in any message');
        $this->assertSame(0, $got['asked']);
        if ($keys === null) {
            $this->assertSame([['Nothing was pasted. Every field of this copy that is in this window is skipped, so nothing changes.'], '', true, []], [$got['notes'], $got['count'], $got['off'], $got['sent']]);

            return;
        }
        $n = count($changed);
        $this->assertGreaterThan(0, $n);
        $cleared = count(array_filter($changed, fn ($value) => $value === ''));
        $this->assertSame('Save will change ' . $n . ' field' . ($n === 1 ? '' : 's') . ', and ' . $cleared . ' of them will be cleared.', $got['count']);
        $this->assertSame(['Pasted the copy: each value is in the field with the same name. Not saved yet.', 'Save ' . $n . ' change' . ($n === 1 ? '' : 's')], [$got['notes'][0], $got['save']]);
        $this->assertEquals([$changed], $got['sent'], 'Save sends only those');
    }

    #[DataProvider('targets')]
    public function test_S_343_5_an_older_value_in_the_input_of_a_skipped_field_is_never_saved(string $to, string $page): void
    {
        $got = $this->copyScreen('const WHO = ' . json_encode($to) . ', PAGE = ' . json_encode($page) . ";\n" . self::SKIP . "\n" . <<<'JS'
            const seen = {};
            const make = async (lock = []) => { const S = start(); await begin(S, {rows: rowsWith(PAGE, lock)}); await edit(S, WHO); S.own = field(S, 'price').value; return S; };
            const end = async S => { S.$('pe-save').click(); await S.settle(); return sent(S); };

            // Typed before the paste. It does not come back when the paste box is emptied.
            let S = await make(['price']);
            S.type(field(S, 'price'), 'typed before');
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            seen.typed = [field(S, 'price').value === S.own, skip(S).endsWith('Unsaved text in them was removed.'), await end(S)];
            S = await make(['price']);
            S.type(field(S, 'price'), 'typed before');
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            await pasteBox(S, '');
            seen.emptied = [field(S, 'price').value === S.own, field(S, 'seq_1').value, skip(S), count(S), S.$('pe-save').disabled];

            // Pasted before it became secret, then pasted again: with other fields, alone, and not in the second copy.
            for (const [name, second] of Object.entries({again: {price: '8', seq_1: 'y'}, alone: {price: '8'}, absent: {seq_1: 'y'}})) {
                S = await make();
                await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
                await nowSecret(S, PAGE, ['price']);
                await pasteBox(S, asCopy(second));
                seen[name] = [field(S, 'price').value === S.own, skip(S).includes('PRICE'), notes(S)[0].slice(0, 18), await end(S)];
            }
            // The same copy twice gives the same result.
            S = await make(['price']);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            const once = [JSON.stringify(all(S)), skip(S), count(S)].join();
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            seen.twice = [JSON.stringify(all(S)), skip(S), count(S)].join() === once;
            // The next copy does not have the skipped field: it is not named as skipped any more.
            await pasteBox(S, asCopy({seq_2: 'z'}));
            seen.next = [skip(S), notes(S).includes('Secret fields not in the copy, left as they are: PRICE.'), field(S, 'seq_1').value, await end(S)];

            // Put there by a header paste, then a copy in which it is the only field.
            S = await make();
            S.type(S.$('pe-paste'), 'PRICE\tQUANTITY\n71\t81'); await S.advance(500);
            S.$('pe-map-classic').click(); await S.settle();
            const header = field(S, 'price').value;
            await nowSecret(S, PAGE, ['price']);
            await pasteBox(S, asCopy({price: '9'}));
            seen.header = [header, field(S, 'price').value === S.own, field(S, 'quantity').value, await end(S)];

            // A normal paste afterwards works as today, also on that field.
            S = await make(['price']);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            S.type(S.$('pe-paste'), 'PRICE\tQUANTITY\n72\t82'); await S.advance(500);
            const asks = asked(S);
            S.$('pe-map-classic').click(); await S.settle();
            seen.normal = [asks, field(S, 'price').value, field(S, 'quantity').value, field(S, 'seq_1').value, skip(S), count(S), await end(S)];
            out(seen);
            JS);
        $this->assertSame([true, true, [['seq_1' => 'x']]], $got['typed']);
        $this->assertSame([true, '', '', '', true], $got['emptied']);
        $this->assertSame([true, true, 'Pasted the copy: e', [['seq_1' => 'y']]], $got['again']);
        $this->assertSame([true, true, 'Nothing was pasted', [['seq_1' => 'x']]], $got['alone'], 'the other field of the first paste stays, and price is not saved');
        $this->assertSame([true, false, 'Pasted the copy: e', [['seq_1' => 'y']]], $got['absent']);
        $this->assertTrue($got['twice']);
        $this->assertSame(['', true, '', [['seq_2' => 'z']]], $got['next']);
        $this->assertSame(['71', true, '81', [['quantity' => '81']]], $got['header']);
        $this->assertSame([1, '72', '82', '', '', '', [['price' => '72', 'quantity' => '82']]], $got['normal']);
    }

    #[DataProvider('targets')]
    public function test_S_343_5_a_pasted_field_that_became_secret_or_uncertain_stops_the_save_and_must_be_pasted_again(string $to, string $page): void
    {
        $got = $this->copyScreen('const WHO = ' . json_encode($to) . ', PAGE = ' . json_encode($page) . ";\n" . self::SKIP . "\n" . <<<'JS'
            const seen = {};
            const make = async () => { const S = start(); await begin(S, {rows: rowsWith(PAGE, [])}); await edit(S, WHO); S.own = field(S, 'price').value; return S; };
            const save = async S => { const n = sent(S).length; S.$('pe-save').click(); await S.settle(); return [S.$('pe-error').textContent, sent(S).slice(n)]; };

            // While the list loads, the paste and the save are refused.
            let S = await make();
            await addColumn(S);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            seen.loading = notes(S);
            await reload(S, rowsWith(PAGE, []));
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            await addColumn(S);
            seen.savingWhileLoading = await save(S);
            await reload(S, rowsWith(PAGE, ['price']));
            // It became secret: nothing is saved. Pasted again, it is skipped and the rest is saved.
            seen.secret = await save(S);
            seen.still = [field(S, 'price').value, S.$('pe-save').textContent];
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            seen.pastedAgain = [field(S, 'price').value === S.own, ...await save(S)];

            // Every pasted field became secret.
            S = await make();
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            await nowSecret(S, PAGE, first.copy_fields);
            seen.every = await save(S);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            seen.everyAgain = [notes(S)[0], field(S, 'price').value === S.own, field(S, 'seq_1').value, S.$('pe-save').disabled];

            // A field that was pasted with the value it already had counts too.
            S = await make();
            await pasteBox(S, asCopy({price: S.own, seq_1: 'x'}));
            const same = count(S);
            await nowSecret(S, PAGE, ['price']);
            seen.same = [same, ...await save(S)];

            // Another field became secret: the save goes on.
            S = await make();
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            await nowSecret(S, PAGE, ['seq_9', 'quantity']);
            seen.other = await save(S);

            // The save itself got no clear answer.
            S = await make();
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            const first1 = await save(S);
            await S.open(WHO === 'uno' ? '/chatbot/cells' : '/chatbot/ad-groups/value')[0].answer({}, 500);
            seen.unknown = [first1[1].length, ...await save(S)];
            out(seen);
            JS);
        $list = 'The list of pages is loading, or it may be out of date. Wait for it to load, or reload the page, then try again.';
        $one = 'Nothing was saved. Since the paste, this field became secret or may be out of date: PRICE. Paste the copy again.';
        $this->assertSame([['Nothing was pasted. ' . $list], ['Nothing was saved. ' . $list, []]], [$got['loading'], $got['savingWhileLoading']]);
        $this->assertSame([[$one, []], ['7', 'Save 2 changes']], [$got['secret'], $got['still']]);
        $this->assertSame([true, '', [['seq_1' => 'x']]], $got['pastedAgain']);
        $this->assertSame(['Nothing was saved. Since the paste, these fields became secret or may be out of date: PRICE, Seq 1. Paste the copy again.', []],
            [str_replace('Seq 1, PRICE', 'PRICE, Seq 1', $got['every'][0]), $got['every'][1]]);
        $this->assertSame(['Nothing was pasted. Every field of this copy that is in this window is skipped, so nothing changes.', true, '', true], $got['everyAgain']);
        $this->assertSame(['Save will change 1 field, and 0 of them will be cleared.', $one, []], $got['same']);
        $this->assertSame(['', [['price' => '7', 'seq_1' => 'x']]], $got['other']);
        [$n, $error, $again] = $got['unknown'];
        $this->assertSame([1, []], [$n, $again]);
        $this->assertSame($to === 'uno' ? 'Nothing was saved. Since the paste, these fields became secret or may be out of date: PRICE, Seq 1. Paste the copy again.'
            : 'Nothing was saved. The ad groups of this page are loading, or they may be out of date. Wait for them to load, or reload the page, then try again.', str_replace('Seq 1, PRICE', 'PRICE, Seq 1', $error));
    }

    #[DataProvider('targets')]
    public function test_S_343_5_what_the_person_types_after_the_paste_or_without_one_follows_todays_rules(string $to, string $page): void
    {
        $got = $this->copyScreen('const WHO = ' . json_encode($to) . ', PAGE = ' . json_encode($page) . ";\n" . self::SKIP . "\n" . <<<'JS'
            const seen = {};
            const make = async (lock = []) => { const S = start(); await begin(S, {rows: rowsWith(PAGE, lock)}); await edit(S, WHO); return S; };
            const save = async S => { S.$('pe-save').click(); await S.settle(); return [S.$('pe-error').textContent, sent(S)]; };
            // In a skipped field, after the paste. Emptying the paste box keeps it.
            let S = await make(['price']);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            S.type(field(S, 'price'), 'mine');
            const line = [skip(S), count(S)];
            seen.skipped = [line, ...await save(S)];
            S = await make(['price']);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            S.type(field(S, 'price'), 'mine');
            await pasteBox(S, '');
            seen.kept = field(S, 'price').value;
            // In a pasted field, also when it ends up as the pasted text; then it becomes secret.
            for (const text of ['mine', '7']) {
                S = await make();
                await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
                S.type(field(S, 'price'), '7 and more'); S.type(field(S, 'price'), text);
                await nowSecret(S, PAGE, ['price']);
                seen['pasted, then ' + text] = await save(S);
            }
            // Without a paste, and in a secret field that is not in the copy.
            S = await make(['price']);
            S.type(field(S, 'price'), 'mine');
            seen.alone = await save(S);
            S = await make(['price']);
            S.type(field(S, 'price'), 'mine');
            await pasteBox(S, asCopy({seq_1: 'x'}));
            seen.absent = await save(S);
            // "Use template" is the person's choice too.
            S = await make(['comment_pm']);
            await pasteBox(S, asCopy({comment_pm: '7', seq_1: 'x'}));
            btn(S, 'Use template for Comment PM').click();
            seen.template = [skip(S), field(S, 'comment_pm').value !== '7' && field(S, 'comment_pm').value !== '', Object.keys((await save(S))[1][0]).sort()];
            out(seen);
            JS);
        $this->assertSame([['', 'Save will change 2 fields, and 0 of them will be cleared.'], '', [['price' => 'mine', 'seq_1' => 'x']]], $got['skipped']);
        $this->assertSame('mine', $got['kept']);
        foreach (['mine', '7'] as $text) $this->assertSame(['', [['price' => $text, 'seq_1' => 'x']]], $got['pasted, then ' . $text], $text);
        $this->assertSame(['', [['price' => 'mine']]], $got['alone']);
        $this->assertSame(['', [['price' => 'mine', 'seq_1' => 'x']]], $got['absent']);
        $this->assertSame(['', true, ['comment_pm', 'seq_1']], $got['template']);
    }

    public function test_S_343_5_a_restore_in_the_window_is_the_saved_value_and_the_old_one_does_not_come_back(): void
    {
        $got = $this->copyScreen(self::SKIP . "\n" . <<<'JS'
            const seen = {};
            const version = {id: 5, value: '99', secret: false, current: false, by: 'A', at: '2026-10-01 10:00', restorable: true};
            for (const [name, lock] of Object.entries({skipped: ['price'], pasted: []})) {
                const S = start();
                await begin(S, {rows: rowsWith('Page Uno', lock)});
                await edit(S, 'uno');
                await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
                btn(S, 'History of PRICE').click(); await S.settle();
                await S.one('/chatbot/history').answer({versions: [version]});
                btn(S, 'Restore the version of 2026-10-01 10:00').click(); await S.settle();
                await S.one('/chatbot/restore').answer({status: 'replaced', key: 'price', value: '99'});
                for (const s of S.open('/chatbot/history')) await s.answer({versions: []});
                const now = [field(S, 'price').value, skip(S)];
                await pasteBox(S, '');
                seen[name] = [now, field(S, 'price').value, S.$('pe-save').disabled];
            }
            out(seen);
            JS);
        $this->assertSame(['skipped' => [['99', ''], '99', true], 'pasted' => [['99', ''], '99', true]], $got);
    }

    public function test_S_343_5_line_breaks_that_the_browser_changes_by_itself_do_not_change_a_field(): void
    {
        $got = $this->copyScreen(self::SKIP . "\n" . <<<'JS'
            // As in a browser: a text box gives back Windows line breaks as plain ones. Every screen has its own boxes.
            const asBrowser = S => {
            const box = Object.getPrototypeOf(S.$('pe-paste')), value = Object.getOwnPropertyDescriptor(box, 'value');
            Object.defineProperty(box, 'value', {...value, get() { const v = value.get.call(this); return this.tagName === 'TEXTAREA' && typeof v === 'string' ? v.replace(/\r\n?/g, '\n') : v; }});
            return S;
            };
            const S = asBrowser(start());
            const rows = rowsWith('Page Uno', ['main_flow', 'prompt_2']);
            Object.assign(rows[0].cells, {main_flow: 's\r\nt', prompt_2: 'p\r\nq', seq_3: 'a\r\nb', seq_4: 'c\r\nd'});
            await begin(S, {rows, groups: null});
            await edit(S, 'uno');
            const today = S.$('pe-save').textContent;
            // main_flow is skipped, prompt_2 (secret) and seq_3 are not in the copy, and seq_4 is the same in the copy.
            await pasteBox(S, asCopy({main_flow: 'x', price: '7', seq_4: 'c\r\nd'}));
            const after = [count(S), S.$('pe-save').textContent];
            S.$('pe-save').click(); await S.settle();
            const only = sent(S);
            // Every field skipped: nothing is left to save.
            const T = asBrowser(start());
            await begin(T, {rows, groups: null});
            await edit(T, 'uno');
            await pasteBox(T, asCopy({main_flow: 'x'}));
            out({today, after, only, none: T.$('pe-save').disabled});
            JS);
        $this->assertSame('Save 4 changes', $got['today'], 'without a copy, as today');
        $this->assertSame([['Save will change 1 field, and 0 of them will be cleared.', 'Save 1 change'], [['price' => '7']], true], [$got['after'], $got['only'], $got['none']]);
    }

    #[DataProvider('targets')]
    public function test_S_343_6_the_item_warning_still_works_when_the_item_is_skipped_and_never_shows_the_secret_item(string $to, string $page): void
    {
        $got = $this->copyScreen('const WHO = ' . json_encode($to) . ', PAGE = ' . json_encode($page) . ";\n" . self::SKIP . "\n" . <<<'JS'
            const ITEM = 'item_name_in_jnt_dashboard', seen = {}, warn = S => S.$('pe-copy-item').textContent;
            const rows = lock => { const r = rowsWith(PAGE, lock); for (const x of r) x.cells[ITEM] = 'HIDDENitem Glow'; return r; };
            const make = async lock => { const S = start(); await begin(S, {rows: rows(lock)}); await edit(S, WHO); return S; };
            const paste = async (S, item, more = {price: '7'}) => { await pasteBox(S, asCopy({[ITEM]: item, ...more})); return warn(S); };
            let S = await make([ITEM]);
            seen.different = await paste(S, 'Rice Cooker');
            seen.kept = field(S, ITEM).value === (WHO === 'uno' ? 'HIDDENitem Glow' : '');
            seen.said = said(S).includes('HIDDEN');
            seen.same = await paste(S, 'Glow Serum');
            seen.blank = await paste(S, '');
            seen.notInCopy = (await pasteBox(S, asCopy({price: '8'})), warn(S));
            seen.alone = await paste(S, 'Rice Cooker', {});
            // It became secret after the warning was shown: the save stops, and the warning stops showing it.
            S = await make([]);
            const before = await paste(S, 'Rice Cooker');
            await nowSecret(S, PAGE, []);
            await reload0(S);
            out({seen, before});

            async function reload0(S) {
                await addColumn(S);
                await reload(S, rows([ITEM]));
                S.$('pe-save').click(); await S.settle();
                seen.later = [warn(S), S.$('pe-error').textContent, sent(S).length];
            }
            JS);
        $hidden = "The pasted texts mention Rice Cooker; this page's item is different. It is not shown because it is secret or may be out of date. Check you copied the right row.";
        $seen = $got['seen'];
        $this->assertSame([$hidden, true, false], [$seen['different'], $seen['kept'], $seen['said']]);
        $this->assertSame(['', '', '', ''], [$seen['same'], $seen['blank'], $seen['notInCopy'], $seen['alone']]);
        $this->assertSame("The pasted texts mention Rice Cooker; this page's item is HIDDENitem Glow. Check you copied the right row.", $got['before']);
        $this->assertSame([$hidden, 0], [$seen['later'][0], $seen['later'][2]]);
        $this->assertStringContainsString('became secret or may be out of date: ITEM NAME IN JNT DASHBOARD.', $seen['later'][1]);
        $this->assertStringNotContainsString('HIDDEN', $seen['later'][1]);
    }

    public function test_S_343_5_the_check_at_paste_and_the_check_at_save_are_two_functions(): void
    {
        $got = $this->screen(<<<'JS'
            const P = start().window.ChatbotPaste, values = {a: '1', b: '', c: '3'};
            const split = (secret, unsure) => { const r = P.splitCopyForPaste(values, secret, unsure); return [r.paste, r.skip]; };
            out({
                none: split([], []), one: split(['b'], []), both: split(['a'], ['c', 'x']), twice: split(['a'], ['a']), all: split(['a', 'b'], ['c']),
                later: [[[], []], [['b'], []], [[], ['c']], [['x'], ['y']], [['a', 'b', 'c'], []], [['a', 'b'], ['c']]].map(([s, u]) => P.pastedFieldsNowLocked(['a', 'b', 'c'], s, u)),
                nothingPasted: P.pastedFieldsNowLocked([], ['a'], ['b']),
            });
            JS);
        $this->assertSame([['a' => '1', 'b' => '', 'c' => '3'], []], $got['none']);
        $this->assertSame([['a' => '1', 'c' => '3'], ['b' => 'secret']], $got['one']);
        $this->assertSame([['b' => ''], ['a' => 'secret', 'c' => 'unsure']], $got['both']);
        $this->assertSame([['b' => '', 'c' => '3'], ['a' => 'secret']], $got['twice']);
        $this->assertSame([[], ['a' => 'secret', 'b' => 'secret', 'c' => 'unsure']], $got['all']);
        $this->assertSame([[], ['b'], ['c'], [], ['a', 'b', 'c'], ['a', 'b', 'c']], $got['later']);
        $this->assertSame([], $got['nothingPasted']);
    }

    // Amendment 3, item 2

    public function test_S_343_9_columns_named_like_object_properties_show_and_count_only_their_own_values(): void
    {
        $this->postJson('/chatbot/column', ['name' => 'Constructor'])->assertOk();
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'constructor', 'Uno own');
        app(PageSettings::class)->set('Page Uno', 'chatbot', '__proto__', 'Uno proto');
        \Illuminate\Support\Facades\Cache::flush();
        $got = $this->copyScreen(<<<'JS'
            const S = start(), seen = {}, KEYS = ['constructor', '__proto__'];
            await begin(S);
            const pick = o => KEYS.map(k => Object.hasOwn(o, k) ? o[k] : null);
            const uno = await copy(S, 'uno'), dos = await copy(S, 'dos'), dosSaid = msg(S), g1 = await copy(S, 'g1');
            seen.copies = [pick(read(uno).values), pick(read(dos).values), pick(read(g1).values)];
            seen.blank = [Object.values(read(dos).values).filter(v => v === '').length, +/, (\d+) blank\)/.exec(dosSaid)[1]];
            for (const who of ['dos', 'g1', 'uno']) {
                await edit(S, who);
                const own = KEYS.map(k => field(S, k).value), save = S.$('pe-save').textContent, code = S.$('pe-fields').textContent.includes('native code') || S.$('pe-fields').textContent.includes('[object');
                await pasteBox(S, uno);
                const fromUno = [KEYS.map(k => field(S, k).value), KEYS.map(k => was(S, k)), S.$('pe-save').textContent === 'Save ' + S.qa('#pe-fields .pe-changed').length + ' change' + (S.qa('#pe-fields .pe-changed').length === 1 ? '' : 's') || S.$('pe-save').textContent];
                seen[who] = [own, save, code, fromUno];
                if (who === 'dos') { await pasteBox(S, g1); seen.cleared = KEYS.map(k => [field(S, k).value, was(S, k)]); await pasteBox(S, asCopy({constructor: ''})); seen.noChange = [S.$('pe-copy-count').textContent, S.$('pe-save').disabled]; }
                S.$('pe-cancel').click(); await S.settle();
            }
            btn(S, 'Edit Constructor of G1').click();
            const box = S.q('[role="dialog"][aria-label="G1 · Constructor"]');
            seen.editor = [S.q('textarea', box).value, box.textContent.includes('native code')];
            out(seen);
            JS);
        $this->assertSame([['Uno own', 'Uno proto'], ['', ''], ['', '']], $got['copies']);
        $this->assertSame($got['blank'][0], $got['blank'][1]);
        foreach (['dos', 'g1'] as $who) {
            $this->assertSame([['', ''], 'Save', false, [['Uno own', 'Uno proto'], ['Was: (empty)', 'Was: (empty)'], true]], $got[$who], $who);
        }
        $this->assertSame([['Uno own', 'Uno proto'], 'Save', false, [['Uno own', 'Uno proto'], ['', ''], 'Save']], $got['uno']);
        $this->assertSame([[['', ''], ['', '']], ['Save will change 0 fields, and 0 of them will be cleared.', true]], [$got['cleared'], $got['noChange']]);
        $this->assertSame(['', false], $got['editor']);
    }

    public function test_S_343_5_values_that_changed_after_the_window_was_opened_stop_the_paste(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S, {groups: null});
            await edit(S, 'uno');
            await addColumn(S);
            const uno = rowOf('Page Uno'); uno.cells.price = 'changed by someone';
            await reload(S, [uno, rowOf('Page Dos')]);
            await pasteBox(S, asCopy({price: '7', seq_1: 'x'}));
            const stopped = [notes(S), field(S, 'price').value, field(S, 'seq_1').value];
            await pasteBox(S, asCopy({seq_1: 'x'}));
            out({stopped, other: field(S, 'seq_1').value});
            JS);
        $this->assertSame([['Nothing was pasted. These values changed after this window was opened: PRICE. Close it, open Edit again, then paste.'], '100', ''], $got['stopped']);
        $this->assertSame('x', $got['other']);
    }

    public function test_S_343_3_flags_stay_right_after_a_save_clear_restore_undo_and_reload(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const secret = () => { const r = rowOf('Page Uno'); r.secret = ['main_flow', 'price']; return r; };
            const keys = async (S) => { const t = await copy(S, 'uno'); return t === null ? msg(S) : ['main_flow', 'price'].filter(k => k in read(t).values); };
            const seen = {};
            const make = async () => { const S = start(); await begin(S, {rows: [secret(), rowOf('Page Dos')], groups: null}); return S; };
            const cell = async (S, value) => { S.q('.cb-edit', S.cell('Page Uno', 'main_flow')).click(); S.type(S.$('long-text'), value); await S.advance(900); return S.one('/chatbot/cell'); };
            const close = async S => { S.$('long-close').click(); await S.advance(20); };

            let S = await make();
            seen.before = await keys(S);
            await (await cell(S, 'new')).answer({status: 'replaced', value: 'new'}); await close(S);
            seen.saved = await keys(S);
            S = await make();
            await (await cell(S, '')).answer({status: 'cleared', value: null}); await close(S);
            seen.cleared = await keys(S);
            S = await make();
            await (await cell(S, 'new')).answer({error: 'no'}, 422);
            S.type(S.$('long-text'), rowOf('Page Uno').cells.main_flow); await close(S);
            seen.refused = await keys(S);
            // No clear answer: the flag may be wrong, so the field is refused until the next list.
            for (const [name, end] of Object.entries({'no connection': s => s.fail(), 'a 500': s => s.answer({}, 500), 'a 504': s => s.answer({}, 504), 'a page that is not JSON': s => s.answer(undefined)})) {
                S = start();
                await begin(S, {groups: null});
                await end(await cell(S, 'new'));
                S.type(S.$('long-text'), rowOf('Page Uno').cells.main_flow); await S.advance(900);
                for (const s of S.open('/chatbot/cell')) await s.fail();
                await close(S);
                for (const s of S.open('/chatbot/cell')) await s.fail();
                seen[name] = [await keys(S), msg(S).includes('Not copied because they may be out of date: Main Flow. Reload the page to copy them too.')];
                // As a target it is skipped, like a secret.
                await edit(S, 'uno');
                const flow = field(S, 'main_flow').value;
                await pasteBox(S, asCopy({main_flow: 'x', price: '7'}));
                seen[name].push(S.$('pe-copy-skip')?.textContent ?? '', field(S, 'price').value, field(S, 'main_flow').value === flow);
            }

            // Restore from History.
            S = await make();
            await edit(S, 'uno');
            btn(S, 'History of PRICE').click(); await S.settle();
            const version = {id: 5, value: '99', secret: false, current: false, by: 'A', at: '2026-10-01 10:00', restorable: true};
            await S.one('/chatbot/history').answer({versions: [version]});
            btn(S, 'Restore the version of 2026-10-01 10:00').click(); await S.settle();
            S.$('pe-cancel').click(); await S.settle();
            seen['while it is restored'] = await keys(S);
            await S.one('/chatbot/restore').answer({status: 'replaced', key: 'price', value: '99'});
            seen.restored = await keys(S);

            // Grid Save and Undo: refused while their list loads, right after it, and refused when it fails.
            S = await make();
            S.cell('Page Uno', 'price').click();
            S.paste(S.cell('Page Uno', 'price'), '5'); await S.advance(20);
            S.$('bar-save').click(); await S.settle();
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: [{page_name: 'Page Uno', key: 'price', value: '100'}]});
            seen['list loading'] = await keys(S);
            const after = secret(); after.secret = ['main_flow']; after.cells.price = '5';
            await reload(S, [after, rowOf('Page Dos')]);
            seen['saved in the grid'] = await keys(S);
            S.$('bar-undo').click(); await S.settle();
            seen['while undoing'] = await keys(S);
            await S.one('/chatbot/cells').answer({saved: 1, unchanged: 0, skipped: 0, pages: 1, undo: []});
            await S.one('/chatbot/data').fail(); await S.advance(20);
            seen['list failed'] = await keys(S);
            // Saved while a list that was asked for before is still on its way.
            S = start();
            await begin(S, {groups: null});
            await addColumn(S);
            const save = await cell(S, 'new');
            await save.answer({status: 'replaced', value: 'new'}); await close(S);
            for (const s of S.open('/chatbot/cell')) await s.answer({status: 'unchanged', value: 'new'});
            await reload(S, [rowOf('Page Uno'), rowOf('Page Dos')]);
            seen['an older list came after the save'] = [await keys(S), msg(S).includes('may be out of date: Main Flow.')];
            out({seen, rejections: S.rejections});
            JS);
        $seen = $got['seen'];
        $loading = 'Nothing was copied. The list of pages is loading, or it may be out of date. Wait for it to load, or reload the page, then try again.';
        $unsaved = 'Nothing was copied: Page Uno has unsaved changes. Save or cancel them first.';
        $this->assertSame([], $seen['before']);
        $this->assertSame([['main_flow'], ['main_flow'], []], [$seen['saved'], $seen['cleared'], $seen['refused']]);
        foreach (['no connection', 'a 500', 'a 504', 'a page that is not JSON'] as $name) {
            $this->assertSame([['price'], true], array_slice($seen[$name], 0, 2), $name);
            $this->assertSame('7', $seen[$name][3], $name);
            $this->assertSame(['Skipped fields stay as they are. May be out of date, so may be secret: Main Flow.', true], [$seen[$name][2], $seen[$name][4]], $name);
        }
        $this->assertSame([$unsaved, ['price']], [$seen['while it is restored'], $seen['restored']]);
        $this->assertSame([$loading, ['price'], $unsaved, $loading], [$seen['list loading'], $seen['saved in the grid'], $seen['while undoing'], $seen['list failed']]);
        $this->assertSame([['price'], true], $seen['an older list came after the save']);
    }

    public function test_S_343_3_group_values_that_may_be_old_are_not_copied_or_pasted_over(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const seen = {};
            const make = async () => { const S = start(); await begin(S); return S; };
            const value = async (S, v) => {
                btn(S, 'Edit PRICE of G1').click();
                const box = S.q('[role="dialog"][aria-label="G1 · PRICE"]');
                S.type(S.q('textarea', box), v); S.button('Save', box).click(); await S.settle();
                return S.one('/chatbot/ad-groups/value');
            };
            const say = async (S, who = 'g1') => { const t = await copy(S, who); return t === null ? msg(S) : read(t).values.price; };
            let S = await make();
            const save = await value(S, '77');
            seen.saving = await say(S);
            await save.answer({ok: true, id: 1});
            seen.loading = await say(S);
            const next = structuredClone(GROUPS); next.groups.find(g => g.name === 'G1').values.price = '77';
            await S.one('/chatbot/ad-groups').answer(next); await S.advance(20);
            seen.loaded = await say(S);

            S = await make();
            await (await value(S, '78')).fail();
            S.button('Cancel', S.q('[role="dialog"][aria-label="G1 · PRICE"]')).click();
            seen.unknown = await say(S);
            await edit(S, 'g1');
            await pasteBox(S, asCopy({quantity: '7'}));
            seen.target = [notes(S)[0], field(S, 'quantity').value];
            S.$('pe-cancel').click(); await S.settle();
            seen['page values are not affected'] = (await copy(S, 'uno')) !== null;

            S = await make();
            await (await value(S, '78')).answer({error: 'no'}, 422);
            S.button('Cancel', S.q('[role="dialog"][aria-label="G1 · PRICE"]')).click();
            seen.refused = await say(S);
            out(seen);
            JS);
        $old = 'The ad groups of this page are loading, or they may be out of date. Wait for them to load, or reload the page, then try again.';
        $this->assertSame('Nothing was copied: "G1" of Page Dos has unsaved changes. Save or cancel them first.', $got['saving']);
        $this->assertSame(['Nothing was copied. ' . $old, '77'], [$got['loading'], $got['loaded']]);
        $this->assertSame(['Nothing was copied. ' . $old, ['Nothing was pasted. ' . $old, ''], true], [$got['unknown'], $got['target'], $got['page values are not affected']]);
        $this->assertSame('55', $got['refused']);
    }

    public function test_S_343_3_without_the_servers_list_or_flags_nothing_is_copied_or_pasted(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const seen = {};
            const noFlag = rowOf('Page Uno'); delete noFlag.secret;
            for (const [name, opts] of Object.entries({'an answer without the fields': {data: {copy_fields: undefined}}, 'a row without the flags': {rows: [noFlag, rowOf('Page Dos')]}})) {
                const S = start();
                await begin(S, {groups: null, ...opts});
                const text = await copy(S, 'uno'), say = msg(S);
                await edit(S, 'uno');
                await pasteBox(S, asCopy({price: '7'}));
                seen[name] = [text, say.startsWith('Nothing was copied. The list of pages'), notes(S)[0].startsWith('Nothing was pasted. The list of pages'), field(S, 'price').value, asked(S)];
            }
            out(seen);
            JS);
        foreach ($got as $name => $seen) $this->assertSame([null, true, true, '100', 0], $seen, $name);
    }

    // S-343.9

    public function test_S_343_9_the_copy_buttons_work_with_a_keyboard_and_the_other_pastes_are_as_before(): void
    {
        $got = $this->copyScreen(<<<'JS'
            const S = start();
            await begin(S);
            const buttons = Object.values(COPY).map(l => { const b = btn(S, l); b.focus(); return [b.tagName, b.getAttribute('type'), b.textContent, b.tabIndex, S.document.activeElement === b]; });
            await copy(S, 'uno');
            const focus = S.document.activeElement === btn(S, COPY.g2); // Copy does not move the focus
            // AI paste, then the header/position paste.
            await edit(S, 'uno');
            S.type(S.$('pe-paste'), 'PRICE\tQUANTITY\n7\t8'); await S.advance(500);
            const ai = S.one('/chatbot/paste-map');
            const body = ai.body;
            await ai.answer({mapping: [{cell: 0, key: 'quantity', confidence: 'high'}, {cell: 1, key: 'price', confidence: 'high'}], missing: []});
            S.$('pe-map-apply').click(); await S.settle();
            const mapped = [field(S, 'price').value, field(S, 'quantity').value, S.$('pe-copy-count').textContent];
            S.type(S.$('pe-paste'), 'PRICE\tQUANTITY\n7\t8'); await S.advance(500);
            S.$('pe-map-classic').click(); await S.settle();
            const classic = [field(S, 'price').value, field(S, 'quantity').value];
            S.type(S.$('pe-paste'), 'Text with ' + MARK + ' later'); await S.advance(500);
            const mention = S.open('/chatbot/paste-map').length;
            const normal = S.paste(S.$('pe-paste'), 'just text').defaultPrevented;
            out({buttons, focus, body, mapped, classic, mention, normal});
            JS);
        foreach ($got['buttons'] as $b) $this->assertSame(['BUTTON', 'button', 'Copy', 0, true], $b);
        $this->assertTrue($got['focus']);
        $this->assertSame(['page_name' => 'Page Uno', 'cells' => ['7', '8'], 'header' => ['PRICE', 'QUANTITY'], 'guesses' => ['price', 'quantity']], $got['body']);
        $this->assertSame([['8', '7', ''], ['7', '8']], [$got['mapped'], $got['classic']]);
        $this->assertGreaterThan(0, $got['mention'], 'text that only mentions the marker goes to the AI as before');
        $this->assertFalse($got['normal']);
    }
}

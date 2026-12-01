<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

/**
 * Spec 338, release 1 (the editor only): a button never turns Wait on, every button, quick reply and link is on the card,
 * and Done says which wires it removed. The page's own script and the real chatbot-buttons.js run in node
 * (tests/js/flow-editor.cjs) on the real page and the real JSON of /graph. Without node: "skipped: node not found", which
 * is not a pass.
 */
class ButtonsWithoutWaitEditorTest extends ChatblastTestCase
{
    private const ORDER = ['title' => 'Order na', 'type' => 'postback', 'payload' => 'ORDER_NA', 'id' => 'ordr0001'];
    private const ASK = ['title' => 'Magtanong 😊', 'type' => 'postback', 'payload' => 'MAGTANONG', 'id' => 'magt0001'];
    private const SITE = ['title' => 'Site', 'type' => 'web_url', 'url' => 'https://shop.example.test/', 'id' => 'site0001'];
    private const SMALL = ['title' => 'Small', 'payload' => 'SMALL', 'id' => 'size000s'];
    private const LARGE = ['title' => 'Large', 'payload' => 'LARGE', 'id' => 'size000l'];
    private const HINT = 'A tap answers a question the customer\'s main flow is waiting on, or starts that flow (their ad group\'s flow, if it has one).';
    private const SKIP = ['skip_after' => ['amount' => 30, 'unit' => 'minutes']];

    private static ?bool $node = null;

    /** What the tests read from the page. rows(): the card below its summary, in order; note(): the removed-wire message. */
    private const HELPERS = <<<'JS'
        let puts = 0;
        const answer = global.fetch;
        global.fetch = (url, o) => { if (o && o.body) puts++; return answer(url, o); };
        const pause = ms => new Promise(ok => setTimeout(ok, ms));
        const of = (e, c) => e.querySelectorAll('.' + c).map(x => x.textContent);
        const rows = id => E.card(id).children.filter(c => /^nd-(p|t|n)$/.test(c.className)).map(c => c.className === 'nd-p'
            ? ['exit', c.querySelector('.dot').dataset.port, c.children[0].textContent]
            : c.className === 'nd-t' ? ['row', ...of(c, 'nd-tt'), ...of(c, 'nd-tk')] : ['hint', c.textContent]);
        const dots = id => E.card(id).querySelectorAll('.dot').map(d => d.dataset.port);
        const note = () => of(E.$('wire-note'), 'wire-gone');
        const press = text => E.body().querySelectorAll('button').find(b => b.textContent === text).click();
        const waitBox = () => E.body().querySelectorAll('input').find(i => i.parentNode.textContent.startsWith('Wait for the reply'));
        const wait = on => { waitBox().checked = on; waitBox().dispatch('change'); };
        const says = text => E.body().querySelectorAll('p').some(p => p.textContent.startsWith(text) && !E.hidden(p));
        const step = (g, id) => g.nodes.find(n => n.id === id);
        const edges = (g, id) => g.edges.filter(e => e.from === id).map(e => e.port + ' ' + e.to);
        const point = (type, target, extra = {}) => E.$('cv').dispatch(type, Object.assign({target, type, pointerId: 1, pointerType: 'mouse', button: 0, clientX: 5, clientY: 5}, extra));

        JS;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
        ]]);
        $this->actingAs($this->user());
    }

    /** Start → n2 (a Send message with these messages) → the wires (port => step); n3 to n6 are End steps, n7 is a plain Send message. */
    private function flow(array $items, array $config = [], array $wires = []): ChatbotFlow
    {
        $edges = [['from' => 'n1', 'port' => 'next', 'to' => 'n2']];
        foreach ($wires as $port => $to) $edges[] = ['from' => 'n2', 'port' => $port, 'to' => $to];
        $graph = FlowGraph::clean(['nodes' => array_merge([['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'send', 'config' => ['items' => $items] + $config]],
            array_map(fn ($id) => ['id' => $id, 'type' => 'end'], ['n3', 'n4', 'n5', 'n6']),
            [['id' => 'n7', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'Hi']]]]]), 'edges' => $edges]);

        $flow = ChatbotFlow::create(['name' => 'Main ' . random_int(1, 99999), 'graph' => $graph]);
        $flow->forceFill(['published_at' => now()])->save(); // not fillable; Discard needs a published flow

        return $flow;
    }

    private static function text(string $value, array $buttons = [], array $quick = []): array
    {
        return ['type' => 'text', 'value' => $value] + ($buttons ? ['buttons' => $buttons] : []) + ($quick ? ['quick_replies' => $quick] : []);
    }

    private function node(string $js): mixed
    {
        // Asked once, with up to three tries: one failed start of node must not skip a test quietly. Later failures fail the test.
        for ($try = 0; self::$node !== true && $try < 3; $try++) {
            try {
                $probe = new Process(['node', '--version']);
                $probe->run();
                self::$node = $probe->isSuccessful();
            } catch (\Throwable) {
                self::$node = false;
            }
        }
        if (!self::$node) $this->markTestSkipped('skipped: node not found');
        $process = new Process(['node', '-']);
        $process->setInput($js);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Open the flow's editor in node and run $script (E = the editor); returns what it returns. */
    private function editor(ChatbotFlow $flow, string $script): mixed
    {
        $html = $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent();
        $data = $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json();

        return $this->node('const {open} = require(' . json_encode(base_path('tests/js/flow-editor.cjs')) . ");\n(async () => {\n"
            . 'const E = await open(' . json_encode($html) . ', ' . json_encode(public_path('js/chatbot-buttons.js')) . ', ' . json_encode($data) . ");\n"
            . self::HELPERS . "const out = await (async () => {\n{$script}\n})();\nprocess.stdout.write(JSON.stringify(out), () => process.exit(0));\n"
            . "})().catch(e => { console.error(e && e.stack || e); process.exit(1); });\n");
    }

    public function test_S_338_1_1_adding_a_button_or_a_quick_reply_leaves_wait_as_it_is(): void
    {
        $out = $this->editor($this->flow([self::text('Ano po?')]), <<<'JS'
            E.edit('n2'); press('+ Button');
            const button = waitBox().checked;
            E.type(E.control('Button title'), 'Order na'); E.done();
            E.edit('n7'); press('+ Quick reply');
            const quick = waitBox().checked;
            E.type(E.control('Quick reply title'), 'Small'); E.done();
            const off = await E.save();
            // Wait on: the same, and it stays on.
            E.edit('n7'); wait(true); press('+ Quick reply'); E.type(E.control('Quick reply title', 1), 'Large');
            const on = waitBox().checked;
            E.done();
            return {button, quick, on, off, after: await E.save()};
            JS);

        $this->assertFalse($out['button'], 'a new button does not turn Wait on');
        $this->assertFalse($out['quick'], 'a new quick reply does not turn Wait on');
        $off = array_column($out['off']['nodes'], 'config', 'id');
        $this->assertSame([false, 'Order na', 'ORDER_NA'], [$off['n2']['wait'], $off['n2']['items'][0]['buttons'][0]['title'], $off['n2']['items'][0]['buttons'][0]['payload']]);
        $this->assertSame([false, 'Small'], [$off['n7']['wait'], $off['n7']['items'][0]['quick_replies'][0]['title']]);
        $this->assertTrue($out['on']);
        $after = array_column($out['after']['nodes'], 'config', 'id');
        $this->assertSame([true, ['Small', 'Large']], [$after['n7']['wait'], array_column($after['n7']['items'][0]['quick_replies'], 'title')]);
    }

    public function test_S_338_1_2_turning_wait_on_and_off_keeps_every_button(): void
    {
        $items = [self::text('Ano po?', [self::ORDER, self::SITE]), self::text('Size?', [], [self::SMALL, self::LARGE])];
        $out = $this->editor($this->flow($items), <<<'JS'
            E.edit('n2'); wait(true); E.done();
            const on = await E.save();
            E.edit('n2'); wait(false); E.done();
            return {on: step(on, 'n2').config, off: step(await E.save(), 'n2').config};
            JS);

        $this->assertSame([true, false], [$out['on']['wait'], $out['off']['wait']]);
        $this->assertEquals($items, $out['on']['items']);
        $this->assertEquals($items, $out['off']['items']);
    }

    public function test_S_338_1_3_the_form_never_says_that_wait_was_turned_on(): void
    {
        $flow = $this->flow([self::text('Ano po?')]);
        $shown = $this->editor($flow, "E.edit('n2'); press('+ Button'); return E.body().textContent;");

        $this->assertStringNotContainsString('Wait turned on', $shown);
        $this->assertStringNotContainsString('continue wire is removed', $shown);
        $this->assertStringNotContainsString('tapAdded', $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent());
    }

    public function test_S_338_1_4_a_link_changed_to_a_postback_leaves_wait_off(): void
    {
        $out = $this->editor($this->flow([self::text('Tingnan po', [self::SITE])]), <<<'JS'
            E.edit('n2'); E.type(E.control('Type', 1), 'postback');
            const checked = waitBox().checked;
            E.done();
            return {checked, config: step(await E.save(), 'n2').config};
            JS);

        $this->assertFalse($out['checked']);
        $this->assertSame([false, 'postback', 'site0001'], [$out['config']['wait'], $out['config']['items'][0]['buttons'][0]['type'], $out['config']['items'][0]['buttons'][0]['id']]);
    }

    public function test_S_338_2_1_with_wait_off_every_button_quick_reply_and_link_is_a_row_without_a_connector(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER, self::SITE, self::ASK]), self::text('O kaya', [['title' => 'Mamaya', 'payload' => 'MAMAYA', 'id' => 'mmya0001'] + self::ORDER]),
            self::text('Size?', [], [self::SMALL, self::LARGE])], [], ['continue' => 'n3']);
        $out = $this->editor($flow, "return {rows: rows('n2'), dots: dots('n2'), plain: rows('n7')};");

        $this->assertSame([['exit', 'continue', 'continue'], ['row', 'Order na', 'button'], ['row', 'Site', 'link'], ['row', 'Magtanong 😊', 'button'], ['row', 'Mamaya', 'button'],
            ['row', 'Small', 'quick reply'], ['row', 'Large', 'quick reply'], ['hint', self::HINT]], $out['rows']);
        $this->assertSame(['continue'], $out['dots'], 'only continue can be connected');
        $this->assertSame([['exit', 'continue', 'continue']], $out['plain'], 'a step without buttons looks the same');

        // A link alone has no tap: no hint.
        $this->assertSame([['exit', 'continue', 'continue'], ['row', 'Site', 'link']], $this->editor($this->flow([self::text('Tingnan po', [self::SITE])]), "return rows('n2');"));
    }

    public function test_S_338_2_1_b_a_row_cannot_be_dragged_from_or_dropped_on_by_mouse_touch_or_keyboard(): void
    {
        $out = $this->editor($this->flow([self::text('Ano po?', [self::ORDER, self::SITE])]), <<<'JS'
            const list = () => E.card('n2').children.filter(c => /^nd-[tn]$/.test(c.className));
            const found = list().length;
            for (const pointerType of ['mouse', 'touch']) for (let i = 0; i < found; i++) {
                // From the row (and its title) to another step.
                for (const from of [list()[i], list()[i].children[0] || list()[i]]) {
                    document.under = E.card('n3');
                    point('pointerdown', from, {pointerType}); point('pointermove', E.card('n3'), {pointerType, clientX: 90, clientY: 90}); point('pointerup', E.card('n3'), {pointerType, clientX: 90, clientY: 90});
                }
                // From a real exit to the row.
                document.under = list()[i].children[0] || list()[i];
                point('pointerdown', E.card('n7').querySelector('.dot'), {pointerType}); point('pointerup', document.under, {pointerType});
            }
            E.add('end'); E.done(); // one real change, so there is something to save
            const rowsOnly = await E.save();
            E.edit('n2');
            const form = !E.$('form-box').className.includes('hidden');
            // The rest of the card still takes a wire, as today.
            E.wire('n7', 'continue', 'n2');
            return {found, form, rowsOnly: rowsOnly.edges, after: (await E.save()).edges};
            JS);

        $this->assertSame(3, $out['found'], 'two rows and the hint');
        $this->assertSame([['from' => 'n1', 'port' => 'next', 'to' => 'n2']], $out['rowsOnly'], 'no wire was made');
        $this->assertTrue($out['form'], 'Enter only opens the step');
        $this->assertContains(['from' => 'n7', 'port' => 'continue', 'to' => 'n2'], $out['after']);
    }

    public function test_S_338_2_1_c_the_form_says_what_a_tap_does_and_warns_about_quick_replies(): void
    {
        $this->assertSame(['none' => [false, false, false], 'link' => [false, false, false], 'button' => [true, false, false], 'on' => [false, true, false], 'off' => [true, false, false],
            'quick' => [true, false, true], 'removed' => [false, false, false]], $this->editor($this->flow([self::text('Ano po?')]), <<<'JS'
            const seen = () => [says('Wait is off: the flow goes on right away. A tap answers a question the customer\'s main flow is waiting on, or starts that flow (their ad group\'s flow, if it has one). It\'s the same in a sequence.'),
                says('In a sequence, this step doesn\'t wait: a tap goes to the customer\'s main flow (their ad group\'s flow, if it has one), not to this step\'s exits.'),
                says('Quick replies can disappear when the next message arrives. If this step goes on right away, use buttons so the customer can still tap them.')];
            const out = {};
            E.edit('n2'); out.none = seen();
            press('+ Button'); E.type(E.control('Type', 1), 'web_url'); out.link = seen();
            E.type(E.control('Type', 1), 'postback'); out.button = seen();
            wait(true); out.on = seen();
            wait(false); out.off = seen();
            press('Remove button'); press('+ Quick reply'); out.quick = seen();
            press('Remove'); out.removed = seen(); // the whole message
            return out;
            JS));
    }

    public function test_S_338_2_1_d_a_duplicated_undone_or_discarded_step_shows_its_rows(): void
    {
        $out = $this->editor($this->flow([self::text('Ano po?', [self::ORDER, self::SITE])], [], ['continue' => 'n3']), <<<'JS'
            E.edit('n2'); E.$('form-duplicate').click();
            const copy = rows('n8'), before = rows('n2');
            E.edit('n2'); press('Remove button'); E.done();
            const removed = rows('n2');
            E.$('undo').click();
            const undone = rows('n2');
            E.$('redo').click();
            const published = JSON.parse(JSON.stringify(await (await fetch('/graph')).json())).graph, plain = global.fetch;
            global.fetch = async (url, o) => o && o.method === 'POST' ? {ok: true, status: 200, json: async () => ({graph: published, version: 9, status: 'published'})} : plain(url, o);
            E.$('discard').click(); await E.settle();
            return {copy, before, removed, undone, discarded: rows('n2')};
            JS);

        $rows = [['exit', 'continue', 'continue'], ['row', 'Order na', 'button'], ['row', 'Site', 'link'], ['hint', self::HINT]];
        $this->assertSame([$rows, $rows, [$rows[0], $rows[2]], $rows, $rows], [$out['copy'], $out['before'], $out['removed'], $out['undone'], $out['discarded']]);
    }

    public function test_S_338_2_3_with_wait_on_the_exits_stay_and_a_link_is_a_row_in_form_order(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER, self::SITE, self::ASK]), self::text('Size?', [], [self::SMALL])], ['wait' => true] + self::SKIP);
        $out = $this->editor($flow, "return {rows: rows('n2'), dots: dots('n2')};");

        $this->assertSame([['exit', 'reply', 'reply'], ['exit', 'tap_ordr0001', 'Order na'], ['row', 'Site', 'link'], ['exit', 'tap_magt0001', 'Magtanong 😊'],
            ['exit', 'tap_size000s', 'Small'], ['exit', 'skipped', 'skipped (no reply in time)']], $out['rows']);
        $this->assertSame(FlowGraph::ports($flow->graph['nodes'][1]), $out['dots'], 'the same exits as the server, in the same order');
    }

    public function test_S_338_2_4_a_button_with_no_title_shows_no_title(): void
    {
        $items = [self::text('Ano po?', [['title' => ''] + self::ORDER, ['title' => '   '] + self::ASK, ['title' => ''] + self::SITE])];

        $this->assertSame([['exit', 'continue', 'continue'], ['row', '(no title)', 'button'], ['row', '(no title)', 'button'], ['row', '(no title)', 'link'], ['hint', self::HINT]],
            $this->editor($this->flow($items), "return rows('n2');"));
        $this->assertSame([['exit', 'reply', 'reply'], ['exit', 'tap_ordr0001', '(no title)'], ['exit', 'tap_magt0001', '(no title)'], ['row', '(no title)', 'link']],
            $this->editor($this->flow($items, ['wait' => true]), "return rows('n2');"));
    }

    public function test_S_338_3_3_done_names_each_wire_it_removed_with_its_step_exit_and_target(): void
    {
        $on = $this->flow([self::text('Ano po?', [self::ORDER, self::ASK])], ['wait' => true] + self::SKIP,
            ['reply' => 'n3', 'tap_ordr0001' => 'n4', 'tap_magt0001' => 'n5', 'skipped' => 'n6']);
        $out = $this->editor($on, <<<'JS'
            const start = note();
            E.edit('n2'); wait(false);
            const form = note(); // nothing is removed before Done
            E.done();
            const done = note(), saved = edges(await E.save(), 'n2');
            E.$('undo').click();
            const undone = note();
            E.$('redo').click();
            return {start, form, done, saved, undone, redone: note()};
            JS);
        $gone = ['Removed wire: n2 "reply" → n3', 'Removed wire: n2 "Order na" → n4', 'Removed wire: n2 "Magtanong 😊" → n5', 'Removed wire: n2 "skipped (no reply in time)" → n6'];
        $this->assertSame([[], [], $gone, [], [], []], [$out['start'], $out['form'], $out['done'], $out['saved'], $out['undone'], $out['redone']]);

        $off = $this->flow([self::text('Ano po?')], [], ['continue' => 'n3']);
        $this->assertSame(['Removed wire: n2 "continue" → n3'], $this->editor($off, "E.edit('n2'); wait(true); E.done(); return note();"));
    }

    public function test_S_338_3_3_b_the_message_lists_only_the_last_done_and_goes_away_on_dismiss_or_discard(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER, self::ASK])], ['wait' => true], ['reply' => 'n3', 'tap_ordr0001' => 'n4']);
        $out = $this->editor($flow, <<<'JS'
            const dismiss = () => E.$('wire-note').querySelectorAll('button').find(b => b.textContent === 'Dismiss')?.click();
            E.edit('n2'); press('Remove button'); E.done();
            const first = note();
            E.edit('n2'); wait(false); E.done();
            const second = note();
            E.$('undo').click();
            E.edit('n2'); wait(false); E.done(); // the same wire again
            const again = note();
            dismiss();
            const dismissed = note();
            E.$('undo').click(); E.$('redo').click();
            const later = note();
            E.$('undo').click(); E.edit('n2'); wait(false); E.done();
            const shown = note(), plain = global.fetch, data = await (await plain('/graph')).json();
            global.fetch = async (url, o) => o && o.method === 'POST' ? {ok: true, status: 200, json: async () => ({graph: data.graph, version: 9, status: 'published'})} : plain(url, o);
            E.$('discard').click(); await E.settle();
            return {first, second, again, dismissed, later, shown, discarded: note(), text: E.$('wire-note').textContent};
            JS);

        $order = 'Removed wire: n2 "Order na" → n4';
        $reply = 'Removed wire: n2 "reply" → n3';
        $this->assertSame([[$order], [$reply], [$reply]], [$out['first'], $out['second'], $out['again']]);
        $this->assertSame([[], []], [$out['dismissed'], $out['later']]);
        $this->assertSame([[$reply], [], ''], [$out['shown'], $out['discarded'], $out['text']]);
    }

    public function test_S_338_3_4_deleting_a_connected_button_removes_and_names_only_its_wire(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER, self::ASK])], ['wait' => true], ['reply' => 'n3', 'tap_ordr0001' => 'n4', 'tap_magt0001' => 'n5']);
        $out = $this->editor($flow, <<<'JS'
            // Renamed and then removed in the same form: the message has the title that was on the card.
            E.edit('n2'); E.type(E.control('Button title'), 'Bili na'); press('Remove button'); E.done();
            return {note: note(), edges: edges(await E.save(), 'n2')};
            JS);

        $this->assertSame(['Removed wire: n2 "Order na" → n4'], $out['note']);
        $this->assertSame(['reply n3', 'tap_magt0001 n5'], $out['edges']);
    }

    public function test_S_338_3_4_b_opening_the_editor_or_a_step_without_a_change_saves_nothing_and_keeps_every_wire(): void
    {
        $plain = fn (array $t) => array_diff_key($t, ['id' => 1]);
        $flows = [
            'wait off' => $this->flow([self::text('Ano po?', [self::ORDER, self::SITE])], [], ['continue' => 'n3']),
            'wait on' => $this->flow([self::text('Ano po?', [self::ORDER, self::ASK])], ['wait' => true] + self::SKIP, ['reply' => 'n3', 'tap_ordr0001' => 'n4', 'tap_magt0001' => 'n5', 'skipped' => 'n6']),
            'saved before buttons had ids' => $this->flow([self::text('Ano po?', [$plain(self::ORDER), $plain(self::SITE)])], ['wait' => true], ['reply' => 'n3']),
        ];
        foreach ($flows as $name => $flow) {
            $before = $flow->fresh()->getAttributes();
            $out = $this->editor($flow, <<<'JS'
                await pause(1000); // longer than the autosave delay
                const opened = puts;
                E.edit('n2'); E.done(); E.edit('n2'); E.$('form-box').className += ' hidden';
                await pause(1000);
                E.$('undo').click(); // nothing to undo
                const same = {puts, note: note(), status: E.$('status').textContent};
                E.add('end'); // one real change, to read the wires that are sent
                return {opened, same, edges: edges(await E.save(), 'n2')};
                JS);
            $this->assertSame([0, ['puts' => 0, 'note' => [], 'status' => '']], [$out['opened'], $out['same']], $name);
            $this->assertSame(array_values(array_map(fn ($e) => $e['port'] . ' ' . $e['to'], array_filter($flow->graph['edges'], fn ($e) => $e['from'] === 'n2'))), $out['edges'], $name);
            $this->assertSame($before, $flow->fresh()->getAttributes(), $name . ': the flow in the database is the same');
        }
    }

    public function test_S_338_3_5_undo_brings_back_a_wire_that_done_removed(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER])], ['wait' => true], ['reply' => 'n3', 'tap_ordr0001' => 'n4']);
        $out = $this->editor($flow, <<<'JS'
            E.edit('n2'); wait(false); E.done();
            const removed = edges(await E.save(), 'n2');
            E.$('undo').click();
            const undone = await E.save();
            return {removed, undone: edges(undone, 'n2'), wait: step(undone, 'n2').config.wait};
            JS);

        $this->assertSame([[], ['reply n3', 'tap_ordr0001 n4'], true], [$out['removed'], $out['undone'], $out['wait']]);
    }

    public function test_S_338_3_6_the_message_is_still_there_after_the_autosave(): void
    {
        $flow = $this->flow([self::text('Ano po?')], [], ['continue' => 'n3']);
        $out = $this->editor($flow, <<<'JS'
            E.edit('n2'); wait(true); E.done();
            await pause(1100); // the autosave runs by itself
            return {puts, status: E.$('status').textContent, note: note()};
            JS);

        $this->assertSame([1, 'Draft saved 10:00', ['Removed wire: n2 "continue" → n3']], [$out['puts'], $out['status'], $out['note']]);
    }

    // ---- S-338.12: the fixes after the independent review ----

    /** Wires can be selected; move() drags a card; post() is the server's answer to Publish, Discard and Restore. */
    private const REVIEW = <<<'JS'
        E.$('del-wire').classList.add('hidden'); // as on the page
        const drawn = () => E.$('wires').children.filter(p => p.attrs['data-from']);
        const pick = (from, to) => { const all = E.$('wires').children; all[all.findIndex(p => p.attrs['data-from'] === from && p.attrs['data-to'] === to) + 1].dispatch('pointerdown'); };
        const picked = () => drawn().filter(p => / sel$/.test(p.className)).map(p => p.attrs['data-from'] + '>' + p.attrs['data-to']);
        const canRemove = () => !E.$('del-wire').className.split(/\s+/).includes('hidden');
        const move = id => { document.under = E.card(id); point('pointerdown', E.card(id)); point('pointermove', E.card(id), {clientX: 95, clientY: 95}); point('pointerup', E.card(id), {clientX: 95, clientY: 95}); };
        const all = note;
        const text = () => E.$('wire-note').textContent;
        const post = async extra => {
            const plain = global.fetch, graph = (await (await answer('/graph')).json()).graph;
            global.fetch = async (url, o) => o && o.method === 'POST' ? {ok: true, status: 200, json: async () => ({graph, version: 9, status: 'published', published_at: '2026-12-01 10:00', ...extra})}
                : url === '/versions' ? {ok: true, status: 200, json: async () => ({versions: [{id: 1, at: '2026-12-01 09:00'}]})} : plain(url, o);
        };
        const undo = (n = 1) => { for (; n; n--) E.$('undo').click(); };

        JS;

    /** Start → n2 (a Condition with these values, one row each) → the wires; n3 to n6 are End steps. */
    private function condition(array $values, array $wires, string $type = 'condition'): ChatbotFlow
    {
        $edges = [['from' => 'n1', 'port' => 'next', 'to' => 'n2']];
        foreach ($wires as $port => $to) $edges[] = ['from' => 'n2', 'port' => $port, 'to' => $to];
        $rows = array_map(fn ($v) => ['variable' => 'status', 'rule' => 'is', 'value' => $v] + ($type === 'condition' ? [] : ['id' => 'row0000' . $v, 'then' => 'exit']), $values);
        $flow = ChatbotFlow::create(['name' => 'Condition ' . random_int(1, 99999), 'graph' => FlowGraph::clean(['nodes' => array_merge([['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => $type, 'config' => ['rows' => $rows]]], array_map(fn ($id) => ['id' => $id, 'type' => 'end'], ['n3', 'n4', 'n5', 'n6'])), 'edges' => $edges])]);
        $flow->forceFill(['published_at' => now()])->save();

        return $flow;
    }

    public function test_S_338_12_1_the_message_never_comes_back_when_it_is_false(): void
    {
        $plain = fn () => $this->flow([self::text('Ano po?')], [], ['continue' => 'n3']);
        $cases = [
            'two Undos, so the wire was not made yet' => [$this->flow([self::text('Ano po?')]), "E.wire('n2', 'continue', 'n3'); E.edit('n2'); wait(true); E.done(); first = all().length; undo(2);"],
            'Undo, then the wire is removed by hand' => [$plain(), "E.edit('n2'); wait(true); E.done(); first = all().length; undo(); pick('n2', 'n3'); E.\$('del-wire').click();"],
            'Undo, then the wire is dragged to another step' => [$plain(), "E.edit('n2'); wait(true); E.done(); first = all().length; undo(); E.wire('n2', 'continue', 'n4');"],
            'Wait off again, then connected elsewhere' => [$plain(), "E.edit('n2'); wait(true); E.done(); first = all().length; E.edit('n2'); wait(false); E.done(); E.wire('n2', 'continue', 'n4');"],
            'a button added, connected and deleted, then Undos' => [$this->flow([self::text('Ano po?')], ['wait' => true]), <<<'JS'
                E.edit('n2'); press('+ Button'); E.type(E.control('Button title'), 'Order na'); E.done();
                E.wire('n2', dots('n2').find(p => p.startsWith('tap_')), 'n3');
                E.edit('n2'); press('Remove button'); E.done(); first = all().length; undo(3);
                JS],
            'over 100 later changes' => [$plain(), "E.edit('n2'); wait(true); E.done(); first = all().length; for (let i = 0; i < 101; i++) E.wire('n7', 'continue', i % 2 ? 'n3' : 'n4');"],
            'the number of a deleted step is used again' => [$plain(), <<<'JS'
                E.edit('n2'); E.$('form-duplicate').click(); E.wire('n8', 'continue', 'n3');
                E.edit('n8'); wait(true); E.done(); first = all().length;
                E.edit('n8'); E.$('form-delete').click(); E.add('end');
                if (!E.card('n8')) throw new Error('n8 was not used again');
                JS],
            'Discard, then Undo' => [$plain(), "await post(); E.edit('n2'); wait(true); E.done(); first = all().length; E.\$('discard').click(); await E.settle(); undo();"],
        ];
        $out = [];
        foreach ($cases as $name => [$flow, $script]) $out[$name] = $this->editor($flow, self::REVIEW . "let first = 0;\n{$script}\nreturn [first, all(), text()];");

        $this->assertSame(array_fill_keys(array_keys($cases), [1, [], '']), $out, 'shown once by Done, and never again');
    }

    public function test_S_338_12_2_the_message_stays_until_the_flow_changes_and_the_first_undo_brings_the_wire_back(): void
    {
        $out = $this->editor($this->flow([self::text('Ano po?')], [], ['continue' => 'n3']), self::REVIEW . <<<'JS'
            await post();
            E.edit('n2'); wait(true); E.done();
            const done = [all(), text().includes('Undo brings it back.')], removed = edges(await E.save(), 'n2');
            const saved = all();
            E.$('publish').click(); E.$('pub-go').click(); await E.settle(); await E.settle();
            const published = [E.$('status').textContent.startsWith('Published'), all()];
            E.edit('n7'); E.done(); // no change
            const same = all();
            undo();
            const undone = [all(), edges(await E.save(), 'n2')];
            E.$('redo').click();
            return {done, removed, saved, published, same, undone, redone: [all(), edges(await E.save(), 'n2')]};
            JS);

        $gone = ['Removed wire: n2 "continue" → n3'];
        $this->assertSame(['done' => [$gone, true], 'removed' => [], 'saved' => $gone, 'published' => [true, $gone], 'same' => $gone, 'undone' => [[], ['continue n3']], 'redone' => [[], []]], $out);
    }

    public function test_S_338_12_3_the_next_change_of_any_kind_clears_the_message_for_good(): void
    {
        $changes = ['move' => "move('n7');", 'connect' => "E.wire('n7', 'continue', 'n4');", 'add' => "E.add('end');", 'edit' => "E.edit('n7'); press('+ Button'); E.done();",
            'duplicate' => "E.edit('n7'); E.\$('form-duplicate').click();", 'delete a step' => "E.edit('n6'); E.\$('form-delete').click();", 'arrange' => "E.\$('arrange').click();",
            'undo' => 'undo();', 'discard' => "E.\$('discard').click(); await E.settle();",
            'restore' => "E.\$('ed').dataset.versionsUrl = '/versions'; E.\$('ed').dataset.restoreUrl = '/flows/1/versions/0/restore'; E.\$('history').click(); await E.settle(); E.\$('hist-list').querySelector('button').click(); await E.settle();"];
        $out = [];
        foreach ($changes as $name => $script) {
            $out[$name] = $this->editor($this->flow([self::text('Ano po?')], [], ['continue' => 'n3']), self::REVIEW . <<<JS
                await post();
                E.edit('n2'); wait(true); E.done();
                const done = all().length;
                {$script}
                const now = all();
                undo(); const back = all();
                E.$('redo').click();
                return [done, now, back, all()];
                JS);
        }

        $this->assertSame(array_fill_keys(array_keys($changes), [1, [], [], []]), $out);
    }

    /** Changed by spec 340: every row keeps its own wire, so the removed wire is the deleted row's and no warning is needed. */
    public function test_S_338_12_4_a_condition_names_only_the_deleted_rows_wire_and_never_says_that_rows_moved(): void
    {
        $gone = fn (string $row, string $to) => ["Removed wire: n2 \"status is {$row}\" → {$to}"];
        $row = "const row = n => E.body().querySelectorAll('button').filter(b => b.textContent === 'Remove')[n].click();\n";
        $three = ['row_1' => 'n3', 'row_2' => 'n4', 'row_3' => 'n5', 'no' => 'n6'];
        $cases = [
            'a row above others' => [$three, 'row(0);', $gone('a', 'n3')],
            'the same, and no wire removed' => [['row_2' => 'n4'], 'row(0);', []],
            'the last row' => [$three, 'row(2);', $gone('c', 'n5')],
            'a row above others, and a new one at the end' => [$three, "row(0); press('+ Row');", $gone('a', 'n3')],
            'a new row moves into a deleted row\'s place' => [$three, "press('+ Row'); row(2);", $gone('c', 'n5')],
            'only a new row added and deleted' => [$three, "press('+ Row'); row(3);", []],
            'a changed text' => [$three, "E.type(E.control('Value (contains any of: one per line or comma)'), 'x');", []],
        ];
        $out = [];
        $want = [];
        foreach ($cases as $name => [$wires, $script, $lines]) {
            $out[$name] = $this->editor($this->condition(['a', 'b', 'c'], $wires), self::REVIEW . $row . "E.edit('n2'); {$script} E.done(); return [all(), text().includes('moved up'), text().includes('Its exit is gone. Undo brings it back.')];");
            $want[$name] = [$lines, false, $lines !== []];
        }
        $this->assertSame($want, $out);

        // Cancel: nothing was deleted.
        $this->assertSame([], $this->editor($this->condition(['a', 'b', 'c'], $three), self::REVIEW . $row . "E.edit('n2'); row(0); E.edit('n2'); E.done(); return all();"));
    }

    /** Changed by spec 340: the last row, the only deleted row whose request is still the same as before (S-340.5 has the others). */
    public function test_S_338_12_4_b_the_saved_request_for_a_deleted_condition_row_is_byte_for_byte_as_before(): void
    {
        $out = $this->editor($this->condition(['a', 'b', 'c'], ['row_1' => 'n3', 'row_2' => 'n4', 'row_3' => 'n5', 'no' => 'n6']), self::REVIEW . <<<'JS'
            let body = null;
            const plain = global.fetch;
            global.fetch = (url, o) => { if (o && o.body) body = o.body; return plain(url, o); };
            const data = await (await answer('/graph')).json(), g = data.graph;
            g.nodes.forEach(n => n.config = Array.isArray(n.config) ? {} : n.config);
            step(g, 'n2').config.rows.pop();
            g.edges = g.edges.filter(e => e.port !== 'row_3');
            E.edit('n2'); E.body().querySelectorAll('button').filter(b => b.textContent === 'Remove').pop().click(); E.done(); await E.save();
            return [body, JSON.stringify({graph: g, version: data.version, overwrite: false})];
            JS);

        $this->assertSame($out[1], $out[0]);
        $this->assertStringContainsString('"port":"row_1","to":"n3"', $out[0]);
    }

    public function test_S_338_12_5_condition_set_exits_keep_their_wires_so_it_never_says_that_rows_moved(): void
    {
        $out = $this->editor($this->condition(['a', 'b', 'c'], ['exit_row0000a' => 'n3', 'exit_row0000b' => 'n4', 'exit_row0000c' => 'n5', 'no' => 'n6'], 'condition_set'), self::REVIEW . <<<'JS'
            E.edit('n2'); E.body().querySelectorAll('button').find(b => b.textContent === 'Remove').click(); E.done();
            return [all(), text(), edges(await E.save(), 'n2')];
            JS);

        $this->assertSame([['Removed wire: n2 "status is a" → n3'], 'Removed wire: n2 "status is a" → n3Its exit is gone. Undo brings it back.Dismiss', ['exit_row0000b n4', 'exit_row0000c n5', 'no n6']], $out);
    }

    public function test_S_338_12_6_no_other_wire_becomes_selected_when_the_list_of_wires_changes(): void
    {
        $out = [];
        foreach (['Done' => "E.edit('n2'); wait(true); E.done();", 'connect' => "E.wire('n1', 'next', 'n7');", 'delete a step' => "E.edit('n3'); E.\$('form-delete').click();"] as $name => $change) {
            $out[$name] = $this->editor($this->flow([self::text('Ano po?')], [], ['continue' => 'n3']), self::REVIEW . <<<JS
                E.wire('n7', 'continue', 'n4');
                pick('n2', 'n3');
                const before = [picked(), canRemove()];
                {$change}
                const after = [picked(), canRemove()];
                E.$('del-wire').click(); // a click that still arrives
                return [before, after, drawn().some(p => p.attrs['data-from'] === 'n7' && p.attrs['data-to'] === 'n4')];
                JS);
        }

        $this->assertSame(array_fill_keys(['Done', 'connect', 'delete a step'], [[['n2>n3'], true], [[], false], true]), $out);
    }

    public function test_S_338_12_7_the_message_about_removed_buttons_stays_after_text_is_changed_to_image(): void
    {
        $out = $this->editor($this->flow([self::text('Ano po?', [self::ORDER])]), <<<'JS'
            const gone = 'Buttons removed: an Image link can have quick replies only.', type = () => E.control('Type');
            E.edit('n2'); E.type(type(), 'image');
            const image = [says(gone), E.body().querySelectorAll('input').some(i => i.attrs['aria-label'] === 'Button title')];
            E.type(type(), 'text');
            return {image, back: says(gone)};
            JS);

        $this->assertSame(['image' => [true, false], 'back' => false], $out);
    }

    public function test_S_338_12_8_the_screen_reader_message_is_written_only_when_its_text_changes(): void
    {
        // Rows 1 and 2 have the same text and step, so deleting each of them says the same.
        $out = $this->editor($this->condition(['a', 'a', 'b', 'c'], ['row_2' => 'n3', 'no' => 'n6']), self::REVIEW . <<<'JS'
            const box = E.$('wire-note'), write = box.replaceChildren;
            let writes = 0;
            box.replaceChildren = function (...a) { writes++; return write.apply(this, a); };
            const out = [], done = () => { E.edit('n2'); E.body().querySelectorAll('button').find(b => b.textContent === 'Remove').click(); E.done(); out.push(writes); };
            E.wire('n2', 'row_1', 'n3'); move('n4'); out.push(writes); // no message: nothing is written
            E.wire('n2', 'row_1', 'n3'); done(); // the message
            await E.save(); E.edit('n3'); E.done(); out.push(writes); // the same flow
            done(); // the same text again
            move('n4'); out.push(writes); // cleared
            move('n5'); out.push(writes);
            return [out, all()];
            JS);

        $this->assertSame([[0, 1, 1, 1, 2, 2], []], $out);
    }

    public function test_S_338_12_9_a_new_page_with_an_old_script_says_reload_and_never_saves(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER])], [], ['continue' => 'n3']);
        $html = $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent();
        $data = $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json();
        $out = [];
        foreach (['no cardRows' => 'delete ChatbotButtons.cardRows;', 'no droppedWires' => 'delete ChatbotButtons.droppedWires;', 'no script' => 'delete globalThis.ChatbotButtons;'] as $name => $old) {
            $out[$name] = $this->node('globalThis.self = globalThis; require(' . json_encode(public_path('js/chatbot-buttons.js')) . "); {$old}\n"
                . 'const {open} = require(' . json_encode(base_path('tests/js/flow-editor.cjs')) . ");\n(async () => {\n"
                . 'const E = await open(' . json_encode($html) . ', ' . json_encode(public_path('js/chatbot-buttons.js')) . ', ' . json_encode($data) . ");\n" . self::HELPERS . <<<'JS'
                    process.on('unhandledRejection', () => {}); // the same, in its async handlers
                    const attempt = f => { try { f(); } catch (e) { /* the old page throws here */ } };
                    const start = E.card('n1');
                    if (start) attempt(() => { document.under = start; point('pointerdown', start); point('pointermove', start, {clientX: 95, clientY: 95}); point('pointerup', start, {clientX: 95, clientY: 95}); });
                    attempt(() => E.add('end')); attempt(() => E.$('arrange').click()); attempt(() => E.$('undo').click()); attempt(() => E.$('save-draft').click());
                    attempt(() => E.$('c-overwrite').click()); attempt(() => E.$('publish').click()); attempt(() => E.$('pub-go').click()); attempt(() => E.$('discard').click());
                    await pause(1100); // longer than the autosave delay
                    process.stdout.write(JSON.stringify([E.$('old-script').textContent, E.$('world').querySelectorAll('.nd').length, puts]), () => process.exit(0));
                    })().catch(e => { console.error(e && e.stack || e); process.exit(1); });
                    JS);
        }

        $this->assertSame(array_fill_keys(['no cardRows', 'no droppedWires', 'no script'], ['The editor was updated. Reload this page to continue.', 0, 0]), $out);
    }

    /** The notes about taps, checked against the real runner. A stored tap doesn't say which message it came from, so a tap on a sequence message is this same row. */
    public function test_S_338_12_10_a_tap_starts_or_answers_the_flow_of_the_customers_ad_group_or_else_the_pages(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php', 'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php', 'database/migrations/2025_07_15_232022_create_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_222429_add_headline_and_body_to_ads_manager_reports_table.php', 'database/migrations/2026_05_22_140000_create_ad_catalog_table.php']]);
        config(['services.chatbot.replies_enabled' => true, 'services.botcake.async_sends' => false]);
        \Illuminate\Support\Facades\Http::fake(['https://botcake.io/*' => \Illuminate\Support\Facades\Http::response(['success' => true])]);
        $this->travelTo('2026-10-20 10:00:00');
        $this->page('Page P', '1001');
        $main = function (string $name): ChatbotFlow {
            $send = fn (string $id, string $text, bool $wait = false) => ['id' => $id, 'type' => 'send', 'config' => ['items' => [self::text($text)], 'wait' => $wait]];
            $flow = ChatbotFlow::create(['name' => $name, 'graph' => FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start'], $send('n2', $name . ' question', true), $send('n3', $name . ' answer')],
                'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'reply', 'to' => 'n3']]])]);
            $flow->forceFill(['published_at' => now()])->save();

            return $flow;
        };
        app(\App\Services\Chatbot\ChatbotPage::class)->link('Page P', $main('Page'));
        $groups = app(\App\Services\Chatbot\AdGroups::class);
        $groups->setMode('Page P', true);
        $groups->save('Page P', null, 'Own flow', ['111'], ['flow_id' => (string) $main('Group')->id]);
        $groups->save('Page P', null, 'No flow of its own', ['222'], ['price' => '99']);
        $taps = function (string $ad, string $psid): array {
            for ($i = 0; $i < 2; $i++) {
                $chat = \App\Models\BotcakeChat::create(['page_id' => '1001', 'page_name' => 'Page P', 'psid' => $psid, 'name' => 'Ana', 'message' => 'Order na', 'received_at' => now(),
                    'payload' => ['source' => 'gateway', 'postback' => 'ORDER_NA'] + ($ad !== '' ? ['ad_id' => $ad] : [])]);
                $this->assertSame('done', app(\App\Services\Chatbot\ChatbotRunner::class)->handle($chat->id));
                $this->travel(5)->seconds();
            }

            return \App\Models\ChatbotReply::where('psid', $psid)->where('kind', 'send')->orderBy('id')->get()->map(fn ($r) => $r->content[0]['text'])->all();
        };

        // The first tap starts the flow, and the second answers the question it's waiting on.
        $this->assertSame(['Group question', 'Group answer'], $taps('111', '7001'));
        $this->assertSame(['Page question', 'Page answer'], $taps('222', '7002'));
        $this->assertSame(['Page question', 'Page answer'], $taps('', '7003'));
    }

    /**
     * A click as the browser does it: the press moves the focus, so the field that was typed in fires its change event; the
     * click only happens when the control under the release is the same one that was pressed, and it's on at both moments.
     */
    private const MOUSE = <<<'JS'
        let typedIn = null;
        const off = b => b.disabled || 'disabled' in b.attrs;
        const button = (text, n = 0) => () => E.body().querySelectorAll('button').filter(b => b.textContent === text)[n];
        const field = (name, n = 0) => E.body().querySelectorAll('input').concat(E.body().querySelectorAll('select')).filter(x => x.attrs['aria-label'] === name)[n];
        const area = n => E.body().querySelectorAll('textarea')[n];
        const titles = name => E.body().querySelectorAll('input').filter(x => x.attrs['aria-label'] === name).map(x => x.value);
        const write = (control, value) => { control.focus(); control.dispatch('focus'); control.value = value; control.dispatch('input'); typedIn = control; };
        const leave = () => { const was = typedIn; typedIn = null; if (was) was.dispatch('change'); };
        const mouse = find => {
            const down = find(), wasOff = off(down);
            leave();
            if (find() !== down || wasOff || off(down)) return 'lost';
            down.focus(); down.click();
            return 'clicked';
        };

        JS;

    /** Two messages: "Order na" and the link "Site" on the first, the quick reply "Small" on the last. */
    private function typing(): ChatbotFlow
    {
        return $this->flow([self::text('Ano po?', [self::ORDER, self::SITE]), self::text('Size?', [], [self::SMALL])]);
    }

    public function test_S_338_11_1_the_first_click_on_add_button_works_right_after_typing_in_any_field(): void
    {
        foreach (['title' => "write(field('Button title'), 'Bili na')", 'payload' => "write(field('Payload'), 'BILI')", 'link' => "write(field('Link (https://)'), 'https://new.example.test/')",
            'message text' => "write(area(0), 'Ano po ang order?')", 'a title made empty' => "write(field('Button title'), '')",
            'the title of another message' => "write(field('Quick reply title'), 'Maliit')"] as $where => $type) {
            $out = $this->editor($this->typing(), self::MOUSE . "E.edit('n2'); {$type}; const click = mouse(button('+ Button')); return {click, titles: titles('Button title')};");
            $this->assertSame('clicked', $out['click'], $where);
            $this->assertCount(3, $out['titles'], $where . ': one more button, once');
        }
    }

    public function test_S_338_11_2_the_first_click_on_add_quick_reply_works_right_after_typing_in_any_field(): void
    {
        foreach (['title' => "write(field('Quick reply title'), 'Maliit')", 'payload' => "write(field('Payload', 1), 'MALIIT')", 'message text' => "write(area(1), 'Anong size?')",
            'the message above' => "write(area(0), 'Ano po ang order?')"] as $where => $type) {
            $out = $this->editor($this->typing(), self::MOUSE . "E.edit('n2'); {$type}; const click = mouse(button('+ Quick reply', 1)); return {click, titles: titles('Quick reply title')};");
            $this->assertSame('clicked', $out['click'], $where);
            $this->assertCount(2, $out['titles'], $where . ': one more quick reply, once');
        }
    }

    public function test_S_338_11_3_the_first_click_on_remove_works_right_after_typing_and_removes_only_that_one(): void
    {
        $out = $this->editor($this->typing(), self::MOUSE . <<<'JS'
            E.edit('n2');
            write(field('Button title'), 'Bili na');
            const other = mouse(button('Remove button', 1)), kept = titles('Button title');
            write(area(0), 'Ano po ang order?');
            const last = mouse(button('Remove button')), none = titles('Button title');
            write(field('Quick reply title'), 'Maliit');
            const quick = mouse(button('Remove quick reply'));
            E.done();
            return {other, kept, last, none, quick, items: step(await E.save(), 'n2').config.items};
            JS);

        $this->assertSame(['clicked', ['Bili na'], 'clicked', [], 'clicked'], [$out['other'], $out['kept'], $out['last'], $out['none'], $out['quick']]);
        $this->assertSame([['type' => 'text', 'value' => 'Ano po ang order?'], ['type' => 'text', 'value' => 'Size?']], $out['items']);
    }

    public function test_S_338_11_4_the_type_list_stays_under_the_press_and_keeps_the_focus_when_it_changes(): void
    {
        $out = $this->editor($this->typing(), self::MOUSE . <<<'JS'
            E.edit('n2');
            const type = () => field('Button type'), down = type(), fields = () => E.body().querySelectorAll('input').map(x => x.attrs['aria-label']).filter(x => x === 'Payload' || x === 'Link (https://)');
            write(field('Button title'), 'Bili na'); leave();
            const pressed = type() === down;
            const change = v => { down.focus(); down.value = v; down.dispatch('input'); down.dispatch('change'); };
            change('web_url');
            const link = {same: type() === down, focus: document.activeElement === down, fields: fields()};
            write(field('Link (https://)'), 'https://new.example.test/'); leave();
            change('postback');
            const back = {same: type() === down, focus: document.activeElement === down, fields: fields(), payload: field('Payload').value};
            write(field('Button title'), 'Order po'); // the payload follows the title again
            const follows = field('Payload').value;
            E.done();
            return {pressed, link, back, follows, button: step(await E.save(), 'n2').config.items[0].buttons[0]};
            JS);

        $this->assertTrue($out['pressed'], 'the list that was pressed is still there after the title was typed');
        $this->assertSame(['same' => true, 'focus' => true, 'fields' => ['Link (https://)', 'Link (https://)', 'Payload']], $out['link']);
        $this->assertSame(['same' => true, 'focus' => true, 'fields' => ['Payload', 'Link (https://)', 'Payload'], 'payload' => 'BILI_NA'], $out['back']);
        $this->assertSame('ORDER_PO', $out['follows']);
        $this->assertEquals(['title' => 'Order po', 'type' => 'postback', 'payload' => 'ORDER_PO', 'id' => 'ordr0001'], $out['button']);
    }

    public function test_S_338_11_4_b_the_payload_follows_the_title_by_the_same_rule_as_before(): void
    {
        $out = $this->editor($this->typing(), self::MOUSE . <<<'JS'
            E.edit('n2');
            const out = {}, title = v => { write(field('Button title'), v); leave(); return field('Payload').value; }, payload = v => { write(field('Payload'), v); leave(); };
            out.follows = title('Bili na');
            payload('MINE'); out.own = title('Order po');
            payload(''); out.emptied = title('Sige po');
            payload('OTHER'); payload('SIGE_PO'); out.same = title('Tara na');
            return out;
            JS);

        $this->assertSame(['follows' => 'BILI_NA', 'own' => 'MINE', 'emptied' => 'SIGE_PO', 'same' => 'TARA_NA'], $out);
    }

    public function test_S_338_11_5_one_click_never_adds_or_removes_twice_even_on_a_control_that_is_gone(): void
    {
        $out = $this->editor($this->typing(), self::MOUSE . <<<'JS'
            E.edit('n2');
            const errors = [];
            const fire = (b, n) => { for (let i = 0; i < n; i++) try { b.dispatch('click'); } catch (e) { errors.push(e.message); } };
            const remove = button('Remove button')();
            fire(remove, 2);
            const removed = titles('Button title');
            mouse(button('+ Button'));
            const one = titles('Button title').length, add = button('+ Button')();
            fire(add, 1); // the third and last
            const three = titles('Button title').length;
            fire(add, 1); // at the limit, and on the same control
            const most = titles('Button title').length, quick = button('Remove quick reply')();
            fire(quick, 2);
            E.done();
            return {removed, one, three, most, errors, quick: step(await E.save(), 'n2').config.items[1]};
            JS);

        $this->assertSame([['Site'], 2, 3, 3, []], [$out['removed'], $out['one'], $out['three'], $out['most'], $out['errors']]);
        $this->assertSame(['type' => 'text', 'value' => 'Size?'], $out['quick']);
    }

    public function test_S_338_11_6_the_640_limit_is_current_at_the_click_after_typing_or_a_variable(): void
    {
        $out = $this->editor($this->flow([self::text('Ano po?')]), self::MOUSE . <<<'JS'
            E.edit('n2');
            const why = () => says('A message with buttons can have at most 640 characters.'), state = () => [off(button('+ Button')()), why(), titles('Button title').length];
            write(area(0), 'x'.repeat(641));
            const typed = state(), over = mouse(button('+ Button'));
            button('+ Button')().dispatch('click'); // a click that still arrives is checked again
            const after = state();
            write(area(0), 'x'.repeat(635));
            const shorter = state();
            E.$('vars').querySelectorAll('button')[0].click(); // the first variable, put in the text: over the limit again
            const variable = [area(0).value.length > 640, ...state()];
            write(area(0), 'x'.repeat(640));
            return {typed, over, after, shorter, variable, works: mouse(button('+ Button')), last: titles('Button title').length};
            JS);

        $this->assertSame([[true, true, 0], 'lost', [true, true, 0], [false, false, 0]], [$out['typed'], $out['over'], $out['after'], $out['shorter']]);
        $this->assertSame([true, true, true, 0], $out['variable']);
        $this->assertSame(['clicked', 1], [$out['works'], $out['last']], 'exactly 640: the first click works');
    }

    public function test_S_338_11_7_the_focus_goes_to_the_new_title_and_never_to_another_button_or_text_after_a_remove(): void
    {
        $out = $this->editor($this->typing(), self::MOUSE . <<<'JS'
            E.edit('n2');
            const at = () => { const a = document.activeElement; return a && [a.tagName, a.attrs['aria-label'] ?? '', a.value ?? '']; };
            mouse(button('+ Button'));
            const added = [...at(), document.activeElement === field('Button title', 2)];
            mouse(button('+ Quick reply', 1));
            const quick = [...at(), document.activeElement === field('Quick reply title', 1)];
            mouse(button('Remove button', 2));
            return {added, quick, removed: at().slice(0, 2), tab: document.activeElement.attrs.tabindex};
            JS);

        $this->assertSame([['INPUT', 'Button title', '', true], ['INPUT', 'Quick reply title', '', true]], [$out['added'], $out['quick']]);
        $this->assertSame([['DIV', 'Buttons and quick replies'], '-1'], [$out['removed'], $out['tab']]);
    }

    public function test_S_338_11_8_the_notes_change_while_typing_so_nothing_moves_when_the_field_is_left(): void
    {
        $out = $this->editor($this->typing(), self::MOUSE . <<<'JS'
            E.edit('n2');
            const body = () => E.body().querySelectorAll('p').filter(p => !E.hidden(p)).map(p => p.textContent).join('|'), out = {};
            const step = (name, control, value) => { const before = body(); write(control(), value); const typed = body(); leave(); out[name] = [typed !== before, typed === body()]; };
            step('empty title', () => field('Button title'), '');
            step('title again', () => field('Button title'), 'Order na');
            step('empty payload', () => field('Payload'), '');
            step('wrong link', () => field('Link (https://)'), 'http://shop.example.test/');
            step('empty text', () => area(0), '');
            step('empty quick title', () => field('Quick reply title'), '');
            return out;
            JS);

        foreach ($out as $name => $result) $this->assertSame([true, true], $result, $name . ': the note changes while typing, and leaving the field changes nothing');
        $this->assertCount(6, $out);
    }
}

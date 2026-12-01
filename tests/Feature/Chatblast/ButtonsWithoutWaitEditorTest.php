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
    private const HINT = 'A tap answers a question the page\'s main flow is waiting on, or starts that flow.';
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
            const seen = () => [says('Wait is off: the flow goes on right away. A tap answers a question the page\'s main flow is waiting on, or starts that flow. It\'s the same in a sequence.'),
                says('In a sequence, this step doesn\'t wait: a tap goes to the page\'s main flow, not to this step\'s exits.'),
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
        $this->assertSame([[], [], $gone, [], [], $gone], [$out['start'], $out['form'], $out['done'], $out['saved'], $out['undone'], $out['redone']]);

        $off = $this->flow([self::text('Ano po?')], [], ['continue' => 'n3']);
        $this->assertSame(['Removed wire: n2 "continue" → n3'], $this->editor($off, "E.edit('n2'); wait(true); E.done(); return note();"));
    }

    public function test_S_338_3_3_b_the_message_lists_every_removal_once_and_goes_away_on_dismiss_or_discard(): void
    {
        $flow = $this->flow([self::text('Ano po?', [self::ORDER, self::ASK])], ['wait' => true], ['reply' => 'n3', 'tap_ordr0001' => 'n4']);
        $out = $this->editor($flow, <<<'JS'
            const dismiss = () => E.$('wire-note').querySelectorAll('button').find(b => b.textContent === 'Dismiss')?.click();
            E.edit('n2'); press('Remove button'); E.done();
            E.edit('n2'); wait(false); E.done();
            const both = note();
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
            return {both, again, dismissed, later, shown, discarded: note(), text: E.$('wire-note').textContent};
            JS);

        $order = 'Removed wire: n2 "Order na" → n4';
        $reply = 'Removed wire: n2 "reply" → n3';
        $this->assertSame([$order, $reply], $out['both']);
        $this->assertSame([$order, $reply], $out['again']);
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
}

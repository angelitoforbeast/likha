<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowEngine;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TestOutbox;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Spec 340: deleting a row of a Condition step leaves every other row on its own wire. The page's own script runs in node
 * (tests/js/flow-editor.cjs) on the real page and the real JSON of /graph; the saves, versions and runs use the real server
 * code. All flows are made up. Without node: "skipped: node not found", which is not a pass.
 */
class ConditionWiresEditorTest extends ChatblastTestCase
{
    private const COLORS = ['red', 'blue', 'green'];
    private const WIRES = ['row_1' => 'n3', 'row_2' => 'n4', 'row_3' => 'n5', 'no' => 'n6'];

    private static ?bool $node = null;

    /**
     * answers(): each row's text and the steps its exit goes to ("-" = none), then "no", then how many wires leave the step.
     * So a wire on a wrong row, a lost wire, a second wire and a wire on no row all show.
     */
    private const HELPERS = <<<'JS'
        let body = null, puts = 0;
        const answer = global.fetch;
        global.fetch = (url, o) => { if (o && o.body) { puts++; body = o.body; } return answer(url, o); };
        const VALUE = 'Value (contains any of: one per line or comma)';
        const button = (text, n) => E.body().querySelectorAll('button').filter(b => b.textContent === text)[n].click();
        const remove = n => button('Remove', n);
        const value = (n, text) => E.type(E.control(VALUE, n), text);
        const add = text => { button('+ Row', 0); value(E.body().querySelectorAll('textarea').length - 1, text); };
        const step = (g, id = 'n2') => g.nodes.find(n => n.id === id);
        const answers = (g, id = 'n2') => {
            const out = g.edges.filter(e => e.from === id), to = p => out.filter(e => e.port === p).map(e => e.to).join('+') || '-';
            return [...(step(g, id).config.rows || []).map((r, i) => r.value + ' ' + to('row_' + (i + 1))), 'no ' + to('no'), out.length + ' wires'];
        };
        const note = () => E.$('wire-note').querySelectorAll('.wire-gone').map(x => x.textContent);
        const said = () => E.$('wire-note').textContent;
        // The server's answer to Discard and Restore is this graph, sent when "wait" is done.
        const serve = (graph, wait = Promise.resolve()) => {
            const plain = global.fetch;
            E.$('ed').dataset.versionsUrl = '/versions'; E.$('ed').dataset.restoreUrl = '/flows/1/versions/0/restore'; E.$('ed').dataset.discardUrl = '/discard';
            global.fetch = async (url, o) => o && o.method === 'POST' ? (await wait, {ok: true, status: 200, json: async () => ({graph: JSON.parse(JSON.stringify(graph)), version: 9, status: 'published'})})
                : url === '/versions' ? {ok: true, status: 200, json: async () => ({versions: [{id: 1, at: '2026-12-01 09:00'}]})} : plain(url, o);
        };
        const loaded = async () => { const d = await (await answer('/graph')).json(); d.graph.nodes.forEach(n => n.config = Array.isArray(n.config) ? {} : n.config); return d; };
        // The graph that is sent, or the loaded one when there is nothing to send.
        const current = async () => (await E.save()) || (await loaded()).graph;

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
        Http::preventStrayRequests();
        $this->actingAs($this->user());
    }

    /** Start → n2 (a Condition with these values, one row each) → the wires, in this order; n3 to n6 each send their own text. */
    private static function graph(array $values = self::COLORS, array $wires = self::WIRES): array
    {
        $edges = [['from' => 'n1', 'port' => 'next', 'to' => 'n2']];
        foreach ($wires as $port => $to) $edges[] = ['from' => 'n2', 'port' => $port, 'to' => $to];
        $rows = array_map(fn ($v) => ['variable' => 'last_input', 'rule' => 'contains', 'value' => $v], $values);
        $send = fn (string $id, string $text) => ['id' => $id, 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => $text]]]];

        return ['nodes' => [['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'condition', 'config' => ['rows' => $rows]],
            $send('n3', 'The red answer'), $send('n4', 'The blue answer'), $send('n5', 'The green answer'), $send('n6', 'No match')], 'edges' => $edges];
    }

    private function flow(array $values = self::COLORS, array $wires = self::WIRES): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => 'Made-up ' . random_int(1, 99999), 'graph' => FlowGraph::clean(self::graph($values, $wires))]);
        $flow->forceFill(['published_at' => now()])->save(); // not fillable; Discard needs a published flow

        return $flow;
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

    /** The editor's own save request after $script goes to the real save route; returns the flow as it is now. */
    private function save(ChatbotFlow $flow, string $script): ChatbotFlow
    {
        $body = $this->editor($flow, $script . "\nawait E.save();\nreturn body;");
        $this->assertIsString($body, 'the editor sent a save request');
        $this->putJson("/chatbot/flows/{$flow->id}/graph", json_decode($body, true))->assertOk();

        return $flow->fresh();
    }

    /** The same as answers() in the editor, for a graph in the database. */
    private static function answers(array $graph): array
    {
        $out = array_filter($graph['edges'], fn ($e) => $e['from'] === 'n2');
        $to = fn (string $port) => implode('+', array_column(array_filter($out, fn ($e) => $e['port'] === $port), 'to')) ?: '-';
        $rows = array_column($graph['nodes'], 'config', 'id')['n2']['rows'];

        return array_merge(array_map(fn ($r, $i) => $r['value'] . ' ' . $to('row_' . ($i + 1)), $rows, array_keys($rows)), ['no ' . $to('no'), count($out) . ' wires']);
    }

    /** What the real engine sends to a customer who says this, on the published graph. */
    private function sent(ChatbotFlow $flow, string $input): array
    {
        $run = new FlowRun($flow->id, $flow->fresh()->graph, 'Page Uno', '1001', [], new CustomerFields(1001, 7001), null, $input, 'Ana Cruz', '2026-12-01 10:00');
        $run = app(FlowEngine::class)->run($run, new TestOutbox());
        $this->assertNull($run->stopped);

        return array_map(fn ($s) => $s['messages'][0]['text'], $run->sends);
    }

    // ---- S-340.1: every remaining row keeps its own wire ----

    public static function deletes(): array
    {
        $all = self::WIRES;

        return [
            'the first' => [self::COLORS, $all, 'remove(0);', ['blue n4', 'green n5', 'no n6', '3 wires']],
            'the middle' => [self::COLORS, $all, 'remove(1);', ['red n3', 'green n5', 'no n6', '3 wires']],
            'the last' => [self::COLORS, $all, 'remove(2);', ['red n3', 'blue n4', 'no n6', '3 wires']],
            'all of them' => [self::COLORS, $all, 'remove(0); remove(0); remove(0);', ['no n6', '1 wires']],
            'two next to each other' => [self::COLORS, $all, 'remove(0); remove(0);', ['green n5', 'no n6', '2 wires']],
            'two, the last one first' => [self::COLORS, $all, 'remove(2); remove(0);', ['blue n4', 'no n6', '2 wires']],
            'the wires saved in another order' => [self::COLORS, ['no' => 'n6', 'row_3' => 'n5', 'row_1' => 'n3', 'row_2' => 'n4'], 'remove(0);', ['blue n4', 'green n5', 'no n6', '3 wires']],
            'add, then delete the first' => [self::COLORS, $all, "add('new'); remove(0);", ['blue n4', 'green n5', 'new -', 'no n6', '3 wires']],
            'add, then delete the new one' => [self::COLORS, $all, "add('new'); remove(3);", ['red n3', 'blue n4', 'green n5', 'no n6', '4 wires']],
            'add, delete and add again' => [self::COLORS, $all, "add('one'); remove(1); add('two'); remove(2);", ['red n3', 'green n5', 'two -', 'no n6', '3 wires']],
            'a changed text, then delete another row' => [self::COLORS, $all, "value(1, 'navy'); remove(0);", ['navy n4', 'green n5', 'no n6', '3 wires']],
            'a row gets the text of the deleted row' => [self::COLORS, $all, "value(1, 'red'); remove(0);", ['red n4', 'green n5', 'no n6', '3 wires']],
            'rows with the same text, the first' => [['same', 'same', 'same'], $all, 'remove(0);', ['same n4', 'same n5', 'no n6', '3 wires']],
            'rows with the same text, the middle' => [['same', 'same', 'same'], $all, 'remove(1);', ['same n3', 'same n5', 'no n6', '3 wires']],
            'rows with no text' => [['', '', ''], $all, 'remove(1);', [' n3', ' n5', 'no n6', '3 wires']],
            'a row with no wire stays without one' => [self::COLORS, ['row_1' => 'n3', 'row_3' => 'n5', 'no' => 'n6'], 'remove(0);', ['blue -', 'green n5', 'no n6', '2 wires']],
            'only the deleted row had a wire' => [self::COLORS, ['row_1' => 'n3'], 'remove(0);', ['blue -', 'green -', 'no -', '0 wires']],
            'the deleted row had no wire' => [self::COLORS, ['row_2' => 'n4', 'row_3' => 'n5', 'no' => 'n6'], 'remove(0);', ['blue n4', 'green n5', 'no n6', '3 wires']],
            'two wires to the same step stay' => [self::COLORS, ['row_1' => 'n3', 'row_2' => 'n4', 'row_3' => 'n4', 'no' => 'n4'], 'remove(0);', ['blue n4', 'green n4', 'no n4', '3 wires']],
            'the deleted row and another had the same step' => [self::COLORS, ['row_1' => 'n3', 'row_2' => 'n3', 'row_3' => 'n5'], 'remove(0);', ['blue n3', 'green n5', 'no -', '2 wires']],
            'no match is not connected' => [self::COLORS, ['row_1' => 'n3', 'row_2' => 'n4', 'row_3' => 'n5'], 'remove(1);', ['red n3', 'green n5', 'no -', '2 wires']],
            'only no match is connected' => [self::COLORS, ['no' => 'n6'], 'remove(1);', ['red -', 'green -', 'no n6', '1 wires']],
        ];
    }

    #[DataProvider('deletes')]
    public function test_S_340_1_1_every_remaining_row_keeps_its_own_wire(array $values, array $wires, string $script, array $want): void
    {
        $this->assertSame($want, $this->editor($this->flow($values, $wires), "E.edit('n2'); {$script} E.done(); return answers(await current());"));
    }

    public function test_S_340_1_2_with_20_rows_row_1_and_rows_10_to_19_are_not_mixed_up(): void
    {
        $values = array_map(fn ($i) => "v{$i}", range(1, 20));
        $wires = [];
        foreach ($values as $i => $v) $wires['row_' . ($i + 1)] = 'n' . (3 + $i % 4);
        // Deletes v1 and v12; the two new rows are numbers 19 and 20 again.
        $out = $this->editor($this->flow($values, $wires), "E.edit('n2'); remove(11); remove(0); add('new 1'); add('new 2'); E.done(); return answers(await E.save());");

        $want = [];
        foreach ($values as $i => $v) if (!in_array($v, ['v1', 'v12'], true)) $want[] = $v . ' n' . (3 + $i % 4);
        $this->assertSame([...$want, 'new 1 -', 'new 2 -', 'no -', '18 wires'], $out);
    }

    public function test_S_340_1_3_the_card_shows_each_wire_on_its_own_row_and_a_second_edit_is_right_too(): void
    {
        $out = $this->editor($this->flow(), <<<'JS'
            const on = () => E.card('n2').querySelectorAll('.nd-p').map(p => p.children[0].textContent.split(' ').pop() + (/ on$/.test(p.querySelector('.dot').className) ? ' on' : ' off'));
            E.edit('n2'); remove(0); add('new'); E.done();
            const first = on();
            E.wire('n2', 'row_3', 'n3'); // the new row
            E.edit('n2'); remove(0); E.done();
            return {first, second: on(), saved: answers(await E.save())};
            JS);

        $this->assertSame(['first' => ['blue on', 'green on', 'new off', 'match on'], 'second' => ['green on', 'new on', 'match on'],
            'saved' => ['green n5', 'new n3', 'no n6', '3 wires']], $out);
    }

    // ---- S-340.2: only a deleted row's wire is removed, and Done names it ----

    public function test_S_340_2_1_done_names_only_the_wires_of_deleted_rows_by_the_row_that_was_on_the_card(): void
    {
        $gone = fn (string $row, string $to) => 'Removed wire: n2 "last_input contains' . ($row === '' ? '' : " {$row}") . "\" → {$to}";
        $one = 'Its exit is gone. Undo brings it back.';
        $cases = [
            'the first' => [self::COLORS, self::WIRES, 'remove(0);', [$gone('red', 'n3')], $one],
            'the middle' => [self::COLORS, self::WIRES, 'remove(1);', [$gone('blue', 'n4')], $one],
            'all of them' => [self::COLORS, self::WIRES, 'remove(0); remove(0); remove(0);', [$gone('red', 'n3'), $gone('blue', 'n4'), $gone('green', 'n5')], 'Their exits are gone. Undo brings them back.'],
            'the last, then a new row' => [self::COLORS, self::WIRES, "remove(2); add('new');", [$gone('green', 'n5')], $one],
            'its text was changed first' => [self::COLORS, self::WIRES, "value(0, 'x'); remove(0);", [$gone('red', 'n3')], $one],
            'no text' => [['', '', ''], self::WIRES, 'remove(0);', [$gone('', 'n3')], $one],
            'it had no wire' => [self::COLORS, ['row_2' => 'n4', 'row_3' => 'n5'], 'remove(0);', [], ''],
            'a new row only' => [self::COLORS, self::WIRES, "add('new'); remove(3);", [], ''],
            'no row was deleted' => [self::COLORS, self::WIRES, "value(0, 'x');", [], ''],
        ];
        $out = $want = [];
        foreach ($cases as $name => [$values, $wires, $script, $lines, $hint]) {
            $out[$name] = $this->editor($this->flow($values, $wires), "E.edit('n2'); {$script} E.done(); return [note(), said()];");
            $want[$name] = [$lines, $lines ? implode('', $lines) . $hint . 'Dismiss' : ''];
        }

        $this->assertSame($want, $out);
    }

    // ---- S-340.3: a new or copied row never gets another row's wire ----

    public static function adds(): array
    {
        return [
            'delete the last, then add' => ["remove(2); add('new');", ['red n3', 'blue n4', 'new -', 'no n6', '3 wires']],
            'delete the last, then add one with the same text' => ["remove(2); add('green');", ['red n3', 'blue n4', 'green -', 'no n6', '3 wires']],
            'delete the first, then add' => ["remove(0); add('new');", ['blue n4', 'green n5', 'new -', 'no n6', '3 wires']],
            'delete all, then add three with the same texts' => ["remove(0); remove(0); remove(0); add('red'); add('blue'); add('green');", ['red -', 'blue -', 'green -', 'no n6', '1 wires']],
            'add, then delete the last saved one' => ["add('new'); remove(2);", ['red n3', 'blue n4', 'new -', 'no n6', '3 wires']],
        ];
    }

    #[DataProvider('adds')]
    public function test_S_340_3_1_a_new_row_never_gets_a_deleted_rows_wire(string $script, array $want): void
    {
        $this->assertSame($want, $this->editor($this->flow(), "E.edit('n2'); {$script} E.done(); return answers(await current());"));
    }

    public function test_S_340_3_2_a_duplicated_step_and_the_first_one_each_keep_their_own_wires(): void
    {
        $out = $this->editor($this->flow(), <<<'JS'
            // Duplicate copies the saved rows (not the open form's changes) and no wires, as before.
            E.edit('n2'); remove(0); E.$('form-duplicate').click();
            const copied = [answers(await E.save()), answers(await E.save(), 'n7')];
            E.wire('n7', 'row_1', 'n6'); E.wire('n7', 'row_2', 'n5'); E.wire('n7', 'row_3', 'n4');
            E.edit('n7'); remove(0); add('new'); E.done();
            const copy = await E.save();
            const second = [answers(copy), answers(copy, 'n7')];
            E.edit('n2'); remove(1); E.done();
            const first = await E.save();
            return {copied, second, first: [answers(first), answers(first, 'n7')]};
            JS);

        $three = ['red n3', 'blue n4', 'green n5', 'no n6', '4 wires'];
        $this->assertSame(['copied' => [$three, ['red -', 'blue -', 'green -', 'no -', '0 wires']], 'second' => [$three, ['blue n5', 'green n4', 'new -', 'no -', '2 wires']],
            'first' => [['red n3', 'green n5', 'no n6', '3 wires'], ['blue n5', 'green n4', 'new -', 'no -', '2 wires']]], $out);
    }

    // ---- S-340.4: Cancel, Undo, Redo, saving, versions and copies ----

    public function test_S_340_4_1_cancel_changes_nothing_also_for_the_next_edit(): void
    {
        $out = $this->editor($this->flow(), <<<'JS'
            const before = JSON.stringify((await loaded()).graph);
            E.edit('n2'); remove(0); add('new'); value(0, 'navy'); E.cancel();
            E.done(); // without an open form
            await E.save();
            const cancelled = [puts, note().length, E.shown('n2').ports.map(p => p[0])];
            E.edit('n2'); E.done(); // no change
            await E.save();
            const same = puts;
            E.edit('n2'); remove(1); E.done();
            const next = answers(await E.save());
            E.$('undo').click();
            return {cancelled, same, next, undone: JSON.stringify(await E.save()) === before};
            JS);

        $this->assertSame(['cancelled' => [0, 0, ['row_1', 'row_2', 'row_3', 'no']], 'same' => 0, 'next' => ['red n3', 'green n5', 'no n6', '3 wires'], 'undone' => true], $out);
    }

    public function test_S_340_4_2_undo_and_redo_change_the_rows_and_their_wires_together(): void
    {
        $out = $this->editor($this->flow(), <<<'JS'
            const click = async id => { E.$(id).click(); return answers(await E.save()); };
            const states = [answers((await loaded()).graph)];
            E.edit('n2'); remove(0); E.done(); states.push(answers(await E.save()));
            E.edit('n2'); remove(1); add('new'); E.done(); states.push(answers(await E.save()));
            const back = [await click('undo'), await click('undo')], forward = [await click('redo'), await click('redo')];
            E.$('undo').click(); E.$('undo').click();
            E.edit('n2'); remove(1); E.done(); // another edit after the Undos
            return {states, back, forward, other: answers(await E.save())};
            JS);

        $states = [['red n3', 'blue n4', 'green n5', 'no n6', '4 wires'], ['blue n4', 'green n5', 'no n6', '3 wires'], ['blue n4', 'new -', 'no n6', '2 wires']];
        $this->assertSame(['states' => $states, 'back' => [$states[1], $states[0]], 'forward' => [$states[1], $states[2]],
            'other' => ['red n3', 'green n5', 'no n6', '3 wires']], $out);
    }

    public function test_S_340_4_3_discard_and_restore_bring_back_matching_rows_and_wires_and_undo_returns_the_edit(): void
    {
        $edited = ['blue n4', 'green n5', 'no n6', '3 wires'];
        $saved = ['red n3', 'blue n4', 'green n5', 'no n6', '4 wires'];
        $out = [];
        foreach (['Discard' => "E.$('discard').click();", 'Restore' => "E.$('history').click(); await E.settle(); E.$('hist-list').querySelector('button').click();"] as $name => $click) {
            $out[$name] = $this->editor($this->flow(), <<<JS
                serve((await loaded()).graph);
                E.edit('n2'); remove(0); E.done();
                const edited = answers(await E.save());
                {$click} await E.settle(); await E.settle();
                const shown = E.shown('n2').ports.length;
                E.edit('n2'); remove(1); E.done();
                const next = answers(await E.save());
                E.$('undo').click();
                const back = answers(await E.save());
                E.$('undo').click();
                return {edited, shown, next, back, undone: answers(await E.save())};
                JS);
        }

        $this->assertSame(array_fill_keys(['Discard', 'Restore'], ['edited' => $edited, 'shown' => 4, 'next' => ['red n3', 'green n5', 'no n6', '3 wires'], 'back' => $saved, 'undone' => $edited]), $out);
    }

    public function test_S_340_4_4_done_changes_no_wire_when_the_flow_was_replaced_while_the_form_was_open(): void
    {
        $saved = ['red n3', 'blue n4', 'green n5', 'no n6', '4 wires'];
        // The toolbar is behind the form, but the keyboard can still reach Undo; and the answer to Discard can come late.
        $undo = $this->editor($this->flow(), <<<'JS'
            E.edit('n2'); remove(0); E.done();
            E.edit('n2'); remove(0); E.$('undo').click(); E.done();
            return [answers(await E.save()), note(), E.$('form-box').className.includes('hidden')];
            JS);
        $discard = $this->editor($this->flow(), <<<'JS'
            let go;
            serve((await loaded()).graph, new Promise(ok => go = ok));
            E.edit('n2'); remove(2); E.done(); await E.save();
            E.$('discard').click(); await E.settle();
            E.edit('n2'); remove(0); go(); await E.settle(); await E.settle();
            E.done();
            E.wire('n1', 'next', 'n3'); // something to save
            return [answers(await E.save()), note(), E.$('form-box').className.includes('hidden')];
            JS);

        $this->assertSame(['Undo' => [$saved, [], true], 'Discard' => [$saved, [], true]], ['Undo' => $undo, 'Discard' => $discard]);
    }

    public function test_S_340_4_5_the_wires_stay_right_through_save_reload_publish_restore_discard_and_a_copied_flow(): void
    {
        $flow = ChatbotFlow::create(['name' => 'Made-up versions', 'graph' => FlowGraph::blank()])->fresh();
        $url = "/chatbot/flows/{$flow->id}";
        $now = fn () => ['version' => $flow->fresh()->draft_version];
        $this->putJson("{$url}/graph", ['graph' => self::graph()] + $now())->assertOk();
        $this->postJson("{$url}/publish", $now())->assertOk();
        $v1 = (int) DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->value('id');
        $first = ['red n3', 'blue n4', 'green n5', 'no n6', '4 wires'];
        $this->assertSame($first, self::answers($flow->fresh()->graph));

        // Save, reload (opening it again sends nothing), and save again.
        $flow = $this->save($flow, "E.edit('n2'); remove(0); add('new'); E.done();");
        $this->assertSame(['blue n4', 'green n5', 'new -', 'no n6', '3 wires'], self::answers($flow->draft_graph));
        $this->assertSame([0, ['blue n4', 'green n5', 'new -', 'no n6', '3 wires']], $this->editor($flow, "E.edit('n2'); E.done(); await E.save(); return [puts, answers((await loaded()).graph)];"));
        $flow = $this->save($flow, "E.edit('n2'); remove(0); E.done();");
        $second = ['green n5', 'new -', 'no n6', '2 wires'];
        $this->assertSame([$second, $first], [self::answers($flow->draft_graph), self::answers($flow->graph)], 'the draft changed and the live flow did not');

        $this->postJson("{$url}/publish", $now())->assertOk();
        $this->assertSame($second, self::answers($flow->fresh()->graph));
        $this->assertSame($second, self::answers(json_decode(DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->orderByDesc('id')->value('graph'), true)));

        // An old version back in the draft, an edit on it, a copy of the flow, and Discard.
        $this->postJson("{$url}/versions/{$v1}/restore", $now())->assertOk();
        $this->assertSame([$first, $second], [self::answers($flow->fresh()->draft_graph), self::answers($flow->fresh()->graph)]);
        $flow = $this->save($flow->fresh(), "E.edit('n2'); remove(1); E.done();");
        $third = ['red n3', 'green n5', 'no n6', '3 wires'];
        $this->assertSame($third, self::answers($flow->draft_graph));
        $copy = ChatbotFlow::findOrFail($this->postJson("{$url}/duplicate")->assertOk()->json('id'));
        $this->assertSame([$third, $second], [self::answers($copy->draft_graph), self::answers($copy->graph)]);
        $this->assertSame(['green n5', 'no n6', '2 wires'], self::answers($this->save($copy, "E.edit('n2'); remove(0); E.done();")->draft_graph));
        $this->assertSame($third, self::answers($flow->fresh()->draft_graph), 'the first flow did not change');
        $this->postJson("{$url}/discard", $now())->assertOk();
        $this->assertSame([null, $second], [$flow->fresh()->draft_graph, self::answers($flow->fresh()->graph)]);
    }

    // ---- S-340.5: the saved format ----

    public static function sameBytes(): array
    {
        $other = "g.edges = [...g.edges.filter(e => e.from !== 'n1'), {from: 'n1', port: 'next', to: 'n3'}];";

        return [
            'Done without a change, then another wire is moved' => ["E.edit('n2'); E.done(); E.wire('n1', 'next', 'n3');", $other],
            'a deleted row and Cancel, then another wire is moved' => ["E.edit('n2'); remove(0); E.cancel(); E.wire('n1', 'next', 'n3');", $other],
            'a text is changed' => ["E.edit('n2'); value(1, 'navy'); E.done();", "step(g).config.rows[1].value = 'navy';"],
            'a row is added' => ["E.edit('n2'); button('+ Row', 0); E.done();", "step(g).config.rows.push({variable: 'last_input', rule: 'contains', value: ''});"],
            'the last row is deleted' => ["E.edit('n2'); remove(2); E.done();", "step(g).config.rows.pop(); g.edges = g.edges.filter(e => e.port !== 'row_3');"],
        ];
    }

    /** A guard: these requests are the same bytes before and after spec 340. */
    #[DataProvider('sameBytes')]
    public function test_S_340_5_1_these_save_requests_are_byte_for_byte_the_same_as_before(string $script, string $expected): void
    {
        $flow = $this->flow(self::COLORS, ['row_3' => 'n5', 'no' => 'n6', 'row_1' => 'n3', 'row_2' => 'n4']);
        [$got, $want] = $this->editor($flow, "const data = await loaded(), g = data.graph;\n{$expected}\n{$script}\nawait E.save();\nreturn [body, JSON.stringify({graph: g, version: data.version, overwrite: false})];");

        $this->assertSame($want, $got);
    }

    public function test_S_340_5_2_after_a_delete_only_the_rows_and_exit_numbers_differ_and_nothing_else_is_sent(): void
    {
        $flow = $this->flow(self::COLORS, ['row_3' => 'n5', 'no' => 'n6', 'row_1' => 'n3', 'row_2' => 'n4']);
        [$got, $want] = $this->editor($flow, <<<'JS'
            const data = await loaded(), g = data.graph;
            step(g).config.rows = [...step(g).config.rows.slice(1), {variable: 'last_input', rule: 'contains', value: 'new'}];
            g.edges = g.edges.filter(e => e.port !== 'row_1').map(e => ({from: e.from, port: {row_2: 'row_1', row_3: 'row_2'}[e.port] || e.port, to: e.to}));
            E.edit('n2'); remove(0); add('new'); E.done(); await E.save();
            return [body, JSON.stringify({graph: g, version: data.version, overwrite: false})];
            JS);

        $this->assertSame($want, $got);
        $sent = json_decode($got, true);
        $this->assertSame(['graph', 'version', 'overwrite'], array_keys($sent));
        $this->assertSame(['nodes', 'edges'], array_keys($sent['graph']));
        foreach ($sent['graph']['edges'] as $e) $this->assertSame(['from', 'port', 'to'], array_keys($e));
        foreach ($sent['graph']['nodes'] as $n) $this->assertSame(['id', 'type', 'x', 'y', 'config'], array_keys($n));
        $config = array_column($sent['graph']['nodes'], 'config', 'id')['n2'];
        $this->assertSame(['rows'], array_keys($config));
        foreach ($config['rows'] as $r) $this->assertSame(['variable', 'rule', 'value'], array_keys($r));
    }

    // ---- S-340.6: wires that are already wrong are never repaired ----

    public function test_S_340_6_1_wires_that_are_already_wrong_stay_as_they_are_on_load_save_publish_and_restore(): void
    {
        // As an old delete left them: "blue" goes to the red answer, and "green" to the blue one.
        $wrong = ['blue n3', 'green n4', 'no n6', '3 wires'];
        $flow = $this->flow(['blue', 'green'], ['row_1' => 'n3', 'row_2' => 'n4', 'no' => 'n6']);
        $url = "/chatbot/flows/{$flow->id}";
        $now = fn () => ['version' => $flow->fresh()->draft_version];
        $this->assertSame([0, $wrong], $this->editor($flow, "E.edit('n2'); E.done(); await E.save(); return [puts, answers((await loaded()).graph)];"));

        $flow = $this->save($flow, "E.edit('n2'); value(0, 'sky blue'); E.done();");
        $wrong[0] = 'sky blue n3';
        $this->assertSame($wrong, self::answers($flow->draft_graph));
        $this->postJson("{$url}/publish", $now())->assertOk();
        $this->assertSame($wrong, self::answers($flow->fresh()->graph));
        $version = (int) DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->value('id');
        $flow = $this->save($flow->fresh(), "E.edit('n2'); remove(1); E.done();");
        $this->assertSame(['sky blue n3', 'no n6', '2 wires'], self::answers($flow->draft_graph));
        $this->postJson("{$url}/versions/{$version}/restore", $now())->assertOk();
        $this->assertSame([null, $wrong], [$flow->fresh()->draft_graph, self::answers($flow->fresh()->graph)]);
    }

    /** The server never saves one, but if a flow has a wire on a number that has no row, a new row must not take it. */
    public function test_S_340_6_2_a_wire_on_a_number_that_has_no_row_never_goes_to_a_new_row(): void
    {
        $flow = $this->flow(['red', 'blue'], ['row_1' => 'n3']);
        $graph = $flow->graph;
        $graph['edges'][] = ['from' => 'n2', 'port' => 'row_3', 'to' => 'n5'];
        $flow->forceFill(['graph' => $graph])->save();

        $this->assertSame([[0, '2 wires'], ['red n3', 'blue -', 'new -', 'no -', '1 wires']], $this->editor($flow, <<<'JS'
            await E.save();
            const opened = [puts, answers((await loaded()).graph).pop()];
            E.edit('n2'); add('new'); E.done();
            return [opened, answers(await E.save())];
            JS));
    }

    // ---- S-340.7: the warning of spec 338 is gone ----

    public function test_S_340_7_1_nothing_says_that_rows_moved_up(): void
    {
        $flow = $this->flow();
        $this->assertStringNotContainsString('Rows moved up', $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent());
        $this->assertStringNotContainsString('moved up', $this->editor($flow, "E.edit('n2'); remove(0); E.done(); return said();"));
    }

    // ---- S-340.8: the real engine on the published flow ----

    public function test_S_340_8_1_after_the_edit_the_real_engine_sends_each_answer_to_its_own_step(): void
    {
        $flow = $this->flow();
        $before = array_map(fn ($say) => $this->sent($flow, $say), self::COLORS);
        $flow = $this->save($flow, "E.edit('n2'); remove(0); add('yellow'); E.done();");
        $this->postJson("/chatbot/flows/{$flow->id}/publish", ['version' => $flow->draft_version])->assertOk();
        $after = [];
        foreach (['red', 'blue', 'green', 'yellow'] as $say) $after[$say] = $this->sent($flow, $say);

        $this->assertSame([['The red answer'], ['The blue answer'], ['The green answer']], $before);
        $this->assertSame(['red' => ['No match'], 'blue' => ['The blue answer'], 'green' => ['The green answer'], 'yellow' => []], $after);
    }

    public function test_S_340_8_2_a_new_row_in_a_deleted_rows_place_never_reaches_that_rows_step(): void
    {
        $flow = $this->save($this->flow(), "E.edit('n2'); remove(2); add('yellow'); E.done();");
        $this->postJson("/chatbot/flows/{$flow->id}/publish", ['version' => $flow->draft_version])->assertOk();

        $this->assertSame([['The red answer'], ['The blue answer'], ['No match'], []], array_map(fn ($say) => $this->sent($flow, $say), ['red', 'blue', 'green', 'yellow']));
    }

    // ---- S-340.9: Condition + Set field has ids, so it was never affected (a guard) ----

    public function test_S_340_9_1_condition_set_rows_keep_their_wires_as_before(): void
    {
        $graph = self::graph();
        $graph['nodes'][1] = ['id' => 'n2', 'type' => 'condition_set', 'config' => ['rows' => array_map(fn ($v, $i) => ['id' => "made000{$i}", 'variable' => 'last_input', 'rule' => 'contains', 'value' => $v, 'then' => 'exit'], self::COLORS, [1, 2, 3])]];
        $graph['edges'] = [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'exit_made0001', 'to' => 'n3'], ['from' => 'n2', 'port' => 'exit_made0002', 'to' => 'n4'],
            ['from' => 'n2', 'port' => 'exit_made0003', 'to' => 'n5'], ['from' => 'n2', 'port' => 'no', 'to' => 'n6']];
        $flow = $this->flow();
        $flow->forceFill(['graph' => FlowGraph::clean($graph)])->save();
        $out = $this->editor($flow, "E.edit('n2'); remove(2); button('+ Row', 0); E.done(); E.edit('n2'); remove(0); E.done(); return (await E.save()).edges.filter(e => e.from === 'n2').map(e => e.port + ' ' + e.to);");

        $this->assertSame(['exit_made0002 n4', 'no n6'], $out);
    }
}

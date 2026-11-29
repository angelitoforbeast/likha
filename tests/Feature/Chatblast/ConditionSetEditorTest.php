<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

/**
 * Spec 328: ang "Condition + Set field" sa editor. Ang mga patakaran ng public/js/chatbot-buttons.js ay pareho sa FlowGraph, at
 * ang sariling script ng editor ay pinapatakbo sa node (tests/js/flow-editor.cjs) sa tunay na render at sa tunay na JSON
 * ng /graph. Kapag walang node sa makina: "skipped: node not found", na hindi pasado.
 */
class ConditionSetEditorTest extends ChatblastTestCase
{
    private ?\App\Models\User $me = null;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
        ]]);
        $this->actingAs($this->me = $this->user());
    }

    private static function row(string $id, string $value, string $then = 'exit', string $field = '', string $text = ''): array
    {
        return ['id' => $id, 'variable' => 'order_missing', 'rule' => 'is', 'value' => $value, 'then' => $then, 'field' => $field, 'text' => $text];
    }

    /** Start → n2 (ang box) → ang mga wire, port => step. */
    private function flow(array $rows, array $wires = []): ChatbotFlow
    {
        $edges = [['from' => 'n1', 'port' => 'next', 'to' => 'n2']];
        foreach ($wires as $port => $to) $edges[] = ['from' => 'n2', 'port' => $port, 'to' => $to];

        return ChatbotFlow::create(['name' => 'Main ' . random_int(1, 99999), 'graph' => FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'condition_set', 'config' => ['rows' => $rows]], ['id' => 'n3', 'type' => 'end'], ['id' => 'n4', 'type' => 'end'],
            ['id' => 'n5', 'type' => 'condition', 'config' => ['rows' => [['variable' => 'status', 'rule' => 'is', 'value' => "yes\nno"]]]]], 'edges' => $edges])]);
    }

    private function node(string $js): mixed
    {
        try {
            $probe = new Process(['node', '--version']);
            $probe->run();
            $found = $probe->isSuccessful();
        } catch (\Throwable) {
            $found = false;
        }
        if (!$found) $this->markTestSkipped('skipped: node not found');
        $process = new Process(['node', '-']);
        $process->setInput($js);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'node: ' . trim($process->getErrorOutput()));

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Ang mga function ng chatbot-buttons.js: ang sagot ng bawat tawag, sunod-sunod. */
    private function calls(array $calls): array
    {
        return $this->node('self = globalThis; require(' . json_encode(public_path('js/chatbot-buttons.js')) . ');'
            . 'process.stdout.write(JSON.stringify(' . json_encode($calls, JSON_UNESCAPED_UNICODE) . '.map(([fn, ...args]) => ChatbotButtons[fn](...args))));');
    }

    /** Buksan ang editor ng flow sa node at patakbuhin ang $script (E = ang editor); ang ibinabalik nito. */
    private function editor(ChatbotFlow $flow, string $script): mixed
    {
        $html = $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent();
        $data = $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json();

        return $this->node('const {open} = require(' . json_encode(base_path('tests/js/flow-editor.cjs')) . ");\n(async () => {\n"
            . 'const E = await open(' . json_encode($html) . ', ' . json_encode(public_path('js/chatbot-buttons.js')) . ', ' . json_encode($data) . ");\n"
            . "const out = await (async () => {\n{$script}\n})();\nprocess.stdout.write(JSON.stringify(out), () => process.exit(0));\n"
            . "})().catch(e => { console.error(e && e.stack || e); process.exit(1); });\n");
    }

    private function save(ChatbotFlow $flow, array $graph): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/chatbot/flows/{$flow->id}/graph", ['graph' => $graph, 'version' => ChatbotFlow::find($flow->id)->draft_version]);
    }

    private static function box(array $graph, string $id = 'n2'): array
    {
        return collect($graph['nodes'])->firstWhere('id', $id)['config']['rows'];
    }

    private static function wires(array $graph, string $from = 'n2'): array
    {
        return array_column(array_filter($graph['edges'], fn ($e) => $e['from'] === $from), 'to', 'port');
    }

    public function test_S_328_4_1_the_script_gives_the_same_ports_as_the_server_and_every_row_an_id(): void
    {
        $sets = [
            [], [self::row('first001', 'a')], [self::row('first001', 'a', 'set')],
            [self::row('first001', 'a'), self::row('second01', 'b', 'set', 'f'), self::row('third001', 'c'), ['then' => 'jump'] + self::row('fourth01', 'd')],
            [self::row('first001', 'a'), self::row('first001', 'b'), self::row('BAD ID!', 'c')],
        ];
        foreach ($this->calls(array_map(fn ($rows) => ['rowPorts', $rows], $sets)) as $i => $ports) {
            $this->assertSame(FlowGraph::ports(['type' => 'condition_set', 'config' => ['rows' => $sets[$i]]]), $ports, 'set ' . $i);
        }

        $graph = ['nodes' => [['id' => 'n2', 'type' => 'condition_set', 'config' => ['rows' => [['id' => 'keep0001'], ['id' => 'keep0001'], ['id' => 'BAD ID'], ['value' => 'no id']]]],
            ['id' => 'n3', 'type' => 'condition', 'config' => ['rows' => [['variable' => 'x']]]]], 'edges' => []];
        $out = $this->calls([['withIds', $graph]])[0];
        $ids = array_column($out['nodes'][0]['config']['rows'], 'id');
        $this->assertCount(4, array_unique($ids));
        $this->assertSame('keep0001', $ids[0]);
        foreach ($ids as $id) $this->assertMatchesRegularExpression(FlowGraph::TAP_ID, $id);
        $this->assertSame($graph['nodes'][1], $out['nodes'][1], 'the Condition box gets no id');
    }

    public function test_S_328_4_1_the_add_button_label_colour_exits_and_help_text(): void
    {
        $flow = $this->flow([self::row('proceed1', "PROCEED\nOK"), self::row('askbrgy1', 'barangay', 'set', 'address question', 'Hi')]);
        $html = $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-add="condition">Condition<\/button>\s*<button[^>]*data-add="condition_set"[^>]*>Condition \+ Set field<\/button>\s*<button[^>]*data-add="send">/', $html);
        $this->assertStringContainsString('.t-condition_set .nd-h { background:', $html);

        $out = $this->editor($flow, <<<'JS'
            const before = {box: E.shown('n2'), condition: E.shown('n5'), label: E.card('n2').querySelector('.nd-h').children[0].textContent};
            E.edit('n2');
            const form = {title: E.$('form-title').textContent, help: E.body().querySelectorAll('p').map(p => p.textContent), wide: E.$('form-panel').className,
                then: E.control('Then').options.map(o => [o.attrs.value, o.textContent]), rules: E.control('Rule').options.map(o => o.attrs.value),
                labels: E.body().querySelectorAll('label').map(l => l.children[0].textContent), add: E.body().querySelectorAll('button').map(b => b.textContent).pop()};
            E.$('form-box').classList.add('hidden');
            E.edit('n5');
            form.other = E.$('form-panel').className;
            E.add('condition_set');
            const added = (await E.save()).nodes.pop();
            return {before, form, added, title: E.$('form-title').textContent};
        JS);

        $this->assertSame('Condition + Set field', $out['before']['label']);
        $this->assertSame([['exit_proceed1', 'order_missing is PROCEED'], ['set', 'field set'], ['no', 'no match']], $out['before']['box']['ports']);
        $this->assertSame([['row_1', 'status is yes'], ['no', 'no match']], $out['before']['condition']['ports'], 'an exit is labelled like a Condition row');
        $this->assertSame('Condition + Set field · n2', $out['form']['title']);
        $this->assertContains('The first row that matches wins. Every "Set field" row leaves through one shared exit: "field set". None matches → "no match".', $out['form']['help']);
        $this->assertSame([['set', 'Set field'], ['exit', 'Go to its own exit']], $out['form']['then']);
        $this->assertSame(array_keys(FlowGraph::RULES), $out['form']['rules']);
        $this->assertSame('+ Row', $out['form']['add']);
        $this->assertStringNotContainsString('max-w-2xl', $out['form']['wide'], 'a wider dialog for this box');
        $this->assertStringContainsString('max-w-2xl', $out['form']['other'], 'the other boxes keep their width');

        $this->assertSame('condition_set', $out['added']['type']);
        $this->assertStringStartsWith('Condition + Set field', $out['title']);
        $row = $out['added']['config']['rows'][0];
        $this->assertMatchesRegularExpression(FlowGraph::TAP_ID, $row['id']);
        $this->assertSame(['variable' => 'last_input', 'rule' => 'contains', 'value' => '', 'then' => 'set', 'field' => '', 'text' => ''], array_diff_key($row, ['id' => 1]));
    }

    public function test_S_328_4_1_if_is_left_and_then_right_on_a_wide_screen_and_variables_go_into_the_text_box(): void
    {
        $out = $this->editor($this->flow([self::row('askbrgy1', 'barangay', 'set', 'address question', 'Hi ')]), <<<'JS'
            E.edit('n2');
            const text = E.control('Text (variables allowed)'), field = E.control('Customer field');
            let grid = text;
            while (!/lg:grid-cols-/.test(grid.className)) grid = grid.parentNode;
            const parts = grid.children.map(c => c.textContent.replace(/\s+/g, ' ').trim());
            text.focus(); text.dispatch('focus');
            text.selectionStart = 3;
            E.$('vars').querySelectorAll('button').find(b => b.dataset.var === 'first_name').click();
            return {grid: grid.className, parts, text: text.value, tag: text.tagName, max: [text.attrs.maxlength, field.attrs.maxlength],
                list: [E.control('Variable').attrs.list, field.attrs.list], saved: (E.done(), await E.save()).nodes[1].config.rows[0].text};
        JS);

        $this->assertStringContainsString('grid ', $out['grid'] . ' ');
        $this->assertStringNotContainsString(' grid-cols-', ' ' . $out['grid'], 'one column (stacked) below the wide width');
        $this->assertStringStartsWith('IF', $out['parts'][0]);
        $this->assertStringStartsWith('THEN', $out['parts'][2]);
        $this->assertSame(['Hi {{first_name}}', 'Hi {{first_name}}', 'TEXTAREA'], [$out['text'], $out['saved'], $out['tag']]);
        $this->assertSame(['2000', '100'], $out['max']);
        $this->assertSame(['var-list', 'var-list'], $out['list']);
    }

    public function test_S_328_4_2_switching_then_shows_only_its_inputs_and_done_undo_and_redo_keep_the_rows(): void
    {
        $rows = [self::row('first001', 'a'), self::row('second01', 'b'), self::row('third001', 'c', 'set', 'question', 'Ask')];
        $flow = $this->flow($rows, ['exit_first001' => 'n3', 'exit_second01' => 'n4', 'set' => 'n3', 'no' => 'n4']);

        $out = $this->editor($flow, <<<'JS'
            const seen = {};
            const look = () => [0, 1, 2].map(i => [E.hidden(E.control('Customer field', i)), E.hidden(E.control('Text (variables allowed)', i))]);
            E.edit('n2');
            seen.open = look();
            // Ang unang row: sariling exit → Set field.
            E.type(E.control('Then', 0), 'set');
            seen.switched = look();
            E.type(E.control('Customer field', 0), 'question');
            E.type(E.control('Text (variables allowed)', 0), 'First');
            // Pabalik-balik: ang naisulat ay naroon pa.
            E.type(E.control('Then', 0), 'exit'); E.type(E.control('Then', 0), 'set');
            seen.back = [E.control('Customer field', 0).value, E.control('Text (variables allowed)', 0).value];
            E.done();
            seen.done = await E.save();
            E.$('undo').click();
            seen.undo = await E.save();
            E.$('redo').click();
            seen.redo = await E.save();
            // Inalis ang gitnang row.
            E.edit('n2');
            E.body().querySelectorAll('button').filter(b => b.textContent === 'Remove')[1].click();
            E.done();
            seen.removed = await E.save();
            return seen;
        JS);

        $this->assertSame([[true, true], [true, true], [false, false]], $out['open'], 'own exit: no field and text; Set field: both');
        $this->assertSame([[false, false], [true, true], [false, false]], $out['switched']);
        $this->assertSame(['question', 'First'], $out['back']);

        $set = ['then' => 'set', 'field' => 'question', 'text' => 'First'] + $rows[0];
        $this->assertEquals([$set, $rows[1], $rows[2]], self::box($out['done']));
        $this->assertSame(['exit_second01' => 'n4', 'set' => 'n3', 'no' => 'n4'], self::wires($out['done']), 'only the wire of the switched row is gone');
        $this->assertEquals($rows, self::box($out['undo']));
        $this->assertSame(['exit_first001' => 'n3', 'exit_second01' => 'n4', 'set' => 'n3', 'no' => 'n4'], self::wires($out['undo']));
        $this->assertSame($out['done'], $out['redo']);
        $this->assertEquals([$set, $rows[2]], self::box($out['removed']));
        $this->assertSame(['set' => 'n3', 'no' => 'n4'], self::wires($out['removed']));

        // Reload: ang na-save ng server ang binubuksan ulit, at walang nagbabago rito.
        $this->save($flow, $out['done'])->assertOk();
        $again = $this->editor($flow, "E.edit('n2'); E.done(); E.add('end'); return await E.save();");
        $this->assertEquals([$set, $rows[1], $rows[2]], self::box($again));
        $this->assertSame(self::wires($out['done']), self::wires($again));
    }

    public function test_S_328_4_2_a_duplicated_box_keeps_its_rows_and_has_working_wires_of_its_own(): void
    {
        $rows = [self::row('first001', 'a'), self::row('second01', 'b', 'set', 'question', 'Ask')];
        $flow = $this->flow($rows, ['exit_first001' => 'n3', 'set' => 'n4']);

        $out = $this->editor($flow, <<<'JS'
            E.edit('n2');
            E.$('form-duplicate').click();
            const fresh = await E.save();
            E.wire('n6', 'exit_first001', 'n4'); E.wire('n6', 'set', 'n3'); E.wire('n6', 'no', 'n2');
            const wired = await E.save();
            // Ang pagbabago sa kopya ay hindi gumagalaw sa pinagkopyahan.
            E.edit('n6');
            E.type(E.control('Then', 0), 'set');
            E.done();
            return {fresh, wired, changed: await E.save()};
        JS);

        $this->assertEquals($rows, self::box($out['fresh'], 'n6'));
        $this->assertSame([], self::wires($out['fresh'], 'n6'));
        $own = ['exit_first001' => 'n4', 'set' => 'n3', 'no' => 'n2'];
        $this->assertSame([['exit_first001' => 'n3', 'set' => 'n4'], $own], [self::wires($out['wired']), self::wires($out['wired'], 'n6')]);
        $this->save($flow, $out['wired'])->assertOk();
        $back = $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('graph');
        $this->assertSame([['exit_first001' => 'n3', 'set' => 'n4'], $own], [self::wires($back), self::wires($back, 'n6')], 'both boxes after a reload');
        $this->assertSame([['exit_first001' => 'n3', 'set' => 'n4'], ['set' => 'n3', 'no' => 'n2']], [self::wires($out['changed']), self::wires($out['changed'], 'n6')]);
        $this->assertEquals($rows, self::box($out['changed']));
    }

    public function test_S_328_4_3_the_card_lists_the_own_exits_and_counts_the_rows_per_field_in_a_few_lines(): void
    {
        $ask = fn (int $n, string $field, int $from = 0) => array_map(fn ($i) => self::row('ask' . sprintf('%05d', $from + $i), 'part' . $i, 'set', $field, 'Text ' . $i), range(1, $n));
        // Gaya ng flow ng owner: isang sariling exit at siyam na row na nagse-set ng iisang field.
        $shown = $this->editor($this->flow(array_merge([self::row('proceed1', 'PROCEED')], $ask(9, 'address question'))), "return E.shown('n2');");
        $this->assertSame(['summary' => '9 rows set address question', 'ports' => [['exit_proceed1', 'order_missing is PROCEED'], ['set', 'field set'], ['no', 'no match']]], $shown);

        [$mixed, $many, $none, $exits] = $this->calls([
            ['rowSummary', array_merge($ask(2, 'Address_Question'), $ask(1, 'ADDRESS question', 5), $ask(1, 'note', 7), $ask(1, ' _ ', 8))],
            ['rowSummary', array_merge(...array_map(fn ($i) => $ask(1, 'field ' . $i . str_repeat('x', 40), $i * 10), range(1, 10)))],
            ['rowSummary', []],
            ['rowSummary', [self::row('first001', 'a')]],
        ]);
        $this->assertSame("3 rows set Address_Question\n1 row sets note\n1 row sets ? (no field name)", $mixed);
        $lines = explode("\n", $many);
        $this->assertCount(4, $lines, 'ten fields are still a few lines');
        $this->assertSame('+ 7 more fields', $lines[3]);
        foreach ($lines as $l) $this->assertLessThanOrEqual(36, mb_strlen($l));
        $this->assertSame(['Add rows to check', ''], [$none, $exits], 'own exits are the labelled exits of the card');
    }
}

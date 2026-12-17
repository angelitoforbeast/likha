<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotEvents;
use App\Services\Chatbot\FlowGraph;

/**
 * Spec 355, S-355.11: the four steps in the editor (ports that survive save and reload, missing parts named, the form's
 * wiring) and the history lines; the existing Sheet and Webhook steps unchanged, with no migration of saved flows.
 */
class TableStepsEditorTest extends TableStepsTestCase
{
    private function graphBody(array $nodes, array $edges): array
    {
        return ['nodes' => array_map(fn ($n) => $n + ['x' => 10, 'y' => 20, 'config' => []], $nodes), 'edges' => $edges];
    }

    public function test_S_355_11_1_the_ports_appear_and_survive_save_and_reload(): void
    {
        $this->actingAs($this->user());
        $src = $this->tableSource();
        $this->assertSame(['found', 'not_found', 'failed'], FlowGraph::ports(['type' => 'get_row']));
        foreach (['insert_row', 'update_row', 'upsert_row'] as $t) $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => $t]));

        $find = ['source' => $src, 'column' => 'waybill', 'value' => '{{last_input}}', 'pick' => 'oldest', 'match' => 'loose'];
        $body = $this->graphBody([
            ['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'get_row', 'config' => $find + ['save' => [['column' => 'STATUS', 'field' => 'Order State']]]],
            ['id' => 'n3', 'type' => 'end'], ['id' => 'n4', 'type' => 'end'], ['id' => 'n5', 'type' => 'end'],
        ], [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'found', 'to' => 'n3'], ['from' => 'n2', 'port' => 'not_found', 'to' => 'n4'], ['from' => 'n2', 'port' => 'failed', 'to' => 'n5']]);
        $flow = ChatbotFlow::create(['name' => 'Editor', 'graph' => FlowGraph::blank()]);
        $this->putJson('/chatbot/flows/' . $flow->id . '/graph', ['version' => 0, 'graph' => $body])->assertOk();
        $back = $this->getJson('/chatbot/flows/' . $flow->id . '/graph')->assertOk()->json('graph');
        $this->assertSame($body['edges'], $back['edges']);
        $this->assertSame($find + ['save' => [['column' => 'STATUS', 'field' => 'order state']]], $back['nodes'][1]['config']);

        // A port a step does not have is refused; a wire on "next" of Get row too.
        $bad = $body;
        $bad['edges'][1]['port'] = 'next';
        $this->putJson('/chatbot/flows/' . $flow->id . '/graph', ['version' => 1, 'graph' => $bad])->assertStatus(422)->assertJsonPath('error', 'Node n2 has no port "next".');

        // Writes: next and failed; the options are kept.
        $up = ['nodes' => [1 => ['config' => FlowGraph::cleanConfig('upsert_row', $find + ['values' => [['column' => 'STATUS', 'value' => 'x']], 'empty' => 'clear'])]]];
        $this->assertSame('clear', $up['nodes'][1]['config']['empty']);
        $this->assertSame('skip', FlowGraph::cleanConfig('update_row', ['empty' => 'nonsense'])['empty']);
        $this->assertSame(['newest', 'exact'], [FlowGraph::cleanConfig('get_row', ['pick' => 'random', 'match' => 'regex'])['pick'], FlowGraph::cleanConfig('get_row', [])['match']]);
        $this->assertSame('', FlowGraph::cleanConfig('get_row', ['source' => 'https://evil.example'])['source'], 'a source is an id only');
    }

    public function test_S_355_11_2_missing_parts_are_named_on_save_and_block_publish(): void
    {
        $this->actingAs($this->user());
        $src = $this->tableSource();
        $flow = ChatbotFlow::create(['name' => 'Missing', 'graph' => FlowGraph::blank()]);
        $body = $this->graphBody([['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'get_row', 'config' => ['source' => '']],
            ['id' => 'n3', 'type' => 'update_row', 'config' => ['source' => $src, 'column' => '', 'value' => '', 'values' => [['column' => '', 'value' => 'x']]]],
            ['id' => 'n4', 'type' => 'insert_row', 'config' => ['source' => $src, 'values' => []]],
            ['id' => 'n5', 'type' => 'get_row', 'config' => ['source' => $src, 'column' => 'waybill', 'value' => 'x', 'save' => [['column' => 'STATUS', 'field' => '']]]]], []);
        $res = $this->putJson('/chatbot/flows/' . $flow->id . '/graph', ['version' => 0, 'graph' => $body])->assertOk();
        $this->assertSame([
            'Get row step n2 needs a source.',
            'Update row step n3 needs a column to find the row by.', 'Update row step n3 needs a value to look for.', 'Update row step n3, row 1: pick a column.',
            'Insert row step n4 needs at least one column to write.',
            'Get row step n5, row 1: name the customer field to save into.',
        ], $res->json('missing'));
        $this->postJson('/chatbot/flows/' . $flow->id . '/publish', ['version' => 1])->assertStatus(422)->assertJsonPath('error', 'This flow cannot be published: Get row step n2 needs a source.');
    }

    public function test_S_355_11_3_the_sheet_and_webhook_steps_are_unchanged_and_saved_flows_need_no_migration(): void
    {
        $sheet = ['sheet' => 'https://docs.google.com/spreadsheets/d/' . self::SHEET . '/edit', 'tab' => 'Orders', 'columns' => ['{{full_name}}', '=TODAY()']];
        $this->assertSame(['sheet' => $sheet['sheet'], 'tab' => 'Orders', 'columns' => ['{{full_name}}', '=TODAY()']], FlowGraph::cleanConfig('sheet', $sheet));
        $this->assertSame(['destination' => 'telesms'], FlowGraph::cleanConfig('webhook', ['destination' => 'telesms']));
        $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => 'sheet']));
        $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => 'webhook']));

        // A flow saved before (sheet + webhook) is cleaned to exactly what it was.
        $old = ['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []],
            ['id' => 'n2', 'type' => 'sheet', 'x' => 1, 'y' => 2, 'config' => ['sheet' => self::SHEET, 'tab' => 'Orders', 'columns' => ['a']]],
            ['id' => 'n3', 'type' => 'webhook', 'x' => 3, 'y' => 4, 'config' => ['destination' => 'telesms']]],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'next', 'to' => 'n3']]];
        $this->assertSame($old, FlowGraph::clean($old));

        // The Sheet step still appends through the outbox, as before.
        $run = $this->step('sheet', ['sheet' => self::SHEET, 'tab' => 'Orders', 'columns' => ['{{full_name}}']]);
        $this->assertSame('next', self::out($run)[0]);
    }

    public function test_S_355_11_4_the_editor_and_the_settings_screen_carry_the_steps(): void
    {
        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Page', 'graph' => FlowGraph::blank()]);
        $page = $this->get('/chatbot/flows/' . $flow->id)->assertOk()->getContent();
        foreach (['data-add="get_row"', 'data-add="insert_row"', 'data-add="update_row"', 'data-add="upsert_row"', "get_row: 'Get row'", "case 'get_row': return ['found', 'not_found', 'failed'];",
            'function tableForm(', 'data-table-columns-url="' . url('/chatbot/table-sources/SOURCE/columns') . '"', 'Still missing: '] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
        $this->get('/chatbot/pages/table')->assertOk()->assertSee('/chatbot/table-steps');
        $this->get('/chatbot/table-steps')->assertOk()->assertSee('Our tables')->assertSee('Sources')->assertSee('Trusted internal API hosts')->assertSee('Add a source');

        // A non-CEO editor does not see the link, and the columns call is the editor's (403 without it).
        $this->actingAs($this->user('Marketing', 'm@example.test'));
        $this->get('/chatbot/pages/table')->assertDontSee('/chatbot/table-steps');
    }

    public function test_S_355_11_5_the_history_lines(): void
    {
        $line = fn (array $d) => ChatbotEvents::text('table', 'n4', $d);
        $this->assertSame('Get row step n4 → found row 12 (3 matches) in Orders', $line(['step' => 'get_row', 'result' => 'found', 'row' => '12', 'matches' => '3', 'source' => 'Orders']));
        $this->assertSame('Get row step n4 → not found (0 matches) in Orders', $line(['step' => 'get_row', 'result' => 'not_found', 'matches' => '0', 'source' => 'Orders']));
        $this->assertSame('Upsert step n4 → inserted row 7 in Leads', $line(['step' => 'upsert_row', 'result' => 'inserted', 'row' => '7', 'source' => 'Leads']));
        $this->assertSame('Insert row step n4 → failed in Leads: The table refused the row', $line(['step' => 'insert_row', 'result' => 'failed', 'source' => 'Leads', 'error' => 'The table refused the row']));
        $this->assertSame('Update row step n4 → failed: Source missing', $line(['step' => 'update_row', 'result' => 'failed', 'error' => 'Source missing']));
    }
}

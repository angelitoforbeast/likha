<?php

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use Tests\Feature\Chatblast\TableStepsTestCase;

/**
 * Spec 355: the pages for browser355.mjs, which runs it (it isn't in a test suite). On the tests' own in-memory database with
 * made-up sources, it renders the CEO's Table steps screen, the flow editor with the four steps, the editor's graph answer and
 * a sheet source's columns answer, and writes them into W355_WORK. No .env, no network.
 */
class Seed355Test extends TableStepsTestCase
{
    public function test_render(): void
    {
        $work = rtrim(str_replace('\\', '/', (string) getenv('W355_WORK')), '/');
        if ($work === '' || !is_dir($work)) throw new RuntimeException('Set W355_WORK to a new folder.');
        $this->actingAs($this->user());

        $this->tabs['Orders'] = [['Waybill', 'Status', 'Customer', 'Amount', 'Phone']];
        $this->settings()->saveHosts("likha.example.com\nincepxion.example.com", null);
        $this->allowLeads(['code', 'name', 'note'], ['code', 'name', 'note']);
        $sheet = $this->sheetSource('Orders', 'Orders sheet');
        $table = $this->tableSource('macro_output', 'Orders (macro output)');
        $leads = $this->tableSource('leads', 'Leads');
        $api = $this->apiSource(['name' => 'Courier tracking', 'lookup_only' => '1']);
        $this->apiSource(['name' => 'Likha orders API', 'internal' => '1', 'url' => 'https://likha.example.com/api/orders?waybill={{value}}'], null);

        $graph = FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start', 'x' => 40, 'y' => 160],
            ['id' => 'n2', 'type' => 'get_row', 'x' => 320, 'y' => 60, 'config' => ['source' => $table, 'column' => 'waybill', 'value' => '{{last_input}}',
                'save' => [['column' => 'STATUS', 'field' => 'order status'], ['column' => 'ITEM', 'field' => 'order item']]]],
            ['id' => 'n3', 'type' => 'send', 'x' => 640, 'y' => 0, 'config' => ['items' => [['type' => 'text', 'value' => 'Your order is {{order status}}.']]]],
            ['id' => 'n4', 'type' => 'send', 'x' => 640, 'y' => 150, 'config' => ['items' => [['type' => 'text', 'value' => 'No order with that waybill.']]]],
            ['id' => 'n5', 'type' => 'upsert_row', 'x' => 640, 'y' => 300, 'config' => ['source' => $leads, 'column' => 'code', 'value' => '{{psid}}',
                'values' => [['column' => 'name', 'value' => '{{full_name}}'], ['column' => 'note', 'value' => 'tracking failed']]]],
            ['id' => 'n6', 'type' => 'insert_row', 'x' => 320, 'y' => 420, 'config' => ['source' => $sheet, 'values' => [['column' => 'Waybill', 'value' => '{{last_input}}']]]],
            ['id' => 'n7', 'type' => 'update_row', 'x' => 40, 'y' => 420, 'config' => ['source' => $api, 'column' => 'waybill', 'value' => '{{last_input}}', 'values' => [['column' => 'status', 'value' => 'asked']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'found', 'to' => 'n3'], ['from' => 'n2', 'port' => 'not_found', 'to' => 'n4'],
            ['from' => 'n2', 'port' => 'failed', 'to' => 'n5']]]);
        $flow = ChatbotFlow::create(['name' => 'Order status by waybill', 'graph' => $graph]);

        file_put_contents("$work/settings.html", $this->get('/chatbot/table-steps')->assertOk()->getContent());
        file_put_contents("$work/editor.html", $this->get('/chatbot/flows/' . $flow->id)->assertOk()->getContent());
        file_put_contents("$work/graph.json", $this->getJson('/chatbot/flows/' . $flow->id . '/graph')->assertOk()->getContent());
        file_put_contents("$work/columns.json", $this->getJson('/chatbot/table-sources/' . $sheet . '/columns')->assertOk()->getContent());
        file_put_contents("$work/flow.txt", (string) $flow->id);
        $this->assertFileExists("$work/editor.html");
    }
}

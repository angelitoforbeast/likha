<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Spec 328: ang graph ng "Condition + Set field": ang paglilinis, ang mga port (exit_<id> ng bawat sariling exit, set, no)
 * at ang Publish. Ang ibang box ay walang nagbago (fixture na ginawa ng code bago ang spec na ito).
 */
class ConditionSetGraphTest extends ChatblastTestCase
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
    }

    private static function row(string $id, string $then = 'exit', string $field = ''): array
    {
        return ['id' => $id, 'variable' => 'status', 'rule' => 'is', 'value' => $id, 'then' => $then, 'field' => $field, 'text' => ''];
    }

    /** Start → n2 (ang box) → ang mga wire na ibinigay: port => step. */
    private static function graph(array $rows, array $wires = []): array
    {
        $edges = [['from' => 'n1', 'port' => 'next', 'to' => 'n2']];
        foreach ($wires as $port => $to) $edges[] = ['from' => 'n2', 'port' => $port, 'to' => $to];

        return ['nodes' => [['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'condition_set', 'config' => ['rows' => $rows]],
            ['id' => 'n3', 'type' => 'end'], ['id' => 'n4', 'type' => 'end'], ['id' => 'n5', 'type' => 'end']], 'edges' => $edges];
    }

    private static function wires(array $graph): array
    {
        return array_column(array_filter($graph['edges'], fn ($e) => $e['from'] === 'n2'), 'to', 'port');
    }

    private static function ports(array $rows): array
    {
        return FlowGraph::ports(['type' => 'condition_set', 'config' => ['rows' => $rows]]);
    }

    private function flow(): ChatbotFlow
    {
        $this->actingAs($this->me ??= $this->user());

        return ChatbotFlow::create(['name' => 'Main ' . random_int(1, 99999), 'graph' => FlowGraph::blank()]);
    }

    private function save(ChatbotFlow $flow, array $graph): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/chatbot/flows/{$flow->id}/graph", ['graph' => $graph, 'version' => ChatbotFlow::find($flow->id)->draft_version]);
    }

    private function publish(ChatbotFlow $flow): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/chatbot/flows/{$flow->id}/publish", ['version' => ChatbotFlow::find($flow->id)->draft_version]);
    }

    private function reload(ChatbotFlow $flow): array
    {
        return $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('graph');
    }

    public function test_S_328_2_1_a_posted_config_is_cleaned(): void
    {
        $clean = FlowGraph::cleanConfig('condition_set', ['junk' => 1, 'counts_order' => true, 'rows' => [
            ['id' => 'goodid01', 'variable' => str_repeat('v', 120), 'rule' => 'contains_any', 'value' => str_repeat('ñ', 2100), 'then' => 'set',
                'field' => ' Address_QUESTION ' . str_repeat('x', 120), 'text' => str_repeat('ñ', 2100), 'junk' => 'x'],
            ['id' => 'exitid01', 'rule' => 'nope', 'then' => 'exit', 'field' => 'kept', 'text' => 'kept'],
            ['then' => 'jump', 'rule' => ['array'], 'variable' => ['array'], 'field' => ['array'], 'text' => 5],
            'not a row',
        ]], 'n2');

        $this->assertSame(['rows'], array_keys($clean));
        $this->assertCount(3, $clean['rows']);
        $this->assertSame(['id' => 'goodid01', 'variable' => str_repeat('v', 100), 'rule' => 'contains_any', 'value' => str_repeat('ñ', 2000), 'then' => 'set',
            'field' => mb_substr('address question ' . str_repeat('x', 120), 0, 100), 'text' => str_repeat('ñ', 2000)], $clean['rows'][0]);
        $this->assertSame(['id' => 'exitid01', 'variable' => '', 'rule' => 'is', 'value' => '', 'then' => 'exit', 'field' => 'kept', 'text' => 'kept'], $clean['rows'][1]);
        $this->assertSame(['variable' => '', 'rule' => 'is', 'value' => '', 'then' => 'set', 'field' => '', 'text' => '5'], array_diff_key($clean['rows'][2], ['id' => 1]));
        $this->assertSame(['rows' => []], FlowGraph::cleanConfig('condition_set', ['rows' => 'x']));
    }

    public function test_S_328_2_1_missing_invalid_and_duplicate_ids_are_repaired_the_same_way_every_time(): void
    {
        $posted = array_merge([[], ['id' => 'BAD ID!'], ['id' => 12345678], ['id' => 'abcde'], ['id' => str_repeat('a', 17)], ['id' => "abcdef\n"], ['id' => ['x']],
            ['id' => 'twice001', 'value' => 'first'], ['id' => 'twice001', 'value' => 'second'], ['id' => '10000012'], ['id' => '10000012']], array_fill(0, 15, ['then' => 'exit']));
        $clean = fn (array $rows) => FlowGraph::cleanConfig('condition_set', ['rows' => $rows], 'n2')['rows'];

        $rows = $clean($posted);
        $this->assertCount(20, $rows, 'at most 20 rows');
        $this->assertCount(20, array_unique(array_column($rows, 'id')));
        foreach ($rows as $r) $this->assertSame(1, is_string($r['id']) ? preg_match(FlowGraph::TAP_ID, $r['id']) : 0);
        $this->assertSame(['twice001', 'first'], [$rows[7]['id'], $rows[7]['value']], 'the first owner keeps the id, and so its wire');
        $this->assertNotSame('twice001', $rows[8]['id']);
        $this->assertSame('10000012', $rows[9]['id']);

        // Ang draft at ang Publish ay ikinukumpara: pareho ang kalalabasan ng parehong graph, at hindi na nagbabago ang malinis na.
        $this->assertSame($rows, $clean($posted));
        $this->assertSame($rows, $clean($rows));
        // Ang bagong id ay hindi kumukuha ng id ng ibang row, kahit nasa huli ang row na iyon.
        $taken = $clean([['id' => '']])[0]['id'];
        $two = $clean([['id' => ''], ['id' => $taken, 'value' => 'owner']]);
        $this->assertSame([$taken, 'owner'], [$two[1]['id'], $two[1]['value']]);
        $this->assertNotSame($taken, $two[0]['id']);
    }

    public function test_S_328_2_2_ports_are_the_own_exits_in_row_order_then_set_then_no(): void
    {
        $this->assertContains('condition_set', FlowGraph::TYPES);
        $this->assertSame(['exit_first001', 'exit_third001', 'set', 'no'],
            self::ports([self::row('first001'), self::row('second01', 'set', 'f'), self::row('third001'), self::row('fourth01', 'set', 'f')]));
        $this->assertSame(['exit_first001', 'no'], self::ports([self::row('first001')]), 'no Set field row: no set port');
        $this->assertSame(['set', 'no'], self::ports([self::row('first001', 'set')]), 'a Set field row with no field name still has the shared exit');
        $this->assertSame(['no'], self::ports([]));
        $this->assertSame(['no'], FlowGraph::ports(['type' => 'condition_set']));
    }

    /** Gaya ng ibang box: ang server ay tumatanggi sa wire ng port na wala; ang editor ang nag-aalis nito sa Done (ConditionSetEditorTest). */
    public function test_S_328_2_2_a_wire_on_a_port_that_no_longer_exists_is_handled_as_for_the_other_boxes(): void
    {
        $refused = function (array $graph): string {
            try {
                FlowGraph::clean($graph);
            } catch (InvalidArgumentException $e) {
                return $e->getMessage();
            }
            $this->fail('expected a refusal');
        };
        $condition = self::graph([], ['row_2' => 'n3']);
        $condition['nodes'][1] = ['id' => 'n2', 'type' => 'condition', 'config' => ['rows' => [['variable' => 'status']]]];
        $this->assertSame('Node n2 has no port "row_2".', $refused($condition), 'the Condition box');

        $rows = [self::row('first001'), self::row('second01', 'set', 'f')];
        $this->assertSame('Node n2 has no port "exit_gone0001".', $refused(self::graph($rows, ['exit_gone0001' => 'n3'])));
        $this->assertSame('Node n2 has no port "exit_second01".', $refused(self::graph($rows, ['exit_second01' => 'n3'])), 'a Set field row has no exit of its own');
        $this->assertSame('Node n2 has no port "set".', $refused(self::graph([self::row('first001')], ['set' => 'n3'])));
        $this->assertSame('Node n2 has no port "row_1".', $refused(self::graph($rows, ['row_1' => 'n3'])));
        $this->assertSame('Node n2 has no port "exit_BAD ID!".', $refused(self::graph([self::row('BAD ID!')], ['exit_BAD ID!' => 'n3'])));

        $kept = ['exit_first001' => 'n3', 'set' => 'n4', 'no' => 'n5'];
        $this->assertSame($kept, self::wires(FlowGraph::clean(self::graph($rows, $kept))));
    }

    public function test_S_328_2_3_deleting_or_switching_a_row_keeps_every_other_rows_wire(): void
    {
        $flow = $this->flow();
        $rows = [self::row('first001'), self::row('second01'), self::row('third001'), self::row('fourth01', 'set', 'f')];
        $wires = ['exit_first001' => 'n3', 'exit_second01' => 'n4', 'exit_third001' => 'n5', 'set' => 'n4', 'no' => 'n3'];
        $this->save($flow, self::graph($rows, $wires))->assertOk();
        $this->assertSame($wires, self::wires($this->reload($flow)));

        // Inalis ang gitnang row.
        unset($wires['exit_second01'], $rows[1]);
        $this->save($flow, self::graph(array_values($rows), $wires))->assertOk();
        $this->assertSame($wires, self::wires($this->reload($flow)));

        // Ang unang row: sariling exit → Set field.
        unset($wires['exit_first001']);
        $rows[0] = self::row('first001', 'set', 'f');
        $this->save($flow, self::graph(array_values($rows), $wires))->assertOk();
        $back = $this->reload($flow);
        $this->assertSame($wires, self::wires($back));
        $this->assertSame(['first001', 'third001', 'fourth01'], array_column($back['nodes'][1]['config']['rows'], 'id'));
        $this->assertSame(['exit_third001', 'set', 'no'], FlowGraph::ports($back['nodes'][1]));
    }

    public function test_S_328_2_4_publish_is_refused_for_a_set_row_with_no_field_name_and_the_draft_still_saves(): void
    {
        $flow = $this->flow();
        $rows = [self::row('first001'), self::row('second01', 'set', 'question'), self::row('third001', 'set', ' _ ')];
        $this->save($flow, self::graph($rows))->assertOk();
        $this->assertSame('', $this->reload($flow)['nodes'][1]['config']['rows'][2]['field']);

        $this->assertSame('This flow cannot be published: Condition + Set field step n2, row 3: "Set field" needs a field name.', $this->publish($flow)->assertStatus(422)->json('error'));
        $this->assertNull($flow->fresh()->published_at);

        // Ang row na may sariling exit ay walang kailangang field.
        $rows[2] = self::row('third001');
        $this->save($flow, self::graph($rows))->assertOk();
        $this->publish($flow)->assertOk();
        $this->assertNotNull($flow->fresh()->published_at);
    }

    /** Ang fixture ay ginawa ng code bago ang spec na ito (b2f75ac1), mula sa parehong input. */
    public function test_S_328_2_5_existing_boxes_are_cleaned_and_published_byte_for_byte_as_before(): void
    {
        $f = json_decode(file_get_contents(__DIR__ . '/fixtures/328/existing-boxes.json'), true, 512, JSON_THROW_ON_ERROR);
        $types = array_column($f['input']['nodes'], 'type');
        $this->assertSame([], array_values(array_diff(FlowGraph::TYPES, $types, ['condition_set', 'get_row', 'insert_row', 'update_row', 'upsert_row', 'booking_open_times', 'booking_book', 'booking_change', 'booking_fields'])), 'every existing type is in the fixture (the later steps are not)');

        $clean = FlowGraph::clean($f['input']);
        $this->assertSame($f['clean'], json_encode($clean));
        $ports = [];
        foreach ($clean['nodes'] as $n) $ports[$n['id']] = FlowGraph::ports($n);
        $this->assertSame($f['ports'], $ports);
        $this->assertSame($f['problems'], FlowGraph::publishProblems($clean));

        $flow = $this->flow();
        $this->save($flow, $f['input'])->assertOk();
        $this->assertSame($f['draft'], DB::table('chatbot_flows')->value('draft_graph'));
        $this->assertSame($f['notice'], $this->publish($flow)->assertOk()->json('notice'));
        $this->assertSame([$f['published'], $f['version']], [DB::table('chatbot_flows')->value('graph'), DB::table('chatbot_flow_versions')->value('graph')]);
    }
}

<?php

namespace Tests\Feature\OrderEncode;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;

/** Spec 315 OM-2 at OM-3 sa builder: ang "Wait for the result (and Astra)", ang max wait, ang timeout port at ang order_missing. */
class EncodeWaitBuilderTest extends UploadEncodeTestCase
{
    /** @return array<string, array{0: array, 1: array}> ang config na ipinasa → ang naka-save */
    public static function configs(): array
    {
        return [
            'wait off (default): the config is as before' => [[], ['astra' => true]],
            'an old config loads unchanged' => [['astra' => false], ['astra' => false]],
            'the 137 wait key is still dropped' => [['wait' => 120, 'astra' => true], ['astra' => true]],
            'wait off drops a max wait' => [['wait_result' => false, 'max_wait' => 90], ['astra' => true]],
            'wait on: default 180 s' => [['wait_result' => true], ['astra' => true, 'wait_result' => true, 'max_wait' => 180]],
            'wait on: 90 s' => [['wait_result' => '1', 'max_wait' => '90'], ['astra' => true, 'wait_result' => true, 'max_wait' => 90]],
            'wait on: below 30 is 30' => [['wait_result' => true, 'max_wait' => 5], ['astra' => true, 'wait_result' => true, 'max_wait' => 30]],
            'wait on: above 180 is 180 (amendment 315-1)' => [['wait_result' => true, 'max_wait' => 600], ['astra' => true, 'wait_result' => true, 'max_wait' => 180]],
            'wait on: not a number is 180' => [['wait_result' => true, 'max_wait' => 'soon'], ['astra' => true, 'wait_result' => true, 'max_wait' => 180]],
        ];
    }

    /** @dataProvider configs */
    public function test_S_315_3_the_wait_config_is_cleaned(array $config, array $saved): void
    {
        $this->assertSame($saved, FlowGraph::cleanConfig('encode_macro', $config));
    }

    public function test_S_315_3_the_timeout_port_is_there_only_when_the_wait_is_on(): void
    {
        $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => 'encode_macro', 'config' => ['astra' => true]]));
        $this->assertSame(['next', 'timeout', 'failed'], FlowGraph::ports(['type' => 'encode_macro', 'config' => ['astra' => true, 'wait_result' => true, 'max_wait' => 180]]));

        // Walang timeout port kapag naka-off ang wait: ang wire doon ay hindi tinatanggap (ang editor ang nagtatanggal nito sa Apply).
        $this->expectExceptionMessage('Node n5 has no port "timeout".');
        $this->graph(['n5' => ['encode_macro', ['wait_result' => false]], 'n3' => ['end'], 'n4' => ['end']],
            [['n1', 'next', 'n5'], ['n5', 'next', 'n3'], ['n5', 'timeout', 'n4']]);
    }

    public function test_S_315_3_the_wait_saves_and_reloads_with_its_timeout_wire(): void
    {
        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);
        $graph = $this->graph(['n5' => ['encode_macro', ['wait_result' => true, 'max_wait' => 150, 'astra' => true]], 'n3' => ['end'], 'n4' => ['end']],
            [['n1', 'next', 'n5'], ['n5', 'next', 'n3'], ['n5', 'timeout', 'n4']]);

        $this->putJson("/chatbot/flows/{$flow->id}/graph", ['graph' => $graph, 'version' => 0])->assertOk();
        $saved = $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('graph');

        $this->assertSame(['astra' => true, 'wait_result' => true, 'max_wait' => 150], collect($saved['nodes'])->firstWhere('id', 'n5')['config']);
        $this->assertContains(['from' => 'n5', 'port' => 'timeout', 'to' => 'n4'], $saved['edges']);
    }

    public function test_S_315_3_the_form_summary_port_label_and_help_explain_the_wait_and_order_missing(): void
    {
        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);

        $this->get("/chatbot/flows/{$flow->id}")->assertOk()
            ->assertSee('Wait for the result (and Astra)')
            ->assertSee('Max wait (seconds, 30 to 180)')
            ->assertSee("'\\n⏳ waits up to ' + (c.max_wait || 180) + ' s'", false)
            ->assertSee("timeout: 'timeout (no result in time)'", false)
            ->assertSee("case 'encode_macro': return ['next', ...(c.wait_result ? ['timeout'] : []), 'failed'];", false)
            ->assertSee('order_missing (barangay, city, province, address_line, full_address, barangay_address_line, city_address_line, province_address_line, full_address_address_line or blank)')
            ->assertSee('Off: runs in the background and goes on with next at once.');
    }

    public function test_S_315_1_the_variable_picker_lists_order_missing_with_help(): void
    {
        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);

        $groups = collect($this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('variable_groups'))->where('group', 'order');

        $this->assertContains('order_missing', $groups->pluck('name')->all());
        // Spec 322 S-322.3.9: ang help ay may mga value din ng lugar at address line na magkasama.
        $this->assertSame('Order: what the address lacks when order_hold_reason is address: barangay, city, province, address_line, full_address, or a place and the address line '
            . 'together (barangay_address_line, city_address_line, province_address_line, full_address_address_line: ask both in one message); blank otherwise',
            $groups->firstWhere('name', 'order_missing')['tip']);
    }
}

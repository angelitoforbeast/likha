<?php

namespace Tests\Feature\OrderEncode;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\WebhookDestinations;
use App\Services\Chatbot\WebhookHosts;

/** Spec 321 in the builder: the Webhook step's config, ports, publish check and the editor's rendered form and list. */
class FlowWebhookBuilderTest extends UploadEncodeTestCase
{
    private const KEY = 'whk_live_secret_0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(WebhookHosts::class, new class extends WebhookHosts {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    private function hooks(string $name = 'Hooks'): string
    {
        return app(WebhookDestinations::class)->add($name, 'https://hooks.example.com/orders?token=urlsecret', 'order_json', self::KEY, null)['id'];
    }

    /** Start → n6 Webhook → next n3, failed n4. */
    private function webhookGraph(string $destination): array
    {
        return $this->graph(['n6' => ['webhook', ['destination' => $destination]], 'n3' => ['end'], 'n4' => ['end']],
            [['n1', 'next', 'n6'], ['n6', 'next', 'n3'], ['n6', 'failed', 'n4']]);
    }

    private function publish(array $graph): \Illuminate\Testing\TestResponse
    {
        $flow = ChatbotFlow::create(['name' => 'Main ' . random_int(1, 99999), 'graph' => FlowGraph::blank()]);
        $this->putJson("/chatbot/flows/{$flow->id}/graph", ['graph' => $graph, 'version' => ChatbotFlow::find($flow->id)->draft_version])->assertOk();

        return $this->postJson("/chatbot/flows/{$flow->id}/publish", ['version' => ChatbotFlow::find($flow->id)->draft_version]);
    }

    public function test_s_321_2_4_the_webhook_type_has_next_and_failed_ports_and_a_clean_destination_config(): void
    {
        $this->assertContains('webhook', FlowGraph::TYPES);
        $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => 'webhook', 'config' => ['destination' => 'telesms']]));
        $this->assertSame(['destination' => 'telesms'], FlowGraph::cleanConfig('webhook', ['destination' => 'telesms', 'url' => 'https://x', 'key' => 'k', 'counts_order' => true]));
        $this->assertSame(['destination' => 'd0a1b2c3d'], FlowGraph::cleanConfig('webhook', ['destination' => 'd0a1b2c3d']));
        $this->assertSame(['destination' => ''], FlowGraph::cleanConfig('webhook', ['destination' => '../etc']));
        $this->assertSame(['destination' => ''], FlowGraph::cleanConfig('webhook', []));

        $graph = $this->webhookGraph('telesms');
        $this->assertSame(['n6', 'webhook', ['destination' => 'telesms']], [$graph['nodes'][1]['id'], $graph['nodes'][1]['type'], $graph['nodes'][1]['config']]);
        $this->expectExceptionMessage('Node n6 has no port "timeout".');
        $this->graph(['n6' => ['webhook', ['destination' => 'telesms']], 'n3' => ['end']], [['n1', 'next', 'n6'], ['n6', 'timeout', 'n3']]);
    }

    public function test_s_321_2_5_publish_needs_a_destination_that_exists_and_a_draft_still_saves(): void
    {
        $this->actingAs($this->user());
        $id = $this->hooks();

        $this->publish($this->webhookGraph($id))->assertOk();
        $this->publish($this->webhookGraph('telesms'))->assertOk();
        $this->assertStringContainsString('Webhook step n6 needs a destination', $this->publish($this->webhookGraph(''))->assertStatus(422)->json('error'));
        app(WebhookDestinations::class)->delete($id, null);
        $this->assertStringContainsString('Webhook step n6 posts to a destination that no longer exists', $this->publish($this->webhookGraph($id))->assertStatus(422)->json('error'));
    }

    public function test_s_321_2_6_the_editor_lists_destinations_by_name_and_format_only_and_never_the_url_or_key(): void
    {
        $this->actingAs($this->user());
        $id = $this->hooks();
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);

        $res = $this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk();
        $this->assertSame([['id' => 'telesms', 'name' => 'TeleSMS', 'format' => 'TeleSMS order'], ['id' => $id, 'name' => 'Hooks', 'format' => 'Order JSON']], $res->json('webhooks'));
        foreach ([self::KEY, 'urlsecret', 'hooks.example.com'] as $secret) $this->assertStringNotContainsString($secret, $res->getContent());
        foreach ([self::KEY, 'urlsecret'] as $secret) $this->assertStringNotContainsString($secret, $this->get("/chatbot/flows/{$flow->id}")->getContent());
    }

    public function test_s_321_2_6_the_editor_renders_the_webhook_step_its_ports_summary_and_form(): void
    {
        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);

        $this->get("/chatbot/flows/{$flow->id}")->assertOk()
            ->assertSee('data-add="webhook"', false)
            ->assertSee("webhook: 'Webhook'", false)
            ->assertSee("case 'sheet': case 'encode_order': case 'upload_macro': case 'webhook': return ['next', 'failed'];", false)
            ->assertSee('webhook: {destination: \'\'}', false)
            ->assertSee("if (n.type === 'webhook') webhookForm(c, body);", false)
            ->assertSee("Posts this run's order row (the row Upload to macro saved, or else the customer's open order row) to the destination.", false)
            ->assertSee('Destination')
            ->assertSee('.t-webhook .nd-h', false);
    }

    /** The rendered editor's inline scripts parse (node --check); without node on the machine: skipped, which is not a pass. */
    public function test_s_321_2_6_the_rendered_editor_script_is_valid_javascript(): void
    {
        try {
            $probe = new \Symfony\Component\Process\Process(['node', '--version']);
            $probe->run();
            $hasNode = $probe->isSuccessful();
        } catch (\Throwable) {
            $hasNode = false;
        }
        if (!$hasNode) $this->markTestSkipped('skipped: node not found');

        $this->actingAs($this->user());
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::blank()]);
        preg_match_all('#<script>(.*?)</script>#s', $this->get("/chatbot/flows/{$flow->id}")->assertOk()->getContent(), $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $i => $js) {
            $file = tempnam(sys_get_temp_dir(), 'ed321') . '.js';
            file_put_contents($file, $js);
            $check = new \Symfony\Component\Process\Process(['node', '--check', $file]);
            $check->run();
            @unlink($file);
            $this->assertTrue($check->isSuccessful(), 'script ' . $i . ': ' . trim($check->getErrorOutput()));
        }
    }

    public function test_s_321_6_2_existing_types_keep_their_ports_and_config(): void
    {
        $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => 'upload_macro', 'config' => []]));
        $this->assertSame(['next', 'failed'], FlowGraph::ports(['type' => 'encode_macro', 'config' => ['astra' => true]]));
        $this->assertSame(['next', 'timeout', 'failed'], FlowGraph::ports(['type' => 'encode_macro', 'config' => ['wait_result' => true]]));
        $this->assertSame(['next'], FlowGraph::ports(['type' => 'sequence', 'config' => []]));
        $this->assertSame(['astra' => true], FlowGraph::cleanConfig('encode_macro', []));
        $this->assertSame(['action' => 'subscribe', 'sequence_id' => 3], FlowGraph::cleanConfig('sequence', ['sequence_id' => 3]));
        $this->assertSame(['start', 'condition', 'send', 'set', 'ai', 'clear_ai', 'sheet', 'encode_order', 'upload_macro', 'encode_macro', 'sequence', 'end'],
            array_values(array_diff(FlowGraph::TYPES, ['webhook', 'condition_set', 'get_row', 'insert_row', 'update_row', 'upsert_row', 'booking_open_times', 'booking_book', 'booking_change', 'booking_fields'])));
    }
}

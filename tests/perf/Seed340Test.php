<?php

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 340: the throwaway SQLite file and made-up flows for browser340.mjs, which runs it (it isn't in a test suite). It
 * stops unless the database is its own file in storage/framework/testing/340.
 */
class Seed340Test extends ChatblastTestCase
{
    protected function setUp(): void
    {
        $file = str_replace('\\', '/', dirname(__DIR__, 2)) . '/storage/framework/testing/340/db.sqlite';
        if (getenv('DB_CONNECTION') !== 'sqlite' || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $file || !is_file($file) || filesize($file) !== 0) {
            throw new RuntimeException('Refusing to run: only for its own new and empty SQLite file.');
        }
        parent::setUp();
        if (str_replace('\\', '/', (string) DB::connection()->getDatabaseName()) !== $file) throw new RuntimeException('Refusing to run: another database is open.');
    }

    public function test_seed(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php', 'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php', 'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_11_14_100000_add_template_code_to_chatbot_flows.php']]);
        $this->user();

        // 20 copies of one flow, so each check has its own: red → n3, blue → n4, green → n5, no match → n6.
        $send = fn (string $id, int $y, string $text) => ['id' => $id, 'type' => 'send', 'x' => 752, 'y' => $y, 'config' => ['items' => [['type' => 'text', 'value' => $text]]]];
        $edge = fn (string $port, string $to) => ['from' => 'n2', 'port' => $port, 'to' => $to];
        $graph = FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 48, 'y' => 48],
            ['id' => 'n2', 'type' => 'condition', 'x' => 400, 'y' => 48, 'config' => ['rows' => array_map(fn ($v) => ['variable' => 'color', 'rule' => 'is', 'value' => $v], ['red', 'blue', 'green'])]],
            $send('n3', 48, 'The red answer'), $send('n4', 192, 'The blue answer'), $send('n5', 336, 'The green answer'), $send('n6', 480, 'No match')],
            'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], $edge('row_1', 'n3'), $edge('row_2', 'n4'), $edge('row_3', 'n5'), $edge('no', 'n6')]]);
        foreach (range(1, 20) as $i) {
            $flow = ChatbotFlow::create(['name' => "Made-up colors {$i}", 'graph' => $graph]);
            $flow->forceFill(['published_at' => now()])->save();
            DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($graph), 'note' => 'All three colors', 'created_at' => now()]);
        }
        $this->assertSame(20, ChatbotFlow::count());
    }
}

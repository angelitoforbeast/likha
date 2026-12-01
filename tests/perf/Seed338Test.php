<?php

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 338: the throwaway SQLite file and made-up flows for browser338.mjs, which runs it (it isn't in a test suite). It
 * has the tables of the chatbot tests. It stops unless the database is its own file in storage/framework/testing/338.
 */
class Seed338Test extends ChatblastTestCase
{
    protected function setUp(): void
    {
        $file = str_replace('\\', '/', dirname(__DIR__, 2)) . '/storage/framework/testing/338/db.sqlite';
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

        $b = fn (string $title, string $id, string $type = 'postback') => ['title' => $title, 'type' => $type, 'id' => $id] + ($type === 'web_url' ? ['url' => 'https://shop.example.test/'] : ['payload' => strtoupper($id)]);
        $send = fn (string $id, int $x, int $y, array $items, array $config = []) => ['id' => $id, 'type' => 'send', 'x' => $x, 'y' => $y, 'config' => ['items' => $items] + $config];
        $end = fn (string $id, int $x, int $y) => ['id' => $id, 'type' => 'end', 'x' => $x, 'y' => $y];
        $text = fn (string $value, array $more = []) => ['type' => 'text', 'value' => $value] + $more;
        $start = ['id' => 'n1', 'type' => 'start', 'x' => 48, 'y' => 48];
        $edge = fn (string $from, string $port, string $to) => ['from' => $from, 'port' => $port, 'to' => $to];
        $many = [
            $text('First made-up message', ['buttons' => [$b('WWWWWWWWWWWWWWWWWWWW', 'wide0001'), $b('😊🎉👍 Order na po!', 'emoj0001'), $b('', 'none0001')]]),
            $text('Second made-up message', ['buttons' => [$b('Our made-up shop', 'site0001', 'web_url')]]),
            $text('Pick a size', ['quick_replies' => array_map(fn ($i) => ['title' => 'Size ' . $i, 'payload' => 'SIZE_' . $i, 'id' => sprintf('size%04d', $i)], range(1, 13))]),
        ];
        $flows = [
            'Made-up flow 1 (plain)' => [[$start, $send('n2', 400, 48, [$text('Hello! How can we help?')]), $end('n3', 752, 48)],
                [$edge('n1', 'next', 'n2'), $edge('n2', 'continue', 'n3')]],
            'Made-up flow 2 (waits)' => [[$start, $send('n2', 400, 48, [$text('What would you like?', ['buttons' => [$b('Order na', 'ordr0001'), $b('Magtanong', 'magt0001'), $b('Shop', 'shop0001', 'web_url')]])],
                ['wait' => true, 'skip_after' => ['amount' => 30, 'unit' => 'minutes']]), $end('n3', 752, 48), $end('n4', 752, 144), $end('n5', 752, 240), $end('n6', 752, 336)],
                [$edge('n1', 'next', 'n2'), $edge('n2', 'reply', 'n3'), $edge('n2', 'tap_ordr0001', 'n4'), $edge('n2', 'tap_magt0001', 'n5'), $edge('n2', 'skipped', 'n6')]],
            'Made-up flow 3 (many buttons)' => [[$start, $send('n2', 400, 48, $many), $end('n3', 752, 48), $send('n4', 1104, 48, $many, ['wait' => true, 'skip_after' => ['amount' => 1, 'unit' => 'hours']]),
                $end('n5', 1456, 48), $end('n6', 400, 800)],
                [$edge('n1', 'next', 'n2'), $edge('n2', 'continue', 'n3'), $edge('n4', 'reply', 'n5'), $edge('n4', 'tap_size0013', 'n6'), $edge('n4', 'skipped', 'n5')]],
            // Saved before buttons had ids.
            'Made-up flow 4 (old)' => [[$start, $send('n2', 400, 48, [$text('An old made-up question', ['buttons' => [['title' => 'Yes', 'type' => 'postback', 'payload' => 'YES'], ['title' => 'No', 'type' => 'postback', 'payload' => 'NO']]])],
                ['wait' => true]), $end('n3', 752, 48)], [$edge('n1', 'next', 'n2'), $edge('n2', 'reply', 'n3')]],
            // For the clicks right after typing; browser338.mjs never saves these two.
            'Made-up flow 5 (typing)' => [[$start, $send('n2', 400, 48, [$text('Pick one', ['buttons' => [$b('One', 'one00001'), $b('Shop', 'shop0001', 'web_url')]]),
                $text('Pick a size', ['quick_replies' => [['title' => 'Small', 'payload' => 'SMALL', 'id' => 'small001']]])])], [$edge('n1', 'next', 'n2')]],
            'Made-up flow 6 (text only)' => [[$start, $send('n2', 400, 48, [$text('Hello!')])], [$edge('n1', 'next', 'n2')]],
            // The wire of n7 is first, so when it's removed, the next one takes its place in the list.
            'Made-up flow 7 (condition)' => [[$start, ['id' => 'n2', 'type' => 'condition', 'x' => 400, 'y' => 48, 'config' => ['rows' => array_map(fn ($v) => ['variable' => 'status', 'rule' => 'is', 'value' => $v], ['red', 'green', 'blue'])]],
                $end('n3', 752, 48), $end('n4', 752, 144), $end('n5', 752, 240), $end('n6', 752, 336), $send('n7', 400, 432, [$text('A made-up message')]), $end('n8', 752, 432), $end('n9', 752, 528)],
                [$edge('n7', 'continue', 'n8'), $edge('n1', 'next', 'n2'), $edge('n2', 'row_1', 'n3'), $edge('n2', 'row_2', 'n4'), $edge('n2', 'row_3', 'n5'), $edge('n2', 'no', 'n6')]],
        ];
        foreach ($flows as $name => [$nodes, $edges]) {
            $flow = ChatbotFlow::create(['name' => $name, 'graph' => FlowGraph::clean(['nodes' => $nodes, 'edges' => $edges])]);
            $flow->forceFill(['published_at' => now()])->save();
        }
        // A made-up Botcake page uses flow 1: the form says that it gets the text only.
        app(PageSettings::class)->set('Made-up Botcake Page', 'chatbot', 'flow_id', '1', false, null, true);
        $this->assertSame(7, ChatbotFlow::count());
    }
}

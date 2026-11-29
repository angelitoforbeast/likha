<?php

namespace Tests\Feature\Chatblast;

use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Spec 328: ang mga talaan ng "Condition + Set field": ang mga linya sa Inbox, ang Test tab (walang nababago sa totoong
 * customer), ang listahan ng variable at ang Check ng page.
 */
class ConditionSetRecordsTest extends ChatblastTestCase
{
    private const SEND = 'https://botcake.io/api/public_api/v1/pages/1001/flows/send_content';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
        ]]);
        config(['services.chatbot.replies_enabled' => true]);
        $this->page('Page Uno', '1001');
        $this->travelTo('2026-11-30 12:00:00');
        Http::fake([self::SEND => Http::response(['success' => true])]);
    }

    private const ROWS = [
        ['id' => 'proceed1', 'variable' => 'last_input', 'rule' => 'is', 'value' => 'proceed', 'then' => 'exit', 'field' => 'OLD NAME', 'text' => 'Only {{Prompt 2}}'],
        ['id' => 'askbrgy1', 'variable' => 'last_input', 'rule' => 'is', 'value' => 'barangay', 'then' => 'set', 'field' => 'address question', 'text' => 'Anong barangay po, {{first_name}}?'],
    ];

    private function flow(): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'condition_set', 'config' => ['rows' => self::ROWS]],
            ['id' => 'n3', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => '{{address question}}']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'set', 'to' => 'n3']]])]);
        app(ChatbotPage::class)->link('Page Uno', $flow);

        return $flow;
    }

    private function say(string $message, string $at): void
    {
        app(ChatbotRunner::class)->handle(BotcakeChat::create(['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => '7001', 'name' => 'Ana Cruz',
            'message' => $message, 'payload' => [], 'received_at' => $at])->id);
    }

    private static function real(): array
    {
        return DB::table('chatbot_customer_values')->where('psid', 7001)->orderBy('key')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_S_328_3_1_the_inbox_shows_the_row_and_the_field_in_plain_english(): void
    {
        $this->flow();
        $this->say('barangay', '2026-11-30 11:57:00');
        $this->say('proceed', '2026-11-30 11:58:00');
        $this->say('magkano', '2026-11-30 11:59:00');
        $this->actingAs($this->user());

        $lines = collect($this->getJson('/chatbot/inbox/thread?page_id=1001&psid=7001&events=1')->assertOk()->json('items'));
        $this->assertSame([
            'Condition n2 → row 2', 'Custom field value changed — ADDRESS QUESTION was set to Anong barangay po, Ana?',
            'Condition n2 → row 1', 'Condition n2 → no match',
        ], $lines->whereIn('type', ['condition', 'field'])->pluck('text')->values()->all());
        $this->assertSame(['Anong barangay po, Ana?'], $lines->where('side', 'out')->map(fn ($x) => $x['messages'][0]['text'])->values()->all());
        $panel = $this->getJson('/chatbot/inbox/panel?page_id=1001&psid=7001')->assertOk()->json();
        $this->assertContains(['n1', 'n2', 'n3'], array_column($panel['runs'], 'path'));
    }

    public function test_S_328_3_3_the_test_tab_shows_the_matched_row_and_changes_no_real_customer(): void
    {
        $flow = $this->flow();
        (new CustomerFields(1001, 7001))->set('address question', 'the real value');
        $before = self::real();
        $this->assertCount(1, $before);
        $this->actingAs($this->user());
        $test = fn (string $m) => $this->postJson('/chatbot/test/send', ['page_name' => 'Page Uno', 'flow_id' => $flow->id, 'version' => 'published', 'message' => $m])->assertOk()->json();

        $res = $test('barangay');
        $this->assertContains(['node' => 'n2', 'type' => 'condition_set', 'port' => 'set', 'note' => 'Row 2: last input is; set address question'], $res['path']);
        $this->assertSame('Anong barangay po, Test?', $res['sends'][0]['messages'][0]['text']);
        $this->assertSame([['key' => 'address question', 'from' => null, 'to' => 'Anong barangay po, Test?']], $res['changes']);
        $this->assertContains(['node' => 'n2', 'type' => 'condition_set', 'port' => 'exit_proceed1', 'note' => 'Row 1: last input is'], $test('proceed')['path']);
        $this->assertContains(['node' => 'n2', 'type' => 'condition_set', 'port' => 'no', 'note' => 'No row matched'], $test('magkano')['path']);

        $this->assertSame($before, self::real(), 'the real customer is untouched');
        $this->assertSame(0, DB::table('chatbot_events')->count(), 'the Test tab records no events');
        Http::assertNothingSent();
    }

    public function test_S_328_3_4_the_variable_list_names_the_box_for_a_set_row_and_not_for_an_exit_row(): void
    {
        $flow = $this->flow();
        $this->actingAs($this->user());

        $customer = collect($this->getJson("/chatbot/flows/{$flow->id}/graph")->assertOk()->json('variable_groups'))->where('group', 'customer')->pluck('tip', 'name')->all();
        $this->assertSame(['ADDRESS QUESTION' => 'Customer field: set by n2 (Condition + Set field)'], $customer);
    }

    public function test_S_328_3_4_the_page_check_knows_the_field_and_ignores_what_an_exit_row_still_stores(): void
    {
        $flow = $this->flow();
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'main_flow', 'Tanong: {{address question}} {{OLD NAME}}');
        $this->actingAs($this->user());

        $reasons = implode("\n", $this->getJson('/chatbot/check?page_name=Page%20Uno')->assertOk()->json('reasons'));
        $this->assertStringNotContainsString('{{address question}}', $reasons, 'a field the box sets is known');
        $this->assertStringContainsString('uses {{OLD NAME}} (unknown)', $reasons, 'an exit row sets nothing');

        // Ang text na naiwan sa row na may sariling exit ay hindi ipinapadala: hindi kailangan ng page ang botfield nito.
        $names = ChatbotPageCheck::names($flow->graph);
        $this->assertNotContains('prompt 2', $names);
        foreach (['first name', 'last input', 'address question'] as $name) $this->assertContains($name, $names);
    }
}

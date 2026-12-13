<?php

namespace Tests\Feature\Company\S368b\A;

use App\Http\Controllers\ChatbotFlowController;
use App\Models\ChatbotFlow;
use App\Models\ChatbotSequence;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.4: /chatbot/sequences (shared sequences) counts and lists the subscribers of the user's
 * company's pages only; the flow editor's saved customer fields come from the company's pages only.
 */
class ChatbotSequenceScreensCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_11_07_100000_turn_off_exit_on_reply_on_chatbot_sequences.php',
        ]]);
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->travelTo('2026-10-20 10:00:00');
    }

    /** One shared sequence: two likha customers, one incepxion customer. */
    private function drip(): ChatbotSequence
    {
        $seq = ChatbotSequence::create(['name' => 'Drip', 'active' => true, 'exit_on_reply' => false]);
        foreach ([[1001, 7001], [1001, 7002], [2001, 7003]] as [$page, $psid]) {
            DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $seq->id, 'page_id' => $page, 'psid' => $psid, 'status' => 'active',
                'current_step' => 1, 'next_send_at' => now()->addHour(), 'enrolled_via' => 'other', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $seq;
    }

    private function signIn(string $co): void
    {
        $user = $this->user('CEO', $co . '@example.test');
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    public function test_S_368b_1_the_sequence_list_counts_the_companys_subscribers(): void
    {
        $this->twoCompanies();
        $seq = $this->drip();

        $this->signIn('likha');
        $this->get('/chatbot/sequences')->assertOk()->assertViewHas('counts', fn ($c) => (int) $c[$seq->id]['active'] === 2);
        $this->signIn('incepxion');
        $this->get('/chatbot/sequences')->assertOk()->assertViewHas('counts', fn ($c) => (int) $c[$seq->id]['active'] === 1);
    }

    public function test_S_368b_1_the_subscribers_are_the_companys_and_another_companys_page_shows_none(): void
    {
        $this->twoCompanies();
        $seq = $this->drip();

        $this->signIn('incepxion');
        $this->get('/chatbot/sequences/' . $seq->id . '/subscribers')->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('psid')->map(fn ($p) => (int) $p)->all() === [7003]);
        $this->get('/chatbot/sequences/' . $seq->id . '/subscribers?page_id=1001')->assertOk()->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        $this->signIn('likha');
        $this->get('/chatbot/sequences/' . $seq->id . '/subscribers')->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('psid')->map(fn ($p) => (int) $p)->sort()->values()->all() === [7001, 7002]);
    }

    public function test_S_368b_1_the_flow_editor_lists_the_customer_fields_of_the_companys_pages(): void
    {
        $this->twoCompanies();
        $flow = ChatbotFlow::create(['name' => 'Shared', 'graph' => FlowGraph::clean(['nodes' => [['id' => 'n1', 'type' => 'start']], 'edges' => []])]);
        foreach (['Shop L', 'Shop I'] as $page) {
            DB::table('page_settings')->insert(['page_name' => $page, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => (string) $flow->id, 'active' => true]);
            PageSettings::forget($page);
        }
        DB::table('chatbot_customer_values')->insert([
            ['page_id' => 1001, 'psid' => 7001, 'key' => 'likha size', 'value' => 'M', 'updated_at' => now()],
            ['page_id' => 2001, 'psid' => 7003, 'key' => 'incepxion color', 'value' => 'red', 'updated_at' => now()],
        ]);
        $keys = fn () => (fn () => $this->savedCustomerKeys($flow))->call(app(ChatbotFlowController::class));

        $this->signIn('likha');
        $this->assertSame(['likha size'], $keys());
        $this->signIn('incepxion');
        $this->assertSame(['incepxion color'], $keys());
    }

    public function test_S_368b_4_one_company_the_list_counts_every_page(): void
    {
        $seq = $this->drip();
        $this->actingAs($this->user());
        DB::enableQueryLog();
        $this->get('/chatbot/sequences')->assertOk()->assertViewHas('counts', fn ($c) => (int) $c[$seq->id]['active'] === 3);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('"page_id" not in', $sql);
        $this->assertStringNotContainsString("'site'", $sql);
    }
}

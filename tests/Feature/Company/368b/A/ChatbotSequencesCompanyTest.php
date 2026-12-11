<?php

namespace Tests\Feature\Company\S368b\A;

use App\Jobs\RunChatbotSequenceStep;
use App\Models\BotcakeChat;
use App\Models\ChatbotFlow;
use App\Models\ChatbotSequence;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\ChatbotSequences;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3/.4: the chatbot runtime (an inbound chat's run, the sequence tick, its step job and the step
 * itself) runs as the company of the customer's page, so its sends, AI and gateway keys are that company's. With one
 * company nothing changes: the tick reads the same columns and no company row is read.
 */
class ChatbotSequencesCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    /** @var array<int, array{0: string, 1: string}> page id => company at the moment of each Botcake send */
    private array $sends = [];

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
        ]]);
        config(['services.chatbot.replies_enabled' => true]);
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        Http::fake(['https://botcake.io/*' => function (HttpRequest $r) {
            if (preg_match('~/pages/(\d+)/flows/send_content~', $r->url(), $m)) $this->sends[] = [$m[1], Company::current()];

            return Http::response(['success' => true]);
        }]);
        $this->travelTo('2026-10-21 09:00:00');
    }

    private function flowSending(string $text): ChatbotFlow
    {
        $flow = ChatbotFlow::create(['name' => 'Flow ' . $text, 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'], ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => $text]]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);

        return $flow->fresh();
    }

    private function chatOn(string $pageId, string $page, string $psid = '7001'): BotcakeChat
    {
        return BotcakeChat::create(['page_id' => $pageId, 'page_name' => $page, 'psid' => $psid, 'name' => 'Ana Cruz', 'message' => 'Hi', 'payload' => [], 'received_at' => now()]);
    }

    /** Both pages' customers in a one-step sequence, due at 10:00. */
    private function subscribeBoth(): ChatbotSequence
    {
        $seq = ChatbotSequence::create(['name' => 'Drip', 'active' => true, 'exit_on_reply' => true]);
        $seq->steps()->create(['position' => 1, 'delay_amount' => 1, 'delay_unit' => 'hours', 'flow_id' => $this->flowSending('Step 1')->id, 'active' => true]);
        foreach (['1001' => 'Shop L', '2001' => 'Shop I'] as $id => $page) {
            $this->chatOn($id, $page);
            app(ChatbotSequences::class)->subscribe($seq->id, (int) $id, 7001, 'other');
        }

        return $seq;
    }

    public function test_S_368b_3_the_tick_queues_each_step_as_its_pages_company_and_the_step_sends_as_it(): void
    {
        $this->twoCompanies();
        $this->subscribeBoth();
        $jobs = [];
        Event::listen(JobProcessing::class, function (JobProcessing $e) use (&$jobs) {
            if ($e->job->resolveName() === RunChatbotSequenceStep::class) $jobs[] = $e->job->payload()['company'] ?? null;
        });

        $this->travelTo('2026-10-21 10:01:00');
        Artisan::call('chatbot:sequence-tick');

        sort($jobs);
        $this->assertSame(['incepxion', 'likha'], $jobs);
        $this->assertEqualsCanonicalizing([['1001', 'likha'], ['2001', 'incepxion']], $this->sends);
    }

    public function test_S_368b_3_a_step_run_outside_its_job_still_runs_as_its_pages_company(): void
    {
        $this->twoCompanies();
        $this->subscribeBoth();
        $this->travelTo('2026-10-21 10:01:00');
        $sub = DB::table('chatbot_sequence_subscriptions')->where('page_id', 2001)->value('id');

        $this->assertSame('completed', app(ChatbotSequences::class)->runStep((int) $sub)); // the one step ran, the sequence is done
        $this->assertSame([['2001', 'incepxion']], $this->sends);
        $this->assertSame('likha', Company::current()); // restored after the step
    }

    public function test_S_368b_3_an_inbound_chat_runs_as_its_pages_company(): void
    {
        $this->twoCompanies();
        $flow = $this->flowSending('Hello');
        foreach (['Shop I', 'Shop L'] as $page) {
            DB::table('page_settings')->insert(['page_name' => $page, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => (string) $flow->id, 'active' => true]);
            PageSettings::forget($page);
        }

        $this->assertSame('done', app(ChatbotRunner::class)->handle($this->chatOn('2001', 'Shop I')->id));
        $this->assertSame('done', app(ChatbotRunner::class)->handle($this->chatOn('1001', 'Shop L')->id));
        $this->assertSame([['2001', 'incepxion'], ['1001', 'likha']], $this->sends);
    }

    public function test_S_368b_3_sequence_lateness_counts_the_company_it_runs_for(): void
    {
        $this->twoCompanies();
        $this->subscribeBoth();
        DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => 1, 'page_id' => 2001, 'psid' => 7002, 'status' => 'active',
            'current_step' => 1, 'next_send_at' => '2026-10-21 10:00:00', 'enrolled_via' => 'other', 'created_at' => now(), 'updated_at' => now()]);
        $this->travelTo('2026-10-21 10:30:00');
        $due = function (array $args): string {
            $this->assertSame(0, Artisan::call('chatbot:sequence-lateness', ['--date' => '2026-10-21'] + $args));
            $line = collect(explode("\n", Artisan::output()))->first(fn ($l) => str_contains($l, '| 10:00'));

            return trim(explode('|', (string) $line)[3] ?? '');
        };

        $this->assertSame('1', $due([]), 'the server\'s company (likha): its one customer');
        $this->assertSame('2', $due(['--company' => 'incepxion']), 'incepxion: its two customers');
    }

    public function test_S_368b_4_one_company_the_tick_reads_the_same_columns_and_no_company_row(): void
    {
        $this->subscribeBoth();
        $this->travelTo('2026-10-21 10:01:00');
        DB::enableQueryLog();
        Artisan::call('chatbot:sequence-tick');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertEqualsCanonicalizing([['1001', 'likha'], ['2001', 'likha']], $this->sends);
        $this->assertMatchesRegularExpression('/select "s"\."id", "s"\."next_send_at", "s"\."dispatched_at"(, "s"\."send_request_id", "s"\."attempt")? from "chatbot_sequence_subscriptions"/', $sql);
        $this->assertStringNotContainsString('"s"."page_id" from', $sql);
        $this->assertStringNotContainsString("'site'", $sql);
        $this->assertStringNotContainsString('company.', $sql);
    }
}

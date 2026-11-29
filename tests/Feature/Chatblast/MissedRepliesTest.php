<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\RunChatbotFlow;
use App\Jobs\RunMissedReplies;
use App\Models\ChatbotFlow;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\ChatbotEvents;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotRunner;
use App\Services\Chatbot\CustomerFields;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\MissedReplies;
use App\Services\Chatbot\MissedRepliesRefused;
use App\Services\PageSettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 325, /chatbot/speed/missed: the customers an outage left unanswered, previewed and answered again with the Main
 * Flow. Now is 2026-11-29 12:00 (Manila). Page Uno (1001), Page Dos (1002) and Page Kwatro (1004) run the Main flow on
 * Botcake; Page Tres (1003) is switched off. Fake Botcake HTTP: no real call.
 */
class MissedRepliesTest extends ChatblastTestCase
{
    private const SEND = 'botcake.io/api/public_api/v1/pages/*/flows/send_content';
    private const NAMES = ['1001' => 'Page Uno', '1002' => 'Page Dos', '1003' => 'Page Tres', '1004' => 'Page Kwatro'];
    private const WINDOW = ['from' => '2026-11-28T11:00', 'to' => '2026-11-29T10:00', 'pages' => ['1001', '1002', '1003']];

    private int $flowId;
    /** @var array<int, string> the psids Botcake answers with a failure, and the text it says */
    private array $fail = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
        ]]);
        config(['services.chatbot.replies_enabled' => true, 'services.chatbot.ai_async' => false, 'services.botcake.async_sends' => false]);
        Http::fake([self::SEND => function (HttpRequest $r) {
            $why = $this->fail[(string) ($r->data()['psid'] ?? '')] ?? null;

            return $why === null ? Http::response(['success' => true]) : Http::response(['success' => false, 'message' => $why]);
        }, 'botcake.io/*' => Http::response(['success' => true])]);
        $this->travelTo('2026-11-29 12:00:00');
        foreach (self::NAMES as $id => $name) $this->page($name, (string) $id);
        // The Main flow: an opening question that waits for the answer, then the next message.
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'Hello po! You wrote at {{last_interaction}}']], 'wait' => true, 'save_to' => 'answer']],
            ['id' => 'n3', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'Got: {{answer}}']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'reply', 'to' => 'n3']]])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        foreach (self::NAMES as $name) app(ChatbotPage::class)->link($name, $flow->fresh());
        app(PageSettings::class)->set('Page Tres', 'chatbot', 'active', '0', false, null, true);
        $this->flowId = $flow->id;
    }

    private function chat(string $page, string $psid, string $at, array $payload = [], string $text = 'Magkano po?'): int
    {
        return (int) DB::table('botcake_chats')->insertGetId(['page_id' => $page, 'page_name' => self::NAMES[$page], 'psid' => $psid, 'name' => 'Ana Cruz',
            'message' => $text, 'received_at' => $at, 'payload' => json_encode($payload + ['message' => ['text' => $text]])]);
    }

    private function reply(string $page, string $psid, ?int $chat, string $at, string $status = 'sent', array $extra = []): void
    {
        DB::table('chatbot_replies')->insert($extra + ['page_id' => (int) $page, 'psid' => (int) $psid, 'chat_id' => $chat, 'flow_id' => $this->flowId, 'node_id' => 'n2',
            'kind' => 'send', 'status' => $status, 'sent_at' => $at] + ($status === 'failed' ? ['error' => 'Botcake said "(#551) This person isn\'t available right now." (HTTP 200)'] : []));
    }

    private function field(string $page, string $psid, string $key, string $value): void
    {
        DB::table('chatbot_customer_values')->insert(['page_id' => (int) $page, 'psid' => (int) $psid, 'key' => $key, 'value' => $value, 'updated_at' => now()]);
    }

    private function event(string $page, string $psid, string $type, string $at): void
    {
        DB::table('chatbot_events')->insert(['page_id' => (int) $page, 'psid' => (int) $psid, 'type' => $type, 'detail' => '{}', 'created_at' => $at]);
    }

    /**
     * The outage (window 2026-11-28 11:00 to 2026-11-29 10:00 on Page Uno, Dos and Tres):
     * - 7002 (21:00, failed), 7001 (01:00, never sent), 7006 (04:00, the question never arrived), 7010 (12:40, answered
     *   only on a later message after the window): still within 24h, least time left first in that order.
     * - 7004 ordered, 7005 has the question delivered, 7007 bot paused, 7008 already done by this tool, 7009 window
     *   closed, 7013 on a page that is off: unanswered but skipped.
     * - Not candidates: 7003 answered, 7014 twin rows answered once, 7016 answered on its last message, 7012 only an ad
     *   open and a Botcake copy, 7011 only sequence sends, 7017 before the window, 7015 on a page not chosen.
     */
    private function outage(): void
    {
        $wait = $this->flowId . ':n2';
        $c = $this->chat('1001', '7002', '2026-11-28 21:00:00');
        $this->reply('1001', '7002', $c, '2026-11-28 21:00:03', 'failed');
        $this->chat('1001', '7001', '2026-11-29 01:00:00');
        $this->reply('1001', '7001', null, '2026-11-29 01:30:00', 'sent', ['sequence_id' => 5, 'sequence_step' => 1]); // a sequence send is no reply
        $c = $this->chat('1001', '7003', '2026-11-29 09:00:00');
        $this->reply('1001', '7003', $c, '2026-11-29 09:00:04');
        $this->chat('1001', '7004', '2026-11-29 02:00:00');
        $this->event('1001', '7004', 'order', '2026-11-29 03:00:00');
        $this->chat('1001', '7005', '2026-11-29 03:00:00');
        $this->field('1001', '7005', CustomerFields::WAIT, $wait);
        $this->chat('1001', '7006', '2026-11-29 04:00:00');
        $this->field('1001', '7006', CustomerFields::WAIT, $wait);
        $this->field('1001', '7006', CustomerFields::WAIT_UNSENT, $wait);
        $this->chat('1001', '7012', '2026-11-29 05:00:00', ['_standby' => true]);
        $this->chat('1001', '7012', '2026-11-29 05:00:01', [\App\Services\Chatbot\ChatbotInbound::AD_OPEN => true]);
        $c = $this->chat('1001', '7014', '2026-11-29 06:00:00');
        $this->chat('1001', '7014', '2026-11-29 06:00:00');
        $this->reply('1001', '7014', $c, '2026-11-29 06:00:05');
        $c = $this->chat('1001', '7016', '2026-11-29 07:00:00');
        $this->reply('1001', '7016', $c, '2026-11-29 07:00:05', 'failed');
        $c = $this->chat('1001', '7016', '2026-11-29 08:00:00');
        $this->reply('1001', '7016', $c, '2026-11-29 08:00:05');
        $this->chat('1001', '7017', '2026-11-28 10:30:00');
        $this->chat('1002', '7007', '2026-11-29 05:00:00');
        $this->field('1002', '7007', CustomerFields::BOT_PAUSED, '1');
        $this->chat('1002', '7008', '2026-11-29 06:00:00');
        $this->event('1002', '7008', MissedReplies::EVENT, '2026-11-29 11:00:00');
        $this->chat('1002', '7009', '2026-11-28 12:30:00');
        $this->chat('1002', '7010', '2026-11-28 12:40:00');
        $c = $this->chat('1002', '7010', '2026-11-29 11:00:00');
        $this->reply('1002', '7010', $c, '2026-11-29 11:00:04');
        $this->reply('1002', '7011', null, '2026-11-29 02:00:00', 'sent', ['sequence_id' => 5, 'sequence_step' => 2]);
        $this->chat('1003', '7013', '2026-11-29 01:30:00');
        $this->chat('1004', '7015', '2026-11-29 01:30:00');
    }

    private function ceo(): void
    {
        $this->actingAs($this->user('CEO', 'ceo@example.test'));
    }

    private function missed(): MissedReplies
    {
        return app(MissedReplies::class);
    }

    private function preview(array $input = self::WINDOW): array
    {
        return $this->missed()->preview(MissedReplies::window($input));
    }

    /** The psids Botcake was asked to send to, in order, and the first text of each. */
    private function sends(): array
    {
        return collect(Http::recorded())->map(fn ($x) => $x[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), '/flows/send_content'))
            ->map(fn (HttpRequest $r) => [(string) $r->data()['psid'], (string) ($r->data()['data']['content']['messages'][0]['text'] ?? '')])->values()->all();
    }

    private function start(array $input = self::WINDOW): array
    {
        return $this->missed()->start(MissedReplies::window($input), $this->user('CEO', 'ceo-' . uniqid() . '@example.test'));
    }

    /** $n customers on Page Uno, each with one message that was never answered, a minute apart from 2026-11-29 00:00. */
    private function many(int $n, int $first = 8000): void
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['page_id' => '1001', 'page_name' => 'Page Uno', 'psid' => (string) ($first + $i), 'name' => 'Ana Cruz', 'message' => 'Hm',
                'received_at' => date('Y-m-d H:i:s', strtotime('2026-11-29 00:00:00') + 60 * $i), 'payload' => json_encode(['message' => ['text' => 'Hm']])];
        }
        foreach (array_chunk($rows, 200) as $chunk) DB::table('botcake_chats')->insert($chunk);
    }

    private const MANY = ['from' => '2026-11-28T23:00', 'to' => '2026-11-29T10:00', 'pages' => ['1001']];

    // S-325.1 Preview before sending

    public function test_S_325_1_1_the_preview_counts_every_bucket_per_page_and_the_first_window_that_closes(): void
    {
        $this->outage();
        $p = $this->preview();

        $row = fn (array $r) => array_intersect_key($r, array_flip(['unanswered', 'within', 'ordered', 'delivered', 'paused', 'done', 'off', 'closed', 'first_close']));
        $this->assertSame(['Page Dos', 'Page Tres', 'Page Uno'], array_column($p['pages'], 'page'));
        $this->assertSame(['unanswered' => 4, 'ordered' => 0, 'done' => 1, 'off' => 0, 'paused' => 1, 'delivered' => 0, 'closed' => 1, 'within' => 1, 'first_close' => '2026-11-30 11:00'], $row($p['pages'][0]));
        $this->assertSame(['unanswered' => 1, 'ordered' => 0, 'done' => 0, 'off' => 1, 'paused' => 0, 'delivered' => 0, 'closed' => 0, 'within' => 0, 'first_close' => null], $row($p['pages'][1]));
        $this->assertSame(['unanswered' => 5, 'ordered' => 1, 'done' => 0, 'off' => 0, 'paused' => 0, 'delivered' => 1, 'closed' => 0, 'within' => 3, 'first_close' => '2026-11-29 21:00'], $row($p['pages'][2]));
        $this->assertSame(['unanswered' => 10, 'ordered' => 1, 'done' => 1, 'off' => 1, 'paused' => 1, 'delivered' => 1, 'closed' => 1, 'within' => 4, 'first_close' => '2026-11-29 21:00'], $row($p['total']));
        $this->assertSame(['7002', '7001', '7006', '7010'], array_column($p['customers'], 'psid'), 'least window time left first');

        // The controller JSON: the same counts, no customer list.
        $this->ceo();
        $json = $this->getJson('/chatbot/speed/missed/preview?' . http_build_query(self::WINDOW))->assertOk();
        $json->assertJsonPath('total.within', 4)->assertJsonPath('total.unanswered', 10)->assertJsonPath('total.first_close', '2026-11-29 21:00')->assertJsonMissingPath('customers');

        // The rendered page: every label, the counts per page and the button.
        $html = $this->get('/chatbot/speed/missed?' . http_build_query(self::WINDOW))->assertOk()->getContent();
        foreach (['Unanswered', 'Still within 24h', 'Already ordered', 'Question already delivered', 'Bot paused', 'Already done', 'Page not running', 'Window closed',
            'First window closes at 2026-11-29 21:00 (Manila)', 'Send to 4 customers'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertSame(1, preg_match('#data-mr-page-row="1001">.*?data-mr-col="unanswered">5<.*?data-mr-col="ordered">1<.*?data-mr-col="delivered">1<.*?data-mr-col="within">3<#s', $html));
        $this->assertSame(1, preg_match('#data-mr-page-row="1002">.*?data-mr-col="done">1<.*?data-mr-col="paused">1<.*?data-mr-col="closed">1<.*?data-mr-col="within">1<#s', $html));
        $this->assertSame(1, preg_match('#data-mr-page-row="1003">.*?data-mr-col="off">1<#s', $html));
        $this->assertSame(1, preg_match('#data-mr-page-row="total">.*?data-mr-col="unanswered">10<.*?data-mr-col="within">4<#s', $html));
    }

    public function test_S_325_1_2_a_20_hour_window_on_25_pages_reads_only_through_indexes_within_the_budget(): void
    {
        $pages = [];
        $s = app(PageSettings::class);
        for ($i = 1; $i <= 25; $i++) {
            $id = (string) (3000 + $i);
            $pages[] = $id;
            $s->set('Page ' . $id, 'botcake', 'page_id', $id);
        }
        Cache::flush(); // the page list (pageMap) is cached
        // 25 pages x 40 customers in the window, chats before and after it, and many reply rows of other customers.
        $chats = $replies = [];
        foreach ($pages as $p => $id) {
            for ($c = 0; $c < 40; $c++) {
                $at = date('Y-m-d H:i:s', strtotime('2026-11-28 15:00:00') + 1700 * $c + $p);
                $chats[] = ['page_id' => $id, 'page_name' => 'Page ' . $id, 'psid' => (string) (900000 + $p * 100 + $c), 'name' => 'X', 'message' => 'Hm', 'received_at' => $at, 'payload' => '{}'];
                $chats[] = ['page_id' => $id, 'page_name' => 'Page ' . $id, 'psid' => (string) (950000 + $p * 100 + $c), 'name' => 'X', 'message' => 'Hm', 'received_at' => '2026-11-27 10:00:00', 'payload' => '{}'];
            }
        }
        foreach (array_chunk($chats, 300) as $chunk) DB::table('botcake_chats')->insert($chunk);
        for ($i = 0; $i < 100000; $i++) {
            $replies[] = ['page_id' => 3001 + $i % 25, 'psid' => 990000 + $i, 'chat_id' => 5000000 + $i, 'kind' => 'send', 'status' => $i % 3 ? 'sent' : 'failed', 'sent_at' => '2026-11-28 0' . ($i % 10) . ':00:00'];
            if (count($replies) === 2000) {
                DB::table('chatbot_replies')->insert($replies);
                $replies = [];
            }
        }
        $events = [];
        for ($i = 0; $i < 3000; $i++) $events[] = ['page_id' => 3001 + $i % 25, 'psid' => 990000 + $i, 'type' => $i % 2 ? 'order' : 'send', 'detail' => '{}', 'created_at' => '2026-11-28 1' . ($i % 10) . ':00:00'];
        foreach (array_chunk($events, 500) as $chunk) DB::table('chatbot_events')->insert($chunk);

        $big = ['botcake_chats', 'chatbot_replies', 'chatbot_events', 'chatbot_customer_values'];
        $reads = [];
        DB::listen(function ($q) use (&$reads, $big): void {
            if (!str_starts_with(strtolower(ltrim($q->sql)), 'select')) return;
            foreach ($big as $t) if (str_contains($q->sql, '"' . $t . '"')) $reads[] = [$t, $q->sql, $q->bindings];
        });
        $input = ['from' => '2026-11-28T14:00', 'to' => '2026-11-29T10:00', 'pages' => $pages];
        $t = microtime(true);
        $p = $this->preview($input);
        $took = microtime(true) - $t;

        $this->assertSame(1000, $p['total']['unanswered']);
        $this->assertLessThan(15.0, $took, 'the preview answers within 15 s');
        $this->assertNotEmpty($reads);
        foreach ($reads as [$table, $sql, $bindings]) {
            $plan = implode(' | ', array_map(fn ($r) => (string) $r->detail, DB::select('EXPLAIN QUERY PLAN ' . $sql, $bindings)));
            $this->assertStringNotContainsString('SCAN ' . $table, $plan, 'no full scan: ' . $sql . ' → ' . $plan);
            $this->assertMatchesRegularExpression('/SEARCH ' . $table . ' USING (COVERING )?INDEX/', $plan, $sql . ' → ' . $plan);
        }
        $this->assertSame(1, collect($reads)->filter(fn ($r) => $r[0] === 'chatbot_events' && str_contains($r[1], '"type" = ?') && in_array('order', $r[2], true))->count(), 'orders: one read');

        // The web request sets a statement time limit (MySQL max_execution_time), and a timed-out read answers at once.
        $this->assertLessThanOrEqual(15, MissedReplies::PREVIEW_SECONDS);
        $source = (string) file_get_contents(app_path('Http/Controllers/ChatbotMissedRepliesController.php'));
        $this->assertStringContainsString('ResponseSpeed::withBudget(MissedReplies::PREVIEW_SECONDS', $source);
        $pdo = new \PDOException('SQLSTATE[HY000]: General error: 3024 Query execution was interrupted, maximum statement execution time exceeded');
        $pdo->errorInfo = ['HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded'];
        $timeout = new QueryException('mysql', 'select 1', [], $pdo);
        $this->app->instance(MissedReplies::class, new class ($timeout) extends MissedReplies {
            public function __construct(private \Throwable $e)
            {
            }

            public function preview(array $w): array
            {
                throw $this->e;
            }
        });
        $this->ceo();
        $this->getJson('/chatbot/speed/missed/preview?' . http_build_query(self::WINDOW))->assertStatus(503)
            ->assertJsonPath('message', 'The preview is taking too long. Try a shorter window or fewer pages.');
        $this->get('/chatbot/speed/missed?' . http_build_query(self::WINDOW))->assertOk()->assertSee('The preview is taking too long. Try a shorter window or fewer pages.');
    }

    public function test_S_325_1_3_a_wrong_window_or_page_is_refused_with_a_message(): void
    {
        $this->ceo();
        $cases = [
            [['from' => '2026-11-29T10:00', 'to' => '2026-11-29T09:00'], 'From must be before To.'],
            [['from' => '2026-11-29T10:00', 'to' => '2026-11-29T10:00'], 'From must be before To.'],
            [['from' => '2026-11-27T08:59', 'to' => '2026-11-29T09:00'], 'The window can be at most 48 hours.'],
            [['from' => 'yesterday', 'to' => '2026-11-29T09:00'], 'From must be a date and time.'],
            [['from' => '2026-11-28T09:00', 'to' => '2026-02-31T09:00'], 'To must be a date and time.'],
            [['from' => '2026-11-28T09:00', 'to' => '2026-11-29T09:00', 'pages' => []], 'Choose at least one page.'],
            [['from' => '2026-11-28T09:00', 'to' => '2026-11-29T09:00', 'pages' => ['9999']], 'Choose pages from the list.'],
            [['from' => '2026-11-28T09:00', 'to' => '2026-11-29T09:00', 'pages' => ["1001' OR 1=1"]], 'Choose pages from the list.'],
        ];
        foreach ($cases as [$input, $message]) {
            $input += ['pages' => ['1001']];
            $this->getJson('/chatbot/speed/missed/preview?' . http_build_query($input))->assertStatus(422)->assertJsonPath('message', $message);
            $html = $this->get('/chatbot/speed/missed?' . http_build_query($input))->assertOk()->getContent();
            $this->assertStringContainsString('data-mr-error>' . e($message) . '</p>', $html);
            $this->assertStringNotContainsString('Send to', $html);
            $this->postJson('/chatbot/speed/missed/send', $input)->assertStatus(422)->assertJsonPath('message', $message);
        }
        $this->assertNull(MissedReplies::current(), 'nothing started');
        // Exactly 48 hours is allowed.
        $this->getJson('/chatbot/speed/missed/preview?' . http_build_query(['from' => '2026-11-27T09:00', 'to' => '2026-11-29T09:00', 'pages' => ['1001']]))->assertOk();

        // Same access as /chatbot/speed: a role without /chatblast gets 403 on every part.
        $this->actingAs($this->user('Data Encoder', 'enc@example.test'));
        $this->get('/chatbot/speed/missed')->assertForbidden();
        $this->getJson('/chatbot/speed/missed/preview?' . http_build_query(self::WINDOW))->assertForbidden();
        $this->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertForbidden();
        $this->getJson('/chatbot/speed/missed/progress')->assertForbidden();
    }

    // S-325.2 Send

    public function test_S_325_2_1_send_runs_200_a_minute_least_time_first_one_main_flow_run_each(): void
    {
        Queue::fake([RunMissedReplies::class, RunChatbotFlow::class]);
        $this->many(205);
        $this->ceo();
        $this->postJson('/chatbot/speed/missed/send', self::MANY)->assertStatus(202)->assertJsonPath('job.total', 205)->assertJsonPath('job.status', 'running')
            ->assertJsonPath('message', 'Sending to 205 customers, 200 a minute.');
        Queue::assertPushed(RunMissedReplies::class, 1);
        $this->assertSame([], $this->sends(), 'the web request only enqueues');
        $id = MissedReplies::current()['id'];

        $this->missed()->tick($id);
        $sends = $this->sends();
        $this->assertCount(200, $sends, '200 in the first minute');
        $this->assertSame(array_map('strval', range(8000, 8199)), array_column($sends, 0), 'the oldest message (least window time left) first');
        Queue::assertPushed(RunMissedReplies::class, fn ($job, $queue) => $job->jobId === $id && $job->delay !== null
            && \Illuminate\Support\Carbon::parse($job->delay)->getTimestamp() === strtotime('2026-11-29 12:01:00'));
        $this->assertSame(['status' => 'running', 'pos' => 200, 'sent' => 200, 'failed' => 0, 'skipped' => 0], array_intersect_key(MissedReplies::job($id), array_flip(['status', 'pos', 'sent', 'failed', 'skipped'])));

        $this->travel(60)->seconds();
        $this->missed()->tick($id);
        $this->assertCount(205, $this->sends());
        $this->assertSame('done', MissedReplies::job($id)['status']);
        Queue::assertPushed(RunMissedReplies::class, 2);

        // Each customer: one Main Flow run from Start (no sequence, startedBy null: a RESPONSE to their message), the
        // question now waited for, the mark, and the line in the Inbox.
        $chat = DB::table('botcake_chats')->where('psid', '8000')->first();
        $run = collect(DB::table('chatbot_events')->where('psid', 8000)->where('type', 'run')->get())->map(fn ($e) => json_decode($e->detail, true));
        $this->assertCount(1, $run);
        $this->assertSame('new', $run[0]['start']);
        $this->assertSame($this->flowId . ':n2', (new CustomerFields(1001, 8000))->get(CustomerFields::WAIT));
        $this->assertSame((string) $chat->id, (new CustomerFields(1001, 8000))->get(CustomerFields::LAST_CHAT), 'a runner job still queued for the chat does nothing');
        $reply = DB::table('chatbot_replies')->where('psid', 8000)->first();
        $this->assertSame((int) $chat->id, (int) $reply->chat_id);
        $this->assertNull($reply->sequence_id);
        $this->assertSame(205, DB::table('chatbot_events')->where('type', MissedReplies::EVENT)->count());
        $mark = DB::table('chatbot_events')->where('type', MissedReplies::EVENT)->where('psid', 8000)->first();
        $this->assertSame('Missed replies: the Main Flow ran again for this customer (started by CEO User)', ChatbotEvents::text('missed_reply', null, json_decode($mark->detail, true)));
    }

    public function test_S_325_2_1_the_undelivered_question_is_asked_again_and_the_others_start_at_start(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $id = $this->start()['id'];
        $this->missed()->tick($id);

        $this->assertSame([['7002', 'Hello po! You wrote at 2026-11-28 21:00'], ['7001', 'Hello po! You wrote at 2026-11-29 01:00'],
            ['7006', 'Hello po! You wrote at 2026-11-29 04:00'], ['7010', 'Hello po! You wrote at 2026-11-29 11:00']], $this->sends());
        $start = fn (string $psid) => json_decode((string) DB::table('chatbot_events')->where('psid', (int) $psid)->where('type', 'run')->value('detail'), true)['start'] ?? null;
        $this->assertSame('question not delivered; asking again', $start('7006'));
        $this->assertSame('new', $start('7001'));
        $this->assertSame('done', MissedReplies::job($id)['status']);
        $this->assertSame(4, MissedReplies::job($id)['sent']);
    }

    public function test_S_325_2_2_a_customer_who_ordered_meanwhile_or_whose_window_closed_before_their_turn_is_skipped(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $id = $this->start()['id'];
        $this->assertSame(4, MissedReplies::job($id)['total']);

        $this->event('1001', '7001', 'order', '2026-11-29 12:01:00');
        $this->travelTo('2026-11-29 20:30:00'); // 7002 wrote at 21:00 yesterday: 23 h (the 1 h margin) passed at 20:00
        $this->missed()->tick($id);

        $this->assertSame(['7006', '7010'], array_column($this->sends(), 0));
        $job = MissedReplies::job($id);
        $this->assertEquals(['Already ordered' => 1, 'Window closed' => 1], $job['skipped_reasons']);
        $this->assertSame([2, 2, 0], [$job['sent'], $job['skipped'], $job['failed']]);
        $this->assertSame(0, DB::table('chatbot_events')->where('type', MissedReplies::EVENT)->whereIn('psid', [7001, 7002])->count(), 'no mark for the skipped');
    }

    public function test_S_325_2_3_send_twice_or_two_people_at_once_runs_each_customer_once(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $this->ceo();
        $this->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertStatus(202);
        $this->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'A send is already running (started by CEO User at 2026-11-29 12:00).'));
        Queue::assertPushed(RunMissedReplies::class, 1);
        $id = MissedReplies::current()['id'];
        $this->assertCount(1, MissedReplies::jobs());

        // Two at the same moment: the start lock is held by the other request.
        $other = Cache::lock(MissedReplies::KEY . 'start', 30);
        $this->assertTrue($other->get());
        $this->actingAs($this->user('CEO', 'ceo2@example.test'))->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertStatus(409)
            ->assertJsonPath('message', 'A send is being started right now. Wait a moment and look again.');
        $other->release();

        // Two ticks at once: the second does nothing.
        $tick = Cache::lock(MissedReplies::KEY . 'tick', 300);
        $this->assertTrue($tick->get());
        $this->missed()->tick($id);
        $this->assertSame([], $this->sends());
        $tick->release();

        // A customer the bot is answering right now (the run lock) is not run over.
        $busy = Cache::lock('chatbot-run:1002:7010', 300);
        $this->assertTrue($busy->get());
        $this->missed()->tick($id);
        $busy->release();
        $this->missed()->tick($id); // a duplicate dispatch of a finished job
        $this->assertSame(['7002', '7001', '7006'], array_column($this->sends(), 0));
        $this->assertSame(['The bot was answering this customer' => 1], MissedReplies::job($id)['skipped_reasons']);

        // The same window again: the four are already done (the per-customer mark), so nothing more is sent.
        $p = $this->preview();
        $this->assertSame([7, 1, 1], [$p['total']['unanswered'], $p['total']['done'], $p['total']['within']], '7002, 7001 and 7006 are answered now (out of the count); 7008 was done before; only 7010 is left');
        $id2 = $this->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertStatus(202)->json('job.id');
        $queued = Cache::get(MissedReplies::KEY . 'queue:' . $id2);
        $this->assertSame(['7010'], array_column($queued, 'psid'));
        // A copy of the first job's list run again (e.g. a list taken before the marks): every one is skipped as done.
        Cache::put(MissedReplies::KEY . 'queue:' . $id2, Cache::get(MissedReplies::KEY . 'queue:' . $id), 600);
        $s = MissedReplies::job($id2);
        Cache::put(MissedReplies::KEY . 'job:' . $id2, ['total' => 4] + $s, 600);
        $this->missed()->tick($id2);
        $this->assertSame(['7002', '7001', '7006', '7010'], array_column($this->sends(), 0), 'each customer once');
        $this->assertSame(['Already done' => 3], MissedReplies::job($id2)['skipped_reasons']);
    }

    public function test_S_325_2_4_the_run_skips_the_runners_age_check_and_keeps_the_original_time_for_the_window(): void
    {
        Queue::fake([RunMissedReplies::class, RunChatbotFlow::class]);
        // A chat 5 hours old (on a page outside the window): the runner skips it ("chat too old", 30 minutes) ...
        $old = $this->chat('1004', '7031', '2026-11-29 07:00:00');
        $this->assertSame('done', app(ChatbotRunner::class)->handle($old));
        $this->assertSame('chat too old', json_decode((string) DB::table('chatbot_events')->where('psid', 7031)->where('type', 'skipped')->value('detail'), true)['reason']);
        $this->assertSame([], $this->sends());
        // ... this tool answers it, with the customer's own time in the run ({{last_interaction}}).
        $this->chat('1001', '7030', '2026-11-29 07:00:00');
        // 7040 wrote 23 h 10 min ago: within Messenger's 24 h, but past the 1 h margin from their original time.
        $this->chat('1001', '7040', '2026-11-28 12:50:00');
        $input = ['from' => '2026-11-28T12:00', 'to' => '2026-11-29T10:00', 'pages' => ['1001']];
        $p = $this->preview($input);
        $this->assertSame(['7030'], array_column($p['customers'], 'psid'));
        $this->assertSame(1, $p['total']['closed']);

        $this->travelTo('2026-11-29 11:45:00'); // 7040 is still within the margin here ...
        $id = $this->start($input)['id'];
        $this->assertSame(['7040', '7030'], array_column(Cache::get(MissedReplies::KEY . 'queue:' . $id), 'psid'));
        $this->travelTo('2026-11-29 11:51:00'); // ... and not at their turn
        $this->missed()->tick($id);

        $this->assertSame([['7030', 'Hello po! You wrote at 2026-11-29 07:00']], $this->sends());
        $this->assertSame(0, DB::table('chatbot_events')->where('psid', 7030)->where('type', 'skipped')->count(), 'no "chat too old"');
        $this->assertSame(['Window closed' => 1], MissedReplies::job($id)['skipped_reasons']);
        $this->assertSame('2026-11-29 07:00:00', (string) DB::table('botcake_chats')->where('psid', '7030')->value('received_at'), 'the chat itself is not changed');
    }

    public function test_S_325_2_5_more_than_20_percent_failing_in_the_first_200_stops_the_job_and_says_why(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->many(205);
        for ($i = 8000; $i < 8205; $i += 4) $this->fail[(string) $i] = "(#551) This person isn't available right now.";
        $id = $this->start(self::MANY)['id'];
        $this->missed()->tick($id);

        $job = MissedReplies::job($id);
        $this->assertSame('stopped', $job['status']);
        $this->assertSame(41, $job['failed']);
        $this->assertSame('Stopped: 41 of the first 161 sends failed (more than 20% of the first 200).', $job['stop_reason']);
        $this->assertCount(161, $this->sends());
        Queue::assertPushed(RunMissedReplies::class, 1); // only the start: no next tick
        $this->missed()->tick($id);
        $this->assertCount(161, $this->sends(), 'a stopped job sends nothing more');
        $this->assertSame(['Botcake said "(#551) This person isn\'t available right now." (HTTP 200)' => 41], $job['failed_reasons']);
        $this->ceo();
        $this->getJson('/chatbot/speed/missed/progress')->assertOk()->assertJsonPath('job.stop_reason', $job['stop_reason'])
            ->assertJsonPath('html', fn ($h) => str_contains($h, e($job['stop_reason'])));
    }

    public function test_S_325_2_5_a_2022_or_restricted_answer_stops_the_job_at_once(): void
    {
        foreach (['(#2022) This message is sent outside of allowed window.', 'Your page is restricted from sending messages.'] as $i => $why) {
            Queue::fake([RunMissedReplies::class]);
            Cache::flush();
            DB::table('botcake_chats')->delete();
            DB::table('chatbot_events')->delete();
            DB::table('chatbot_customer_values')->delete();
            $this->many(30, 8000 + 100 * $i);
            $this->fail = [(string) (8000 + 100 * $i + 4) => $why];
            $before = count($this->sends());
            $id = $this->start(self::MANY)['id'];
            $this->missed()->tick($id);

            $job = MissedReplies::job($id);
            $this->assertSame('stopped', $job['status'], $why);
            $this->assertSame('Stopped: Meta refused a send with "Botcake said "' . $why . '" (HTTP 200)". Check the page before sending again.', $job['stop_reason']);
            $this->assertSame(5, count($this->sends()) - $before, 'nothing after the refused send');
            $this->assertSame([4, 1], [$job['sent'], $job['failed']]);
        }
    }

    // S-325.3 Progress

    public function test_S_325_3_1_the_screen_shows_sent_failed_skipped_with_reasons_and_refreshes_until_done(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $this->fail['7001'] = 'Rate limited';
        $this->ceo();
        $this->post('/chatbot/speed/missed/send', self::WINDOW)->assertRedirect('/chatbot/speed/missed')->assertSessionHas('missed_notice', 'Sending to 4 customers, 200 a minute.');

        $html = $this->get('/chatbot/speed/missed')->assertOk()->getContent();
        $this->assertStringContainsString('Sending now', $html);
        $this->assertStringContainsString('data-mr-status="running"', $html);
        $this->assertStringContainsString('setTimeout(load, 5000)', $html, 'refreshes while running');
        $this->assertSame(1, preg_match('#data-mr="total">4<#', $html));
        $this->getJson('/chatbot/speed/missed/progress')->assertOk()->assertJsonPath('job.status', 'running')->assertJsonPath('job.left', 4)->assertJsonPath('job.sent', 0);

        // The job runs in the queue: a reload (a new request) shows its numbers.
        $this->missed()->tick(MissedReplies::current()['id']);
        $res = $this->getJson('/chatbot/speed/missed/progress')->assertOk();
        $res->assertJsonPath('job.status', 'done')->assertJsonPath('job.sent', 3)->assertJsonPath('job.failed', 1)->assertJsonPath('job.skipped', 0)->assertJsonPath('job.left', 0)
            ->assertJsonPath('job.failed_reasons', ['Botcake said "Rate limited" (HTTP 200)' => 1]);
        $this->assertStringContainsString('Failed because', $res->json('html'));
        $html = $this->get('/chatbot/speed/missed')->assertOk()->getContent();
        $this->assertStringContainsString('Last send', $html);
        $this->assertStringContainsString('data-mr-status="done"', $html);
        $this->assertSame(1, preg_match('#data-mr="sent">3<.*?data-mr="failed">1<#s', $html));
        $this->assertStringContainsString('Botcake said &quot;Rate limited&quot; (HTTP 200): 1', $html);
    }

    public function test_S_325_3_1_sends_in_the_send_pool_are_counted_when_their_result_arrives(): void
    {
        Queue::fake([RunMissedReplies::class]);
        config(['services.botcake.async_sends' => true]);
        Cache::put(BotcakeSendPool::beatKey(), ['at' => now()->getTimestamp()], 3600);
        $this->outage();
        $id = $this->start()['id'];
        $this->missed()->tick($id);

        $this->assertSame([], $this->sends(), 'handed to botcake:send-pool');
        $job = MissedReplies::job($id);
        $this->assertSame(['running', 4, 0], [$job['status'], $job['sending'], $job['sent']]);
        $this->assertSame(4, DB::table('botcake_send_requests')->count());
        // The pool's results: two sent, one failed, one not yet.
        foreach (['7002' => 'sent', '7001' => 'sent', '7006' => 'failed'] as $psid => $status) {
            $chat = (int) DB::table('botcake_send_requests')->where('psid', $psid)->value('chat_id');
            $this->reply($psid === '7010' ? '1002' : '1001', $psid, $chat, '2026-11-29 12:00:30', $status);
        }
        $this->travel(60)->seconds();
        $this->missed()->tick($id);
        $job = MissedReplies::job($id);
        $this->assertSame(['running', 1, 2, 1], [$job['status'], $job['sending'], $job['sent'], $job['failed']]);
        $this->ceo();
        $this->getJson('/chatbot/speed/missed/progress')->assertJsonPath('job.sending', 1);
    }

    public function test_S_325_3_1_a_job_whose_ticks_stopped_reads_as_stopped_and_does_not_block_the_next_send(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $id = $this->start()['id'];
        $this->travel(9)->minutes();
        $this->assertSame('running', MissedReplies::current()['status']);
        $this->travel(2)->minutes(); // no tick for 11 minutes: the queue worker is down
        $this->assertSame('stopped', MissedReplies::current()['status']);
        $this->assertSame('Stopped: no progress for 10 minutes (the queue worker may be down).', MissedReplies::job($id)['stop_reason']);
        $this->missed()->tick($id);
        $this->assertSame([], $this->sends(), 'a stopped job does not wake up');
        $this->assertNotSame($id, $this->start()['id'], 'a new send can start');
    }

    public function test_S_325_3_3_stop_ends_the_running_send_and_nothing_more_is_sent(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $this->ceo();
        $this->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertStatus(202);
        $id = MissedReplies::current()['id'];
        $this->assertStringContainsString('data-mr-stop', $this->get('/chatbot/speed/missed')->getContent());

        $this->post('/chatbot/speed/missed/stop', ['job' => $id])->assertRedirect('/chatbot/speed/missed')->assertSessionHas('missed_notice', 'Stopped by CEO User.');
        $this->missed()->tick($id);
        $this->assertSame([], $this->sends());
        $this->assertSame(['stopped', 'Stopped by CEO User.', 4], [MissedReplies::job($id)['status'], MissedReplies::job($id)['stop_reason'], MissedReplies::job($id)['total'] - MissedReplies::job($id)['pos']]);
        $this->postJson('/chatbot/speed/missed/stop', ['job' => $id])->assertStatus(409)->assertJsonPath('message', 'This send is not running.');
        $this->actingAs($this->user('Data Encoder', 'enc@example.test'))->postJson('/chatbot/speed/missed/stop', ['job' => $id])->assertForbidden();
    }

    public function test_S_325_3_2_a_finished_job_stays_listed_with_who_when_the_window_and_the_totals(): void
    {
        Queue::fake([RunMissedReplies::class]);
        $this->outage();
        $this->ceo();
        $this->postJson('/chatbot/speed/missed/send', self::WINDOW)->assertStatus(202);
        $this->missed()->tick(MissedReplies::current()['id']);
        $this->travelTo('2026-11-30 09:00:00');

        $html = $this->get('/chatbot/speed/missed')->assertOk()->getContent();
        $this->assertStringContainsString('Past sends', $html);
        $this->assertSame(1, preg_match('#<tr data-mr-job="[^"]+">\s*<td class="tabular-nums">2026-11-29 12:00</td><td>CEO User</td><td class="tabular-nums">2026-11-28 11:00 to 2026-11-29 10:00</td>\s*'
            . '<td>Page Uno, Page Dos, Page Tres</td>\s*<td class="text-right tabular-nums">4</td><td class="text-right tabular-nums">4</td>\s*'
            . '<td class="text-right tabular-nums">0</td><td class="text-right tabular-nums">0</td>\s*<td>Done</td>#', $html), $html);
        $this->assertStringContainsString("<a href=\"{{ route('chatbot.speed.missed', [], false) }}\" class=\"cb-btn\" data-sp-missed>Missed replies</a>", (string) file_get_contents(resource_path('views/chatbot/speed.blade.php')), 'linked from /chatbot/speed');
    }
}

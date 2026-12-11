<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\MissedReplies;
use App\Services\Chatbot\MissedRepliesRefused;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, /chatbot/speed/missed: the window takes the company's pages only, the "already done / ordered"
 * marks are read from the company's pages, and each company has its own current send and past sends (S-368b.1/.2).
 * One company: today's cache keys (S-368b.4).
 */
class MissedRepliesCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const WINDOW = ['from' => '2026-11-28T11:00', 'to' => '2026-11-29T10:00'];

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
        ]]);
        config(['services.chatbot.replies_enabled' => true]);
        $this->travelTo('2026-11-29 12:00:00');
        $flow = ChatbotFlow::create(['name' => 'Main', 'graph' => FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'send', 'config' => ['items' => [['type' => 'text', 'value' => 'Hello po!']]]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $name => $id) {
            $this->page($name, (string) $id);
            app(ChatbotPage::class)->link($name, $flow->fresh());
            foreach (['7001', '7002'] as $psid) {
                DB::table('botcake_chats')->insert(['page_id' => (string) $id, 'page_name' => $name, 'psid' => $psid, 'name' => 'Ana', 'message' => 'Magkano po?',
                    'received_at' => '2026-11-29 09:00:00', 'payload' => json_encode(['message' => ['text' => 'Magkano po?']])]);
            }
            // 7002 of each page already ordered: an "order" mark of that page.
            DB::table('chatbot_events')->insert(['page_id' => (int) $id, 'psid' => 7002, 'type' => 'order', 'detail' => '{}', 'created_at' => '2026-11-29 09:30:00']);
        }
        \App\Models\BotcakeChat::forgetPageMap();
        Queue::fake();
    }

    private function window(array $pages): array
    {
        return MissedReplies::window(self::WINDOW + ['pages' => $pages]);
    }

    public function test_S_368b_2_the_window_takes_only_the_company_pages(): void
    {
        $this->twoCompanies();
        $this->assertSame(['1001' => 'Shop L'], Company::as('likha', fn () => $this->window(['1001']))['pages']);
        try {
            Company::as('likha', fn () => $this->window(['1001', '2001']));
            $this->fail('another company page was taken');
        } catch (MissedRepliesRefused $e) {
            $this->assertSame('Choose pages from the list.', $e->getMessage());
        }
        $this->assertSame(['2001' => 'Shop I'], Company::as('incepxion', fn () => $this->window(['2001']))['pages']);
    }

    public function test_S_368b_1_marks_and_sends_are_per_company(): void
    {
        $this->twoCompanies();
        $keys = new \ReflectionMethod(MissedReplies::class, 'eventKeys');
        $this->assertSame(['1001:7002'], array_keys(Company::as('likha', fn () => $keys->invoke(null, 'order', '2026-11-28 11:00:00'))));
        $this->assertSame(['2001:7002'], array_keys(Company::as('incepxion', fn () => $keys->invoke(null, 'order', '2026-11-28 11:00:00'))));

        $p = Company::as('incepxion', fn () => app(MissedReplies::class)->preview($this->window(['2001'])));
        $this->assertSame([1, 1], [$p['total']['ordered'], count($p['customers'])]);

        $user = $this->user('CEO', 'i-' . uniqid() . '@example.test');
        $job = Company::as('incepxion', fn () => app(MissedReplies::class)->start($this->window(['2001']), $user));
        $this->assertSame($job['id'], Company::as('incepxion', fn () => MissedReplies::current()['id'] ?? null));
        $this->assertNull(Company::as('likha', fn () => MissedReplies::current()));
        $this->assertSame([], Company::as('likha', fn () => MissedReplies::jobs()));
        $this->assertNull(Company::as('likha', fn () => MissedReplies::job($job['id'])));
        // Likha can start its own send while Incepxion's runs.
        $mine = Company::as('likha', fn () => app(MissedReplies::class)->start($this->window(['1001']), $user));
        $this->assertSame($mine['id'], Company::as('likha', fn () => MissedReplies::current()['id']));
    }

    public function test_S_368b_4_one_company_keeps_todays_keys(): void
    {
        $job = app(MissedReplies::class)->start($this->window(['1001', '2001']), $this->user('CEO', 'c-' . uniqid() . '@example.test'));
        $this->assertSame(2, $job['total']);
        $this->assertSame($job['id'], Cache::get(MissedReplies::KEY . 'current'));
        $this->assertIsArray(Cache::get(MissedReplies::KEY . 'job:' . $job['id']));
    }
}

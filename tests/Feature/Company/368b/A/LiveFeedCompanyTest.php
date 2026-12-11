<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\LiveFeed;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.4: /chatbot/live. The counters, the active chats, the last order and the event feed hold
 * the current company's pages only: Shop L (1001) has two messages and one order today, Shop I (2001) three and two.
 */
class LiveFeedCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-21 12:30:00');
        foreach (['Shop L' => ['1001', 2, 1], 'Shop I' => ['2001', 3, 2]] as $name => [$id, $chats, $orders]) {
            $this->page($name, $id);
            for ($i = 0; $i < $chats; $i++) {
                DB::table('botcake_chats')->insert(['page_id' => $id, 'page_name' => $name, 'psid' => (string) (7000 + $i), 'name' => 'Juan',
                    'message' => 'hi', 'received_at' => '2026-10-21 12:2' . $i . ':00', 'payload' => '{}']);
                DB::table('chatbot_replies')->insert(['page_id' => (int) $id, 'psid' => 7000 + $i, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
                    'sent_at' => '2026-10-21 12:2' . $i . ':10', 'via' => 'botcake', 'confirmed_at' => '2026-10-21 12:2' . $i . ':10', 'confirmed_status' => 'sent']);
            }
            for ($i = 0; $i < $orders; $i++) {
                DB::table('chatbot_events')->insert(['page_id' => (int) $id, 'psid' => 7000 + $i, 'type' => 'order', 'detail' => '{}', 'created_at' => '2026-10-21 12:2' . $i . ':30']);
            }
        }
    }

    private function feed(array $q = []): array
    {
        return app(LiveFeed::class)->feed($q);
    }

    public function test_S_368b_1_the_counters_and_lists_are_the_company_pages_only(): void
    {
        $this->twoCompanies();

        $l = Company::as('likha', fn () => $this->feed()['counts']);
        $i = Company::as('incepxion', fn () => $this->feed()['counts']);

        $this->assertSame(2, $l['messages']['today']);
        $this->assertSame(2, $l['confirmed']['today']);
        $this->assertSame(1, $l['orders']['today']);
        $this->assertSame('Shop L', $l['last_order']['page']);
        $this->assertSame(3, $i['messages']['today']);
        $this->assertSame(2, $i['orders']['today']);
        $this->assertSame('Shop I', $i['last_order']['page']);
        // The other company's page in the filter shows nothing.
        $this->assertSame(0, Company::as('likha', fn () => $this->feed(['page_id' => '2001'])['counts']['messages']['today']));
        // Each company keeps its own running totals.
        $this->assertNotNull(Cache::get('chatbot-live:settled:v3:all'));
        $this->assertNotNull(Cache::get('chatbot-live:settled:v3:all:incepxion'));
    }

    public function test_S_368b_1_the_event_feed_shows_the_company_events_only(): void
    {
        $this->twoCompanies();
        $cursor = Company::as('incepxion', fn () => $this->feed()['cursor']);
        $this->travelTo('2026-10-21 12:40:00');
        foreach (['1001', '2001'] as $id) DB::table('botcake_chats')->insert(['page_id' => $id, 'page_name' => 'x', 'psid' => '9000', 'received_at' => '2026-10-21 12:35:00', 'payload' => '{}']);

        $events = Company::as('incepxion', fn () => $this->feed(['cursor' => $cursor])['events']);
        $this->assertSame(['Shop I'], array_column($events, 'page'));
    }

    public function test_S_368b_4_one_company_counts_every_page_with_todays_sql(): void
    {
        DB::enableQueryLog();
        $c = $this->feed()['counts'];
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertSame(5, $c['messages']['today']);
        $this->assertSame(3, $c['orders']['today']);
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertStringNotContainsString('1 = 0', $sql);
    }
}

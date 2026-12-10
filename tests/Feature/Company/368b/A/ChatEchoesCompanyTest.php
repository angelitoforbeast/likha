<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatEchoes;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.3/.4: the "who answered" health of Bot Health (ChatEchoes::warm, background) is built once
 * per company over its own pages and stored under the company's key; each company's screen reads its own.
 */
class ChatEchoesCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_22_100000_widen_source_on_botcake_psids.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_08_100000_create_chatbot_comment_events_table.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-27 12:00:00');
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $name => $id) {
            $this->page($name, $id);
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => '7',
                'active' => true, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
            Cache::put('chat-echoes:page:' . $id, now()->getTimestamp(), 3600);
            // One customer not answered on each page.
            DB::table('botcake_chats')->insert(['page_id' => $id, 'page_name' => $name, 'psid' => '7001', 'message' => 'hi',
                'payload' => json_encode(['source' => 'gateway']), 'received_at' => '2026-10-27 11:30:00']);
        }
    }

    private function pageIds(array $health): array
    {
        $ids = array_map('strval', array_column($health['pages'], 'page_id'));
        sort($ids);

        return $ids;
    }

    public function test_S_368b_1_3_each_company_gets_its_own_pages_under_its_own_key(): void
    {
        $this->twoCompanies();

        app(ChatEchoes::class)->warm();

        $this->assertSame(['1001'], $this->pageIds(Company::as('likha', fn () => app(ChatEchoes::class)->health())));
        $this->assertSame(['2001'], $this->pageIds(Company::as('incepxion', fn () => app(ChatEchoes::class)->health())));
        $this->assertSame(['1001'], $this->pageIds(Cache::get(ChatEchoes::HEALTH_CACHE)), 'the default company keeps today\'s key');
        $this->assertSame(['2001'], $this->pageIds(Cache::get(ChatEchoes::HEALTH_CACHE . ':incepxion')));

        $user = $this->user();
        $this->userOf((int) $user->id, 'incepxion');
        $this->actingAs($user);
        $this->assertSame(['2001'], $this->pageIds(app(ChatEchoes::class)->health()), 'a signed-in incepxion user reads incepxion\'s');
    }

    public function test_S_368b_4_one_company_measures_every_page_under_todays_key(): void
    {
        $out = app(ChatEchoes::class)->warm();

        $this->assertSame(['1001', '2001'], $this->pageIds($out));
        $this->assertSame(['1001', '2001'], $this->pageIds(Cache::get(ChatEchoes::HEALTH_CACHE)));
    }
}

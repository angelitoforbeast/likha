<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Services\Chatbot\ChatEchoes;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/../../368b/A/TwoCompanies.php';

/**
 * Spec 368c (368b review): the "who answered" warm of every company shares one run time. The first company of the run is
 * always built; a later one is skipped once the time is used and goes first next run. One company: no turn key.
 */
class ChatEchoesWarmLimitTest extends ChatblastTestCase
{
    use \Tests\Feature\Company\S368b\A\TwoCompanies;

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
            DB::table('botcake_chats')->insert(['page_id' => $id, 'page_name' => $name, 'psid' => '7001', 'message' => 'hi',
                'payload' => json_encode(['source' => 'gateway']), 'received_at' => '2026-10-27 11:30:00']);
        }
    }

    public function test_the_company_cut_short_is_built_first_next_run(): void
    {
        $this->twoCompanies();

        $mine = app(ChatEchoes::class)->warm(0.0);

        $this->assertIsArray(Cache::get(ChatEchoes::HEALTH_CACHE), 'the first company is always built');
        $this->assertNull(Cache::get(ChatEchoes::HEALTH_CACHE . ':incepxion'), 'the second waits: the time was used');
        $this->assertSame('incepxion', Cache::get(ChatEchoes::WARM_TURN_KEY));
        $this->assertSame(Cache::get(ChatEchoes::HEALTH_CACHE), $mine, 'the current company gets its own measure');

        $this->travel(5)->minutes();
        $again = app(ChatEchoes::class)->warm(0.0);

        $this->assertIsArray(Cache::get(ChatEchoes::HEALTH_CACHE . ':incepxion'), 'its turn now');
        $this->assertSame('likha', Cache::get(ChatEchoes::WARM_TURN_KEY));
        $this->assertSame($mine, $again, 'likha was not built this run: its stored measure');
        $this->assertSame('likha', Company::current());

        app(ChatEchoes::class)->warm(600.0);
        $this->assertFalse(Cache::has(ChatEchoes::WARM_TURN_KEY), 'nobody cut: the plain order again');
    }

    public function test_one_company_builds_and_keeps_no_turn_key(): void
    {
        $out = app(ChatEchoes::class)->warm(0.0);

        $this->assertSame($out, Cache::get(ChatEchoes::HEALTH_CACHE));
        $this->assertFalse(Cache::has(ChatEchoes::WARM_TURN_KEY));
    }
}

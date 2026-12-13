<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\BotHealth;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.1/.4: /chatbot/health (tiles, failures, page problems, unreachable skips) counts only the
 * current company's pages. Shop L (1001) is likha, Shop I (2001) incepxion; each gets the same day of chats and sends.
 */
class BotHealthCompanyTest extends ChatblastTestCase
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
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-21 12:00:00');
        foreach (['Shop L' => '1001', 'Shop I' => '2001'] as $name => $id) {
            $this->page($name, $id);
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => '1', 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
        }
    }

    /** One page's day: $chats answered chats, $failed failed sends (in the last hour), one order, one AI call. */
    private function day(string $page, int $chats, int $failed): void
    {
        for ($i = 0; $i < $chats; $i++) {
            $chat = DB::table('botcake_chats')->insertGetId(['page_id' => $page, 'page_name' => 'x', 'psid' => (string) (7000 + $i), 'received_at' => '2026-10-21 09:0' . $i . ':00']);
            DB::table('chatbot_replies')->insert(['page_id' => (int) $page, 'psid' => 7000 + $i, 'chat_id' => $chat, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent', 'sent_at' => '2026-10-21 09:0' . $i . ':05']);
        }
        for ($i = 0; $i < $failed; $i++) {
            DB::table('chatbot_replies')->insert(['page_id' => (int) $page, 'psid' => 7100 + $i, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'failed',
                'error' => 'Page temporarily restricted', 'http' => 400, 'sent_at' => '2026-10-21 11:3' . $i . ':00']);
        }
        DB::table('chatbot_events')->insert(['page_id' => (int) $page, 'psid' => 7000, 'type' => 'order', 'created_at' => '2026-10-21 09:40:00']);
        DB::table('chatbot_ai_requests')->insert(['request_id' => uniqid('r', true), 'page_id' => (int) $page, 'psid' => 7000, 'flow_id' => 1, 'node_id' => 'n3',
            'page_name' => 'x', 'model' => 'm', 'messages' => '[]', 'max_tokens' => 10, 'context' => '{}', 'status' => 'answered', 'attempts' => 1,
            'deadline_at' => '2026-10-21 09:00:00', 'answered_at' => '2026-10-21 09:00:02', 'created_at' => '2026-10-21 09:00:00', 'updated_at' => '2026-10-21 09:00:00']);
    }

    private function seedBoth(): void
    {
        $this->day('1001', 2, 1);
        $this->day('2001', 3, 4);
    }

    public function test_S_368b_1_health_tiles_and_lists_count_the_company_pages_only(): void
    {
        $this->twoCompanies();
        $this->seedBoth();

        $l = Company::as('likha', fn () => app(BotHealth::class)->output([]));
        $i = Company::as('incepxion', fn () => app(BotHealth::class)->output([]));

        $this->assertSame(2, $l['tiles']['today']['inbound']);
        $this->assertSame(3, $i['tiles']['today']['inbound']);
        $this->assertSame(1, $l['tiles']['today']['failed']);
        $this->assertSame(4, $i['tiles']['today']['failed']);
        $this->assertSame(1, $l['tiles']['today']['orders']);
        $this->assertSame(1, $l['tiles']['today']['ai_calls']);
        $this->assertSame(['Shop L'], array_values(array_unique(array_column($l['failures'], 'page'))));
        $this->assertSame(['Shop I'], array_values(array_unique(array_column($i['failures'], 'page'))));
        // The other company's page chosen in the filter shows nothing.
        $this->assertSame(0, Company::as('likha', fn () => app(BotHealth::class)->output(['page_id' => '2001']))['tiles']['today']['inbound']);
    }

    public function test_S_368b_1_page_problems_and_the_banner_are_per_company(): void
    {
        $this->twoCompanies();
        $this->seedBoth();

        $l = Company::as('likha', fn () => app(BotHealth::class)->problems());
        $i = Company::as('incepxion', fn () => app(BotHealth::class)->problems());

        $this->assertSame(['1001'], array_column($l, 'page_id'));
        $this->assertSame(['2001'], array_column($i, 'page_id'));
        // Each company has its own cached copy (the default company keeps today's key).
        $this->assertNotNull(Cache::get(BotHealth::PROBLEM_CACHE));
        $this->assertNotNull(Cache::get(BotHealth::PROBLEM_CACHE . ':incepxion'));
    }

    public function test_S_368b_4_one_company_reads_every_page_with_todays_sql(): void
    {
        $this->seedBoth();
        DB::enableQueryLog();
        $out = app(BotHealth::class)->output([]);
        $problems = app(BotHealth::class)->problems();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertSame(5, $out['tiles']['today']['inbound']);
        $this->assertEqualsCanonicalizing(['1001', '2001'], array_column($problems, 'page_id'));
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($q) => in_array(Company::PROVIDER, $q['bindings'], true) && in_array(Company::KEY, $q['bindings'], true)));
    }
}

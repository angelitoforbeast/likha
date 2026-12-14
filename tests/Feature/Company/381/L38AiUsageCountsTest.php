<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotAiUsage;
use App\Services\Chatbot\Gateways;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L38: the AI usage counts on /chatbot/ai-keys are the viewer's company's (its page ids), once the
 * (usage_status, usage_gateway, page_id) index is built; until then today's count of every company (and a log line).
 * The default company keeps the rows of page ids no company row names (not in BotcakeChat::pageMap()).
 */
class L38AiUsageCountsTest extends JntCompanyTestCase
{
    private const MIGRATION = 'database/migrations/later/2026_12_15_381000_add_usage_page_index_to_chatbot_ai_requests.php';

    private function buildIndex(): void
    {
        (require base_path(self::MIGRATION))->up();
        \Illuminate\Support\Facades\Cache::forget(ChatbotAiUsage::INDEX_CACHE);
    }

    private function pageId(string $page, string $id): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'active' => true]);
        \App\Models\BotcakeChat::forgetPageMap();
        Company::flush();
    }

    private function request(int $pageId, string $status): void
    {
        DB::table('chatbot_ai_requests')->insert(['request_id' => uniqid('r', true), 'page_id' => $pageId, 'psid' => 7000, 'flow_id' => 1, 'node_id' => 'n',
            'page_name' => 'x', 'model' => 'm', 'messages' => '[]', 'max_tokens' => 10, 'context' => '{}', 'status' => 'answered', 'attempts' => 1,
            'usage_status' => $status, 'usage_gateway' => Gateways::ALL[0],
            'deadline_at' => '2026-12-01 09:00:00', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00']);
    }

    private function counts(string $co): array
    {
        $panel = Company::as($co, fn () => ChatbotAiUsage::panel());

        return collect($panel)->firstWhere('gateway', Gateways::ALL[0])['counts'] ?? [];
    }

    public function test_S_381_1_L38_each_company_counts_only_its_pages_requests(): void
    {
        $this->twoCompanies();
        $this->buildIndex();
        $this->pageId('Shop L', '1001');
        $this->pageId('Shop I', '2001');
        $this->request(1001, 'sent');
        $this->request(1001, 'sent');
        $this->request(2001, 'sent');
        $this->request(2001, 'sent');
        $this->request(2001, 'sent');
        $this->request(2001, 'pending');

        $this->assertSame(['sent' => 2], $this->counts('likha'));
        $this->assertSame(['pending' => 1, 'sent' => 3], collect($this->counts('incepxion'))->sortKeys()->all());
    }

    public function test_S_381_1_L38_the_default_company_keeps_unknown_page_ids_and_no_empty_id_is_compared(): void
    {
        $this->twoCompanies();
        $this->buildIndex();
        $this->pageId('Shop L', '1001');
        $this->pageId('Shop I', '2001');
        $this->request(1001, 'sent');
        $this->request(9999, 'sent'); // a page id no company row names
        $this->request(2001, 'sent');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(['sent' => 2], $this->counts('likha'));
        $log = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'COUNT(*) AS n'));
        $this->assertNotContains('', $log['bindings'], 'page_id is a BIGINT: no empty-string compare');
        $this->assertSame(['sent' => 1], $this->counts('incepxion'));
    }

    public function test_S_381_1_L38_without_the_index_the_count_is_today_s_and_logged(): void
    {
        $this->twoCompanies();
        \Illuminate\Support\Facades\Cache::forget(ChatbotAiUsage::INDEX_CACHE);
        $this->pageId('Shop L', '1001');
        $this->pageId('Shop I', '2001');
        $this->request(1001, 'sent');
        $this->request(2001, 'sent');

        \Illuminate\Support\Facades\Log::spy();
        $this->assertSame(['sent' => 2], $this->counts('likha'));
        $this->assertSame(['sent' => 2], $this->counts('incepxion'));
        // The check is cached for 10 minutes: one line for both reads.
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains((string) $m, 'chatbot_ai_usage_page_idx'))->once();
    }

    public function test_S_381_3_L38_one_company_counts_every_request_as_before(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageId('Shop L', '1001');
        $this->request(1001, 'sent');
        $this->request(9999, 'sent');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(['sent' => 2], $this->counts('likha'));
        $sql = collect(DB::getQueryLog())->pluck('query')->first(fn ($q) => str_contains($q, 'COUNT(*) AS n'));
        $this->assertStringNotContainsString('page_id', (string) $sql);
    }
}

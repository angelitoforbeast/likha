<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotAiUsage;
use App\Services\Chatbot\Gateways;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 381 L38: the AI usage counts on /chatbot/ai-keys are the viewer's company's (its page ids). */
class L38AiUsageCountsTest extends JntCompanyTestCase
{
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

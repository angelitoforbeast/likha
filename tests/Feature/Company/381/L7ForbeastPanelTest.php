<?php

namespace Tests\Feature\Company\S381;

use App\Services\Chatbot\ForbeastSendHealth;
use App\Support\Company;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 L7: the Forbeast send panel of /chatbot/health lists only the viewer's Forbeast pages; the alarm checks keep
 * reading every company's pages (allCompaniesForbeastPages).
 */
class L7ForbeastPanelTest extends AChatbotCase
{
    private function forbeast(bool $two = true): void
    {
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gw-key']);
        $this->chatbotPages($two);
        $this->setting('Shop L', 'chatbot', 'provider', 'gateway');
        if ($two) $this->setting('Shop I', 'chatbot', 'provider', 'gateway');
    }

    public function test_S_381_1_L7_panel_lists_only_own_forbeast_pages(): void
    {
        $this->forbeast();

        $this->assertSame(['1001'], Company::as('likha', fn () => app(ForbeastSendHealth::class)->panel())['page_ids']);
        $this->assertSame(['2001'], Company::as('incepxion', fn () => app(ForbeastSendHealth::class)->panel())['page_ids']);
        $this->assertSame(['1001' => 'Shop L', '2001' => 'Shop I'], Company::as('likha', fn () => app(ForbeastSendHealth::class)->allCompaniesForbeastPages()));
    }

    public function test_S_381_3_L7_one_company_unchanged(): void
    {
        $this->forbeast(false);
        $this->assertSame(['1001'], Company::as('likha', fn () => app(ForbeastSendHealth::class)->panel())['page_ids']);
    }
}

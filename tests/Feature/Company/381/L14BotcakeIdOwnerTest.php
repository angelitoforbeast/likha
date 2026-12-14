<?php

namespace Tests\Feature\Company\S381;

use App\Services\Chatbot\ChatbotConnections;
use App\Support\Company;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 L14: one Botcake ID, one page, across every company (kept). When the ID is another company's page, the error
 * says so without naming it; an own page is named as before.
 */
class L14BotcakeIdOwnerTest extends AChatbotCase
{
    public function test_S_381_1_L14_the_error_does_not_name_another_company_page(): void
    {
        $this->chatbotPages();
        $this->pageOf('Shop L2', 'likha');

        $foreign = json_encode(Company::as('likha', fn () => app(ChatbotConnections::class)->saveBotcake('Shop L2', '2001', 'tok', false, null)));
        $this->assertStringContainsString('422', $foreign);
        $this->assertStringContainsString('another company', $foreign);
        $this->assertStringNotContainsString('Shop I', $foreign);

        $own = json_encode(Company::as('likha', fn () => app(ChatbotConnections::class)->saveBotcake('Shop L2', '1001', 'tok', false, null)));
        $this->assertStringContainsString('already used by Shop L', $own);
    }
}

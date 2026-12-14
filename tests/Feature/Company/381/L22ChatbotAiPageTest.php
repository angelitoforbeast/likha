<?php

namespace Tests\Feature\Company\S381;

require_once __DIR__ . '/AChatbotCase.php';

/** Spec 381 L22: the chatbot AI settings save takes only a page of the viewer's company. */
class L22ChatbotAiPageTest extends AChatbotCase
{
    public function test_S_381_1_L22_ai_settings_refuse_another_company_page(): void
    {
        $this->chatbotPages();
        $this->setting('Shop L', 'botcake', 'token', 'tok-l');
        $this->setting('Shop I', 'botcake', 'token', 'tok-i');

        $this->signIn('likha');
        $this->postJson('/chatbot/ai', ['page_name' => 'Shop I'])->assertStatus(422)->assertJson(['error' => 'This page is not on the chatbot list.']);
        $this->assertNotSame('This page is not on the chatbot list.', $this->postJson('/chatbot/ai', ['page_name' => 'Shop L'])->json('error'));
    }
}

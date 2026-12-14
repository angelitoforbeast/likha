<?php

namespace Tests\Feature\Company\S381;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 H1 (amendment 381-1): custom field names are shared between companies like flows, so /chatbot/data lists the
 * other company's field name as a column; the values in the columns are only the viewer's company's pages'.
 */
class H1ChatbotDataFieldsTest extends AChatbotCase
{
    public function test_S_381_1_H1_shared_field_names_but_own_values_only(): void
    {
        $this->chatbotPages();
        $this->setting('Shop L', 'botcake', 'token', 'tok-l');
        $this->setting('Shop I', 'botcake', 'token', 'tok-i');
        $this->setting('Shop L', 'chatbot', 'promo_l', 'Likha promo value');
        $this->setting('Shop I', 'chatbot', 'promo_i', 'Incepxion promo value');

        $this->signIn('likha');
        $r = $this->getJson('/chatbot/data')->assertOk();
        $body = $r->getContent();
        $this->assertContains('promo_i', array_column($r->json('columns'), 'key'));
        $this->assertStringContainsString('Likha promo value', $body);
        $this->assertStringNotContainsString('Incepxion promo value', $body);
        $this->assertStringNotContainsString('Shop I', $body);
    }
}

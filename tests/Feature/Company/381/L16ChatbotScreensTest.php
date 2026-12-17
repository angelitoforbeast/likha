<?php

namespace Tests\Feature\Company\S381;

require_once __DIR__ . '/AChatbotCase.php';

/**
 * Spec 381 L16 (Guard 1 follow-up): the chatbot Test screen's page-to-flow map and the "+ Page" list of /chatbot/pages
 * hold only the viewer's pages.
 */
class L16ChatbotScreensTest extends AChatbotCase
{
    public function test_S_381_1_L16_test_screen_and_add_page_list_are_the_viewers(): void
    {
        $this->chatbotPages();
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->useFlow('Shop I', $flow);
        $this->setting('Shop L2', 'chatbot', 'active', '1');
        $this->pageOf('Shop L2', 'likha');
        $this->setting('Shop I2', 'chatbot', 'active', '1');
        $this->pageOf('Shop I2', 'incepxion');

        $this->signIn('likha');
        $this->assertSame(['Shop L'], $this->get('/chatbot/test')->assertOk()->viewData('pageFlows')->keys()->all());
        $others = collect($this->get('/chatbot/pages/table')->assertOk()->viewData('otherPages'))->all();
        $this->assertContains('Shop L2', $others);
        $this->assertNotContains('Shop I2', $others);
        $this->assertNotContains('Shop I', $others);
    }
}

<?php

namespace Tests\Feature\Company\S381;

use App\Services\Chatbot\ButtonPages;
use App\Support\Company;

require_once __DIR__ . '/AChatbotCase.php';

/** Spec 381 L8: the editor's text-only warning and the publish notice name only the viewer's pages of a shared flow. */
class L8TextOnlyPagesTest extends AChatbotCase
{
    public function test_S_381_1_L8_text_only_pages_are_the_viewers_only(): void
    {
        $this->chatbotPages();
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->useFlow('Shop I', $flow);

        $this->assertSame(['Shop L'], Company::as('likha', fn () => ButtonPages::textOnly($flow->id)));
        $this->assertSame(['Shop I'], Company::as('incepxion', fn () => ButtonPages::textOnly($flow->id)));
        $this->signIn('likha');
        $this->assertSame(['Shop L'], $this->get("/chatbot/flows/{$flow->id}")->assertOk()->viewData('textOnlyPages'));
    }

    public function test_S_381_3_L8_one_company_unchanged(): void
    {
        $this->chatbotPages(false);
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->assertSame(['Shop L'], Company::as('likha', fn () => ButtonPages::textOnly($flow->id)));
    }
}

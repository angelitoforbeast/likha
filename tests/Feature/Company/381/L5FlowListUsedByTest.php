<?php

namespace Tests\Feature\Company\S381;

require_once __DIR__ . '/AChatbotCase.php';

/** Spec 381 L5: the /chatbot flow list's "used by" column names only the viewer's pages. */
class L5FlowListUsedByTest extends AChatbotCase
{
    public function test_S_381_1_L5_used_by_lists_only_own_pages(): void
    {
        $this->chatbotPages();
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->useFlow('Shop I', $flow);

        $this->signIn('likha');
        $this->assertSame(['Shop L'], $this->get('/chatbot')->assertOk()->viewData('usedBy')->get((string) $flow->id));
        $this->signIn('incepxion');
        $this->assertSame(['Shop I'], $this->get('/chatbot')->assertOk()->viewData('usedBy')->get((string) $flow->id));
    }

    public function test_S_381_3_L5_one_company_unchanged(): void
    {
        $this->chatbotPages(false);
        $flow = $this->flow();
        $this->useFlow('Shop L', $flow);
        $this->signIn('likha');
        $this->assertSame(['Shop L'], $this->get('/chatbot')->assertOk()->viewData('usedBy')->get((string) $flow->id));
    }
}

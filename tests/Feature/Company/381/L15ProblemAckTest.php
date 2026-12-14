<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;

require_once __DIR__ . '/AChatbotCase.php';

/** Spec 381 L15: a user can acknowledge or clear only their own company's problem lines (and the whole-site line). */
class L15ProblemAckTest extends AChatbotCase
{
    private function ack(string $page, string $status = 'done')
    {
        return $this->postJson('/chatbot/problems/ack', ['page' => $page, 'kind' => 'abcdef012345', 'status' => $status, 'note' => 'on it']);
    }

    private function acks(string $page): int
    {
        return PageSetting::where('page_name', $page)->where('key', 'like', '%abcdef012345')->where('active', true)->count();
    }

    public function test_S_381_1_L15_other_company_problem_line_cannot_be_acked_or_cleared(): void
    {
        $this->chatbotPages();
        $this->signIn('incepxion');
        $this->ack('Shop I')->assertOk();
        $this->assertSame(1, $this->acks('Shop I'));

        $this->signIn('likha');
        $this->ack('Shop I')->assertStatus(422);
        $this->ack('Shop I', 'clear')->assertStatus(422);
        $this->assertSame(1, $this->acks('Shop I'));
        $this->ack('Shop L')->assertOk();
        $this->ack(\App\Services\Chatbot\ProblemsPanel::SITE)->assertOk();
    }
}

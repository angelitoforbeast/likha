<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use App\Models\ChecklistAiFollowup;
use App\Models\ChecklistTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368e E2.3: the AI follow-ups inbox (/checklist/ai-followups) listed, approved and sent to chat every company's
 * follow-ups. A follow-up belongs to the company of the staff it is for: everyone, the owner too (spec 368l), sees only their own; another
 * company's CEO sees only their own, and approve, edit, reject and "send to chat" of another company's follow-up are 404
 * (nothing approved, nothing sent).
 */
class AiFollowupsCompanyTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function followup(User $person, string $text, string $status = 'draft'): ChecklistAiFollowup
    {
        $task = ChecklistTask::create(['title' => 'Task of ' . $person->name, 'type' => 'note', 'is_active' => true]);
        $task->assignedUsers()->sync([$person->id]);
        $f = ChecklistAiFollowup::create(['title' => $task->title, 'description' => $text, 'deadline_time' => '21:00',
            'follows_task_id' => $task->id, 'follows_date' => now('Asia/Manila')->toDateString(), 'follows_reason' => 'late',
            'review_status' => $status, 'is_active' => $status === 'approved', 'ai_draft' => ['message' => $text, 'deadline' => '21:00'],
            'ai_cost_usd' => 0.0001]);
        $f->assignedUsers()->sync([$person->id]);

        return $f->fresh();
    }

    public function test_second_company_ceo_neither_sees_approves_nor_sends_server_company_followups(): void
    {
        $likhaStaff = $this->person('likha');
        $draft = $this->followup($likhaStaff, 'Likha secret follow-up draft');
        $approved = $this->followup($likhaStaff, 'Likha secret follow-up approved', 'approved');

        $this->signIn('incepxion');
        $this->get('/checklist/ai-followups')->assertOk()->assertDontSee('Likha secret follow-up draft');
        $this->get('/checklist/ai-followups?tab=sent')->assertOk()->assertDontSee('Likha secret follow-up approved');
        $this->postJson("/checklist/ai-followups/{$draft->id}/approve")->assertNotFound();
        $this->postJson("/checklist/ai-followups/{$draft->id}/edit", ['message' => 'Changed', 'deadline' => '21:00'])->assertNotFound();
        $this->postJson("/checklist/ai-followups/{$draft->id}/reject", ['note' => 'No'])->assertNotFound();
        $this->postJson("/checklist/ai-followups/{$approved->id}/chat")->assertNotFound();

        $this->assertSame('draft', $draft->fresh()->review_status);
        $this->assertSame('Likha secret follow-up draft', $draft->fresh()->description);
        $this->assertNull($approved->fresh()->chat_message_id);
        $this->assertSame(0, DB::table('chat_messages')->count(), 'nothing was sent to chat');
    }

    public function test_second_company_ceo_reviews_its_own_followups(): void
    {
        $iStaff = $this->person('incepxion');
        $draft = $this->followup($iStaff, 'Incepxion follow-up draft');

        $this->signIn('incepxion');
        $this->get('/checklist/ai-followups')->assertOk()->assertSee('Incepxion follow-up draft');
        $this->postJson("/checklist/ai-followups/{$draft->id}/reject", ['note' => 'Not today'])->assertOk();
        $this->assertSame('rejected', $draft->fresh()->review_status);
    }

    /** Spec 368l (iii), "sariling company lang": the owner sees and reviews only his own company's follow-ups. */
    public function test_owner_sees_only_his_own_company_followups(): void
    {
        $iStaff = $this->person('incepxion');
        $draft = $this->followup($iStaff, 'Incepxion follow-up for the owner');
        $own = $this->followup($this->person('likha'), 'Likha follow-up for the owner');

        $this->signIn('likha');
        $this->get('/checklist/ai-followups')->assertOk()->assertDontSee('Incepxion follow-up for the owner')
            ->assertSee('Likha follow-up for the owner');
        $this->postJson("/checklist/ai-followups/{$draft->id}/reject", ['note' => 'Owner says no'])->assertNotFound();
        $this->assertSame('draft', $draft->fresh()->review_status);
        $this->postJson("/checklist/ai-followups/{$own->id}/reject", ['note' => 'Owner says no'])->assertOk();
        $this->assertSame('rejected', $own->fresh()->review_status);
    }
}

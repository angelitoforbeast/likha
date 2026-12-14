<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use App\Models\ChecklistSubmission;
use App\Models\ChecklistTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368e E2.3 (review proof ChecklistCrossCompanyTest): the Daily Checklist had no company check; another company's
 * CEO listed, edited and deleted the server company's tasks. A checklist task now belongs to the company of its creator
 * or of an assignee: everyone, the owner too (spec 368l), sees only their own; another company's task or submission
 * is 404 and nothing is changed.
 */
class ChecklistCompanyTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function task(string $title, ?User $creator, array $assignees = [], array $attrs = []): ChecklistTask
    {
        $t = ChecklistTask::create(array_merge(['title' => $title, 'description' => 'd', 'type' => 'note', 'is_active' => true,
            'created_by' => $creator?->id], $attrs));
        $t->assignedUsers()->sync(array_map(fn (User $u) => $u->id, $assignees));

        return $t;
    }

    public function test_second_company_ceo_neither_lists_edits_nor_deletes_server_company_checklist_task(): void
    {
        $likhaCeo = $this->signIn('likha');
        $staff = $this->person('likha');
        $task = $this->task('Likha secret task', $likhaCeo);

        $this->signIn('incepxion');
        $this->get('/checklist/manage')->assertOk()->assertDontSee('Likha secret task');
        $this->get('/checklist/report')->assertOk()->assertDontSee('Likha secret task');
        $this->get('/checklist/report?view=range')->assertOk()->assertDontSee('Likha secret task');
        $this->get('/checklist/manage/history')->assertOk()->assertDontSee('Likha secret task');
        $this->get('/checklist/manage/history?task=' . $task->id)->assertNotFound();
        $this->patch('/checklist/tasks/' . $task->id, ['title' => 'Changed by incepxion', 'type' => 'note', 'assigned_users' => [$staff->id]])
            ->assertNotFound();
        $this->post('/checklist/tasks/' . $task->id . '/duplicate')->assertNotFound();
        $this->delete('/checklist/tasks/' . $task->id)->assertNotFound();
        $this->post('/checklist/tasks/bulk-type', ['task_ids' => [$task->id], 'type' => 'photo'])->assertNotFound();
        $this->postJson('/checklist/tasks/reorder', ['order' => [$task->id]])->assertNotFound();

        $row = DB::table('checklist_tasks')->find($task->id);
        $this->assertSame('Likha secret task', $row->title);
        $this->assertSame('note', $row->type);
        $this->assertNull($row->deleted_at);
        $this->assertSame(1, DB::table('checklist_tasks')->count());
    }

    public function test_second_company_staff_do_not_get_server_company_open_tasks_or_submissions(): void
    {
        $likhaCeo = $this->signIn('likha');
        $likhaStaff = $this->person('likha');
        $this->task('Likha open task', $likhaCeo);
        $closed = $this->task('Likha assigned task', $likhaCeo, [$likhaStaff]);
        $sub = ChecklistSubmission::create(['checklist_task_id' => $closed->id, 'user_id' => $likhaStaff->id, 'date' => now()->toDateString(), 'notes' => 'Likha notes']);

        $iCeo = $this->person('incepxion', 'CEO');
        $this->task('Incepxion open task', $iCeo);
        $iStaff = $this->signIn('incepxion', 'Marketing');
        $this->get('/checklist')->assertOk()->assertDontSee('Likha open task')->assertSee('Incepxion open task');
        $this->post('/checklist/' . $closed->id . '/submit', ['notes' => 'x'])->assertNotFound();

        $this->actingAs($iCeo);
        $this->getJson('/checklist/submission/' . $sub->id . '/analysis-logs')->assertNotFound();
        $this->getJson('/checklist/submission/' . $sub->id . '/approval-logs')->assertNotFound();
        $this->postJson('/checklist/submission/' . $sub->id . '/approval-override', ['verdict' => 'approved', 'reason' => 'x'])->assertNotFound();
        $this->delete('/checklist/submission/' . $sub->id)->assertNotFound();
        $this->assertTrue(ChecklistSubmission::whereKey($sub->id)->exists());
        $this->assertSame(0, DB::table('checklist_analysis_logs')->count());
        $this->assertSame(0, DB::table('checklist_submissions')->where('user_id', $iStaff->id)->count());
    }

    public function test_a_task_the_owner_assigned_to_second_company_staff_is_theirs_too(): void
    {
        $owner = $this->signIn('likha');
        $iStaff = $this->person('incepxion');
        $task = $this->task('Owner task for incepxion', $owner, [$iStaff]);

        $this->signIn('incepxion');
        $this->get('/checklist/manage')->assertOk()->assertSee('Owner task for incepxion');
        $this->patch('/checklist/tasks/' . $task->id, ['title' => 'Edited by incepxion', 'type' => 'note', 'assigned_users' => [$iStaff->id]])
            ->assertRedirect();
        $this->assertSame('Edited by incepxion', $task->fresh()->title);
    }

    public function test_second_company_ceo_cannot_assign_server_company_staff(): void
    {
        $likhaStaff = $this->person('likha');
        $iStaff = $this->person('incepxion');
        $this->signIn('incepxion');

        $this->get('/checklist/manage')->assertOk()->assertDontSee($likhaStaff->name)->assertSee($iStaff->name);
        // Spec 381 L39: the pick of another company's person is refused; the task is not created.
        $this->post('/checklist/tasks', ['title' => 'Incepxion new task', 'type' => 'note', 'assigned_users' => [$likhaStaff->id, $iStaff->id]])
            ->assertSessionHasErrors('assigned_users');
        $this->assertFalse(ChecklistTask::where('title', 'Incepxion new task')->exists());
    }

    /** Spec 368l (iii), "sariling company lang": the owner sees and edits only his own company's tasks. */
    public function test_owner_sees_and_edits_only_his_own_company_tasks(): void
    {
        $iCeo = $this->person('incepxion', 'CEO');
        $task = $this->task('Incepxion task for the owner', $iCeo);
        $own = $this->task('Likha task for the owner', $this->person('likha', 'Marketing'));

        $this->signIn('likha');
        $this->get('/checklist/manage')->assertOk()->assertDontSee('Incepxion task for the owner')->assertSee('Likha task for the owner');
        $this->patch('/checklist/tasks/' . $task->id, ['title' => 'Edited by the owner', 'type' => 'note'])->assertNotFound();
        $this->assertSame('Incepxion task for the owner', $task->fresh()->title);
        $this->patch('/checklist/tasks/' . $own->id, ['title' => 'Edited by the owner', 'type' => 'note'])->assertRedirect();
        $this->assertSame('Edited by the owner', $own->fresh()->title);
    }
}

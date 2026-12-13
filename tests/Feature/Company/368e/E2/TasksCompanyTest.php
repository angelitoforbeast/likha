<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use Illuminate\Support\Facades\DB;

/**
 * Spec 368e E2.2 (review proof Review2HelpersLeakTest, tasks part): /task/index and /task/team-tasks listed every
 * company's tasks, and /task/update-team-task and /task/update-creator-remarks changed any task by id. Now a task is seen
 * when its owner (user_id) or creator is of the viewer's company; everyone, the owner too (spec 368l), sees only their own; another company's task id is 404.
 */
class TasksCompanyTest extends SliceE2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_second_company_ceo_neither_sees_nor_changes_server_company_tasks(): void
    {
        $a = $this->signIn('likha');
        $taskId = $this->teamTask($a, $a, 'Likha secret task');

        $this->signIn('incepxion');
        $this->get('/task/team-tasks')->assertOk()->assertDontSee('Likha secret task');
        $this->get('/task/index')->assertOk()->assertDontSee('Likha secret task');

        $this->post('/task/update-team-task', ['statuses' => [$taskId => 'completed'], 'creator_remarks' => [$taskId => 'changed by incepxion']])
            ->assertNotFound();
        $this->post('/task/update-creator-remarks', ['task_id' => $taskId, 'creator_remarks' => 'again by incepxion'])->assertNotFound();

        $row = DB::table('tasks')->find($taskId);
        $this->assertSame('pending', $row->status);
        $this->assertNull($row->creator_remarks);
    }

    public function test_second_company_sees_and_changes_its_own_tasks_and_those_assigned_to_its_staff(): void
    {
        $owner = $this->signIn('likha');
        $iStaff = $this->person('incepxion');
        $iCeo = $this->person('incepxion', 'CEO');
        $own = $this->teamTask($iStaff, $iCeo, 'Incepxion own task');
        $assigned = $this->teamTask($iStaff, $owner, 'Owner gave incepxion a task');

        $this->actingAs($iCeo);
        $this->get('/task/team-tasks')->assertOk()->assertSee('Incepxion own task')->assertSee('Owner gave incepxion a task');
        $this->post('/task/update-team-task', ['statuses' => [$own => 'completed', $assigned => 'in_progress']])->assertRedirect();
        $this->post('/task/update-creator-remarks', ['task_id' => $own, 'creator_remarks' => 'ok'])->assertRedirect();

        $this->assertSame('completed', DB::table('tasks')->where('id', $own)->value('status'));
        $this->assertSame('in_progress', DB::table('tasks')->where('id', $assigned)->value('status'));
        $this->assertSame('ok', DB::table('tasks')->where('id', $own)->value('creator_remarks'));
    }

    public function test_one_foreign_task_in_a_team_update_changes_nothing(): void
    {
        $l = $this->signIn('likha');
        $likha = $this->teamTask($l, $l, 'Likha task');
        $iCeo = $this->signIn('incepxion');
        $mine = $this->teamTask($iCeo, $iCeo, 'Incepxion task');

        $this->post('/task/update-team-task', ['statuses' => [$mine => 'completed', $likha => 'completed']])->assertNotFound();

        $this->assertSame('pending', DB::table('tasks')->where('id', $mine)->value('status'));
        $this->assertSame('pending', DB::table('tasks')->where('id', $likha)->value('status'));
    }

    /** Spec 368l (iii), "sariling company lang": the owner sees and changes only his own company's tasks. */
    public function test_owner_sees_and_changes_only_his_own_company_tasks(): void
    {
        $iCeo = $this->person('incepxion', 'CEO');
        $taskId = $this->teamTask($iCeo, $iCeo, 'Incepxion task for the owner');

        $this->signIn('likha');
        $this->get('/task/team-tasks')->assertOk()->assertDontSee('Incepxion task for the owner');
        $this->get('/task/index')->assertOk()->assertDontSee('Incepxion task for the owner');
        $this->post('/task/update-team-task', ['statuses' => [$taskId => 'completed']])->assertNotFound();

        $this->assertNotSame('completed', DB::table('tasks')->where('id', $taskId)->value('status'));
    }

    public function test_server_company_staff_who_are_not_the_owner_do_not_see_the_second_company_tasks(): void
    {
        $iCeo = $this->person('incepxion', 'CEO');
        $taskId = $this->teamTask($iCeo, $iCeo, 'Incepxion only task');
        $l = $this->signIn('likha', 'Marketing - OIC');
        $mine = $this->teamTask($l, $l, 'Likha OIC task');

        $this->get('/task/team-tasks')->assertOk()->assertDontSee('Incepxion only task')->assertSee('Likha OIC task');
        $this->post('/task/update-creator-remarks', ['task_id' => $taskId, 'creator_remarks' => 'x'])->assertNotFound();
        $this->post('/task/update-creator-remarks', ['task_id' => $mine, 'creator_remarks' => 'x'])->assertRedirect();
    }
}

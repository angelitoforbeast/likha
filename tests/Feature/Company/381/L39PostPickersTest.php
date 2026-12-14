<?php

namespace Tests\Feature\Company\S381;

use App\Models\ChecklistTask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L39: the people pickers' POSTs (task, everyday task, checklist assignment, chat direct, group and members)
 * refuse a user of another company, with the endpoint's validation error (422 for JSON). The default company's CEO is no
 * exception: these are not owner screens. One company: every user is picked as before.
 */
class L39PostPickersTest extends SweepPeopleTestCase
{
    /** @return array<string, int> picker => HTTP status for a pick of $other by the signed-in viewer */
    private function picks(User $own, User $other): array
    {
        $task = ['name' => 'Count stock', 'type' => 'daily', 'priority_score' => 50, 'due_date' => '2026-12-13'];
        $out = [];
        $out['task/create'] = $this->postJson('/task/create', $task + ['target_users' => [$own->id, $other->id]])->status();
        $out['task/create-everyday-task'] = $this->postJson('/task/create-everyday-task', $task + ['target_users' => [$own->id, $other->id]])->status();
        $out['checklist store'] = $this->postJson('/checklist/tasks', ['title' => 'Picked ' . $other->id, 'type' => 'note',
            'assigned_users' => [$own->id, $other->id]])->status();

        // A task of the viewer's company to edit and bulk-assign.
        $this->postJson('/checklist/tasks', ['title' => 'Own ' . $own->id, 'type' => 'note', 'assigned_users' => [$own->id]]);
        $mine = ChecklistTask::where('title', 'Own ' . $own->id)->firstOrFail();
        $out['checklist update'] = $this->patchJson('/checklist/tasks/' . $mine->id, ['title' => 'Own ' . $own->id, 'type' => 'note',
            'assigned_users' => [$own->id, $other->id]])->status();
        $out['checklist bulk-assign'] = $this->postJson('/checklist/tasks/bulk-assign', ['task_ids' => [$mine->id], 'user_ids' => [$own->id, $other->id]])->status();
        $out['assigned'] = $mine->assignedUsers()->pluck('users.id')->map(fn ($v) => (int) $v)->all() === [(int) $own->id] ? 1 : 0;

        $out['chat/direct'] = $this->postJson('/chat/direct', ['user_id' => $other->id])->status();
        $out['chat/groups'] = $this->postJson('/chat/groups', ['title' => 'Team ' . $own->id, 'user_ids' => [$own->id, $other->id]])->status();
        $group = $this->postJson('/chat/groups', ['title' => 'Own team ' . $own->id, 'user_ids' => [$own->id]])->assertOk()->json('id');
        $out['chat members'] = $this->postJson('/chat/' . $group . '/members', ['user_ids' => [$other->id]])->status();

        return $out;
    }

    private const REFUSED = ['task/create' => 422, 'task/create-everyday-task' => 422, 'checklist store' => 422, 'checklist update' => 422,
        'checklist bulk-assign' => 422, 'assigned' => 1, 'chat/direct' => 422, 'chat/groups' => 422, 'chat members' => 422];

    public function test_S_381_1_L39_the_default_company_ceo_cannot_pick_another_company_s_person(): void
    {
        $this->twoCompaniesWithStaff();
        $this->signIn('likha');

        $this->assertSame(self::REFUSED, $this->picks($this->lina, $this->ivo));
        $this->assertSame(0, Task::where('user_id', $this->ivo->id)->count());
        $this->assertSame(0, DB::table('everyday_tasks')->where('user_id', $this->ivo->id)->count());
        $this->assertSame(0, DB::table('checklist_task_users')->where('user_id', $this->ivo->id)->count());
        $this->assertSame(0, DB::table('chat_members')->where('user_id', $this->ivo->id)->count());
    }

    public function test_S_381_1_L39_a_second_company_user_cannot_pick_the_default_company_s_person(): void
    {
        $this->twoCompaniesWithStaff();
        $this->signIn('incepxion');

        $this->assertSame(self::REFUSED, $this->picks($this->ivo, $this->lina));
        $this->assertSame(0, Task::where('user_id', $this->lina->id)->count());
        $this->assertSame(0, DB::table('everyday_tasks')->where('user_id', $this->lina->id)->count());
        $this->assertSame(0, DB::table('checklist_task_users')->where('user_id', $this->lina->id)->count());
        $this->assertSame(0, DB::table('chat_members')->where('user_id', $this->lina->id)->count());
    }

    public function test_S_381_3_L39_one_company_picks_every_user_as_before(): void
    {
        $this->pageOf('Shop L', 'likha');
        $lina = $this->staff('Staff Lina', 'likha', 'Role Lina');
        $uno = $this->staff('Staff Uno', 'likha', 'Role Uno');
        $this->signIn('likha');

        $picks = $this->picks($lina, $uno);
        foreach (['task/create', 'task/create-everyday-task', 'checklist store', 'checklist update', 'checklist bulk-assign'] as $p) {
            $this->assertNotSame(422, $picks[$p], $p);
        }
        $this->assertSame([200, 200, 200], [$picks['chat/direct'], $picks['chat/groups'], $picks['chat members']]);
        $this->assertSame(1, Task::where('user_id', $uno->id)->count());
        $this->assertSame(1, DB::table('everyday_tasks')->where('user_id', $uno->id)->count());
        $this->assertGreaterThan(0, DB::table('checklist_task_users')->where('user_id', $uno->id)->count());
    }
}

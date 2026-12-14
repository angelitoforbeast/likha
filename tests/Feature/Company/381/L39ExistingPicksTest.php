<?php

namespace Tests\Feature\Company\S381;

use App\Models\ChatConversation;
use App\Models\ChatMember;
use App\Models\ChecklistTask;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L39 (review): a person already saved on the record (another company's, from before spec 381, e.g. under the
 * 368d owner rule) is never refused and is kept; only a new person of another company is refused. Checklist task edit,
 * the enable/disable toggle and bulk assign keep the task's other-company assignees; an existing direct chat with another
 * company's person opens; adding people to a group skips members who are already in it.
 */
class L39ExistingPicksTest extends SweepPeopleTestCase
{
    private function taskWithBoth(): ChecklistTask
    {
        $task = ChecklistTask::create(['title' => 'Shared stock count', 'type' => 'note', 'is_active' => true]);
        $task->assignedUsers()->sync([$this->lina->id, $this->ivo->id]);

        return $task;
    }

    /** @return int[] */
    private function assignees(ChecklistTask $task): array
    {
        $ids = $task->assignedUsers()->pluck('users.id')->map(fn ($v) => (int) $v)->all();
        sort($ids);

        return $ids;
    }

    /** @return int[] */
    private function both(): array
    {
        $ids = [(int) $this->lina->id, (int) $this->ivo->id];
        sort($ids);

        return $ids;
    }

    public function test_S_381_1_L39_the_toggle_keeps_an_existing_other_company_assignee(): void
    {
        $this->twoCompaniesWithStaff();
        $task = $this->taskWithBoth();
        $this->signIn('likha');

        // What the Disable button posts: every field of the task and every current assignee.
        $this->patchJson('/checklist/tasks/' . $task->id, ['title' => $task->title, 'type' => 'note', 'is_active' => '0',
            'assigned_users' => [$this->lina->id, $this->ivo->id]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse((bool) $task->fresh()->is_active);
        $this->assertSame($this->both(), $this->assignees($task));
    }

    public function test_S_381_1_L39_the_edit_form_keeps_an_existing_other_company_assignee(): void
    {
        $this->twoCompaniesWithStaff();
        $task = $this->taskWithBoth();
        $this->signIn('likha');

        // The edit form lists only the viewer's company's people: the other company's assignee goes as a hidden input.
        $html = $this->get('/checklist/manage')->assertOk()->getContent();
        $hidden = '<input type="hidden" name="assigned_users[]" value="' . $this->ivo->id . '">';
        $this->assertSame(2, substr_count($html, $hidden), 'the toggle and the edit form each carry the existing assignee');

        // A post without it (an older form) keeps it too.
        $this->patchJson('/checklist/tasks/' . $task->id, ['title' => 'Renamed', 'type' => 'note', 'assigned_users' => [$this->lina->id]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->both(), $this->assignees($task));
    }

    public function test_S_381_1_L39_bulk_assign_keeps_an_existing_other_company_assignee(): void
    {
        $this->twoCompaniesWithStaff();
        $task = $this->taskWithBoth();
        $lina2 = $this->staff('Staff Lina Two', 'likha', 'Role Lina');
        $this->signIn('likha');

        $this->postJson('/checklist/tasks/bulk-assign', ['task_ids' => [$task->id], 'user_ids' => [$lina2->id]])->assertSessionHasNoErrors()->assertRedirect();
        $expected = [(int) $lina2->id, (int) $this->ivo->id];
        sort($expected);
        $this->assertSame($expected, $this->assignees($task));
    }

    public function test_S_381_1_L39_a_new_other_company_person_is_still_refused(): void
    {
        $this->twoCompaniesWithStaff();
        $task = ChecklistTask::create(['title' => 'Own only', 'type' => 'note', 'is_active' => true]);
        $task->assignedUsers()->sync([$this->lina->id]);
        $this->signIn('likha');

        $this->patchJson('/checklist/tasks/' . $task->id, ['title' => 'Own only', 'type' => 'note',
            'assigned_users' => [$this->lina->id, $this->ivo->id]])->assertStatus(422);
        $this->assertSame([(int) $this->lina->id], $this->assignees($task));
    }

    public function test_S_381_1_L39_an_existing_direct_chat_with_another_company_s_person_opens(): void
    {
        $this->twoCompaniesWithStaff();
        $me = $this->signIn('likha');
        $c = ChatConversation::create(['kind' => ChatConversation::DIRECT, 'direct_key' => ChatConversation::directKey($me->id, $this->ivo->id), 'created_by' => $me->id]);
        foreach ([$me->id, $this->ivo->id] as $uid) {
            ChatMember::create(['conversation_id' => $c->id, 'user_id' => $uid, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);
        }

        $this->assertSame($c->id, $this->postJson('/chat/direct', ['user_id' => $this->ivo->id])->assertOk()->json('id'));
    }

    public function test_S_381_1_L39_adding_people_skips_another_company_s_existing_member(): void
    {
        $this->twoCompaniesWithStaff();
        $lina2 = $this->staff('Staff Lina Two', 'likha', 'Role Lina');
        $me = $this->signIn('likha');
        $group = $this->postJson('/chat/groups', ['title' => 'Team', 'user_ids' => [$this->lina->id]])->assertOk()->json('id');
        ChatMember::create(['conversation_id' => $group, 'user_id' => $this->ivo->id, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);

        // The members list the client posts may still hold the existing member; only the new person is added.
        $this->postJson('/chat/' . $group . '/members', ['user_ids' => [$lina2->id, $this->ivo->id]])->assertOk();
        $this->assertSame(1, DB::table('chat_members')->where('conversation_id', $group)->where('user_id', $lina2->id)->count());
        $this->assertSame(1, DB::table('chat_members')->where('conversation_id', $group)->where('user_id', $this->ivo->id)->count());
    }
}

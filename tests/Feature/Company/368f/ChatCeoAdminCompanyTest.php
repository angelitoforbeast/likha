<?php

namespace Tests\Feature\Company\S368f;

require_once __DIR__ . '/ChatCompanyTestCase.php';

use App\Models\ChatMember;

/**
 * Spec 368e merge of 368f, reviewer ruling on 368f open question 2: spec 296's "a CEO added to a group is its admin" holds
 * only for CEOs of the conversation's company. Another company's CEO that the owner adds (on create, on add, or by a
 * re-add) joins as a plain member: no rename, no removing people. With one company: unchanged (every CEO is an admin).
 */
class ChatCeoAdminCompanyTest extends ChatCompanyTestCase
{
    private function roleOf(int $conversation, int $user): ?string
    {
        return ChatMember::where('conversation_id', $conversation)->where('user_id', $user)->value('role');
    }

    public function test_368e_m_another_company_s_ceo_joins_an_owner_s_group_as_a_plain_member(): void
    {
        $this->twoCompanies();
        $owner = $this->person('likha', 'CEO', 'Owner Boss');
        $ceoL2 = $this->person('likha', 'CEO', 'Second Likha Boss');
        $ceoI = $this->person('incepxion', 'CEO', 'Other Boss');
        $ceoI2 = $this->person('incepxion', 'CEO', 'Other Boss Two');
        $staffL = $this->person('likha', 'Data Encoder', 'Lara');

        // Created with them in it.
        $id = (int) $this->actingAs($owner)->postJson('/chat/groups', ['title' => 'Bosses', 'user_ids' => [$ceoI->id, $ceoL2->id, $staffL->id]])
            ->assertOk()->json('id');
        $this->assertSame(ChatMember::MEMBER, $this->roleOf($id, $ceoI->id));
        $this->assertSame(ChatMember::ADMIN, $this->roleOf($id, $ceoL2->id), "a CEO of the conversation's company is still its admin");

        // Added later.
        $this->actingAs($owner)->postJson("/chat/$id/members", ['user_ids' => [$ceoI2->id]])->assertOk();
        $this->assertSame(ChatMember::MEMBER, $this->roleOf($id, $ceoI2->id));

        // A plain member: no rename, no removing people.
        $this->actingAs($ceoI)->patchJson("/chat/$id", ['title' => 'Renamed'])->assertForbidden();
        $this->actingAs($ceoI)->deleteJson("/chat/$id/members/{$staffL->id}")->assertForbidden();
        $this->assertSame(ChatMember::MEMBER, $this->roleOf($id, $staffL->id));
        $this->assertNull(ChatMember::where('conversation_id', $id)->where('user_id', $staffL->id)->value('left_at'));

        // Removed and added again: still a plain member.
        $this->actingAs($owner)->deleteJson("/chat/$id/members/{$ceoI->id}")->assertOk();
        $this->actingAs($owner)->postJson("/chat/$id/members", ['user_ids' => [$ceoI->id]])->assertOk();
        $this->assertSame(ChatMember::MEMBER, $this->roleOf($id, $ceoI->id));

        // In their own company's group a CEO is an admin, as in spec 296.
        $own = (int) $this->actingAs($ceoI)->postJson('/chat/groups', ['title' => 'Own', 'user_ids' => [$ceoI2->id]])->assertOk()->json('id');
        $this->assertSame(ChatMember::ADMIN, $this->roleOf($own, $ceoI2->id));

        // The owner joining it is a plain member too, and still manages it by overseeing (368f F2).
        $this->actingAs($owner)->postJson("/chat/$own/join")->assertOk();
        $this->assertSame(ChatMember::MEMBER, $this->roleOf($own, $owner->id));
        $this->actingAs($owner)->patchJson("/chat/$own", ['title' => 'Renamed by the owner'])->assertOk();
    }

    public function test_368e_m_one_company_every_ceo_added_is_an_admin_as_before(): void
    {
        $owner = $this->person('likha', 'CEO', 'Owner Boss');
        $ceo2 = $this->person('likha', 'CEO', 'Second Boss');
        $staff = $this->person('likha', 'Data Encoder', 'Lara');
        $id = (int) $this->actingAs($owner)->postJson('/chat/groups', ['title' => 'Team', 'user_ids' => [$staff->id]])->assertOk()->json('id');
        $this->actingAs($owner)->postJson("/chat/$id/members", ['user_ids' => [$ceo2->id]])->assertOk();
        $this->assertSame(ChatMember::ADMIN, $this->roleOf($id, $ceo2->id));
    }
}

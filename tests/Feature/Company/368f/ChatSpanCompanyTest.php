<?php

namespace Tests\Feature\Company\S368f;

require_once __DIR__ . '/ChatCompanyTestCase.php';

use App\Models\ChatMember;

/**
 * Review 2 of 368e (major 3), from the reviewer's R2HuntTest: F1 applied. A conversation whose members are of more than
 * one company is the owner's: another company's CEO no longer oversees it (no reading it without being a member, no
 * removing people, not in their "All conversations" list), and reads it only as a member. One company: no change
 * (368f's OneCompanyChatSqlTest).
 */
class ChatSpanCompanyTest extends ChatCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_r2_a_group_spanning_companies_is_the_owner_s_not_overseen_by_another_company_s_ceo(): void
    {
        $owner = $this->person('likha', 'CEO');
        $aStaff = $this->person('likha', 'Data Encoder', 'A staff');
        $bOic = $this->person('incepxion', 'Marketing - OIC');
        $bCeo = $this->person('incepxion', 'CEO');
        $g = $this->group($bOic, [], 'B group');
        $own = $this->group($bOic, [], 'B only');

        // Before it spans, it is B's: B's CEO oversees it.
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk();

        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$aStaff->id]])->assertSuccessful();
        $this->message($g, $aStaff, 'A internal secret');

        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertNotFound();
        $this->actingAs($bCeo->fresh())->deleteJson('/chat/' . $g->id . '/members/' . $aStaff->id)->assertNotFound();
        $this->actingAs($bCeo->fresh())->postJson('/chat/' . $g->id . '/join')->assertNotFound();
        $this->assertNull(ChatMember::where('conversation_id', $g->id)->where('user_id', $aStaff->id)->value('left_at'));
        $this->assertSame([$own->id], $this->listIds($bCeo->fresh()), "B's All conversations: its own group, not the spanning one");

        // A member reads it; the owner oversees it.
        $this->actingAs($bOic->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A internal secret');
        $this->actingAs($owner->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A internal secret');

        // B's CEO added by the owner reads it as a member, and still manages nothing in it.
        $this->actingAs($owner->fresh())->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$bCeo->id]])->assertSuccessful();
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A internal secret');
        $this->actingAs($bCeo->fresh())->deleteJson('/chat/' . $g->id . '/members/' . $aStaff->id)->assertForbidden();
        $this->assertSame(ChatMember::MEMBER, ChatMember::where('conversation_id', $g->id)->where('user_id', $bCeo->id)->value('role'));
    }

    public function test_r2_a_person_who_left_still_makes_it_span(): void
    {
        $owner = $this->person('likha', 'CEO');
        $aStaff = $this->person('likha', 'Data Encoder', 'A staff');
        $bOic = $this->person('incepxion', 'Marketing - OIC');
        $bCeo = $this->person('incepxion', 'CEO');
        $g = $this->group($bOic, [], 'B group');
        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$aStaff->id]])->assertSuccessful();
        $this->message($g, $aStaff, 'A said this before leaving');
        $this->actingAs($owner)->deleteJson('/chat/' . $g->id . '/members/' . $aStaff->id)->assertSuccessful();

        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertNotFound();
    }
}

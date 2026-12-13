<?php

namespace Tests\Feature\Company\S368f;

require_once __DIR__ . '/ChatCompanyTestCase.php';

use App\Models\ChatMember;

/**
 * Review 2 of 368e (major 3) made a conversation whose members span companies the owner's. Spec 368g G1 removed that
 * rule: a conversation stays its creator's company whoever its members are, so another company's CEO keeps overseeing
 * their own company's group after the owner adds people of the server's company to it. One company: no change (368f's
 * OneCompanyChatSqlTest).
 */
class ChatSpanCompanyTest extends ChatCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_g1_a_group_with_members_of_two_companies_stays_its_creator_s_company(): void
    {
        $owner = $this->person('likha', 'CEO');
        $aStaff = $this->person('likha', 'Data Encoder', 'A staff');
        $bOic = $this->person('incepxion', 'Marketing - OIC');
        $bCeo = $this->person('incepxion', 'CEO');
        $g = $this->group($bOic, [], 'B group');
        $own = $this->group($bOic, [], 'B only');

        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk();

        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$aStaff->id]])->assertSuccessful();
        $this->message($g, $aStaff, 'A note in B group');

        // Still B's: B's CEO reads it, lists it and manages it.
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A note in B group');
        $this->assertSame([$g->id, $own->id], $this->listIds($bCeo->fresh()));
        $this->actingAs($bCeo->fresh())->deleteJson('/chat/' . $g->id . '/members/' . $aStaff->id)->assertSuccessful();
        $this->assertNotNull(ChatMember::where('conversation_id', $g->id)->where('user_id', $aStaff->id)->value('left_at'));

        // A member reads it; the owner oversees it.
        $this->actingAs($bOic->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A note in B group');
        $this->actingAs($owner->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A note in B group');
    }

    public function test_g1_a_person_who_left_does_not_move_it(): void
    {
        $owner = $this->person('likha', 'CEO');
        $aStaff = $this->person('likha', 'Data Encoder', 'A staff');
        $bOic = $this->person('incepxion', 'Marketing - OIC');
        $bCeo = $this->person('incepxion', 'CEO');
        $g = $this->group($bOic, [], 'B group');
        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$aStaff->id]])->assertSuccessful();
        $this->message($g, $aStaff, 'A said this before leaving');
        $this->actingAs($owner)->deleteJson('/chat/' . $g->id . '/members/' . $aStaff->id)->assertSuccessful();

        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A said this before leaving');
    }
}

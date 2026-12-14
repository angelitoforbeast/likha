<?php

namespace Tests\Feature\Company\S368g;

require_once __DIR__ . '/../368f/ChatCompanyTestCase.php';

use App\Models\ChatMember;
use App\Services\Chat\ChatAccess;
use Tests\Feature\Company\S368f\ChatCompanyTestCase;

/**
 * Spec 368g G1: a conversation belongs to the company of the user who created it. Members never move it: the owner
 * joining or being added, or people the owner adds from another company, leave it the creator's company. Its company's
 * CEO still lists, opens and manages it; the owner oversees all. (368e review 2's "spans companies = the owner's" rule
 * is gone.)
 */
class ChatCreatorCompanyTest extends ChatCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    public function test_g1_the_owner_joining_another_company_s_group_leaves_it_that_company_s(): void
    {
        $owner = $this->person('likha', 'CEO');
        $bOic = $this->person('incepxion', 'Marketing - OIC');
        $bCeo = $this->person('incepxion', 'CEO');
        $bStaff = $this->person('incepxion', 'Data Encoder', 'B staff');
        $g = $this->group($bOic, [$bStaff], 'B group');

        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/join')->assertSuccessful();
        $this->message($g, $owner, 'Owner was here');
        $this->assertSame('incepxion', ChatAccess::companyOf($g->fresh()));

        // B's CEO still lists, opens and manages it.
        $this->assertContains($g->id, $this->listIds($bCeo->fresh()));
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('Owner was here');
        $this->actingAs($bCeo->fresh())->patchJson('/chat/' . $g->id, ['title' => 'B group renamed'])->assertSuccessful();
        $this->actingAs($bCeo->fresh())->deleteJson('/chat/' . $g->id . '/members/' . $bStaff->id)->assertSuccessful();
        $this->assertNotNull(ChatMember::where('conversation_id', $g->id)->where('user_id', $bStaff->id)->value('left_at'));

        // The owner still oversees it.
        $this->actingAs($owner->fresh())->getJson('/chat/' . $g->id)->assertOk();
    }

    public function test_g1_the_owner_adding_people_of_another_company_leaves_it_the_creator_s(): void
    {
        $owner = $this->person('likha', 'CEO');
        $aStaff = $this->person('likha', 'Data Encoder', 'A staff');
        $bOic = $this->person('incepxion', 'Marketing - OIC');
        $bCeo = $this->person('incepxion', 'CEO');
        $g = $this->group($bOic, [], 'B group');
        $own = $this->group($bOic, [], 'B only');

        // The owner adds themself and one of their staff.
        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$owner->id, $aStaff->id]])->assertSuccessful();
        $this->message($g, $aStaff, 'A staff note');
        $this->assertSame('incepxion', ChatAccess::companyOf($g->fresh()));

        $this->assertEqualsCanonicalizing([$g->id, $own->id], $this->listIds($bCeo->fresh()));
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk()->assertSee('A staff note');
        $this->actingAs($bCeo->fresh())->postJson('/chat/' . $g->id . '/join')->assertSuccessful();
        $this->assertSame(ChatMember::ADMIN, ChatMember::where('conversation_id', $g->id)->where('user_id', $bCeo->id)->value('role'));
        $this->actingAs($bCeo->fresh())->deleteJson('/chat/' . $g->id . '/members/' . $aStaff->id)->assertSuccessful();

        // A person who left still does not move it.
        $this->assertSame('incepxion', ChatAccess::companyOf($g->fresh()));
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertOk();
    }

    public function test_g1_the_owner_s_own_group_with_another_company_s_people_stays_the_owner_s(): void
    {
        $owner = $this->person('likha', 'CEO');
        $bStaff = $this->person('incepxion', 'Data Encoder', 'B staff');
        $bCeo = $this->person('incepxion', 'CEO');
        $g = $this->group($owner, [], 'Owner group');
        // Spec 381 L39: the owner can no longer add another company's person; a group made before keeps one.
        $this->actingAs($owner)->postJson('/chat/' . $g->id . '/members', ['user_ids' => [$bStaff->id]])->assertStatus(422);
        ChatMember::create(['conversation_id' => $g->id, 'user_id' => $bStaff->id, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);

        $this->assertSame('likha', ChatAccess::companyOf($g->fresh()));
        $this->assertNotContains($g->id, $this->listIds($bCeo->fresh()));
        $this->actingAs($bCeo->fresh())->getJson('/chat/' . $g->id)->assertNotFound();
        $this->actingAs($bStaff->fresh())->getJson('/chat/' . $g->id)->assertOk(); // a member always sees it
    }
}

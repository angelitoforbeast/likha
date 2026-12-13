<?php

namespace Tests\Feature\Company\S368f;

require_once __DIR__ . '/ChatCompanyTestCase.php';

use App\Models\ChatConversation;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Chat\AiPost;

/**
 * Spec 368f with two companies: likha (the server's, its CEO is the owner) and incepxion. A conversation is its creator's
 * company's (F1); a member always sees it; incepxion's CEO oversees only incepxion's conversations, the owner all (F2).
 */
class ChatPerCompanyTest extends ChatCompanyTestCase
{
    private User $owner;
    private User $ceoI;
    private User $staffL;
    private User $staffL2;
    private User $staffI;
    private User $staffI2;

    /** likha's direct chat, likha's group, incepxion's group. */
    private ChatConversation $directL;
    private ChatConversation $groupL;
    private ChatConversation $groupI;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->owner = $this->person('likha', 'CEO', 'Owner Boss');
        $this->ceoI = $this->person('incepxion', 'CEO', 'Other Boss');
        $this->staffL = $this->person('likha', 'Data Encoder', 'Lara');
        $this->staffL2 = $this->person('likha', 'Data Encoder', 'Leo');
        $this->staffI = $this->person('incepxion', 'Data Encoder', 'Ivy');
        $this->staffI2 = $this->person('incepxion', 'Data Encoder', 'Ian');

        $this->directL = $this->direct($this->staffL, $this->staffL2);
        $this->message($this->directL, $this->staffL, 'likha secret');
        $this->groupL = $this->group($this->staffL, [$this->staffL2], 'Likha ops');
        $this->message($this->groupL, $this->staffL2, 'likha group secret');
        $this->groupI = $this->group($this->staffI, [$this->staffI2], 'Other ops');
        $this->message($this->groupI, $this->staffI2, 'other group note');
    }

    // ---- item 2: lists ----

    public function test_368f_2_all_conversations_of_another_company_s_ceo_are_their_company_s_and_the_owner_s_are_all(): void
    {
        $this->assertSame([$this->groupI->id], $this->listIds($this->ceoI));
        $this->assertSame([], $this->listIds($this->ceoI, false));
        $this->assertSame([$this->directL->id, $this->groupL->id, $this->groupI->id], $this->listIds($this->owner));

        // The poll's list rows (all=1 since a time) follow the same rule.
        $since = now()->subHour()->toIso8601String();
        $rows = $this->actingAs($this->ceoI)->getJson('/chat/poll?all=1&since=' . urlencode($since))->assertOk()->json('conversations');
        $this->assertSame([$this->groupI->id], array_map('intval', array_column($rows, 'id')));
    }

    public function test_368f_2_a_member_keeps_an_owner_s_cross_company_conversation_that_their_ceo_does_not_see(): void
    {
        $mixed = $this->group($this->owner, [$this->staffI, $this->staffL], 'Both teams');
        $this->message($mixed, $this->owner, 'hello both');

        $this->assertContains($mixed->id, $this->listIds($this->staffI, false));
        $this->actingAs($this->staffI)->getJson("/chat/{$mixed->id}")->assertOk();
        $this->actingAs($this->staffI)->postJson("/chat/{$mixed->id}/messages", ['body' => 'Hi'])->assertCreated();
        $this->assertSame(1, $this->actingAs($this->staffI)->getJson('/chat/unread')->json('unread'));

        $this->assertNotContains($mixed->id, $this->listIds($this->ceoI));
        $this->actingAs($this->ceoI)->getJson("/chat/{$mixed->id}")->assertNotFound();
    }

    public function test_368f_2_ai_conversations_belong_to_their_person_s_company(): void
    {
        $mineL = AiPost::post('mira', $this->staffL->id, 'Follow up for likha')->conversation_id;
        $mineI = AiPost::post('mira', $this->staffI->id, 'Follow up for incepxion')->conversation_id;

        $ids = $this->listIds($this->ceoI);
        $this->assertContains((int) $mineI, $ids);
        $this->assertNotContains((int) $mineL, $ids);
        $this->actingAs($this->ceoI)->getJson("/chat/$mineI")->assertOk();
        $this->actingAs($this->ceoI)->getJson("/chat/$mineL")->assertNotFound();
        $this->assertContains((int) $mineL, $this->listIds($this->owner));
    }

    public function test_368f_2_search_finds_only_the_viewer_s_own_conversations(): void
    {
        // Held before 368f too (search joins the viewer's memberships); kept here as the two-company proof.
        $this->actingAs($this->ceoI)->getJson('/chat/search?q=secret')->assertOk()
            ->assertJsonCount(0, 'messages')->assertJsonCount(0, 'chats');
        $this->actingAs($this->staffL)->getJson('/chat/search?q=secret')->assertOk()->assertJsonCount(2, 'messages');
    }

    // ---- item 3: every id route ----

    public function test_368f_3_another_company_s_ceo_gets_404_on_every_route_of_a_server_company_conversation(): void
    {
        [$photo, $voice] = $this->filesIn($this->groupL, $this->staffL);
        $m = ChatMessage::where('conversation_id', $this->groupL->id)->where('body', 'likha group secret')->first();
        $g = $this->groupL->id;
        $this->actingAs($this->ceoI);

        $this->getJson("/chat/$g")->assertNotFound();
        $this->getJson("/chat/poll?c=$g&after=0")->assertNotFound();
        $this->get("/chat/$g/messages/{$photo->id}/files/0")->assertNotFound();
        $this->get("/chat/$g/messages/{$voice->id}/voice")->assertNotFound();
        $this->postJson("/chat/$g/read")->assertNotFound();
        $this->postJson("/chat/$g/join")->assertNotFound();
        $this->postJson("/chat/$g/messages", ['body' => 'Hi'])->assertNotFound();
        $this->patchJson("/chat/$g/messages/{$m->id}", ['body' => 'changed'])->assertNotFound();
        $this->deleteJson("/chat/$g/messages/{$m->id}")->assertNotFound();
        $this->postJson("/chat/$g/messages/{$m->id}/reactions", ['emoji' => config('chat.reactions')[0]])->assertNotFound();
        $this->postJson("/chat/$g/typing")->assertNotFound();
        $this->postJson("/chat/$g/mute", ['mute' => '8h'])->assertNotFound();
        $this->patchJson("/chat/$g", ['title' => 'Taken'])->assertNotFound();
        $this->postJson("/chat/$g/members", ['user_ids' => [$this->staffI->id]])->assertNotFound();
        $this->deleteJson("/chat/$g/members/{$this->staffL2->id}")->assertNotFound();
        $this->postJson("/chat/$g/leave")->assertNotFound();
        $this->getJson("/chat/{$this->directL->id}")->assertNotFound();

        $this->assertSame('Likha ops', $this->groupL->fresh()->title);
        $this->assertFalse(ChatMember::where('conversation_id', $g)->where('user_id', $this->ceoI->id)->exists());
        $this->assertSame(2, ChatMember::where('conversation_id', $g)->whereNull('left_at')->count());
        $this->assertNull(ChatMessage::where('conversation_id', $g)->where('sender_user_id', $this->ceoI->id)->first());
    }

    public function test_368f_3_the_owner_still_reads_downloads_joins_and_manages_another_company_s_conversation(): void
    {
        [$photo, $voice] = $this->filesIn($this->groupI, $this->staffI);
        $g = $this->groupI->id;
        $this->actingAs($this->owner);

        $this->getJson("/chat/$g")->assertOk()->assertJsonPath('conversation.me.can_join', true);
        $this->get("/chat/$g/messages/{$photo->id}/files/0")->assertOk();
        $this->get("/chat/$g/messages/{$voice->id}/voice")->assertOk();
        $this->patchJson("/chat/$g", ['title' => 'Renamed by owner'])->assertOk();
        $this->postJson("/chat/$g/join")->assertOk();
        $this->postJson("/chat/$g/messages", ['body' => 'Owner here'])->assertCreated();
        // The owner may add anyone (item 4).
        $this->postJson("/chat/$g/members", ['user_ids' => [$this->staffL->id]])->assertOk();
    }

    public function test_368f_3_another_company_s_ceo_still_oversees_their_own_company_s_conversations(): void
    {
        $g = $this->groupI->id;
        $this->actingAs($this->ceoI);
        $this->getJson("/chat/$g")->assertOk()->assertJsonPath('conversation.me.can_join', true)->assertJsonPath('conversation.me.can_manage', true);
        $this->patchJson("/chat/$g", ['title' => 'Renamed'])->assertOk();
        $this->postJson("/chat/$g/join")->assertOk();
        $this->postJson("/chat/$g/messages", ['body' => 'Hi team'])->assertCreated();
    }

    public function test_368f_3_a_staff_member_gets_404_for_a_conversation_they_are_not_in(): void
    {
        // With more than one company every conversation the viewer may not see is 404 (one company keeps its 403).
        $this->actingAs($this->staffI2)->getJson("/chat/{$this->groupL->id}")->assertNotFound();
        $other = $this->direct($this->staffI, $this->ceoI);
        $this->actingAs($this->staffI2)->getJson("/chat/{$other->id}")->assertNotFound();
    }

    public function test_368f_3_a_ceo_member_who_left_an_owner_s_conversation_sees_it_only_until_leaving_and_no_edit_history(): void
    {
        $mixed = $this->group($this->owner, [$this->staffL], 'Bosses');
        ChatMember::create(['conversation_id' => $mixed->id, 'user_id' => $this->ceoI->id, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);
        $edited = $this->message($mixed, $this->staffL, 'final text');
        $edited->forceFill(['edited_at' => now(), 'edit_history' => [['body' => 'first draft', 'at' => now()->toIso8601String()]]])->save();

        $res = $this->actingAs($this->ceoI)->getJson("/chat/{$mixed->id}")->assertOk()->json('messages');
        $this->assertArrayNotHasKey('history', collect($res)->firstWhere('id', $edited->id));
        $res = $this->actingAs($this->owner)->getJson("/chat/{$mixed->id}")->assertOk()->json('messages');
        $this->assertSame('first draft', collect($res)->firstWhere('id', $edited->id)['history'][0]['text']);

        $this->actingAs($this->ceoI)->postJson("/chat/{$mixed->id}/leave")->assertOk();
        $this->travel(5)->minutes();
        $later = $this->message($mixed, $this->staffL, 'after you left');
        $ids = array_column($this->actingAs($this->ceoI)->getJson("/chat/{$mixed->id}")->assertOk()->json('messages'), 'id');
        $this->assertContains($edited->id, $ids);
        $this->assertNotContains($later->id, $ids);
        // Leaving an owner's group is final for them: no CEO re-join.
        $this->actingAs($this->ceoI)->postJson("/chat/{$mixed->id}/join")->assertForbidden();
    }

    // ---- item 4: members of the conversation's company ----

    public function test_368f_4_members_added_to_an_owner_s_conversation_by_another_company_s_admin_must_be_of_its_company(): void
    {
        $mixed = $this->group($this->owner, [$this->staffL], 'Bosses');
        ChatMember::create(['conversation_id' => $mixed->id, 'user_id' => $this->ceoI->id, 'role' => ChatMember::ADMIN, 'joined_at' => now()]);

        $this->actingAs($this->ceoI)->postJson("/chat/{$mixed->id}/members", ['user_ids' => [$this->staffI->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('user_ids');
        $this->assertFalse(ChatMember::where('conversation_id', $mixed->id)->where('user_id', $this->staffI->id)->exists());

        // Creating stays as 368d made it: the creator's company's people only.
        $this->actingAs($this->ceoI)->postJson('/chat/groups', ['title' => 'Mixed', 'user_ids' => [$this->staffL->id]])->assertUnprocessable();
        $this->actingAs($this->ceoI)->postJson('/chat/direct', ['user_id' => $this->staffL->id])->assertUnprocessable();
        $id = $this->actingAs($this->ceoI)->postJson('/chat/groups', ['title' => 'Own', 'user_ids' => [$this->staffI->id]])->assertOk()->json('id');
        $this->actingAs($this->ceoI)->postJson("/chat/$id/members", ['user_ids' => [$this->staffI2->id]])->assertOk();
    }

    // ---- item 6: unread counts and alerts ----

    public function test_368f_6_unread_counts_and_alerts_count_only_the_viewer_s_conversations(): void
    {
        // Held before 368f too (unread joins the viewer's active memberships); kept as the two-company proof.
        $this->actingAs($this->ceoI)->getJson('/chat/unread')->assertOk()->assertJsonPath('unread', 0);
        $this->actingAs($this->ceoI)->getJson('/chat/unread?alerts=1&after=0')->assertOk()->assertJsonCount(0, 'alerts');
        $this->actingAs($this->staffI)->getJson('/chat/unread')->assertOk()->assertJsonPath('unread', 1);
        $alerts = $this->actingAs($this->staffI)->getJson('/chat/unread?alerts=1&after=0')->assertOk()->json('alerts');
        $this->assertSame([$this->groupI->id], array_column($alerts, 'conversation_id'));
    }

    // ---- broadcast channels ----

    public function test_368f_there_is_no_chat_broadcast_channel(): void
    {
        // Likha Chat polls (spec 296); routes/channels.php has only the per-user channel, which refuses another user.
        $channels = (string) file_get_contents(base_path('routes/channels.php'));
        $this->assertSame(1, substr_count($channels, 'Broadcast::channel('));
        $this->assertStringContainsString("Broadcast::channel('App.Models.User.{id}'", $channels);
    }
}

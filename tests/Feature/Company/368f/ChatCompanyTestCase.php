<?php

namespace Tests\Feature\Company\S368f;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

use App\Models\AppSetting;
use App\Models\ChatConversation;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368f (Likha Chat per company): every migration on sqlite (JntCompanyTestCase), the public disk faked, and helpers
 * for people of a company and their conversations. likha is the server's company, so its CEO is the owner.
 */
abstract class ChatCompanyTestCase extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /** A person of $co with $role and a profile name (no sign-in). */
    protected function person(string $co, string $role = 'Data Encoder', ?string $name = null): User
    {
        static $n = 0;
        $n++;
        $name ??= ucfirst($co) . " person $n";
        $user = User::create(['name' => $name, 'email' => "p{$n}.{$co}@chat.test", 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => $role, 'name' => $name]);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        AppSetting::set(Company::USER_PREFIX . $user->id, $co);
        Company::flush();

        return $user->fresh();
    }

    protected function direct(User $a, User $b): ChatConversation
    {
        $c = ChatConversation::create(['kind' => ChatConversation::DIRECT, 'direct_key' => ChatConversation::directKey($a->id, $b->id), 'created_by' => $a->id]);
        foreach ([$a, $b] as $u) {
            ChatMember::create(['conversation_id' => $c->id, 'user_id' => $u->id, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);
        }

        return $c;
    }

    /** A group; $admin is its creator and admin. */
    protected function group(User $admin, array $members, string $title = 'Ops team'): ChatConversation
    {
        $c = ChatConversation::create(['kind' => ChatConversation::GROUP, 'title' => $title, 'created_by' => $admin->id]);
        ChatMember::create(['conversation_id' => $c->id, 'user_id' => $admin->id, 'role' => ChatMember::ADMIN, 'joined_at' => now()]);
        foreach ($members as $u) {
            ChatMember::create(['conversation_id' => $c->id, 'user_id' => $u->id, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);
        }

        return $c;
    }

    protected function message(ChatConversation $c, ?User $from, string $body = 'Hello', array $extra = []): ChatMessage
    {
        $m = ChatMessage::create(array_merge(['conversation_id' => $c->id, 'sender_user_id' => $from?->id, 'body' => $body], $extra));
        $c->forceFill(['last_message_at' => $m->created_at])->save();

        return $m;
    }

    /** A message with a photo and one with a voice clip, both on the faked public disk. @return array{0: ChatMessage, 1: ChatMessage} */
    protected function filesIn(ChatConversation $c, User $from): array
    {
        $disk = Storage::disk('public');
        $photo = 'chat/2026-12-12/p' . $c->id . '.png';
        $voice = 'chat/2026-12-12/v' . $c->id . '.webm';
        $disk->put($photo, 'png bytes');
        $disk->put($voice, 'webm bytes');
        $p = $this->message($c, $from, '', ['body' => null, 'attachments' => [['path' => $photo, 'name' => 'p.png', 'size' => 9, 'mime' => 'image/png', 'kind' => 'image']]]);
        $v = $this->message($c, $from, '', ['body' => null, 'attachments' => [['path' => $voice, 'name' => 'Voice message', 'size' => 10, 'mime' => 'audio/webm', 'kind' => 'audio', 'duration' => 3]]]);

        return [$p, $v];
    }

    /** @return int[] the ids of the "All conversations" list (all=1) or the member list of $viewer */
    protected function listIds(User $viewer, bool $all = true): array
    {
        $rows = $this->actingAs($viewer)->getJson('/chat/conversations' . ($all ? '?all=1' : ''))->assertOk()->json('conversations');
        $ids = array_map('intval', array_column($rows, 'id'));
        sort($ids);

        return $ids;
    }
}

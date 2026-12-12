<?php

namespace Tests\Feature\Company\S368f;

require_once __DIR__ . '/ChatCompanyTestCase.php';

use App\Models\ChatMember;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368f: with one company on the server every Likha Chat route sends the SQL it sent before 368f (fixture recorded on
 * 39d68044, the live 368d, before these edits), with the company rows switch off and on. Covers a member's and the CEO's
 * (owner's) list, thread, poll, posts, edits, reactions, removals, files, voice, search, unread, alerts, the group
 * routes (rename, add, remove, join, leave), a new group and a direct chat, and a non-member's refusal (still 403).
 */
class OneCompanyChatSqlTest extends ChatCompanyTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-chat-sql.json';

    public function test_368f_one_company_the_sql_of_every_chat_route_equals_the_base(): void
    {
        $this->freezeSecond(); // spec 368g: one clock second for the whole run (a step that crossed a second boundary sent other SQL)
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            Company::flush();
            $this->assertTrue(Company::single());
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured();
        }

        if (getenv('S368F_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array<int, string>> step => SQL */
    private function measured(): array
    {
        $ceo = $this->person('likha', 'CEO', 'Owner Boss');
        $ana = $this->person('likha', 'Data Encoder', 'Ana');
        $ben = $this->person('likha', 'Data Encoder', 'Ben');
        $cy = $this->person('likha', 'Data Encoder', 'Cy');
        $dee = $this->person('likha', 'Data Encoder', 'Dee');
        $d = $this->direct($ana, $ben);
        $first = $this->message($d, $ben, 'hello there');
        [$photo, $voice] = $this->filesIn($d, $ben);
        $g = $this->group($ana, [$ben], 'Ops');
        $edited = $this->message($g, $ben, 'final');
        $edited->forceFill(['edited_at' => now(), 'edit_history' => [['body' => 'draft', 'at' => now()->toIso8601String()]]])->save();
        $since = urlencode(now()->subHour()->toIso8601String());
        $emoji = config('chat.reactions')[0];
        $mine = null;
        // Warm what a running server has cached (company rows, the page map).
        $this->actingAs($ceo)->getJson('/chat/unread')->assertOk();

        $steps = [
            'index' => fn () => $this->actingAs($ana)->get('/chat')->assertOk(),
            'member_list' => fn () => $this->actingAs($ana)->getJson('/chat/conversations')->assertOk(),
            'member_show' => fn () => $this->actingAs($ana)->getJson("/chat/{$d->id}")->assertOk(),
            'member_poll' => fn () => $this->actingAs($ana)->getJson("/chat/poll?c={$d->id}&after={$first->id}&since=$since")->assertOk(),
            'member_send' => function () use ($ana, $d, &$mine) {
                $mine = $this->actingAs($ana)->postJson("/chat/{$d->id}/messages", ['body' => 'reply', 'reply_to_id' => $d->messages()->min('id')])
                    ->assertCreated()->json('message.id');
            },
            'member_edit' => function () use ($ana, $d, &$mine) {
                $this->actingAs($ana)->patchJson("/chat/{$d->id}/messages/$mine", ['body' => 'reply edited'])->assertOk();
            },
            'member_react' => fn () => $this->actingAs($ana)->postJson("/chat/{$d->id}/messages/{$first->id}/reactions", ['emoji' => $emoji])->assertOk(),
            'member_typing' => fn () => $this->actingAs($ana)->postJson("/chat/{$d->id}/typing")->assertNoContent(),
            'member_mute' => fn () => $this->actingAs($ana)->postJson("/chat/{$d->id}/mute", ['mute' => 'off'])->assertOk(),
            'member_read' => fn () => $this->actingAs($ana)->postJson("/chat/{$d->id}/read")->assertOk(),
            'member_file' => fn () => $this->actingAs($ana)->get("/chat/{$d->id}/messages/{$photo->id}/files/0")->assertOk(),
            'member_voice' => fn () => $this->actingAs($ana)->get("/chat/{$d->id}/messages/{$voice->id}/voice")->assertOk(),
            'member_remove' => function () use ($ana, $d, &$mine) {
                $this->actingAs($ana)->deleteJson("/chat/{$d->id}/messages/$mine")->assertOk();
            },
            'member_search' => fn () => $this->actingAs($ana)->getJson('/chat/search?q=hello')->assertOk(),
            'member_unread' => fn () => $this->actingAs($ben)->getJson('/chat/unread')->assertOk(),
            'member_alerts' => fn () => $this->actingAs($ben)->getJson('/chat/unread?alerts=1&after=0')->assertOk(),
            'member_alerts_start' => fn () => $this->actingAs($ben)->getJson('/chat/unread?alerts=1')->assertOk(),
            'non_member_show' => fn () => $this->actingAs($cy)->getJson("/chat/{$d->id}")->assertForbidden(),
            'non_member_post' => fn () => $this->actingAs($cy)->postJson("/chat/{$d->id}/messages", ['body' => 'x'])->assertForbidden(),
            'ceo_list_all' => fn () => $this->actingAs($ceo)->getJson('/chat/conversations?all=1')->assertOk(),
            'ceo_poll_all' => fn () => $this->actingAs($ceo)->getJson("/chat/poll?all=1&since=$since&c={$g->id}&after=0")->assertOk(),
            'ceo_show_direct' => fn () => $this->actingAs($ceo)->getJson("/chat/{$d->id}")->assertOk(),
            'ceo_show_group' => fn () => $this->actingAs($ceo)->getJson("/chat/{$g->id}")->assertOk()->assertJsonPath('conversation.me.can_join', true),
            'ceo_file' => fn () => $this->actingAs($ceo)->get("/chat/{$d->id}/messages/{$photo->id}/files/0")->assertOk(),
            'ceo_voice' => fn () => $this->actingAs($ceo)->get("/chat/{$d->id}/messages/{$voice->id}/voice")->assertOk(),
            'ceo_rename' => fn () => $this->actingAs($ceo)->patchJson("/chat/{$g->id}", ['title' => 'Ops 2'])->assertOk(),
            'ceo_add' => fn () => $this->actingAs($ceo)->postJson("/chat/{$g->id}/members", ['user_ids' => [$cy->id]])->assertOk(),
            'ceo_remove_member' => fn () => $this->actingAs($ceo)->deleteJson("/chat/{$g->id}/members/{$cy->id}")->assertOk(),
            'ceo_join' => fn () => $this->actingAs($ceo)->postJson("/chat/{$g->id}/join")->assertOk(),
            'ceo_leave' => fn () => $this->actingAs($ceo)->postJson("/chat/{$g->id}/leave")->assertOk(),
            'ceo_show_after_leave' => fn () => $this->actingAs($ceo)->getJson("/chat/{$g->id}")->assertOk(),
            'admin_add' => fn () => $this->actingAs($ana)->postJson("/chat/{$g->id}/members", ['user_ids' => [$dee->id]])->assertOk(),
            'ceo_new_group' => fn () => $this->actingAs($ceo)->postJson('/chat/groups', ['title' => 'New', 'user_ids' => [$ana->id, $ben->id]])->assertOk(),
            'ceo_direct' => fn () => $this->actingAs($ceo)->postJson('/chat/direct', ['user_id' => $dee->id])->assertOk(),
            'ceo_search' => fn () => $this->actingAs($ceo)->getJson('/chat/search?q=final')->assertOk(),
        ];
        $out = [];
        foreach ($steps as $name => $fn) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $fn();
            $out[$name] = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
        }
        $this->assertTrue(ChatMember::where('conversation_id', $g->id)->where('user_id', $dee->id)->exists());

        return $out;
    }
}

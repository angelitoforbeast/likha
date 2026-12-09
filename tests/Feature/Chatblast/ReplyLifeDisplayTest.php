<?php

namespace Tests\Feature\Chatblast;

use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Spec 366 S-366.I: staff see each outgoing message's status and its times. */
class ReplyLifeDisplayTest extends ChatblastTestCase
{
    use ReplyLifeSetup;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->migrateReplies();
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'gateway');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
    }

    private function reply(string $sent, array $more = []): int
    {
        return DB::table('chatbot_replies')->insertGetId($more + ['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent',
            'sent_at' => $sent, 'via' => 'forbeast', 'route' => 'forbeast', 'content' => json_encode([['type' => 'text', 'text' => 'Hi ' . $sent]])]);
    }

    public function test_S_366_I1_each_outgoing_message_shows_one_status_and_clicked_with_the_time_on_hover(): void
    {
        $this->reply('2026-12-09 19:50:00', ['status' => 'failed', 'error' => 'Forbeast could not send (#551)', 'error_code' => 551, 'confirmed_status' => 'failed']);
        $this->reply('2026-12-09 19:51:00', ['confirmed_at' => '2026-12-09 19:51:02', 'confirmed_status' => 'sent']);
        $this->reply('2026-12-09 19:52:00', ['delivered_at' => '2026-12-09 19:52:03']);
        $this->reply('2026-12-09 19:53:00', ['delivered_at' => '2026-12-09 19:53:03', 'seen_at' => '2026-12-09 19:54:00', 'clicked_at' => '2026-12-09 19:55:00']);
        $this->actingAs($this->user());

        $out = collect($this->getJson('/chatbot/inbox/thread?page_id=1001&psid=7001')->assertOk()->json('items'))->where('side', 'out')->values();

        $this->assertSame(['Failed (#551)', 'Sent', 'Delivered', 'Seen'], $out->pluck('life.label')->all());
        $this->assertSame([false, false, false, true], $out->map(fn ($x) => $x['life']['clicked'] !== null)->all());
        $this->assertSame(['Failed 2026-12-09 19:50:00', 'Sent 2026-12-09 19:51:02', 'Delivered 2026-12-09 19:52:03', 'Seen 2026-12-09 19:54:00 · Clicked 2026-12-09 19:55:00'],
            $out->pluck('life.title')->all());
        $view = file_get_contents(resource_path('views/chatbot/inbox.blade.php'));
        $this->assertStringContainsString("x.life.title", $view);
        $this->assertStringContainsString("' · Clicked'", $view);
        $this->assertStringContainsString("title: x.life ? x.life.title : ''", $view, 'the failed line shows its time on hover too');
    }

    public function test_S_366_I2_the_replies_detail_shows_the_sender_the_error_code_and_every_time(): void
    {
        $id = $this->reply('2026-12-09 19:50:00', ['confirmed_at' => '2026-12-09 19:50:02', 'confirmed_status' => 'sent', 'echoed_at' => '2026-12-09 19:50:03',
            'delivered_at' => '2026-12-09 19:50:04', 'seen_at' => '2026-12-09 19:51:00', 'clicked_at' => '2026-12-09 19:52:00', 'replied_at' => '2026-12-09 19:52:30', 'error_code' => 10]);
        $this->actingAs($this->user());

        $life = $this->getJson('/chatbot/replies/' . $id)->assertOk()->json('life');

        $this->assertSame(['sender' => 'bot', 'error_code' => 10, 'times' => [
            ['Sent', '2026-12-09 19:50:00'], ['Confirmed', '2026-12-09 19:50:02'], ['Echoed', '2026-12-09 19:50:03'], ['Delivered', '2026-12-09 19:50:04'],
            ['Seen', '2026-12-09 19:51:00'], ['Clicked', '2026-12-09 19:52:00'], ['Replied', '2026-12-09 19:52:30']]], $life);
        $view = file_get_contents(resource_path('views/chatbot/replies.blade.php'));
        $this->assertStringContainsString("['Sender', ", $view);
        $this->assertStringContainsString("['Error code', ", $view);
    }

    public function test_S_366_I3_old_rows_show_only_what_they_have_and_seen_is_never_guessed(): void
    {
        $id = $this->reply('2026-12-09 19:50:00');
        $this->actingAs($this->user());

        $item = collect($this->getJson('/chatbot/inbox/thread?page_id=1001&psid=7001')->assertOk()->json('items'))->firstWhere('side', 'out');
        $life = $this->getJson('/chatbot/replies/' . $id)->assertOk()->json('life');

        $this->assertSame(['label' => 'Sent', 'title' => 'Sent 2026-12-09 19:50:00', 'clicked' => null], array_intersect_key($item['life'], array_flip(['label', 'title', 'clicked'])));
        $this->assertSame([['Sent', '2026-12-09 19:50:00']], $life['times']);
        $this->assertNull($life['error_code']);
    }
}

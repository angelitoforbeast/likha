<?php

namespace Tests\Feature\Meta;

use App\Services\Chatbot\CommentReplies;
use App\Services\Chatbot\GatewayComments;
use App\Services\PageSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Spec 454 S-07: a meta page's comments get the public reply and the private reply straight from Meta, never retried. */
class MetaCommentsTest extends MetaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->metaApp();
        $this->metaPage();
        $s = app(PageSettings::class);
        foreach (['comment_pm' => 'Hi po! Check your inbox.', 'comment_reply_1' => 'Sent you a message po'] as $k => $v) $s->set('Page Uno', 'chatbot', $k, $v);
        CommentReplies::pickUsing(fn (array $variants) => $variants[0]);
    }

    protected function tearDown(): void
    {
        CommentReplies::pickUsing(null);
        parent::tearDown();
    }

    private function comment(string $id = '1001555_777'): void
    {
        $this->inbound(['object' => 'page', 'entry' => [['id' => '1001', 'time' => 1, 'changes' => [['field' => 'feed', 'value' => [
            'item' => 'comment', 'verb' => 'add', 'comment_id' => $id, 'post_id' => '1001_555', 'parent_id' => '1001_555',
            'message' => 'How much?', 'created_time' => 1761037200, 'from' => ['id' => self::PSID, 'name' => 'Ana Cruz']]]]]]]);
    }

    public function test_S_454_07_1_a_new_comment_gets_the_private_reply_and_the_public_reply_from_meta(): void
    {
        Http::fake([
            self::GRAPH . '1001/messages' => Http::response(['recipient_id' => self::PSID, 'message_id' => 'm_pm1']),
            self::GRAPH . '1001555_777/comments' => Http::response(['id' => '1001555_901']),
        ]);

        $this->comment();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::GRAPH . '1001/messages' && $r->data()['recipient'] === ['comment_id' => '1001555_777']
            && $r->data()['message'] === ['text' => 'Hi po! Check your inbox.'] && $r->hasHeader('Authorization', 'Bearer ' . self::PAGE_TOKEN));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::GRAPH . '1001555_777/comments' && $r->data()['message'] === 'Sent you a message po');
        $e = DB::table('chatbot_comment_events')->sole();
        $this->assertSame(['sent', 'sent', '1001555_901'], [$e->pm_status, $e->reply_status, $e->reply_comment_id]);
        $this->assertSame('ok', app(PageSettings::class)->get('Page Uno', 'meta', 'comments'));
    }

    public function test_S_454_07_2_already_replied_a_timeout_and_a_permission_refusal_are_never_tried_again(): void
    {
        $gc = app(GatewayComments::class);
        $calls = [];
        Http::fake([self::GRAPH . '*' => function (HttpRequest $r) use (&$calls) {
            $calls[] = $r->url();
            return match (true) {
                str_ends_with($r->url(), '1001/messages') => Http::response(['error' => ['code' => 10900, 'message' => 'Activity already replied to']], 400),
                str_contains($r->url(), '1001555_2/') => throw new ConnectionException('cURL error 28: Operation timed out'),
                str_contains($r->url(), '1001555_3/') => Http::response(['error' => ['code' => 200, 'message' => 'Permissions error']], 403),
                default => Http::response(['error' => ['code' => 613, 'message' => 'Rate limited']], 400),
            };
        }]);

        $this->assertSame(GatewayComments::ALREADY_REPLIED, $gc->privateReply('Page Uno', '1001', '1001555_1', 'Hi')['status']);
        $this->assertSame(GatewayComments::UNKNOWN, $gc->reply('Page Uno', '1001', '1001555_2', 'Hi')['status']);
        $r = $gc->reply('Page Uno', '1001', '1001555_3', 'Hi');
        $this->assertSame(GatewayComments::NO_PERMISSION, $r['status']);
        $this->assertStringStartsWith(GatewayComments::REFUSED_PREFIX, $r['error']);
        $this->assertSame('no_permission', app(PageSettings::class)->get('Page Uno', 'meta', 'comments'));
        $this->assertSame('failed', $gc->reply('Page Uno', '1001', '1001555_4', 'Hi')['status']); // a rate limit too: no retry loop
        // One call each, never again (a permission refusal that reads as "reconnect" also makes the read-only token probe).
        $this->assertCount(4, array_filter($calls, fn ($u) => !str_contains($u, '/me?')));
    }

    public function test_S_454_07_3_a_comment_on_a_page_that_is_not_on_meta_is_never_answered_through_meta(): void
    {
        Http::fake();
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'provider', 'botcake');

        $this->comment('1001555_778');

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('chatbot_comment_events')->count());
        $this->assertSame(1, $this->metaCounted('not_meta_page'));
    }
}

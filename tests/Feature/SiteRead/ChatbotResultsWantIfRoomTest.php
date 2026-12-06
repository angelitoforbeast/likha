<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Spec 357, the shared Results changes: requestId() is now public (same value as before), and wantIfRoom() adds a set
 * only when it is new, the list has room and the caller's limit agrees, under the same lock, never writing without it
 * and never removing an entry. want() and the staff screen are unchanged (their own tests: ChatbotResultsBackgroundTest).
 */
class ChatbotResultsWantIfRoomTest extends TestCase
{
    private ChatbotResults $results;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-05 10:00:00', 'Asia/Manila'));
        $this->results = app(ChatbotResults::class);
    }

    public function test_357_9_shared_request_id_is_the_key_of_the_copy_and_of_the_wanted_entry_as_before(): void
    {
        foreach ([[], ['from' => '2026-12-01', 'to' => '2026-12-03'], ['page_id' => '1001', 'via' => 'botcake'], ['compare' => 'flow', 'a' => '1', 'b' => '2']] as $in) {
            // The formula the private method had, unchanged.
            $this->assertSame(md5(json_encode([ChatbotResults::filters($in), ChatbotResults::compareFrom($in)])), ChatbotResults::requestId($in));
            Cache::put('chatbot-results:copy:v3:' . ChatbotResults::requestId($in), ['built_at' => now()->toIso8601String(), 'out' => ['x' => 1]], 60);
            $this->assertSame(['x' => 1], $this->results->stored($in)['out']);
        }
        $this->results->want(['from' => '2026-11-01', 'to' => '2026-11-02']);
        $this->assertSame([ChatbotResults::requestId(['from' => '2026-11-01', 'to' => '2026-11-02'])], array_keys($this->results->wanted()));
    }

    public function test_357_9_shared_want_if_room_adds_a_new_set_like_want_does(): void
    {
        $in = ['from' => '2026-11-01', 'to' => '2026-11-02'];
        $this->assertSame('added', $this->results->wantIfRoom($in, fn () => true, 1.0));
        $this->results->want(['from' => '2026-11-05', 'to' => '2026-11-06']);
        $list = $this->results->wanted();
        $this->assertSame(['in' => ChatbotResults::request($in), 'at' => now()->getTimestamp()], $list[ChatbotResults::requestId($in)]);
        $this->assertCount(2, $list);
    }

    public function test_357_9_shared_a_listed_set_is_not_claimed_again(): void
    {
        $in = ['from' => '2026-11-01', 'to' => '2026-11-02'];
        $this->results->want($in);
        $claimed = 0;
        $this->assertSame('listed', $this->results->wantIfRoom($in, function () use (&$claimed) { $claimed++; return true; }, 1.0));
        $this->assertSame(0, $claimed);
    }

    public function test_357_9_shared_a_full_list_is_left_as_it_is_and_nothing_is_claimed(): void
    {
        for ($i = 1; $i <= ChatbotResults::WANTED_MAX; $i++) $this->results->want(['from' => '2026-01-01', 'to' => sprintf('2026-%02d-%02d', intdiv($i, 28) + 1, $i % 28 + 1)]);
        $before = $this->results->wanted();
        $this->assertCount(ChatbotResults::WANTED_MAX, $before);
        $claimed = 0;
        $this->assertSame('full', $this->results->wantIfRoom(['from' => '2026-11-01', 'to' => '2026-11-02'], function () use (&$claimed) { $claimed++; return true; }, 1.0));
        $this->assertSame(0, $claimed);
        $this->assertSame($before, $this->results->wanted());
    }

    public function test_357_9_shared_a_refused_claim_adds_nothing(): void
    {
        $this->assertSame('capped', $this->results->wantIfRoom(['from' => '2026-11-01', 'to' => '2026-11-02'], fn () => false, 1.0));
        $this->assertSame([], $this->results->wanted());
    }

    public function test_357_9_shared_a_held_lock_changes_nothing_and_waits_at_most_the_given_time(): void
    {
        $lock = Cache::lock('chatbot-results:wanted-lock', 30);
        $this->assertTrue($lock->get());
        $t = microtime(true);
        $this->assertSame('busy', $this->results->wantIfRoom(['from' => '2026-11-01', 'to' => '2026-11-02'], fn () => true, 0.3));
        $this->assertLessThan(1.0, microtime(true) - $t);
        $this->assertSame([], $this->results->wanted());
        $lock->release();
        // The lock is released after use, so want() and warm() can take it.
        $this->assertSame('added', $this->results->wantIfRoom(['from' => '2026-11-01', 'to' => '2026-11-02'], fn () => true, 0.3));
        $this->assertTrue(Cache::lock('chatbot-results:wanted-lock', 1)->get());
    }
}

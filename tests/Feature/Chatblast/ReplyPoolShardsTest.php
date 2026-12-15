<?php

namespace Tests\Feature\Chatblast;

use App\Models\PageSetting;
use App\Services\Chatbot\BotcakeReplyPool;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\SequenceSendPool;
use App\Services\PageSettings;
use Carbon\Carbon;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/**
 * Spec 384: the bot's replies go through N reply pools (services.botcake.reply_pools), one process per share of the pages
 * (the sequence pool's rule, page_id % N), each with its own heartbeat and ceil(total / N) of the pool-wide in-flight limits.
 * botcake:send-pool takes the replies of a dead share's pages only. The harness is spec 383's (GatewaySendStallsTest):
 * gateway pages, a fake handler whose promises we answer, the frozen test clock; one handler per process here, so each call
 * shows which process sent it. Eight pages, 1001..1008: with 4 shares, 1004 and 1008 are share 0, 1001 and 1005 share 1,
 * 1002 and 1006 share 2, 1003 and 1007 share 3.
 */
class ReplyPoolShardsTest extends ChatblastTestCase
{
    private const GW = 'https://gw.example.test';
    private const PAGES = ['Page 1001' => '1001', 'Page 1002' => '1002', 'Page 1003' => '1003', 'Page 1004' => '1004',
        'Page 1005' => '1005', 'Page 1006' => '1006', 'Page 1007' => '1007', 'Page 1008' => '1008'];

    /** @var array<string, object> label => fake handler (calls kept per process) */
    private array $handlers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
            'database/migrations/2026_11_13_100000_widen_via_on_chatbot_replies.php',
            'database/migrations/2026_11_17_100000_add_route_to_chatbot_replies.php',
        ]]);
        config(['services.chatbot.replies_enabled' => true, 'services.botcake.async_sends' => true,
            'services.gateway.url' => self::GW, 'services.gateway.key' => 'gw_test_key_7y6t5r4e', 'services.gateway.timeout' => 10,
            'services.gateway.failover.enabled' => false,
            'services.gateway.pool_in_flight' => 1000, 'services.gateway.pool_per_page' => 1000]);
        $this->travelTo(Carbon::parse('2026-12-15 10:14:00'));
        Http::fake([self::GW . '/*' => Http::response(['status' => 'queued'], 202)]);
        Queue::fake(); // the resume and the gateway watcher: not under test
        foreach (self::PAGES as $name => $id) $this->gatewayPage($name, $id);
    }

    private function gatewayPage(string $name, string $id): void
    {
        $this->page($name, $id);
        app(PageSettings::class)->set($name, 'forbeast', 'token', 'fbp_test_token_' . $id, true, null, true);
        app(PageSettings::class)->set($name, 'forbeast', 'token_status', 'ok · Forbeast connected', false, null, true);
        app(PageSettings::class)->set($name, 'chatbot', 'provider', 'gateway');
        PageSetting::where('provider', 'chatbot')->where('key', 'provider')->update(['created_at' => now()->subHours(3)]);
        $this->assertSame('gateway', ChatbotProvider::name($name));
    }

    /** A fake handler: a promise per call (kept with its page and PSID), answered by the test; $answer = 202 at once. */
    private function handler(string $label, bool $answer = false): object
    {
        return $this->handlers[$label] = new class($answer) {
            /** @var array<int, array{req: RequestInterface, p: Promise, page: string, psid: string}> */
            public array $calls = [];

            public function __construct(private bool $answer)
            {
            }

            public function __invoke(RequestInterface $req, array $options)
            {
                $body = json_decode((string) $req->getBody(), true) ?? [];
                $page = (string) (explode('/', $req->getUri()->getPath())[3] ?? '');
                if ($this->answer) {
                    $this->calls[] = ['req' => $req, 'p' => null, 'page' => $page, 'psid' => (string) ($body['psid'] ?? '')];

                    return new FulfilledPromise(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));
                }
                $p = new Promise();
                $this->calls[] = ['req' => $req, 'p' => $p, 'page' => $page, 'psid' => (string) ($body['psid'] ?? '')];

                return $p;
            }

            public function drive(): void
            {
            }
        };
    }

    /** @return array<int, BotcakeReplyPool> the $pools reply shares, each started with its own handler ("shard k") */
    private function shards(int $pools, bool $answer = false): array
    {
        config(['services.botcake.reply_pools' => $pools]);
        $out = [];
        for ($k = 0; $k < $pools; $k++) {
            $out[$k] = new BotcakeReplyPool($this->handler('shard ' . $k, $answer), $this->clock, $k);
            $this->assertSame($pools, $out[$k]->pools);
            $this->assertTrue($out[$k]->start(), 'share ' . $k . ' starts');
        }

        return $out;
    }

    private function sendPool(): BotcakeSendPool
    {
        $pool = new BotcakeSendPool($this->handler('send-pool'), $this->clock);
        $this->assertTrue($pool->start());

        return $pool;
    }

    /** A pending bot reply ticket (as submitChatbot writes it, no chat). @return string its request_id */
    private function ticket(int $n, string $pageId, ?string $psid = null): string
    {
        $id = (string) Str::uuid();
        $psid ??= (string) (6012345678900000 + $n);
        $page = array_search($pageId, self::PAGES, true) ?: 'Page ' . $pageId;
        DB::table(BotcakeSendQueue::TABLE)->insert($this->row($id, $n, $page, $pageId, $psid));

        return $id;
    }

    private function row(string $id, int $n, string $page, string $pageId, string $psid): array
    {
        return ['request_id' => $id, 'kind' => 'chatbot', 'priority' => 0, 'customer' => BotcakeSendQueue::chatbotCustomer($pageId, $psid),
            'page_id' => (int) $pageId, 'page_name' => $page, 'psid' => $psid, 'chat_id' => null, 'flow_id' => null, 'node_id' => 'n2', 'run_id' => 'r' . $n,
            'payload' => json_encode(['messages' => [['type' => 'text', 'text' => 'Reply ' . $n, 'ai' => false]]]), 'context' => '[]',
            'status' => 'pending', 'deadline_at' => now()->addSeconds(BotcakeSendQueue::CHATBOT_SECONDS), 'created_at' => now(), 'updated_at' => now()];
    }

    /** $count pending replies spread over the eight pages (one customer each), inserted in batches. */
    private function backlog(int $count, int $from = 1000): void
    {
        $ids = array_values(self::PAGES);
        $rows = [];
        for ($n = $from; $n < $from + $count; $n++) {
            $pageId = $ids[$n % count($ids)];
            $rows[] = $this->row((string) Str::uuid(), $n, (string) array_search($pageId, self::PAGES, true), $pageId, (string) (6012345678900000 + $n));
            if (count($rows) === 200) {
                DB::table(BotcakeSendQueue::TABLE)->insert($rows);
                $rows = [];
            }
        }
        if ($rows) DB::table(BotcakeSendQueue::TABLE)->insert($rows);
    }

    /** Answer every call of every process still waiting with a 202. */
    private function answerAll(): void
    {
        foreach ($this->handlers as $h) foreach ($h->calls as $c) {
            if ($c['p'] !== null && $c['p']->getState() === 'pending') $c['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));
        }
    }

    /** @return array<int, int> the page ids of the tickets $owner claimed */
    private function claimedPages(string $owner): array
    {
        return DB::table(BotcakeSendQueue::TABLE)->where('claimed_by', $owner)->pluck('page_id')->map(fn ($p) => (int) $p)->all();
    }

    private function pending(): int
    {
        return DB::table(BotcakeSendQueue::TABLE)->where('status', 'pending')->count();
    }

    /** A beat written $ago seconds ago (a process that stopped ticking). */
    private function staleBeat(int $shard, int $ago = 30): void
    {
        $beat = Cache::get(BotcakeReplyPool::beatKey($shard));
        Cache::put(BotcakeReplyPool::beatKey($shard), ['at' => now()->getTimestamp() - $ago] + (array) $beat, 60);
    }

    // ---- S-384.A Shares ----

    public function test_S_384_A_1_with_4_reply_pools_each_share_claims_only_its_own_pages_and_together_every_reply_once(): void
    {
        $shards = $this->shards(4);
        $this->backlog(400);

        for ($round = 0; $round < 20 && $this->pending() > 0; $round++) foreach ($shards as $s) $s->tick();

        $this->assertSame(0, $this->pending(), 'every reply was claimed');
        $total = 0;
        foreach ($shards as $k => $s) {
            $pages = $this->claimedPages($s->owner);
            $this->assertNotEmpty($pages, 'share ' . $k . ' claimed its pages');
            foreach (array_unique($pages) as $p) $this->assertSame($k, $p % 4, 'share ' . $k . ' claimed a reply of page ' . $p);
            $this->assertCount(100, $pages, 'two pages of 50 replies each');
            $this->assertCount(count($pages), $this->handlers['shard ' . $k]->calls, 'and sent each');
            $total += count($pages);
        }
        $this->assertSame(400, $total);
        $this->assertSame(400, DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->where('attempts', 1)->count(), 'each claimed exactly once');
        $psids = array_merge(...array_map(fn ($h) => array_column($h->calls, 'psid'), array_values($this->handlers)));
        $this->assertCount(400, array_unique($psids), 'one call per reply');

        $this->answerAll();
        foreach ($shards as $s) for ($i = 0; $i < 25; $i++) $s->tick(false);
        $this->assertSame(400, DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count());
        $this->assertSame(400, DB::table('chatbot_replies')->where('status', 'sent')->count());
    }

    public function test_S_384_A_2_all_replies_of_one_page_are_claimed_and_sent_by_one_share_in_order(): void
    {
        $shards = $this->shards(4);
        $n = 0;
        // Page 1006 (share 2): 30 customers, and one customer with two replies (the second waits for the first).
        foreach (range(1, 30) as $_) $this->ticket(++$n, '1006');
        $first = $this->ticket(++$n, '1006', '7777000000000001');
        $second = $this->ticket(++$n, '1006', '7777000000000001');
        foreach (['1001', '1003', '1004', '1005', '1007', '1008', '1002'] as $other) foreach (range(1, 5) as $_) $this->ticket(++$n, $other);

        for ($round = 0; $round < 5; $round++) foreach ($shards as $s) $s->tick();

        foreach ([0, 1, 3] as $k) {
            $this->assertNotContains('1006', array_column($this->handlers['shard ' . $k]->calls, 'page'), 'share ' . $k . ' never sends for page 1006');
        }
        $calls = array_values(array_filter($this->handlers['shard 2']->calls, fn ($c) => $c['page'] === '1006'));
        $this->assertCount(31, $calls, 'share 2 sent the 30 replies and the customer\'s first');
        $psids = array_column($calls, 'psid');
        $this->assertSame(array_merge(array_map(fn ($i) => (string) (6012345678900000 + $i), range(1, 30)), ['7777000000000001']), $psids, 'in ticket order');
        $this->assertSame('pending', DB::table(BotcakeSendQueue::TABLE)->where('request_id', $second)->value('status'), 'the customer\'s second reply waits for the first');

        $this->answerAll();
        foreach ($shards as $s) for ($i = 0; $i < 3; $i++) $s->tick(false);
        $this->assertSame('done', DB::table(BotcakeSendQueue::TABLE)->where('request_id', $first)->value('status'));
        foreach ($shards as $s) $s->tick();
        $this->assertSame($shards[2]->owner, DB::table(BotcakeSendQueue::TABLE)->where('request_id', $second)->value('claimed_by'), 'the second, by the same share');
        $this->assertSame('7777000000000001', end($this->handlers['shard 2']->calls)['psid']);
    }

    public function test_S_384_A_3_the_page_to_share_rule_is_the_sequence_pool_rule(): void
    {
        // Real page ids are large (Facebook ids); with 2, 4 and 8 pools, the reply share that claims a page's reply is the
        // sequence share whose query finds that page's sequence ticket.
        $pageIds = ['1001', '1006', '104857600012345', '112233445566778', '987654321098765', '100000000000007', '61550000000000003', '1048576'];
        foreach ([2, 4, 8] as $pools) {
            DB::table(BotcakeSendQueue::TABLE)->delete();
            foreach ($pageIds as $i => $id) $this->ticket($i + 1, $id);
            $shards = [];
            for ($k = 0; $k < $pools; $k++) {
                $shards[$k] = new BotcakeReplyPool($this->handler('rule ' . $k), $this->clock, $k, $pools);
                $shards[$k]->tick();
            }
            foreach ($pageIds as $id) {
                $claimedBy = DB::table(BotcakeSendQueue::TABLE)->where('page_id', (int) $id)->value('claimed_by');
                $reply = array_search($claimedBy, array_map(fn ($s) => $s->owner, $shards), true);
                $this->assertIsInt($reply, $pools . ' pools: page ' . $id . ' was claimed by a share');

                DB::table(BotcakeSendQueue::TABLE)->insert(['priority' => BotcakeSendQueue::SEQUENCE_PRIORITY, 'kind' => BotcakeSendQueue::SEQUENCE, 'request_id' => 'seq-' . $id,
                    'customer' => BotcakeSendQueue::sequenceCustomer($id, '1')] + $this->row('x', 0, 'Page ' . $id, $id, '1'));
                $sequence = array_values(array_filter(range(0, $pools - 1), fn ($k) => BotcakeSendQueue::sequencePending(SequenceSendPool::part($k, $pools))));
                DB::table(BotcakeSendQueue::TABLE)->where('request_id', 'seq-' . $id)->delete();

                $this->assertSame([$reply], $sequence, $pools . ' pools: page ' . $id . ' is reply share ' . $reply . ' and sequence share ' . implode(',', $sequence));
                $this->assertSame($reply, BotcakeReplyPool::shardOf($id, $pools));
            }
            foreach ($shards as $s) $s->stop();
        }
    }

    public function test_S_384_A_4_without_the_setting_or_with_1_share_0_is_the_old_single_pool(): void
    {
        $this->assertSame(1, config('services.botcake.reply_pools'), 'config/services.php default (no BOTCAKE_REPLY_POOLS)');
        config()->offsetUnset('services.botcake.reply_pools');
        $this->assertSame(1, BotcakeReplyPool::pools(), 'absent');
        foreach (['0', '-1', 'abc', '33', ''] as $bad) {
            config(['services.botcake.reply_pools' => $bad]);
            $this->assertSame(1, BotcakeReplyPool::pools(), "'$bad' is outside 1..32: one pool");
        }
        config(['services.botcake.reply_pools' => 1, 'services.botcake.send_concurrency' => 100, 'services.gateway.pool_in_flight' => 100]);

        $pool = new BotcakeReplyPool($this->handler('one'), $this->clock);
        $this->assertSame([0, 1, null], [$pool->shard, $pool->pools, $pool->part()]);
        $this->assertSame([100, 100], [$pool->replyMax(), $pool->gatewayCap()], 'the whole limits');
        $this->assertTrue($pool->start());
        $this->assertSame('botcake-reply-pool:beat', BotcakeReplyPool::beatKey(), 'the old key');
        $beat = Cache::get('botcake-reply-pool:beat');
        $this->assertSame($pool->owner, $beat['owner']);
        $this->assertArrayNotHasKey('pools', $beat, 'the old beat');
        $this->assertArrayNotHasKey('shard', $beat);
        $this->assertTrue(BotcakeReplyPool::alive());

        // Every page, no share in the claim's SQL.
        foreach (self::PAGES as $id) $this->ticket((int) $id, $id);
        DB::enableQueryLog();
        $this->assertSame(8, $pool->tick());
        $claims = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'not exists'));
        DB::disableQueryLog();
        $this->assertCount(1, $claims);
        $this->assertStringNotContainsString('%', reset($claims), 'no page_id % N in the claim');
        $this->assertCount(8, $this->handlers['one']->calls);
    }

    // ---- S-384.B Fallback ----

    public function test_S_384_B_1_with_share_2_stale_the_send_pool_takes_share_2_pages_only(): void
    {
        $send = $this->sendPool();
        $shards = $this->shards(4);
        foreach (self::PAGES as $id) foreach (range(1, 3) as $i) $this->ticket((int) $id * 10 + $i, $id);

        // All shares alive: the send pool takes no reply.
        $send->tick();
        $this->assertSame([], $this->claimedPages($send->owner));

        // Share 2 stops beating (its process hangs or died); a second later the send pool sees it.
        $this->staleBeat(2);
        $this->travel(2)->seconds();
        foreach ([0, 1, 3] as $k) $shards[$k]->beat();
        $send->tick();
        $taken = $this->claimedPages($send->owner);
        $this->assertSame([1002, 1002, 1002, 1006, 1006, 1006], collect($taken)->sort()->values()->all(), 'share 2\'s pages (1002, 1006), all of them');
        foreach (['1002', '1006'] as $p) $this->assertContains($p, array_column($this->handlers['send-pool']->calls, 'page'), 'and sends them');

        // The live shares still claim their own pages, never share 2's.
        foreach ([0, 1, 3] as $k) $shards[$k]->tick();
        $this->assertSame(0, $this->pending());
        foreach ([0, 1, 3] as $k) foreach ($this->claimedPages($shards[$k]->owner) as $p) $this->assertSame($k, $p % 4);

        // Share 2 back: the send pool takes no new reply of its pages.
        $shards[2]->beat();
        $this->travel(2)->seconds();
        foreach (['1002', '1006', '1001'] as $p) $this->ticket(900 + (int) $p, $p);
        $send->tick();
        $this->assertCount(6, $this->claimedPages($send->owner), 'nothing new for the send pool');
        $shards[2]->tick();
        $shards[1]->tick();
        $this->assertSame(0, $this->pending());

        // Every share dead: the send pool takes every reply, as with the one pool dead.
        foreach (range(0, 3) as $k) $this->staleBeat($k);
        $this->travel(2)->seconds();
        foreach (self::PAGES as $id) $this->ticket(5000 + (int) $id, $id);
        $send->tick();
        $this->assertSame(0, $this->pending(), 'all 8 pages');
    }

    public function test_S_384_B_2_a_second_process_of_the_same_share_refuses_to_start_and_another_share_starts(): void
    {
        config(['services.botcake.reply_pools' => 4]);
        $one = new BotcakeReplyPool($this->handler('one'), $this->clock, 1);
        $this->assertTrue($one->start());
        $this->assertFalse((new BotcakeReplyPool($this->handler('again'), $this->clock, 1))->start(), 'share 1 again: refused');
        $this->assertTrue((new BotcakeReplyPool($this->handler('three'), $this->clock, 3))->start(), 'share 3 starts');
        $this->assertSame('botcake-reply-pool:beat:1', BotcakeReplyPool::beatKey(1));
        $this->assertSame(['pools' => 4, 'shard' => 1], array_intersect_key(Cache::get(BotcakeReplyPool::beatKey(1)), ['pools' => 1, 'shard' => 1]));

        // A process with another number of pools (e.g. the old one while the number changes) never runs beside them.
        $this->assertFalse((new BotcakeReplyPool($this->handler('two'), $this->clock, 0, 2))->start(), 'a 2-pool share 0 beside the 4-pool shares: refused');
        $this->assertFalse((new BotcakeReplyPool($this->handler('single'), $this->clock, 0, 1))->start(), 'the single pool beside them: refused');

        // Through the command: share 1 is running.
        Sleep::fake();
        $this->assertSame(1, Artisan::call('botcake:reply-pool', ['--shard' => 1]));
        $this->assertStringContainsString('Another botcake:reply-pool is running for share 1', Artisan::output());

        // Stopped cleanly: a new share 1 starts.
        $one->stop();
        $this->assertTrue((new BotcakeReplyPool($this->handler('again'), $this->clock, 1))->start());
    }

    public function test_S_384_B_3_a_share_outside_0_to_reply_pools_minus_1_refuses_to_start_with_a_clear_message(): void
    {
        Sleep::fake();
        config(['services.botcake.reply_pools' => 4]);
        foreach ([4, 7, -1] as $shard) {
            $this->assertSame(1, Artisan::call('botcake:reply-pool', ['--shard' => $shard]), 'share ' . $shard);
            $this->assertStringContainsString('botcake:reply-pool --shard=' . $shard . ' is outside the number of reply pools, 4 (services.botcake.reply_pools, BOTCAKE_REPLY_POOLS; shares 0 to 3).', Artisan::output());
            $this->assertFalse((new BotcakeReplyPool($this->handler('x'), $this->clock, $shard))->start());
        }
        config(['services.botcake.reply_pools' => 1]);
        $this->assertSame(1, Artisan::call('botcake:reply-pool', ['--shard' => 1]));
        $this->assertStringContainsString('is outside the number of reply pools, 1', Artisan::output(), 'one pool: share 0 only');
        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 10, 4);
        $this->assertNull(Cache::get(BotcakeReplyPool::beatKey(0)), 'nothing started');
    }

    /**
     * Not in the spec's stories (spec 384 result, "not decided"): a share's start and the sweep never take back a ticket a
     * live process holds; the dead share's are taken back by its new process, its pages only.
     */
    public function test_S_384_B_4_a_share_restart_takes_back_only_its_dead_process_tickets_never_a_live_process(): void
    {
        $send = $this->sendPool();
        $shards = $this->shards(4);
        foreach (self::PAGES as $id) $this->ticket((int) $id, $id);
        foreach ($shards as $s) $s->tick();
        $this->assertSame(8, DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->whereNotNull('called_at')->count(), 'every call out');

        // Share 1 dies with its two calls out; its new process starts (a minute later, the dead one's beat gone).
        Cache::forget(BotcakeReplyPool::beatKey(1));
        $new = new BotcakeReplyPool($this->handler('shard 1 new'), $this->clock, 1);
        $this->assertTrue($new->start());
        $sending = DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->pluck('claimed_by', 'page_id')->all();
        $this->assertCount(6, $sending, 'the other 6 are untouched');
        foreach ([0, 2, 3] as $k) foreach ($this->claimedPages($shards[$k]->owner) as $p) $this->assertSame($shards[$k]->owner, $sending[$p]);
        $this->assertSame(['failed', 'failed'], DB::table(BotcakeSendQueue::TABLE)->whereIn('page_id', [1001, 1005])->pluck('status')->all(), 'the dead one\'s called replies: recorded, never sent again');
        $this->assertCount(0, $this->handlers['shard 1 new']->calls);

        // The send pool restarts: it takes nothing a live share holds.
        $send->stop();
        $this->assertTrue(($again = new BotcakeSendPool($this->handler('send-pool 2'), $this->clock))->start());
        $this->assertSame(6, DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->count());

        // The send pool dead for a minute: share 0's sweep takes back nothing the live shares hold.
        $again->stop();
        $this->travel(70)->seconds();
        foreach ($shards as $s) $s->beat();
        $new->beat();
        BotcakeSendQueue::sweep();
        $this->assertSame(6, DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->count());
        $this->answerAll();
        foreach ($shards as $s) $s->tick(false);
        $this->assertSame(6, DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count(), 'each live call finished by its own share');
    }

    // ---- S-384.C Limits ----

    public function test_S_384_C_1_with_4_reply_pools_each_share_holds_a_quarter_of_the_in_flight_limits_and_the_per_page_limits_are_unchanged(): void
    {
        config(['services.botcake.send_concurrency' => 100, 'services.gateway.pool_in_flight' => 40, 'services.gateway.pool_per_page' => 5]);
        $shards = $this->shards(4);
        foreach ($shards as $s) $this->assertSame([25, 10], [$s->replyMax(), $s->gatewayCap()], 'ceil(100 / 4), ceil(40 / 4)');
        config(['services.botcake.send_concurrency' => 101, 'services.gateway.pool_in_flight' => 41]);
        $this->assertSame([26, 11], [$shards[0]->replyMax(), $shards[0]->gatewayCap()], 'rounded up');
        config(['services.botcake.send_concurrency' => 100, 'services.gateway.pool_in_flight' => 40]);

        // Share 1 (pages 1001, 1005), 12 replies each: 5 per page (pool_per_page), 10 in all (its quarter of 40).
        foreach (range(1, 12) as $i) {
            $this->ticket($i, '1001');
            $this->ticket(100 + $i, '1005');
        }
        for ($i = 0; $i < 3; $i++) $shards[1]->tick();
        $this->assertSame(10, $shards[1]->inflight());
        $this->assertSame(['1001' => 5, '1005' => 5], array_count_values(array_column($this->handlers['shard 1']->calls, 'page')));

        // Botcake pages (no gateway): its quarter of send_concurrency. Two Botcake pages of share 0 with their own tokens.
        config(['services.botcake.send_concurrency' => 8, 'services.botcake.lane_seconds' => 100]);
        foreach (['Page 2000' => '2000', 'Page 2004' => '2004'] as $name => $id) {
            $this->page($name, $id);
            app(PageSettings::class)->set($name, 'botcake', 'token', 'tok-' . $id);
            $this->assertSame('botcake', ChatbotProvider::name($name));
            foreach (range(1, 6) as $i) $this->ticket((int) $id * 10 + $i, $id);
        }
        $this->assertSame(2, $shards[0]->replyMax());
        for ($i = 0; $i < 3; $i++) $shards[0]->tick();
        $this->assertSame(2, $shards[0]->inflight(), 'ceil(8 / 4)');
    }

    public function test_S_384_C_2_under_a_backlog_over_every_share_the_sum_in_flight_never_exceeds_today_total(): void
    {
        config(['services.gateway.pool_in_flight' => 20, 'services.gateway.pool_per_page' => 1000]);
        $send = $this->sendPool();
        $shards = $this->shards(4);
        $this->backlog(240);
        $max = 0;
        $answered = 0;
        $sum = fn () => array_sum(array_map(fn ($p) => $p->inflight(), array_merge($shards, [$send])));
        for ($round = 0; $round < 60 && DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count() < 240; $round++) {
            if ($round === 10) {
                $this->staleBeat(2); // share 2 dies with its calls out: the send pool takes its pages' replies in its place
                $this->travel(2)->seconds();
            }
            if ($round >= 10) foreach ([0, 1, 3] as $k) $shards[$k]->beat();
            foreach ($round >= 10 ? [$shards[0], $shards[1], $shards[3], $send] : array_merge($shards, [$send]) as $p) {
                $p->tick();
                $max = max($max, $sum());
            }
            // Half of the calls out are answered each round.
            foreach ($this->handlers as $h) foreach ($h->calls as $i => $c) {
                if ($c['p']->getState() === 'pending' && ($answered++ % 2 === 0)) $c['p']->resolve(new Response(202, [], '{"status":"queued"}'));
            }
        }
        $this->assertSame(20, $max, 'the sum reached today\'s total (pool_in_flight 20) and never went above it');
        $this->assertGreaterThan(0, count($this->claimedPages($send->owner)), 'the send pool took share 2\'s pages');
        foreach ($this->claimedPages($send->owner) as $p) $this->assertSame(2, $p % 4);
        // Share 2's own calls (out when it died) are still held by it; the rest are done, once each.
        $this->assertSame(240 - $shards[2]->inflight(), DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count());
        $this->assertSame(240, DB::table(BotcakeSendQueue::TABLE)->where('attempts', 1)->count(), 'each claimed once');
    }

    // ---- S-384.D Scale ----

    /**
     * D.1: replies per second for 1 and 4 shares on the same backlog, with spec 383's measurement setup (a gateway that
     * answers at once, SQLite in memory). One PHP process runs the 4 shares in turn here, so their wall time is the same
     * work; each share's own time (the sum of its ticks) is what it needs as its own process. SPEC384_PRINT=1 prints them;
     * SPEC384_ROWS sets the backlog (default 1,200).
     */
    public function test_S_384_D_1_replies_per_second_for_1_and_4_shares_on_the_same_backlog(): void
    {
        $rows = max(80, (int) (getenv('SPEC384_ROWS') ?: 1200));
        $out = [];
        $queries = 0;
        $counting = false;
        DB::listen(function () use (&$queries, &$counting) {
            if ($counting) $queries++;
        });
        foreach ([1, 4] as $pools) {
            DB::table(BotcakeSendQueue::TABLE)->delete();
            DB::table('chatbot_replies')->delete();
            Cache::flush();
            $this->handlers = [];
            $shards = $this->shards($pools, true);
            $this->backlog($rows);
            $busy = array_fill(0, $pools, 0.0);
            $queries = 0;
            $t0 = microtime(true);
            for ($round = 0; $round < 10000 && DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count() < $rows; $round++) {
                foreach ($shards as $k => $s) {
                    $counting = true;
                    $t = microtime(true);
                    $s->tick();
                    $busy[$k] += microtime(true) - $t;
                    $counting = false;
                }
            }
            $wall = microtime(true) - $t0;
            $this->assertSame($rows, DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->where('attempts', 1)->count(), $pools . ' shares: every reply done once');
            $this->assertSame($rows, DB::table('chatbot_replies')->where('status', 'sent')->count());
            $out[$pools] = ['wall' => $wall, 'busy' => $busy, 'queries' => $queries];
            foreach ($shards as $s) $s->stop();
        }

        // A process's time is the sum of its ticks (the loop's own "done yet?" count is the test's, not the pool's).
        $one = $out[1]['busy'][0];
        $slowest = max($out[4]['busy']);
        if (getenv('SPEC384_PRINT')) {
            fwrite(STDERR, sprintf("D1 %d replies. 1 share: %.2f s in ticks, %.0f replies/s, %.1f queries/reply. 4 shares: %.2f s in ticks in all (%.0f replies/s in one PHP process); "
                . "each share's own time %s s; as 4 processes: %.0f replies/s (backlog / slowest share), %.1f queries/reply\n",
                $rows, $one, $rows / $one, $out[1]['queries'] / $rows, array_sum($out[4]['busy']), $rows / array_sum($out[4]['busy']),
                implode(' / ', array_map(fn ($b) => sprintf('%.2f', $b), $out[4]['busy'])), $rows / $slowest, $out[4]['queries'] / $rows));
        }
        // Each share does about a quarter of the work: its own time is well under the single pool's.
        $this->assertLessThan(0.6 * $one, $slowest, sprintf('the slowest share took %.2f s, one pool %.2f s', $slowest, $one));
    }
}

<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\BotcakeReplyPool;
use App\Services\Chatbot\BotcakeSendPool;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\ReplyPoolScale;
use App\Services\Chatbot\ReplyPoolScaler;
use App\Services\Chatbot\SweepLimit;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Spec 387: the reply pools scale by themselves (botcake:reply-pool-scale writes the number in the cache with a generation;
 * the shards hand over without two processes ever holding one page). Flag off (BOTCAKE_REPLY_POOLS_AUTO): spec 384 as it
 * was, query for query and key for key. The harness is spec 384's (ReplyPoolHarness). Pages 1001..1008: with 8 pools page
 * 100k is share k % 8; with 12 pools share k % 12.
 */
class ReplyPoolAutoScaleTest extends ChatblastTestCase
{
    use ReplyPoolHarness;

    private const PAGES = ['Page 1001' => '1001', 'Page 1002' => '1002', 'Page 1003' => '1003', 'Page 1004' => '1004',
        'Page 1005' => '1005', 'Page 1006' => '1006', 'Page 1007' => '1007', 'Page 1008' => '1008'];
    private const FIXTURES = __DIR__ . '/fixtures';

    protected function setUp(): void
    {
        parent::setUp();
        $this->harness(self::PAGES);
    }

    // ---- S-387.A Flag off ----

    /**
     * A.1: with the flag off, the reply shares, the send pool's fallback, a share's restart (recover), the sweep and the
     * command run the same SQL and touch the same cache keys as on af861555 (fixtures recorded there, SPEC387_RECORD=1).
     */
    public function test_S_387_A_1_flag_off_the_sql_and_the_cache_keys_are_as_before_with_4_pools_and_with_1(): void
    {
        $this->assertFalse((bool) config('services.botcake.reply_pools_auto'), 'off by default');
        foreach ([4, 1] as $pools) {
            DB::table(BotcakeSendQueue::TABLE)->delete();
            DB::table('chatbot_replies')->delete();
            Cache::flush();
            $this->handlers = [];
            config(['services.botcake.reply_pools' => $pools]);
            $this->sameAsBase($pools, self::FIXTURES . '/387-flag-off-' . $pools . '-pools.json');
        }
    }

    private function sameAsBase(int $pools, string $fixture): void
    {
        $sql = [];
        $keys = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        // Reads, writes and forgets (the events of the outcome; the Retrieving/Writing ones repeat them).
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class, KeyForgotten::class], function (CacheEvent $e) use (&$keys) {
            $keys[] = class_basename($e) . ' ' . $e->key;
        });
        Sleep::fake();

        $send = $this->sendPool();
        $shards = [];
        for ($k = 0; $k < $pools; $k++) {
            $shards[$k] = new BotcakeReplyPool($this->handler('shard ' . $k), $this->clock, $k);
            $this->assertTrue($shards[$k]->start());
        }
        foreach (self::PAGES as $id) foreach (range(1, 2) as $i) $this->ticket((int) $id * 10 + $i, $id);
        foreach ($shards as $s) $s->tick();
        $send->tick();
        $this->answerAll();
        foreach ($shards as $s) $s->tick(false);
        foreach ($shards as $s) $s->beat();
        $send->beat();

        // The last share stops beating: the send pool takes its pages' replies (all of them with one pool).
        $this->staleBeat($pools - 1);
        $this->travel(2)->seconds();
        foreach (array_slice($shards, 0, $pools - 1) as $s) $s->beat();
        foreach (self::PAGES as $id) $this->ticket((int) $id * 10 + 5, $id);
        $send->tick();
        foreach (array_slice($shards, 0, $pools - 1) as $s) $s->tick();

        // The last share restarts (recover); then the sweep, and the command with a share outside the pools.
        Cache::forget(BotcakeReplyPool::beatKey($pools - 1));
        $again = new BotcakeReplyPool($this->handler('again'), $this->clock, $pools - 1);
        $this->assertTrue($again->start());
        $again->tick();
        BotcakeSendQueue::sweep();
        $this->assertSame(1, Artisan::call('botcake:reply-pool', ['--shard' => $pools]));
        foreach ($shards as $s) $s->stop();
        $again->stop();
        $send->stop();

        $got = ['sql' => $sql, 'cache' => $keys];
        $this->assertGreaterThan(30, count($sql));
        if (getenv('SPEC387_RECORD') === '1') {
            if (!is_dir(dirname($fixture))) mkdir(dirname($fixture), 0777, true);
            file_put_contents($fixture, json_encode($got, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

            return;
        }
        $this->assertSame(json_decode((string) file_get_contents($fixture), true), $got, $pools . ' pools: the same SQL and cache keys as on af861555');
    }

    // ---- Helpers of the auto scale ----

    /** The auto scale on: floor $floor, ceiling $ceiling. */
    private function auto(int $floor = 8, int $ceiling = 16): void
    {
        config(['services.botcake.reply_pools_auto' => true, 'services.botcake.reply_pools' => $floor, 'services.botcake.reply_pools_max' => $ceiling]);
        ReplyPoolScale::forgetMemo();
    }

    /** Both clocks (the pools' Botcake clock and Carbon) $seconds on. */
    private function step(float $seconds): void
    {
        $this->clock->time += $seconds;
        $this->travel((int) round($seconds * 1000))->milliseconds();
    }

    /** @return array<int, BotcakeReplyPool> shares 0..$count-1, started, each with its own handler ("shard k") */
    private function autoShards(int $count): array
    {
        $out = [];
        for ($k = 0; $k < $count; $k++) {
            $out[$k] = new BotcakeReplyPool($this->handler('shard ' . $k), $this->clock, $k);
            $this->assertTrue($out[$k]->auto);
            $this->assertTrue($out[$k]->start(), 'share ' . $k . ' starts');
        }

        return $out;
    }

    /** @var array<int, float> spl_object_id => the pool clock at its last beat */
    private array $beatAt = [];

    /**
     * Tick every share, $rounds times, $seconds apart; $after runs after every single tick (an invariant). Each share beats
     * every 2 s, as TicketPool::run does.
     */
    private function rounds(array $shards, int $rounds, float $seconds = 0.5, ?\Closure $after = null, ?\Closure $each = null): void
    {
        for ($r = 0; $r < $rounds; $r++) {
            $this->step($seconds);
            if ($each) $each($r);
            foreach ($shards as $s) {
                $s->tick();
                if ($after) $after();
                if ($this->clock->time - ($this->beatAt[spl_object_id($s)] ?? -INF) >= 2) {
                    $s->beat();
                    $this->beatAt[spl_object_id($s)] = $this->clock->time;
                }
            }
        }
    }

    /** Pages whose "sending" replies are held by more than one process now: [page => [owner, ...]]. */
    private function sharedPages(): array
    {
        $out = [];
        foreach (DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->get(['page_id', 'claimed_by'])->groupBy('page_id') as $page => $rows) {
            $owners = $rows->pluck('claimed_by')->unique()->values()->all();
            if (count($owners) > 1) $out[$page] = $owners;
        }

        return $out;
    }

    // ---- S-387.A Flag on ----

    public function test_S_387_A_2_flag_on_no_stored_number_is_the_floor_and_the_shares_above_it_stand_by_and_claim_nothing(): void
    {
        $this->auto(8, 16);
        $this->assertNull(Cache::get(ReplyPoolScale::KEY), 'nothing stored');
        $this->assertSame(['pools' => 8, 'gen' => 0, 'at' => null, 'reason' => null], ReplyPoolScale::read(), 'the floor, generation 0');
        $this->assertSame(8, BotcakeReplyPool::pools());
        $this->assertSame([8, 16], [ReplyPoolScale::floor(), ReplyPoolScale::ceiling()]);

        $send = $this->sendPool();
        $shards = $this->autoShards(16);
        foreach (self::PAGES as $id) foreach (range(1, 3) as $i) $this->ticket((int) $id * 10 + $i, $id);

        // Right after the start nobody claims (a new share takes the generation SETTLE_SECONDS after its start), nor
        // before botcake:send-pool has said it takes no reply since (it may hold a dead share's pages).
        foreach ($shards as $s) $s->tick();
        $this->assertSame(24, $this->pending());
        $this->rounds($shards, 8);
        $this->assertSame(24, $this->pending(), 'the send pool has not been quiet yet');
        foreach ($shards as $s) $this->assertNull($s->generation());
        $send->tick(); // it sees the shares handing over: no reply, and its beat says so (quiet_at)
        $this->assertSame([], $this->claimedPages($send->owner));
        $this->assertSame(now()->getTimestamp(), Cache::get(BotcakeSendPool::BEAT)['quiet_at']);
        $this->rounds($shards, 2);

        $this->assertSame(0, $this->pending(), 'every reply claimed');
        foreach ($shards as $k => $s) {
            $this->assertSame(0, $s->generation());
            $beat = Cache::get(BotcakeReplyPool::beatKey($k));
            $this->assertSame([1, 0, 8, 8, 16], [$beat['auto'], $beat['gen'], $beat['pools'], $beat['floor'], $beat['ceiling']]);
            if ($k >= 8) {
                $this->assertTrue($s->standby(), 'share ' . $k . ' stands by');
                $this->assertSame(1, $beat['standby'] ?? null);
                $this->assertSame([], $this->claimedPages($s->owner), 'share ' . $k . ' claims nothing');
                $this->assertCount(0, $this->handlers['shard ' . $k]->calls);
            } else {
                $this->assertFalse($s->standby());
                $this->assertArrayNotHasKey('standby', $beat);
                $pages = $this->claimedPages($s->owner);
                $this->assertCount(3, $pages, 'share ' . $k . ': its page\'s 3 replies');
                foreach ($pages as $p) $this->assertSame($k, $p % 8);
                $this->assertSame(13, $s->replyMax(), 'ceil(100 / 8)');
            }
        }
        // The standby shares are not dead to the send pool: it takes no reply.
        $this->assertSame([], BotcakeReplyPool::deadShards(BotcakeReplyPool::pools()));
        $this->ticket(9001, '1001');
        $send->tick();
        $this->assertSame([], $this->claimedPages($send->owner));
    }

    // ---- S-387.C The hand-over ----

    /**
     * C.1: 8 → 12 with replies out on every page. Gateway pages 1001..1008 and 1017..1024 (their calls go out at once; those
     * of 1017..1024 are not answered for 8 s, longer than DRAIN_SECONDS, so their pages stay held; each of them moves to
     * another share at 12, and new replies arrive for some of them during the change), Botcake pages 2001..2004 (two calls a
     * second per page: most replies wait in the lane, not called, and are handed back). After every single tick no page has
     * "sending" replies of two processes; every page's calls go out in ticket order; every reply is sent once and done.
     */
    public function test_S_387_C_1_from_8_to_12_with_replies_in_flight_no_page_is_held_by_two_processes_order_kept_none_lost_none_twice(): void
    {
        $this->auto(8, 16);
        foreach (range(1017, 1024) as $id) $this->gatewayPage('Page ' . $id, (string) $id);
        foreach (range(1017, 1024) as $id) $this->pages['Page ' . $id] = (string) $id;
        foreach (range(1017, 1024) as $id) $this->assertNotSame($id % 8, $id % 12, 'page ' . $id . ' moves');
        foreach (range(2001, 2004) as $id) $this->botcakePage('Page ' . $id, (string) $id);
        $shards = $this->autoShards(16);
        $this->rounds($shards, 8); // all take generation 0
        foreach ($shards as $s) $this->assertSame(0, $s->generation());

        $n = 0;
        $tickets = []; // page id => [psid in ticket order]
        $add = function (string $pageId, ?string $psid = null) use (&$n, &$tickets) {
            $psid ??= (string) (6012345678900000 + (++$n));
            $this->ticket(++$n, $pageId, $psid);
            $tickets[$pageId][] = $psid;
        };
        foreach (array_merge(range(1001, 1008), range(1017, 1024)) as $id) {
            foreach (range(1, 3) as $_) $add((string) $id);
            $add((string) $id, '77' . $id . '0001'); // one customer with two replies: the second waits for the first
            $add((string) $id, '77' . $id . '0001');
        }
        foreach (range(2001, 2004) as $id) foreach (range(1, 8) as $_) $add((string) $id);

        $shared = [];
        $held = [];
        $check = function () use (&$shared, &$held) {
            foreach ($this->sharedPages() as $page => $owners) $shared[$page] = $owners;
            for ($k = 0; $k < 16; $k++) foreach ((array) (Cache::get(BotcakeReplyPool::beatKey($k))['held'] ?? []) as $p) $held[$p] = true;
        };
        $slow = fn (array $c) => (int) $c['page'] >= 1017 && (int) $c['page'] <= 1024;
        $answer = function (bool $all) use ($slow) {
            foreach ($this->handlers as $h) foreach ($h->calls as $c) {
                if ($c['p'] !== null && $c['p']->getState() === 'pending' && ($all || !$slow($c))) $c['p']->resolve(new Response(202, ['Content-Type' => 'application/json'], '{"status":"queued"}'));
            }
        };

        // Two rounds at 8: the gateway calls go out, the Botcake pages send two each.
        $this->rounds($shards, 2, 0.5, $check, fn () => $answer(false));
        $this->assertGreaterThan(0, DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->whereNull('called_at')->count(), 'Botcake replies wait in their lanes, not called');
        $slowOut = DB::table(BotcakeSendQueue::TABLE)->where('status', 'sending')->whereNotNull('called_at')->whereBetween('page_id', [1017, 1024])->count();
        $this->assertGreaterThan(0, $slowOut, 'calls out on 1017..1024');

        // The change. More replies arrive during it.
        $changedAt = now()->getPreciseTimestamp(3) / 1000;
        ReplyPoolScale::write(12, 'test');
        $adopted = null;
        for ($r = 0; $r < 60; $r++) {
            $this->rounds($shards, 1, 0.5, $check, fn () => $answer($r >= 16)); // the slow calls answered after 8 s
            if ($r === 4 || $r === 12) foreach ([1001, 1005, 1017, 1020, 1023, 2002] as $id) $add((string) $id);
            if ($adopted === null && count(array_filter($shards, fn ($s) => $s->generation() === 1)) === 16) $adopted = now()->getPreciseTimestamp(3) / 1000;
            if ($adopted !== null && $r >= 20 && DB::table(BotcakeSendQueue::TABLE)->whereIn('status', ['pending', 'sending'])->count() === 0) break;
        }
        $this->assertNotNull($adopted, 'every share took generation 1');
        $this->assertLessThanOrEqual(10.0, $adopted - $changedAt, 'the pause of the hand-over');
        if (getenv('SPEC387_PRINT')) fwrite(STDERR, sprintf("C1 every share on generation 1 %.1f s after the change\n", $adopted - $changedAt));
        $this->assertSame([], $shared, 'no page held by two processes at once');
        ksort($held);
        $this->assertSame(array_map(fn ($i) => 'Page ' . $i, range(1017, 1024)), array_keys($held), 'the pages with calls out past DRAIN_SECONDS were held by their old share');

        // None lost, none twice, every page in ticket order.
        $total = array_sum(array_map('count', $tickets));
        $this->assertSame($total, DB::table(BotcakeSendQueue::TABLE)->where('status', 'done')->count(), 'every reply done');
        $this->assertSame($total, DB::table('chatbot_replies')->where('status', 'sent')->count());
        $this->assertCount($total, $this->callLog, 'one call per reply');
        // A page's replies go out in ticket order; only a customer's next reply waits for its previous one (as always: the
        // claim takes a customer's oldest open ticket only), so other customers' later replies may pass it.
        foreach ($tickets as $pageId => $psids) {
            $calls = array_column(array_values(array_filter($this->callLog, fn ($c) => $c['page'] === (string) $pageId)), 'psid');
            $this->assertEqualsCanonicalizing($psids, $calls, 'page ' . $pageId . ': every reply called once');
            $firsts = fn (array $l) => array_values(array_unique($l));
            $this->assertSame($firsts($psids), $firsts($calls), 'page ' . $pageId . ': its customers\' replies in ticket order');
        }
        // After the change each page is sent by its share of 12; the standby ones (12..15) never sent.
        foreach (range(12, 15) as $k) $this->assertCount(0, $this->handlers['shard ' . $k]->calls);
        foreach ($shards as $k => $s) {
            $this->assertSame([12, $k >= 12], [$s->pools, $s->standby()]);
            if ($k < 12) $this->assertSame([9, 84], [$s->replyMax(), $s->gatewayCap()], 'ceil(100 / 12), ceil(1000 / 12)');
        }
        $after = array_slice($this->callLog, -10);
        foreach ($after as $c) $this->assertSame('shard ' . ((int) $c['page'] % 12), $c['label'], 'page ' . $c['page'] . ' after the change');
        $this->assertGreaterThan(0, DB::table(BotcakeSendQueue::TABLE)->where('attempts', 2)->count(), 'some Botcake replies were handed back (claimed again by their new share)');
    }

    /**
     * C.2: the auto scale's shares refuse to start beside a process of the fixed layout (or another floor/ceiling); the
     * command then waits and tries again inside the process every 5 s, and leaves only at --max-time (exit 0), never
     * within supervisor's start time and never as a failure. Once the old one is gone, it starts.
     */
    public function test_S_387_C_2_a_refused_share_waits_and_retries_inside_the_process_and_never_exits_quickly(): void
    {
        // A share of the fixed layout (auto off, 8 pools) runs.
        config(['services.botcake.reply_pools' => 8]);
        $old = new BotcakeReplyPool($this->handler('old'), $this->clock, 3);
        $this->assertFalse($old->auto);
        $this->assertTrue($old->start());

        $this->auto(8, 16);
        $this->assertFalse((new BotcakeReplyPool($this->handler('x'), $this->clock, 0))->start(), 'beside the fixed layout: refused');

        // Through the command: waits, retries, leaves at --max-time with 0. The old share keeps beating meanwhile.
        $slept = 0;
        Sleep::fake(syncWithCarbon: true);
        Sleep::whenFakingSleep(function () use ($old, &$slept) {
            $slept++;
            $old->beat();
        });
        $started = microtime(true);
        $this->assertSame(0, Artisan::call('botcake:reply-pool', ['--shard' => 0, '--max-time' => 30]));
        $out = Artisan::output();
        $this->assertStringContainsString('trying again every 5 s', $out);
        $this->assertStringContainsString('did not start (still refused); supervisor starts it again', $out);
        $this->assertSame(6, $slept, '30 s of 5 s waits');
        $this->assertNull(Cache::get(BotcakeReplyPool::beatKey(0)), 'it never ran');
        $this->assertLessThan(5, microtime(true) - $started, 'no real wait in the test');

        // Another floor or ceiling: refused too; the fixed layout refuses beside the auto scale.
        $old->stop();
        $a = new BotcakeReplyPool($this->handler('a'), $this->clock, 1);
        $this->assertTrue($a->start(), 'the old one gone: starts');
        config(['services.botcake.reply_pools_max' => 12]);
        $this->assertFalse((new BotcakeReplyPool($this->handler('b'), $this->clock, 2))->start(), 'another ceiling: refused');
        config(['services.botcake.reply_pools_auto' => false, 'services.botcake.reply_pools' => 8]);
        $this->assertFalse((new BotcakeReplyPool($this->handler('c'), $this->clock, 2))->start(), 'the fixed layout beside the auto scale: refused');

        // A share outside the ceiling is a setting error: as spec 384, 10 s then exit 1.
        $this->auto(8, 16);
        Sleep::fake();
        $this->assertSame(1, Artisan::call('botcake:reply-pool', ['--shard' => 16]));
        $this->assertStringContainsString('is outside the ceiling of the reply pools, 16', Artisan::output());
        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 10, 1);
    }

    /** C.3: the send pool takes the replies of a dead share below N only: never a standby share's, never during a hand-over. */
    public function test_S_387_C_3_the_send_pool_takes_a_dead_share_below_n_never_a_standby_one_nor_during_a_hand_over(): void
    {
        $this->auto(8, 16);
        $send = $this->sendPool();
        $shards = $this->autoShards(16);
        $this->rounds(array_merge($shards, [$send]), 8);
        foreach ($shards as $sh) $this->assertSame(0, $sh->generation());
        $beatAll = fn (array $except = []) => array_map(fn ($s) => in_array($s->shard, $except, true) ? null : $s->beat(), $shards);

        // A standby share (12) and a live one die: only the one below N (3: page 1003) is the send pool's.
        foreach ([12, 3] as $k) $this->staleBeat($k);
        $this->step(2);
        $beatAll([12, 3]);
        $this->assertSame([3], BotcakeReplyPool::deadShards(BotcakeReplyPool::pools()));
        foreach (self::PAGES as $id) $this->ticket((int) $id * 10 + 1, $id);
        $send->tick();
        $this->assertSame([1003], $this->claimedPages($send->owner));
        // It holds that page's reply: its beat says so, and no share claims the page meanwhile.
        $send->beat();
        $this->assertSame(['Page 1003'], Cache::get(BotcakeSendPool::BEAT)['held']);
        $this->answerAll();
        for ($i = 0; $i < 3; $i++) $send->tick(false);
        $send->beat();
        $this->assertArrayNotHasKey('held', Cache::get(BotcakeSendPool::BEAT));

        // N = 12 (3 and 12 are back first). During the hand-over the send pool takes nothing.
        foreach ([3, 12] as $k) $shards[$k]->beat();
        ReplyPoolScale::write(12, 'test');
        foreach ($shards as $s) $s->tick(); // they see it: no claim, "ready"
        $this->step(1);
        $this->assertTrue(ReplyPoolScale::handingOver());
        $this->staleBeat(9);
        foreach (self::PAGES as $id) $this->ticket((int) $id * 10 + 2, $id);
        $send->tick();
        $this->assertSame([1003], $this->claimedPages($send->owner), 'nothing new during the hand-over');

        // After it: share 9 (page 1005 at 12) dead → the send pool takes 1005 only; standby 12..15 never.
        $this->rounds(array_filter($shards, fn ($s) => $s->shard !== 9), 8);
        $this->assertFalse(ReplyPoolScale::handingOver());
        $this->staleBeat(9);
        $this->step(1);
        $this->assertSame([9], BotcakeReplyPool::deadShards(BotcakeReplyPool::pools()));
        $send->tick();
        $this->assertSame([1003, 1005], collect($this->claimedPages($send->owner))->unique()->sort()->values()->all(), 'page 1005\'s two replies, nothing else');
        foreach (array_filter($shards, fn ($s) => $s->shard >= 12) as $s) $this->assertSame([], $this->claimedPages($s->owner));
    }

    // ---- The controller's helpers ----

    /** Live beats of shares 0..$count-1 as the auto scale's shares write them (generation $gen; work = [ms, answers] each). */
    private function fakeBeats(int $count, int $gen, array $work = [0, 0], int $pools = 0): void
    {
        $pools = $pools ?: ReplyPoolScale::read()['pools'];
        for ($k = 0; $k < $count; $k++) {
            Cache::put(BotcakeReplyPool::beatKey($k), ['owner' => 'owner-' . $k, 'at' => now()->getTimestamp(), 'auto' => 1, 'gen' => $gen, 'pools' => $pools,
                'shard' => $k, 'floor' => ReplyPoolScale::floor(), 'ceiling' => ReplyPoolScale::ceiling(), 'work' => $work] + ($k >= $pools ? ['standby' => 1] : []), 60);
        }
        ReplyPoolScale::forgetMemo();
    }

    /** The window's replies: $count done replies, each claimed $wait s after it was created (the table emptied first). */
    private function replies(int $count, int $wait, int $waiting = 0): void
    {
        DB::table(BotcakeSendQueue::TABLE)->delete();
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $created = now()->subSeconds(30 + $wait + $i % 60);
            $rows[] = ['status' => 'done', 'created_at' => $created, 'claimed_at' => $created->copy()->addSeconds($wait), 'done_at' => $created->copy()->addSeconds($wait + 1)]
                + $this->row('r-' . $i, $i, 'Page 1001', '1001', (string) (6000 + $i));
        }
        for ($i = 0; $i < $waiting; $i++) $rows[] = ['status' => 'pending', 'created_at' => now()->subSeconds(10), 'claimed_at' => null, 'done_at' => null] + $this->row('w-' . $i, $i, 'Page 1002', '1002', (string) (7000 + $i));
        foreach (array_chunk($rows, 200) as $chunk) DB::table(BotcakeSendQueue::TABLE)->insert($chunk);
    }

    private function scale(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('botcake:reply-pool-scale', $options));

        return Artisan::output();
    }

    // ---- S-387.B The controller ----

    public function test_S_387_B_1_replies_waiting_twice_in_a_row_8_to_12_generation_plus_1_one_log_line(): void
    {
        $this->auto(8, 16);
        Log::spy();
        $this->fakeBeats(16, 0, [0, 0]);
        $this->replies(100, 3);
        $out = $this->scale();
        $this->assertStringContainsString('p90 3.0 s, waiting 0', $out);
        $this->assertStringContainsString('decision: no change (replies wait (1 of 2 runs in a row))', $out);
        $this->assertSame(0, ReplyPoolScale::read()['gen']);

        $this->travel(60)->seconds();
        $this->fakeBeats(16, 0, [850, 10]); // 8,500 ms over 100 answers since the last run: 85 ms per reply
        $this->replies(100, 3);
        $out = $this->scale();
        $this->assertStringContainsString('decision: 8 -> 12 (replies wait)', $out);
        $c = ReplyPoolScale::read();
        $this->assertSame([12, 1], [$c['pools'], $c['gen']]);
        $this->assertSame('replies wait (p90 3.0 s, waiting 0, db 85 ms/reply)', $c['reason']);
        $this->assertSame(12, BotcakeReplyPool::pools());
        Log::shouldHaveReceived('info')->with('reply pools: 8 -> 12 (p90 3.0 s, waiting 0, db 85 ms/reply)')->once();
        Log::shouldNotHaveReceived('warning');

        // The same through the waiting count alone (over 50 unclaimed for over 5 s), from the floor again.
        Cache::forget(ReplyPoolScale::KEY);
        Cache::forget(ReplyPoolScale::STATE);
        foreach ([0, 60] as $s) {
            $this->travel($s)->seconds();
            $this->fakeBeats(16, 0);
            $this->replies(0, 0, 51);
            $out = $this->scale();
        }
        $this->assertStringContainsString('waiting 51', $out);
        $this->assertSame(12, ReplyPoolScale::read()['pools']);
    }

    public function test_S_387_B_2_at_the_ceiling_no_change_and_within_10_minutes_of_the_last_change_no_change(): void
    {
        $this->auto(8, 16);
        ReplyPoolScale::write(16, 'test');
        $this->travel(11)->minutes();
        foreach ([0, 1, 2] as $_) {
            $this->travel(60)->seconds();
            $this->fakeBeats(16, 1);
            $this->replies(100, 3);
            $out = $this->scale();
        }
        $this->assertStringContainsString('decision: no change (replies wait, but 16 is the ceiling)', $out);
        $this->assertSame([16, 1], [ReplyPoolScale::read()['pools'], ReplyPoolScale::read()['gen']]);

        // A change now (12); replies wait every minute after it: no change for 10 minutes, then 12 → 16.
        ReplyPoolScale::write(12, 'test');
        for ($m = 1; $m <= 10; $m++) {
            $this->travel(60)->seconds();
            $this->fakeBeats(16, 2);
            $this->replies(100, 3);
            $out = $this->scale();
            if ($m < 10) {
                $this->assertStringContainsString('decision: no change (changed ' . $m . ' min ago; at most one change per 10 min)', $out, 'minute ' . $m);
                $this->assertSame(2, ReplyPoolScale::read()['gen']);
            }
        }
        $this->assertStringContainsString('decision: 12 -> 16 (replies wait)', $out);
        $this->assertSame([16, 3], [ReplyPoolScale::read()['pools'], ReplyPoolScale::read()['gen']]);
    }

    public function test_S_387_B_3_quiet_30_minutes_12_to_8_quiet_29_no_change_never_below_the_floor(): void
    {
        $this->auto(8, 16);
        Log::spy();
        ReplyPoolScale::write(12, 'test');
        $this->travel(15)->minutes();
        DB::table(BotcakeSendQueue::TABLE)->delete();
        for ($m = 0; $m <= 29; $m++) {
            $this->fakeBeats(16, 1);
            $this->replies(50, 0); // claimed in the second they were created
            $out = $this->scale();
            $this->assertSame(12, ReplyPoolScale::read()['pools'], 'quiet for ' . $m . ' min');
            $this->travel(60)->seconds();
        }
        $this->assertStringContainsString('quiet for 29 of 30 min', $out);
        $this->fakeBeats(16, 1);
        $this->replies(50, 0);
        $this->assertStringContainsString('decision: 12 -> 8 (quiet 30 min)', $this->scale());
        $this->assertSame([8, 2], [ReplyPoolScale::read()['pools'], ReplyPoolScale::read()['gen']]);
        Log::shouldHaveReceived('info')->with('reply pools: 12 -> 8 (p90 0.0 s, waiting 0, call 1000 ms/reply)')->once();

        // Quiet for another hour: never below the floor.
        for ($m = 0; $m < 65; $m++) {
            $this->travel(60)->seconds();
            $this->fakeBeats(16, 2);
            $this->replies(0, 0);
            $this->scale();
        }
        $this->assertSame([8, 2], [ReplyPoolScale::read()['pools'], ReplyPoolScale::read()['gen']]);

        // A run that is neither quiet nor hot ends the quiet window (p90 1 s).
        $this->assertNull(ReplyPoolScaler::decide(['ok' => true, 'p90' => 1.0, 'waiting' => 0, 'db' => null, 'call' => null], ['pools' => 12, 'gen' => 3, 'at' => 0, 'reason' => null],
            ['last_run' => 1000, 'quiet_since' => 0], 1060, [])['state']['quiet_since']);
    }

    public function test_S_387_B_4_an_increase_that_did_not_help_while_db_time_rose_steps_back_holds_increases_60_minutes_and_warns(): void
    {
        $this->auto(8, 16);
        Log::spy();
        $work = 0;
        $n = 0;
        $minute = function (int $gen, float $msPerReply, int $wait = 3) use (&$work, &$n) {
            $this->travel(60)->seconds();
            $work += (int) round($msPerReply * 10);
            $n += 10;
            $this->fakeBeats(16, $gen, [$work, $n]);
            $this->replies(100, $wait);

            return $this->scale();
        };
        $minute(0, 85);
        $this->assertStringContainsString('decision: 8 -> 12', $minute(0, 85));
        $changedAt = now()->getTimestamp();
        // The database time per reply rises to 120 ms; replies wait as before. Ten minutes on: one step back.
        for ($m = 1; $m < 10; $m++) $this->assertStringContainsString('decision: no change (changed ' . $m . ' min ago', $minute(1, 120));
        $out = $minute(1, 120);
        $this->assertSame(600, now()->getTimestamp() - $changedAt);
        $this->assertStringContainsString('decision: 12 -> 8 (the increase did not help)', $out);
        $this->assertSame([8, 2], [ReplyPoolScale::read()['pools'], ReplyPoolScale::read()['gen']]);
        Log::shouldHaveReceived('warning')->with('reply pools: 12 -> 8, the increase did not help (p90 3.0 s, waiting 0, db 120 ms/reply; at the increase p90 3.0 s, waiting 0, db 85 ms/reply); no increase until '
            . now()->addHour()->format('H:i'))->once();
        Log::shouldNotHaveReceived('info', ['reply pools: 12 -> 8 (p90 3.0 s, waiting 0, db 120 ms/reply)']);
        $steppedBack = now()->getTimestamp();

        // Replies still wait: no increase for 60 minutes; then it may increase again.
        $out = '';
        while (now()->getTimestamp() - $steppedBack < 3600 - 60) {
            $out = $minute(2, 120);
            $this->assertSame(8, ReplyPoolScale::read()['pools']);
        }
        $this->assertStringContainsString('replies wait, but increases are held until', $out);
        $this->assertStringContainsString('decision: 8 -> 12 (replies wait)', $minute(2, 120));

        // An increase after which the wait got better is kept, whatever the time per reply did.
        $better = ReplyPoolScaler::decide(['ok' => true, 'p90' => 1.0, 'waiting' => 0, 'db' => 200.0, 'call' => null], ['pools' => 12, 'gen' => 1, 'at' => 0, 'reason' => null],
            ['last_run' => 540, 'check' => ['at' => 0, 'from' => 8, 'to' => 12, 'p90' => 3.0, 'waiting' => 0, 'db' => 85.0, 'call' => null]], 600, []);
        $this->assertNull($better['pools']);
        $this->assertNull($better['state']['check']);
    }

    // ---- S-387.D The command ----

    public function test_S_387_D_1_dry_run_writes_nothing_and_status_prints_the_fields(): void
    {
        $this->auto(8, 16);
        $this->assertSame('reply pools: auto scale on, now 8 (floor 8, ceiling 16), generation 0, never changed; shards live 0, standby 0', trim($this->scale(['--status' => true])));
        $this->fakeBeats(16, 0);
        $this->replies(100, 3);
        $this->scale(); // one run that counts: replies wait 1 of 2
        $state = Cache::get(ReplyPoolScale::STATE);

        $written = [];
        Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$written) {
            $written[] = $e->key;
        });
        $this->travel(60)->seconds();
        $this->fakeBeats(16, 0);
        $written = [];
        $out = $this->scale(['--dry-run' => true]);
        $this->assertStringContainsString('signals (last 300 s, 100 replies): p90 3.0 s, waiting 0, ', $out);
        $this->assertStringContainsString('now 8 (floor 8, ceiling 16, generation 0)', $out);
        $this->assertStringContainsString('decision: 8 -> 12 (replies wait) [dry run: nothing written]', $out);
        $this->assertSame([], $written, 'no cache write');
        $this->assertNull(Cache::get(ReplyPoolScale::KEY));
        $this->assertSame($state, Cache::get(ReplyPoolScale::STATE));

        $this->scale();
        $this->assertSame(1, ReplyPoolScale::read()['gen'], 'the real run after it changes');
        $this->fakeBeats(16, 1, [0, 0], 12);
        $this->assertSame('reply pools: auto scale on, now 12 (floor 8, ceiling 16), generation 1, last change 2026-12-15 10:15:00 (replies wait (p90 3.0 s, waiting 0, call 1000 ms/reply)); shards live 12, standby 4',
            trim($this->scale(['--status' => true])));
        $this->fakeBeats(16, 0, [0, 0], 12);
        $this->assertStringEndsWith('shards live 12, standby 4, 16 still handing over', trim($this->scale(['--status' => true])));

        config(['services.botcake.reply_pools_auto' => false]);
        $this->assertSame('reply pools: auto scale off, 8 (BOTCAKE_REPLY_POOLS); shards live 12, standby 4', trim($this->scale(['--status' => true])));
        $this->assertStringContainsString('the auto scale is off', $this->scale());
    }

    public function test_S_387_D_2_the_controller_queries_are_bounded_by_an_index_a_limit_and_the_time_hint(): void
    {
        $this->auto(8, 16);
        $this->replies(10, 3, 3);
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            if (str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from "' . BotcakeSendQueue::TABLE . '"')) $sql[] = $q->sql;
        });
        (new ReplyPoolScaler())->measure();
        $this->assertCount(3, $sql, 'three reads');
        [$recent, $floor, $waiting] = $sql;
        $this->assertStringContainsString('"created_at" >= ? and "created_at" <= ?', $recent);
        $this->assertStringContainsString('order by "created_at" desc, "id" desc limit 20000', $recent);
        $this->assertStringContainsString('"created_at" >= ?', $floor);
        $this->assertStringContainsString('order by "created_at" asc, "id" asc limit 1', $floor);
        $this->assertStringContainsString('"status" = ? and "priority" = ? and "id" >= ?', $waiting);
        $this->assertStringContainsString('order by "id" asc limit 1001', $waiting);

        // On MySQL: USE INDEX and MAX_EXECUTION_TIME (compiled only; no connection is opened).
        $my = DB::connection('mysql');
        $limit = new SweepLimit('reply pool scale', ReplyPoolScaler::QUERY_MS);
        $since = now()->subMinutes(5);
        $q = [
            $limit->cap(ReplyPoolScaler::recentQuery($since, now(), $my), ['id', 'created_at', 'claimed_at', 'done_at'])->toSql(),
            $limit->cap(ReplyPoolScaler::floorIdQuery($since, $my), ['id'])->toSql(),
            $limit->cap(ReplyPoolScaler::waitingQuery(1, now(), now(), $my), ['id'])->toSql(),
        ];
        foreach ($q as $s) {
            $this->assertMatchesRegularExpression('/^select \/\*\+ MAX_EXECUTION_TIME\((\d+)\) \*\/ `id`/', $s);
            preg_match('/MAX_EXECUTION_TIME\((\d+)\)/', $s, $m);
            $this->assertLessThanOrEqual(15000, (int) $m[1], 'at most 15 s (the time left of the run\'s 15 s)');
        }
        $this->assertStringContainsString('from `botcake_send_requests` use index (botcake_send_requests_created_at_index) where `created_at` >= ?', $q[0]);
        $this->assertStringContainsString('from `botcake_send_requests` use index (botcake_send_requests_created_at_index) where `created_at` >= ?', $q[1]);
        $this->assertStringContainsString('from `botcake_send_requests` use index (botcake_send_requests_status_priority_id_index) where `status` = ? and `priority` = ? and `id` >= ?', $q[2]);
        $this->assertStringEndsWith('limit 20000', $q[0]);
        $this->assertStringEndsWith('limit 1', $q[1]);
        $this->assertStringEndsWith('limit 1001', $q[2]);
    }
}

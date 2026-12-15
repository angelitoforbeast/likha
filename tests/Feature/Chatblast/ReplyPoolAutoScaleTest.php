<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\BotcakeReplyPool;
use App\Services\Chatbot\BotcakeSendQueue;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
}

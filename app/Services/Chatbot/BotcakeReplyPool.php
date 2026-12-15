<?php

namespace App\Services\Chatbot;

use App\Support\BotcakeClock;
use Illuminate\Support\Facades\Cache;

/**
 * botcake:reply-pool: the bot's replies (priority 0) in their own process, apart from chatblast. One loop of the send pool
 * does every claim, slot booking and answer of its jobs in turn, so a Delivering or in-transit run (thousands of three-call
 * sends) made each round slow and every reply waited for the next round. While this pool is alive, botcake:send-pool takes
 * only the chatblast; when it is not, botcake:send-pool takes both again. Both share each page's Botcake rate (Redis).
 *
 * Spec 384: N reply pools (pools(): services.botcake.reply_pools, BOTCAKE_REPLY_POOLS, default 1), one process per share
 * (--shard=0..N-1). A share owns the pages of the sequence pool's rule (SequenceSendPool::part: page_id % N = k), so every
 * reply of a page, its lane, rate and per-page gateway limit stay in one process. Each share has its own heartbeat (share 0
 * keeps the old key) and ceil(total / N) of the pool-wide in-flight limits (send_concurrency, pool_in_flight), so all shares
 * together never hold more than one pool did. botcake:send-pool takes the replies of a dead share's pages only. N = 1: one
 * process, as before (same key, same beat, same queries).
 */
class BotcakeReplyPool extends BotcakeSendPool
{
    public const BEAT = 'botcake-reply-pool:beat';
    /** The most reply pools (start() reads every share's beat; a setting above it is 1, the old single pool). */
    public const MAX_POOLS = 32;

    /** This process's share (0..pools-1) and the number of shares: fixed for the life of the process. */
    public readonly int $shard;
    public readonly int $pools;

    public function __construct(mixed $handler = null, ?BotcakeClock $clock = null, int $shard = 0, ?int $pools = null)
    {
        parent::__construct($handler, $clock);
        $this->pools = $pools ?? self::pools();
        $this->shard = $shard;
    }

    protected function onlyReplies(): bool
    {
        return true;
    }

    /** How many reply pools: services.botcake.reply_pools (BOTCAKE_REPLY_POOLS); 1 when absent or outside 1..MAX_POOLS. */
    public static function pools(): int
    {
        $n = filter_var(trim((string) config('services.botcake.reply_pools', 1)), FILTER_VALIDATE_INT);

        return $n !== false && $n >= 1 && $n <= self::MAX_POOLS ? $n : 1;
    }

    /** The beat of share $shard: share 0 is the old key, so the single pool is as before. */
    public static function beatKey(int $shard = 0): string
    {
        return self::BEAT . ($shard > 0 ? ':' . $shard : '');
    }

    protected function ownBeatKey(): string
    {
        return self::beatKey($this->shard);
    }

    /** The share of the pages for the claim ([N, k]: page_id % N = k), null for one pool (every page). The sequence pool's rule. */
    public function part(): ?array
    {
        return SequenceSendPool::part($this->shard, $this->pools);
    }

    /** The share that owns page $pageId among $pools shares (the rule of part(), SequenceSendPool::part and BotcakeSendQueue::inPart). */
    public static function shardOf(int|string $pageId, int $pools): int
    {
        return $pools > 1 ? (int) $pageId % $pools : 0;
    }

    /** Share $shard's beat in the last $seconds (BEAT_FRESH_SECONDS when null). */
    public static function aliveShard(int $shard, ?int $seconds = null): bool
    {
        $beat = Cache::get(self::beatKey($shard));

        return is_array($beat) && (int) ($beat['at'] ?? 0) > now()->getTimestamp() - ($seconds ?? static::BEAT_FRESH_SECONDS);
    }

    /** The shares (of $pools) whose heartbeat is stale: botcake:send-pool takes their pages' replies. */
    public static function deadShards(int $pools): array
    {
        $dead = [];
        for ($k = 0; $k < $pools; $k++) if (!self::aliveShard($k)) $dead[] = $k;

        return $dead;
    }

    /** The owners of the reply pools whose beat is in the last $seconds (every share up to MAX_POOLS): never recovered from. */
    public static function liveOwners(int $seconds): array
    {
        $out = [];
        for ($k = 0; $k < self::MAX_POOLS; $k++) {
            $owner = self::aliveShard($k, $seconds) ? (Cache::get(self::beatKey($k))['owner'] ?? null) : null;
            if (is_string($owner) && $owner !== '') $out[] = $owner;
        }

        return $out;
    }

    /** Spec 384: a share holds ceil(total / pools) of each pool-wide in-flight limit; one pool the whole of it. */
    protected function replyShare(int $total): int
    {
        return $this->pools > 1 ? max(1, (int) ceil($total / $this->pools)) : $total;
    }

    /**
     * As TicketPool::start, and: the share is inside the number of pools, and no live reply pool runs with another number of
     * pools (e.g. the old ones while the number changes), so no two processes ever own one page.
     */
    public function start(): bool
    {
        if ($this->shard < 0 || $this->shard >= $this->pools) return false;
        for ($k = 0; $k < self::MAX_POOLS; $k++) {
            if ($k === $this->shard) continue;
            $beat = Cache::get(self::beatKey($k));
            if (!is_array($beat) || !empty($beat['stopped']) || (int) ($beat['at'] ?? 0) <= now()->getTimestamp() - static::BEAT_FRESH_SECONDS) continue;
            if ($k >= $this->pools || (int) ($beat['pools'] ?? 1) !== $this->pools) return false;
        }

        return parent::start();
    }

    /**
     * One pool: as before (every "sending" ticket not its own). N pools: the bot replies of this share's pages only, and
     * never one held by a live pool (the other shares, botcake:send-pool), as the sequence shares do (spec 301).
     */
    protected function recover(): void
    {
        if ($this->pools === 1) {
            parent::recover();
            return;
        }
        $live = array_merge([$this->owner], self::liveOwners(BotcakeSendQueue::DEAD_POOL_SECONDS), BotcakeSendPool::liveOwner(BotcakeSendQueue::DEAD_POOL_SECONDS));
        BotcakeSendQueue::recover(array_values(array_unique($live)), null, $this->part(), true);
    }

    /** The sweep is for the whole table: share 0 only (and botcake:send-pool), not N times. One pool: as before. */
    protected function sweep(): void
    {
        if ($this->shard === 0) parent::sweep();
    }

    protected function beatInfo(): array
    {
        return parent::beatInfo() + ($this->pools > 1 ? ['pools' => $this->pools, 'shard' => $this->shard] : []);
    }
}

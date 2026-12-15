<?php

namespace App\Services\Chatbot;

use App\Support\BotcakeClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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
 *
 * Spec 387 (services.botcake.reply_pools_auto, off by default; off = spec 384 exactly): N is the number in the cache
 * (ReplyPoolScale, written by botcake:reply-pool-scale) between the floor (BOTCAKE_REPLY_POOLS) and the ceiling
 * (BOTCAKE_REPLY_POOLS_MAX); supervisor runs the ceiling's number of shares and a share at or above N stands by (beats,
 * claims nothing). When the generation changes, every share hands over (follow()):
 *  1. it stops claiming at once, and gives back every reply it holds that was not called yet (pending again, never sent);
 *  2. when it holds nothing more, or after DRAIN_SECONDS, it beats "ready" for the new generation; the replies still out
 *     (called, waiting for their answer) stay its own, and their pages are in its beat as "held";
 *  3. it takes the new N only when every other live share runs the new generation or is ready for it, botcake:send-pool has
 *     said in its beat that it takes no reply since the change (it takes no reply during a hand-over; its beat lists the
 *     pages of the replies it still holds), and no sooner than SETTLE_SECONDS after the change;
 *  4. it then claims the pages of the new layout, never a page another process lists as held.
 * So a page is claimed by one process at a time: before step 3 no share claims at all, after it every share claims under
 * the same N, and the replies still out from the old layout keep their page off every other share until they are answered.
 */
class BotcakeReplyPool extends BotcakeSendPool
{
    public const BEAT = 'botcake-reply-pool:beat';
    /** The most reply pools (start() reads every share's beat; a setting above it is 1, the old single pool). */
    public const MAX_POOLS = 32;
    /** Spec 387: how long a share waits for its called replies to be answered before it is ready anyway (they stay held). */
    public const DRAIN_SECONDS = 5;
    /** Spec 387: a share takes a generation no sooner than this after the change, or after its own start (the same wait for botcake:send-pool). */
    public const SETTLE_SECONDS = 3;

    /** This process's share (0..pools-1): fixed for the life of the process. */
    public readonly int $shard;
    /** The number of shares: fixed for the life of the process, except with the auto scale on (spec 387: the current N). */
    public int $pools;
    /** Spec 387: the auto scale is on for this process (read once, when it starts). */
    public readonly bool $auto;

    /** Spec 387: the generation this process claims in (null: none yet), the one it is moving to, and since when. */
    private ?int $gen = null;
    private ?int $target = null;
    private int $targetPools = 1;
    private ?int $targetAt = null;
    private float $drainFrom = 0.0;
    private float $startedAt = 0.0;
    private bool $ready = false;
    /** @var array<string, true> request ids taken under an older layout: their pages are "held" until they finish */
    private array $carried = [];
    private bool $slowWarned = false;

    public function __construct(mixed $handler = null, ?BotcakeClock $clock = null, int $shard = 0, ?int $pools = null)
    {
        parent::__construct($handler, $clock);
        $this->auto = ReplyPoolScale::auto();
        $this->pools = $pools ?? self::pools();
        $this->shard = $shard;
        if ($this->auto) {
            // A new process holds nothing: it is ready for the current generation from its first beat.
            $s = ReplyPoolScale::current();
            [$this->target, $this->targetPools, $this->targetAt, $this->ready] = [$s['gen'], $s['pools'], $s['at'], true];
            $this->drainFrom = $this->startedAt = self::now();
        }
    }

    protected function onlyReplies(): bool
    {
        return true;
    }

    /**
     * How many reply pools: services.botcake.reply_pools (BOTCAKE_REPLY_POOLS); 1 when absent or outside 1..MAX_POOLS.
     * Spec 387: with the auto scale on, the current number (ReplyPoolScale).
     */
    public static function pools(): int
    {
        return ReplyPoolScale::auto() ? ReplyPoolScale::current()['pools'] : self::configured();
    }

    /** The fixed number of spec 384 (services.botcake.reply_pools); the floor of the auto scale. */
    public static function configured(): int
    {
        $n = filter_var(trim((string) config('services.botcake.reply_pools', 1)), FILTER_VALIDATE_INT);

        return $n !== false && $n >= 1 && $n <= self::MAX_POOLS ? $n : 1;
    }

    /** Spec 387: recovery and the sweep never take what a live process holds (N > 1, or the auto scale on). */
    public static function scoped(): bool
    {
        return ReplyPoolScale::auto() || self::pools() > 1;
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

    /** The shares (of $pools) whose heartbeat is stale: botcake:send-pool takes their pages' replies. A standby share (≥ $pools) never is. */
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
     * Spec 387, auto scale on: the share is inside the ceiling, and every live reply pool scales too with the same floor and
     * ceiling (within the auto scale the shares agree on N through the generation, see follow()). Off: no live pool of the
     * auto scale either (it may run another N at any moment).
     */
    public function start(): bool
    {
        if ($this->auto) return $this->startAuto();
        if ($this->shard < 0 || $this->shard >= $this->pools) return false;
        for ($k = 0; $k < self::MAX_POOLS; $k++) {
            if ($k === $this->shard) continue;
            $beat = Cache::get(self::beatKey($k));
            if (!is_array($beat) || !empty($beat['stopped']) || (int) ($beat['at'] ?? 0) <= now()->getTimestamp() - static::BEAT_FRESH_SECONDS) continue;
            if ($k >= $this->pools || (int) ($beat['pools'] ?? 1) !== $this->pools || !empty($beat['auto'])) return false;
        }

        return parent::start();
    }

    private function startAuto(): bool
    {
        if ($this->shard < 0 || $this->shard >= ReplyPoolScale::ceiling()) return false;
        for ($k = 0; $k < self::MAX_POOLS; $k++) {
            if ($k === $this->shard) continue;
            $beat = Cache::get(self::beatKey($k));
            if (!is_array($beat) || !empty($beat['stopped']) || (int) ($beat['at'] ?? 0) <= now()->getTimestamp() - static::BEAT_FRESH_SECONDS) continue;
            if (empty($beat['auto']) || (int) ($beat['floor'] ?? 0) !== ReplyPoolScale::floor() || (int) ($beat['ceiling'] ?? 0) !== ReplyPoolScale::ceiling()) return false;
        }

        return parent::start();
    }

    /**
     * One pool: as before (every "sending" ticket not its own). N pools: the bot replies of this share's pages only, and
     * never one held by a live pool (the other shares, botcake:send-pool), as the sequence shares do (spec 301).
     * Spec 387, auto scale on: the bot replies of every page whose holder is not live (a share's pages change with N, and
     * a standby share owns none), never one held by a live pool.
     */
    protected function recover(): void
    {
        if ($this->pools === 1 && !$this->auto) {
            parent::recover();
            return;
        }
        $live = array_merge([$this->owner], self::liveOwners(BotcakeSendQueue::DEAD_POOL_SECONDS), BotcakeSendPool::liveOwner(BotcakeSendQueue::DEAD_POOL_SECONDS));
        BotcakeSendQueue::recover(array_values(array_unique($live)), null, $this->auto ? null : $this->part(), true);
    }

    /** The sweep is for the whole table: share 0 only (and botcake:send-pool), not N times. One pool: as before. */
    protected function sweep(): void
    {
        if ($this->shard === 0) parent::sweep();
    }

    // ---- Spec 387: the auto scale ----

    public function tick(bool $claim = true): int
    {
        if (!$this->auto) return parent::tick($claim);
        $this->follow();

        return parent::tick($claim && $this->claims());
    }

    /** Claims now: in the current generation, not moving to another, and owning pages (not standby). */
    public function claims(): bool
    {
        return $this->auto ? $this->gen !== null && $this->target === null && !$this->standby() : true;
    }

    /** A share at or above the current number: it beats, owns no page and claims nothing. */
    public function standby(): bool
    {
        return $this->auto && $this->shard >= $this->pools;
    }

    /** The generation this process claims in (null: none yet, or the auto scale off). */
    public function generation(): ?int
    {
        return $this->gen;
    }

    /** The replies of the pages other processes still hold are not claimed (spec 387; none with the auto scale off). */
    protected function claimExclusions(): array
    {
        return $this->auto ? ReplyPoolScale::heldElsewhere($this->shard) : [];
    }

    private static function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }

    /** The hand-over (see the class comment): called at the start of every tick with the auto scale on. */
    private function follow(): void
    {
        $now = self::now();
        $s = ReplyPoolScale::current();
        if ($this->target === null && $this->gen === $s['gen']) return;
        if ($this->target !== $s['gen']) {
            // A new generation: stop claiming now, and give back what was not called yet.
            [$this->target, $this->targetPools, $this->targetAt, $this->ready, $this->slowWarned] = [$s['gen'], $s['pools'], $s['at'], false, false];
            $this->drainFrom = $now;
            $this->handBack();
        }
        if (!$this->ready) {
            if ($this->inflight() > 0 && $now - $this->drainFrom < self::DRAIN_SECONDS) return;
            $this->handBack();
            $this->ready = true;
            // What is still out (called, waiting for its answer) stays this process's, its page held until answered.
            foreach ($this->heldIds() as $id) $this->carried[$id] = true;
            $this->beat();
        }
        $since = max($this->startedAt, (float) ($this->targetAt ?? 0));
        if ($now < $since + self::SETTLE_SECONDS || !ReplyPoolScale::othersReady($this->shard, $this->target) || !ReplyPoolScale::sendPoolQuiet($since)) {
            if (!$this->slowWarned && $now - $this->drainFrom > 10) {
                $this->slowWarned = true;
                Log::warning('botcake:reply-pool: share ' . $this->shard . ' still waits for the other shares to take generation ' . $this->target . ' after 10 s');
            }
            return;
        }
        [$this->gen, $this->pools, $this->target, $this->ready] = [$this->target, $this->targetPools, null, false];
        $this->beat();
    }

    /** The pages of the replies taken under an older layout that are still out (the rest are forgotten). */
    private function heldPages(): array
    {
        if (!$this->carried) return [];
        $held = array_fill_keys($this->heldIds(), true);
        $this->carried = array_intersect_key($this->carried, $held);

        return $this->heldReplyPages(array_keys($this->carried));
    }

    protected function beatInfo(): array
    {
        if (!$this->auto) return parent::beatInfo() + ($this->pools > 1 ? ['pools' => $this->pools, 'shard' => $this->shard] : []);
        $held = $this->heldPages();

        return parent::beatInfo() + ['pools' => $this->pools, 'shard' => $this->shard, 'auto' => 1, 'gen' => $this->gen,
            'floor' => ReplyPoolScale::floor(), 'ceiling' => ReplyPoolScale::ceiling(), 'work' => $this->work()]
            + ($this->standby() ? ['standby' => 1] : [])
            + ($this->ready && $this->target !== null ? ['ready' => $this->target] : [])
            + ($held ? ['held' => $held] : []);
    }
}

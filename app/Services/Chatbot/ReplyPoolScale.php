<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Cache;

/**
 * Spec 387: the number of reply pools when they scale by themselves (services.botcake.reply_pools_auto,
 * BOTCAKE_REPLY_POOLS_AUTO, off by default). The number lives in the shared cache, the store of the pools' heartbeats, with
 * a generation that grows by one on every change (botcake:reply-pool-scale writes it). Floor: services.botcake.reply_pools
 * (BOTCAKE_REPLY_POOLS); ceiling: services.botcake.reply_pools_max (BOTCAKE_REPLY_POOLS_MAX; absent = the floor; never
 * above BotcakeReplyPool::MAX_POOLS). The stored number is always read clamped to [floor, ceiling]; nothing stored = the
 * floor, generation 0. Supervisor runs the ceiling's number of shards; a shard at or above the current number stands by.
 *
 * Every read of the number and of the shards' beats is kept for one second per process (in the app container, so every
 * test starts clean): a pool reads them on its ticks, not on every query.
 */
final class ReplyPoolScale
{
    public const KEY = 'botcake-reply-pool:scale';
    /** The controller's own memory between runs (streaks, the check after an increase, the hold, the work samples). */
    public const STATE = 'botcake-reply-pool:scale-state';
    private const MEMO = 'reply-pool-scale.memo';
    private const BEATS = 'reply-pool-scale.beats';

    /** Is the auto scale on (read when a process starts, as every setting; there is no config cache on the server)? */
    public static function auto(): bool
    {
        return filter_var(config('services.botcake.reply_pools_auto', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** The floor: the fixed number of spec 384 (BOTCAKE_REPLY_POOLS, 1..MAX_POOLS, anything else 1). */
    public static function floor(): int
    {
        return BotcakeReplyPool::configured();
    }

    /** The ceiling: BOTCAKE_REPLY_POOLS_MAX, never under the floor nor above MAX_POOLS; absent or not a number = the floor. */
    public static function ceiling(): int
    {
        $max = filter_var(trim((string) config('services.botcake.reply_pools_max', '')), FILTER_VALIDATE_INT);

        return $max === false ? self::floor() : max(self::floor(), min(BotcakeReplyPool::MAX_POOLS, $max));
    }

    /** $n inside [floor, ceiling]. */
    public static function clamp(int $n): int
    {
        return max(self::floor(), min(self::ceiling(), $n));
    }

    /**
     * The current number, its generation, when it changed and why (read at most once a second per process).
     * @return array{pools: int, gen: int, at: ?int, reason: ?string}
     */
    public static function current(): array
    {
        $now = microtime(true);
        $memo = app()->bound(self::MEMO) ? app(self::MEMO) : null;
        if ($memo !== null && abs($now - $memo[0]) < 1 && $memo[2] === now()->getTimestamp()) return $memo[1];
        $value = self::read();
        app()->instance(self::MEMO, [$now, $value, now()->getTimestamp()]);

        return $value;
    }

    /** The stored number now (no memo). @return array{pools: int, gen: int, at: ?int, reason: ?string} */
    public static function read(): array
    {
        $s = Cache::get(self::KEY);
        $s = is_array($s) ? $s : [];

        return ['pools' => self::clamp((int) ($s['pools'] ?? self::floor())), 'gen' => (int) ($s['gen'] ?? 0),
            'at' => isset($s['at']) ? (int) $s['at'] : null, 'reason' => isset($s['reason']) ? (string) $s['reason'] : null];
    }

    /** Write a new number (clamped): generation + 1. The shards follow it (BotcakeReplyPool's hand-over). */
    public static function write(int $pools, string $reason): array
    {
        $old = self::read();
        $new = ['pools' => self::clamp($pools), 'gen' => $old['gen'] + 1, 'at' => now()->getTimestamp(), 'reason' => $reason];
        Cache::forever(self::KEY, $new);
        self::forgetMemo();

        return $new;
    }

    public static function forgetMemo(): void
    {
        app()->forgetInstance(self::MEMO);
        app()->forgetInstance(self::BEATS);
    }

    /**
     * Every reply shard's live beat (0..MAX_POOLS-1, fresh and not stopped) and botcake:send-pool's, read at most once a
     * second per process. @return array{shards: array<int, array>, send: ?array}
     */
    public static function beats(): array
    {
        $now = microtime(true);
        $memo = app()->bound(self::BEATS) ? app(self::BEATS) : null;
        if ($memo !== null && abs($now - $memo[0]) < 1 && $memo[2] === now()->getTimestamp()) return $memo[1];
        $live = fn ($b) => is_array($b) && empty($b['stopped']) && (int) ($b['at'] ?? 0) > now()->getTimestamp() - BotcakeReplyPool::BEAT_FRESH_SECONDS;
        // One read of every key (one round trip on Redis, one query on the database store).
        $keys = array_map(fn ($k) => BotcakeReplyPool::beatKey($k), range(0, BotcakeReplyPool::MAX_POOLS - 1));
        $all = Cache::many(array_merge($keys, [BotcakeSendPool::BEAT]));
        $shards = [];
        foreach ($keys as $k => $key) {
            $b = $all[$key] ?? null;
            if ($live($b)) $shards[$k] = $b;
        }
        $send = $all[BotcakeSendPool::BEAT] ?? null;
        $value = ['shards' => $shards, 'send' => $live($send) ? $send : null];
        app()->instance(self::BEATS, [$now, $value, now()->getTimestamp()]);

        return $value;
    }

    /**
     * Is a hand-over going on: a live shard that does not run the current generation yet, or one still holding replies of
     * an older layout? botcake:send-pool takes no reply meanwhile (the pages are changing hands).
     */
    public static function handingOver(): bool
    {
        $gen = self::current()['gen'];
        foreach (self::beats()['shards'] as $b) {
            if (($b['gen'] ?? null) !== $gen || !empty($b['held'])) return true;
        }

        return false;
    }

    /** May share $shard start claiming in generation $gen: every other live shard runs it or is ready for it (holds nothing of the old layout it may claim). */
    public static function othersReady(int $shard, int $gen): bool
    {
        foreach (self::beats()['shards'] as $k => $b) {
            if ($k === $shard) continue;
            if (empty($b['auto'])) return false; // a process of the fixed layout: it never follows a generation
            if (($b['gen'] ?? null) !== $gen && ($b['ready'] ?? null) !== $gen) return false;
        }

        return true;
    }

    /**
     * Has botcake:send-pool taken no reply since $since (its beat's quiet_at, a second after it at least; its held pages are in
     * the same beat)? It takes the replies of a dead share's pages, so a share that starts, or moves to a new generation, waits
     * for it. No live send pool, or one that does not scale (no "auto" in its beat): nothing to wait for.
     */
    public static function sendPoolQuiet(float $since): bool
    {
        $send = self::beats()['send'];

        return $send === null || empty($send['auto']) || (int) ($send['quiet_at'] ?? 0) > (int) floor($since);
    }

    /** The pages other processes still hold replies of from an older layout (or, botcake:send-pool, of a dead share): never claimed meanwhile. */
    public static function heldElsewhere(int $shard): array
    {
        $beats = self::beats();
        $pages = [];
        foreach ($beats['shards'] as $k => $b) if ($k !== $shard) foreach ((array) ($b['held'] ?? []) as $p) $pages[(string) $p] = true;
        foreach ((array) ($beats['send']['held'] ?? []) as $p) $pages[(string) $p] = true;

        return array_keys($pages);
    }
}

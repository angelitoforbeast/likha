<?php

namespace App\Services\Meta;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Spec 454 S-14 (ported from the bot's External\PageSendLimiter, cache store path): at most
 * services.meta_app.page_sends_per_window sends to a page in any page_window_ms window (40 per 1,100 ms), a
 * sliding-window log every worker shares, under a short per-page lock. acquire() never waits: it takes a slot (0) or
 * answers the milliseconds until one frees up; MetaProvider waits that long. The clock is injectable (microseconds).
 */
class PageSendLimiter
{
    /** The wait answered when the lock stayed busy. */
    public const BUSY_MS = 50;

    private const LOCK_TRIES = 3;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(?\Closure $clock = null)
    {
        // The app's clock (Carbon), so a test's Sleep::fake(syncWithCarbon: true) moves it.
        $this->clock = $clock ?? fn (): int => (int) now()->getPreciseTimestamp(6);
    }

    public function acquire(string $pageId, ?int $limit = null): int
    {
        $window = (int) config('services.meta_app.page_window_ms', 1100) * 1000;
        $limit = min($limit ?? PHP_INT_MAX, (int) config('services.meta_app.page_sends_per_window', 40));

        for ($try = 1; $try <= self::LOCK_TRIES; $try++) {
            $lock = Cache::lock('meta:send-rate:lock:'.$pageId, 5);
            try {
                if (! $lock->get()) {
                    usleep(5000 * $try);
                    continue;
                }
            } catch (Throwable) {
                return 0; // a broken lock store never stops a send
            }

            try {
                $now = ($this->clock)();
                $key = 'meta:send-rate:'.$pageId;
                $log = array_values(array_filter((array) Cache::get($key, []), fn (mixed $t) => is_int($t) && $t > $now - $window));

                if (count($log) < $limit) {
                    $log[] = $now;
                    Cache::put($key, $log, 60);

                    return 0;
                }

                return max(1, (int) ceil(($log[0] + $window - $now) / 1000));
            } finally {
                $lock->release();
            }
        }

        return self::BUSY_MS;
    }

    /** Spec 028 (ported): typing takes at most half the window, so it never takes the slots messages need. */
    public static function spare(): int
    {
        return max(1, intdiv((int) config('services.meta_app.page_sends_per_window', 40), 2));
    }
}

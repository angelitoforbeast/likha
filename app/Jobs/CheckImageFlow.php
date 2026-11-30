<?php

namespace App\Jobs;

use App\Services\Chatbot\ImageFlow;
use App\Services\PageSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Re-check one page's SEND IMAGE setup after a send_flow failed (spec 274). A page is re-checked at most once every 15
 * minutes (spec 333), so a burst of failed images, or a page that keeps failing, asks Botcake once.
 *
 * Two marks per page in the cache, which always end by themselves, so a job that dies or never starts is followed by another
 * one at the first failure after its 15 minutes:
 *  - window(): set when a re-check is queued, and again when it starts. Nothing ends it early: not the end of the job,
 *    whatever its result, and not a check of another kind. (ShouldBeUnique does not do this: it lets go when the job ends,
 *    and a worker that dies keeps its lock.)
 *  - since(): a check of any kind (a re-check, Check again, the nightly check) began after the last re-check was queued. The
 *    re-check that still waits is skipped then. The other checks look at neither mark, so they always run, and a failure
 *    after one of them still queues its re-check when the window is free.
 */
class CheckImageFlow implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const DELAY_SECONDS = 120;

    /** The shortest time between two re-checks of one page. */
    public const EVERY_SECONDS = 900;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $page) {}

    /** Queue the re-check of the page (a few minutes later), unless one was queued or started too recently. */
    public static function soon(string $page): void
    {
        if (Cache::add(self::window($page), 1, self::EVERY_SECONDS)) {
            Cache::forget(self::since($page));
            self::dispatch($page)->delay(now()->addSeconds(self::DELAY_SECONDS));
        }
    }

    /** A check of the page, of any kind, begins now. */
    public static function checked(string $page): void
    {
        try {
            Cache::put(self::since($page), 1, self::EVERY_SECONDS);
        } catch (Throwable $e) {
            report($e); // the check itself goes on
        }
    }

    private static function window(string $page): string
    {
        return 'image-flow:recheck:'.sha1((new PageSettings)->pageKey($page));
    }

    private static function since(string $page): string
    {
        return 'image-flow:since:'.sha1((new PageSettings)->pageKey($page));
    }

    public function handle(ImageFlow $flow): void
    {
        try {
            if (Cache::get(self::since($this->page)) !== null) {
                return;
            }
            // The next re-check starts EVERY_SECONDS from now at the earliest, also when this one waited long in the queue.
            // It is queued DELAY_SECONDS before it starts, so the window is that much shorter.
            Cache::put(self::window($this->page), 1, self::EVERY_SECONDS - self::DELAY_SECONDS);
        } catch (Throwable $e) {
            report($e); // not known: check
        }
        $flow->run($this->page);
    }
}

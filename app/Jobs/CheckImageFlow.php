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
 * One cache marker per page holds the 15 minutes, and nothing ends it early: not the end of the job, whatever its result.
 * (ShouldBeUnique does not do this: it lets go when the job ends, and a worker that dies keeps its lock.) The marker always
 * ends by itself, so a job that dies or never starts is followed by another one at the next failure after that.
 *  - "queued": soon() queued a re-check.
 *  - "checked": a check of any kind began after that (the re-check, Check again, the nightly check). Those never look at the
 *    marker. A re-check that still waits in the queue is skipped then: the page was just checked.
 */
class CheckImageFlow implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const DELAY_SECONDS = 120;

    /** The shortest time between two re-checks of one page. */
    public const EVERY_SECONDS = 900;

    private const QUEUED = 'queued';

    private const CHECKED = 'checked';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $page) {}

    /** Queue the re-check of the page (a few minutes later), unless one was queued, or the page was checked, too recently. */
    public static function soon(string $page): void
    {
        if (Cache::add(self::marker($page), self::QUEUED, self::EVERY_SECONDS)) {
            self::dispatch($page)->delay(now()->addSeconds(self::DELAY_SECONDS));
        }
    }

    /**
     * A check of the page begins now: the next re-check runs EVERY_SECONDS from now at the earliest. It is queued
     * DELAY_SECONDS before it runs, so the marker is that much shorter.
     */
    public static function checked(string $page): void
    {
        try {
            Cache::put(self::marker($page), self::CHECKED, self::EVERY_SECONDS - self::DELAY_SECONDS);
        } catch (Throwable $e) {
            report($e); // the check itself goes on
        }
    }

    private static function marker(string $page): string
    {
        return 'image-flow:recheck:'.sha1((new PageSettings)->pageKey($page));
    }

    public function handle(ImageFlow $flow): void
    {
        try {
            if (Cache::get(self::marker($this->page)) === self::CHECKED) {
                return;
            }
        } catch (Throwable $e) {
            report($e); // not known: check
        }
        $flow->run($this->page);
    }
}

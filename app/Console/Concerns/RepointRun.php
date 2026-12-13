<?php

namespace App\Console\Concerns;

/**
 * Spec 378 (review minors): what forbeast:repoint-webhooks and botcake:repoint-chat share. The sleep between pages has a
 * floor of 200 ms, and a stopped run prints the --page list of the pages not yet done, so the next run starts there.
 */
trait RepointRun
{
    public const MIN_SLEEP_MS = 200;

    /** --sleep-ms, at least MIN_SLEEP_MS. */
    protected function sleepMs(): int
    {
        return max(self::MIN_SLEEP_MS, (int) $this->option('sleep-ms'));
    }

    /**
     * "Stopped: <why> at <page>. Resume with: --page="A" --page="B"" ($left: the page names not yet done, in order, the
     * page it stopped at first; each name once). $verify (378b): the page was written before the stop, so it is not in
     * $left and the line asks for it to be checked by hand.
     * @param array<int, string> $left
     */
    protected function stopLine(string $why, string $page, array $left, bool $verify = false): string
    {
        $pages = array_map(fn (string $p) => '--page="' . str_replace('"', '\"', $p) . '"', array_values(array_unique($left)));

        return "Stopped: {$why} at {$page}" . ($verify ? "; verify {$page} by hand." : '.') . ($pages !== [] ? ' Resume with: ' . implode(' ', $pages) : '');
    }

    /** The host of $url without `www.`, lower case ('' when none). */
    protected static function bareHost(string $url): string
    {
        $h = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}

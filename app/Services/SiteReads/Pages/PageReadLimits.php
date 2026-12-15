<?php

namespace App\Services\SiteReads\Pages;

/** Optional: a read's own row cap and time limit (defaults: PageReadLimits::ROWS rows, PageReadLimits::MS ms). */
interface PageReadLimits
{
    public const ROWS = 2000;

    public const MS = 4000;

    /** The most `data.rows` sent; more are cut and `meta.capped` is true. */
    public function maxRows(): int;

    /** The read's whole time (all its statements and its PHP); over it the answer is 503 too_slow. At most 15,000. */
    public function limitMs(): int;
}

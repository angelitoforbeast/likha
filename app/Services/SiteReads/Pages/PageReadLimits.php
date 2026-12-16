<?php

namespace App\Services\SiteReads\Pages;

/**
 * Spec 393: a page read's own caps. A read without this interface gets the defaults of SitePageReadController
 * (2,000 rows of its table, 4 s for all its statements).
 */
interface PageReadLimits
{
    /** Rows of the answer's table at most; more are cut and `meta.capped` is true (totals stay those of every row). */
    public function maxRows(): int;

    /** The time for all the read's statements together, in ms. */
    public function limitMs(): int;
}

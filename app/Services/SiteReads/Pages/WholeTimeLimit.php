<?php

namespace App\Services\SiteReads\Pages;

/**
 * Spec 398 (integration): a page read or export whose time limit covers its PHP work too, not only its statements
 * (spec 397's shipping keys, as built): one that finishes after its limit is answered 503 too_slow, never sent. A read
 * without it keeps spec 393's budget, which stops the statements only.
 */
interface WholeTimeLimit
{
}

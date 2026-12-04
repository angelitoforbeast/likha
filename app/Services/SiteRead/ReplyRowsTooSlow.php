<?php

namespace App\Services\SiteRead;

/** The Replies statement reached its 3 s limit (spec 354): answered 503 too_slow, with no rows. */
final class ReplyRowsTooSlow extends \RuntimeException
{
}

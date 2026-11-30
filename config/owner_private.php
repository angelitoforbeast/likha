<?php

/*
 * Spec 326: the per-day cache of /owner/private/item-summary (App\Services\OwnerPrivate\SummaryDays).
 */
return [
    // Seconds a request with async=1 (the /owner/private page) spends computing missing past days before it answers
    // 202 "calculating" and leaves the rest to owner-private:warm. Today is always computed and does not count.
    'inline_seconds' => 5,

    // Today (and later) is read again when its entry is older than this.
    'today_seconds' => 120,

    // Past days within recheck_days of today that an open finds older than fresh_minutes are read again in the
    // background: the J&T status tracker and the encoders change those days without saying so.
    'fresh_minutes' => 15,
    'recheck_days' => 60,

    // owner-private:warm stops starting new work after this many seconds (it runs every minute, one at a time).
    'warm_seconds' => 240,

    // A range a page asked for stays on the warm's list this long after the last ask. The warm reads only these
    // ranges; with none it reads nothing.
    'wanted_minutes' => 10,
];

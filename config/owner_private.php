<?php

/*
 * Specs 326, 332 and 334: the saved days of /owner/private/item-summary (App\Services\OwnerPrivate\SummaryDays).
 * Saved numbers always show at once. These limits say when they are still called up to date, and how the others are
 * read in the background.
 */
return [
    // Seconds a request with async=1 (the /owner/private page) spends computing days that never had numbers before it
    // answers 202 "calculating" and leaves the rest to owner-private:warm. With numbers for every day, nothing is read.
    'inline_seconds' => 5,

    // The numbers of today (and later) are up to date for this long. After that, an open shows them and asks for new ones.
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

    // A copy of each saved day on the private local disk (storage/app/private/owner-private-days), for when the cache
    // loses it. Days more than file_days ago are only in the cache, and their files are removed. A value that is
    // neither yes nor no (true, 1, on, yes / false, 0, off, no) counts as the default.
    'files' => filter_var(env('OWNER_PRIVATE_FILES', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
    'file_days' => 400,

    // Seconds a finished read waits for another one that is saving the same part. After that it isn't saved, and the
    // day is read again later.
    'save_wait' => 10,

    // owner-private:fill: the days of the page's default range that have no saved numbers, in the night, so the first
    // open of a day has them. OWNER_PRIVATE_FILL is the only switch of the nightly run: only true, 1, on or yes turn it
    // on. fill_time is in Manila time.
    'fill_enabled' => filter_var(env('OWNER_PRIVATE_FILL', false), FILTER_VALIDATE_BOOL),
    'fill_time' => '03:15',
    // It stops after fill_seconds and goes on the next night. A step reads at most fill_days days of one part, and it
    // waits fill_pause seconds between steps.
    'fill_seconds' => 1200,
    'fill_days' => 3,
    'fill_pause' => 5,
    // The database ends each SELECT of the fill after fill_query_seconds, and a step starts no query after
    // fill_step_seconds. Together they must stay well below the 900 s of the locks. Other reads have no such limits.
    'fill_query_seconds' => 60,
    'fill_step_seconds' => 240,
    // It stops when the database runs more queries than this (its own look is one of them), or when more chatbot jobs
    // than this are waiting (due now and not started).
    'fill_max_queries' => 6,
    'fill_max_jobs' => 5,
];

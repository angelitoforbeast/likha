# Result: spec 326 /owner/private opens fast on any date range, even while imports run

**Status:** in progress
**Branch:** `fix/326-owner-private-fast` (cut from 3e244072)

## Plan

What the code says first:
- itemSummary's heavy reads are five: the macro_output stats per (day, page, item), the pages seen (same rows), the ad spend per (day, page), the J&T counts over end-60..end-1 (from_jnts joined to page_sender_mappings on LOWER(TRIM())), and RtsProjection::rows(start, end) (every macro_output row of the range left-joined to from_jnts and walked in PHP). Everything else (daily_page_primary_item, cogs, cogs_ceo, page_item_settings and its log, fee_settings, actions, holds, page_settings) is small and keyed, and stays read live on every request.
- The page's numbers are not a plain sum of per-day finals: the anchor item, the streak, the as-of COGS/RTS and the 1D/3D/7D windows depend on the whole range. So what is cached per day is the heavy reads (the inputs), not the page's rows; the rest of itemSummary runs unchanged on them. Same inputs, same code after the reads, same numbers.
- from_jnts is written by JntTracker, SyncFromJntStatusByTrack, ProcessJntUpload and FromJntController, none of which bump the cache today (the consolidate job writes from_jnts_2); encoders change macro_output STATUS without a bump. The global bump every few seconds hid that.

Build:
1. Base: full suite on 3e244072 in this worktree before any app change (started first), counts and the known failures.
2. Oracle: a seeded dataset (tests/Feature/OwnerPrivate/SummaryDaysDataset.php: several pages, 40 days of macro_output with statuses, prices and waybills, ad spend, from_jnts with mixed-case and spaced senders and status logs, sender mappings, primary items with a streak change and a tie, RTS/COGS/fee history, a waybill on two days, projection rates, a frozen clock). On 3e244072's app code, with refresh=1, its item-summary payloads are written to tests/Feature/OwnerPrivate/fixtures/326/*.json: the 30-day CEO and Marketing views, a range with partial_date today, and the same range after a Nov 28 order change, a COGS change and an RTS change. These are "the old full compute".
3. Red tests, one per case, named after the case ID, committed with the red lines:
   - SummaryDaysTest: S-326.1.1 to S-326.1.4 (payload equals the fixture; with every past day cached the request runs no macro_output, from_jnts or ads_manager_reports query; a Nov 28 order change recomputes only Nov 28's parts; a COGS or RTS save recomputes no day and equals the fixture; today is recomputed after at most the today TTL and equals a fresh compute).
   - JntSenderIndexTest: S-326.2.1 (the migration adds the column and index; the plan uses the index on from_jnts, sqlite EXPLAIN QUERY PLAN here, MySQL EXPLAIN when run on MySQL; counts equal the LOWER(TRIM()) join on mixed case and spaces).
   - SummaryLoadingTest: S-326.3.1 to S-326.3.3 (an async request answers 202 "calculating" and registers the range; the warm command fills it; the page's own load() run in node shows "Calculating…", polls and fills without a reload; a 504/500 or bad JSON shows an error line with "Try again"; a truly empty range shows "No data for selected date").
4. Code:
   - App\Services\OwnerPrivate\SummaryDays: four day parts, `orders` (the macro_output stats query, same SQL with the day as its range), `ads`, `jnt` (by submission day) and `projection` (RtsProjection counts per order day). Cache per part and day with a token: a writer's touch() changes that day's token, so only that day is recomputed; a generation per part for "all days", and the sender mappings' fingerprint in the J&T token so a mapping change recomputes the J&T days by itself. Today and later: kept at most `today_seconds` (120 s). Past days within `recheck_days` (60) of today: served from cache, and re-read in the background when older than `fresh_minutes` (15), which covers the writers that do not touch (J&T tracker, encoders). Older days: kept until touched.
   - RtsProjection: the per-row counting moves to one private method used by rows() (same output) and by the new per-day part; a waybill that also appears on another day is kept apart so the range counts it once, on its earliest day, as rows() does.
   - Migration: from_jnts.sender_norm, a VIRTUAL generated column LOWER(TRIM(COALESCE(sender,''))) with the sender column's collation, and the index (sender_norm, submission_time), online on MySQL (ALGORITHM=INPLACE, LOCK=NONE, short lock_wait_timeout), idempotent. The J&T part joins on fj.sender_norm when the column exists, else as today.
   - itemSummary: reads the parts through SummaryDays (pages seen = the pages of the orders part), the rest unchanged. `async=1` (sent by /owner/private only): missing past days are computed on the request up to `inline_seconds` (5 s), then the range is registered and the answer is 202 `{status: calculating, ready, total}`. Without `async` (the /item pages) everything missing is computed on the request, as today. refresh=1 touches the range's days first.
   - Writers: the macro import, the Likha import, the macro_output edit, the live order, the ads upload and the Meta sync tell SummaryDays which days they changed (next to bumpCacheVersion(), which stays for data()).
   - Command `owner-private:warm`, every minute, withoutOverlapping(15), onOneServer, runInBackground: the default range (30 days to yesterday, plus today) and every range a page asked for in the last 10 minutes: missing parts first, then stale ones, one range at a time under a lock per range, bounded by `warm_seconds`.
   - private.blade.php: load() sends async=1; on 202 it shows "Calculating… (N of M days ready)" and asks again every 3 s until ready (a newer load cancels the old poll); on an HTTP error, a timeout or bad JSON it shows "Could not load the summary (…). Try again" with a button; "No data for selected date" only on a 200 with no rows.
5. Stories in qa/stories.md, targeted runs, full suite on the branch, result, push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger

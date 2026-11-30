# Result: spec 332 /owner/private: no background work while the page is closed, and the J&T read starts from the date

**Status:** done (nothing merged or deployed; MySQL plans and results not checked)
**Date:** 2026-11-30
**Branch:** `fix/332-owner-private-load` (cut from 30efeeca)

## Plan

What the code says first:
- `owner-private:warm` always puts the default range first (`SummaryDays::warm()`), so every run reads the recent days older than `fresh_minutes` of that range whether or not anyone looks. Ranges a page asked for come after it (`wanted()`, `wanted_minutes`). Nothing else uses `defaultRange()` / `default_days`.
- item-summary asks for its range (`want()`) when days are still missing after `inline_seconds` (the 202) or when it served a past day older than `fresh_minutes`. It does not ask when it found a missing day and read it inside `inline_seconds`; that includes a J&T or projection read that failed (left empty, nothing kept), which only the default range's warm used to repair.
- Callers of item-summary: /owner/private (async=1), /item and /item/photo (no async: every missing day is read on the request).
- The J&T rows are used only as a lookup keyed by page, item and COD, summed in PHP, so their order does not matter.
- `from_jnts.submission_time` is DATETIME on MySQL (migration 2026_01_23_221803), so `>= from` and `< day after to` is exactly `DATE(submission_time) BETWEEN from AND to`.

Build:
1. Before any app change: the raw item-summary payloads of the ten spec 326 scenarios on 30efeeca, kept outside the repository, to compare byte for byte after the change.
2. Red tests, named after their case IDs: `JntDateFirstTest` (S-332.2.1 to 2.4; the 30efeeca query kept in the test only, on a hard data set) and `WarmOnlyWhenAskedTest` (S-332.1.1 to 1.5).
3. The J&T read first, compared with the old query before anything else: `SummaryDays::jntQuery()` groups from_jnts by day, stored sender, item and COD with the plain submission_time range as its condition, then joins page_sender_mappings (each duplicate mapping repeats the group, as it repeated each parcel) and sums to (day, page, item, COD). Without sender_norm the first group uses LOWER(TRIM(COALESCE(sender,''))). No hint, no forced order.
4. The warm: only `wanted()` ranges; with none, one log line and an immediate end, before any lock or read. `defaultRange()` and `default_days` go, as nothing else uses them.
5. The open: `load()` reports whether a past day was missing when it began; item-summary asks for its range when one was missing or old, after its own reads (so the warm never repeats a read /item is doing). A complete, fresh open asks for nothing.
6. The spec 326 tests that relied on the default range's warm or on the sender index plan are updated and listed. Stories, targeted runs, result, push.

## What shipped

**Commits in order** (the Incepxion cherry-pick takes them in this order):
1. e01ccf08, 7433575d: spec, template, plan (docs)
2. 4ef525cb: red tests
3. 19e8a611: the J&T read
4. 9161391b: the J&T comparison shows the first differing rows instead of a diff of thousands of rows
5. 719085f3: the warm reads only ranges a page asked for; the open asks for its range
6. 5817a790: the spec 326 tests updated
7. d937160a: one comment in item-summary (no code)
8. this result and the stories

**J&T read** (`SummaryDays::jntQuery`): from_jnts alone is read over `submission_time >= from AND < day after to`, filtered as before, and grouped by (day, stored sender, item, COD) with its four counts. Those groups are joined to page_sender_mappings and summed to (day, page, item, COD). A mapping row repeats its sender's groups, as it repeated each parcel before, so duplicate mappings still count more than once. Without sender_norm the first group uses `LOWER(TRIM(COALESCE(fj.sender,'')))`. The extra `DATE(fj.submission_time) BETWEEN` check is gone. There is no hint and no forced join order.

**Warm** (`owner-private:warm`, still every minute): it reads only the ranges a page asked for in the last `wanted_minutes`, newest first. With none, it writes `owner-private:warm: no page asked for a range, nothing to do` and ends, before taking its lock or reading any data (its only work is one read of the cache for the list; with a database cache store that is a query on the cache table). `SummaryDays::defaultRange()` and `owner_private.default_days` are removed, as nothing else used them.

**Open** (`itemSummary`): `load()` also reports `cold` (a past day was missing when the call began). The range is asked for when a day was missing or older than `fresh_minutes`, for every caller, after the request's own reads. The 202 answer itself has not changed.

## Evidence per done-when item

**1. Every case has a passing test; which were red first.** Red on 30efeeca's app code (30 new tests, 6 failing):

| Red first | Failure on 30efeeca |
|---|---|
| `WarmOnlyWhenAskedTest::test_S_332_1_1_with_nothing_asked_for_...` | "nothing is read from macro_output, ...": the warm read about 80 queries on those tables |
| `test_S_332_1_2_the_warm_reads_the_default_range_after_the_page_asks_...` | after wanted_minutes the warm still read the tables |
| `test_S_332_1_3_an_open_with_one_missing_day_asks_...` | the list stayed empty: a missing day read on the request was not asked for |
| `test_S_332_1_4_several_open_ranges_are_read_newest_first` | the default range was always read first |
| `test_S_332_1_4_a_jnt_read_that_fails_on_the_open_...` | the range was not on the list |
| `JntDateFirstTest::test_S_332_2_3_the_date_range_is_inside_the_grouped_part_...` | no grouped from_jnts part in the SQL |

The other 24 passed on 30efeeca and guard present behaviour: 1.3 (complete and fresh; one old day; today and days before recheck_days), 1.4 (failed computation; overlapping run), 1.5, 2.1, 2.2 and 2.4. For 2.1 and 2.2 this is expected, because on 30efeeca the app's query is the old query. After 4ef525cb one helper in JntDateFirstTest changed how it reports a difference; no case changed. Before the red commit, one assertion in 1.2 was corrected: an open also reads the mappings' fingerprint, so the test checks `_cache` = hit there instead of "no query".

**The comparison was made first and would catch a wrong query.** 19e8a611 changes only the J&T query, and the comparison ran on it before the warm or the open was changed. The data: 15 sender spellings × 14 statuses × 33 days = 6,930 parcels plus one with no submission_time, with random items, COD values and reasons (fixed seed), on the first second, the last second and the middle of each day; 20 mapping rows with every situation S-332.2.1 lists. Deliberately wrong queries, each undone afterwards (8 tests of 2.1 and 2.2):

| Wrong query | Tests failing |
|---|---|
| duplicate mappings removed (DISTINCT) | 7 of 8 |
| total counts groups, not parcels | 7 of 8 |
| the last second of the last day left out | 7 of 8 |
| mappings without a page kept | 6 of 8 |
| the sender not trimmed (no sender_norm) | 3 of 8 (the three without sender_norm) |

**S-332.2.4, byte for byte.** The test encodes each of the ten payloads exactly as the spec 326 fixture files were written (keys sorted, floats to 6 decimals, without cached_at and _cache) and compares the bytes. No fixture file changed. A stricter one-time check outside the repository compared the raw response bodies of the same ten scenarios (full precision, original key order, only cached_at removed), taken on 30efeeca's app code before any app change and again on 5817a790: all ten are identical.

**2. All owner private, summary and J&T sender tests pass.** The full suite was not run. Targeted runs with Herd PHP 8.4 on SQLite:

| Run | Commit | Tests | Assertions | Result |
|---|---|---|---|---|
| tests/Feature/OwnerPrivate | d937160a | 322 | 2,641 | 1 failure, also on the base |
| of which JntDateFirstTest (new) | d937160a | 19 | 117 | pass |
| WarmOnlyWhenAskedTest (new) | d937160a | 11 | 169 | pass |
| SummaryDaysTest | d937160a | 8 | 83 | pass |
| SummaryDaysFixtureTest | d937160a | 10 | 10 | pass (it only checks that the files are there) |
| JntSenderIndexTest | d937160a | 2 | 13 | pass |
| SummaryLoadingTest | d937160a | 7 | 98 | pass, file unchanged |
| tests/Feature/RtsProjection | 5817a790 | 57 | 357 | pass |
| tests/Feature/Item | 5817a790 | 375 | 5,688 | 1 failure, also on the base; 1 skipped |
| tests/Feature/SummaryOverall | 5817a790 + the d937160a comment | 18 | 840 | pass |
| 15 other files that name a changed file (Botcake 2, Chatblast 6, ItemTypes 1, Jnt 1, MetaAds 2, NightRun 2, StaffActivity 1) | 5817a790 | 176 | 1,894 | pass |

The two failures are `SharedPagesBasePinTest::test_S_42_4_...` with "/owner/private" and `ItemTableFitScriptTest::test_every_catalog_column_id_...`. Both fail on 30efeeca too: I ran their two files in a temporary worktree of that commit inside this worktree's ignored storage/logs folder, with its own copy of vendor, and removed it afterwards. This branch changes no view. The 326 result lists the same two.

**3. The final SQL, its indexes, and what starts work.**

The SQL is the same text for 1 and for 31 days; only the two values differ. It was printed from the builder on SQLite with the quotes changed to MySQL's:

```sql
select j.d AS d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))) AS page_key, j.item_key AS item_key, j.cod_val AS cod_val,
       SUM(j.total) AS total, SUM(j.rts_cnt) AS rts_cnt, SUM(j.del_cnt) AS del_cnt, SUM(j.transit_cnt) AS transit_cnt
from (
  select DATE(fj.submission_time) AS d, fj.sender_norm AS sender_key,
         LOWER(TRIM(COALESCE(fj.item_name,''))) AS item_key,
         ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS cod_val,
         COUNT(*) AS total,
         SUM(CASE WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1
                  WHEN TRIM(COALESCE(fj.rts_reason,'')) <> '' AND LOWER(fj.status) NOT LIKE '%delivered%' AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1
                  ELSE 0 END) AS rts_cnt,
         SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt,
         SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%' THEN 1 ELSE 0 END) AS transit_cnt
  from `from_jnts` as `fj`
  where `fj`.`submission_time` >= ? and `fj`.`submission_time` < ?
    and TRIM(COALESCE(fj.sender,'')) != '' and TRIM(COALESCE(fj.item_name,'')) != '' and `fj`.`status` is not null
  group by DATE(fj.submission_time), fj.sender_norm, LOWER(TRIM(COALESCE(fj.item_name,''))),
           ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)))
) as `j`
inner join `page_sender_mappings` as `psm` on `j`.`sender_key` = LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,'')))
where TRIM(COALESCE(psm.`PAGE`,'')) != ''
group by j.d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))), j.item_key, j.cod_val
```

- Values: 1 day (2026-11-27) is `2026-11-27`, `2026-11-28`; 31 days (2026-10-28 to 2026-11-27) is `2026-10-28`, `2026-11-28`.
- Without sender_norm, both `fj.sender_norm` become `LOWER(TRIM(COALESCE(fj.sender,'')))`.
- Index: `idx_from_jnts_submission_time (submission_time)`, as a range on both bounds. `idx_from_jnts_sender_norm_submission` is no longer meant for this read; the stored sender_norm value still is. The mappings have no usable index, because the match is on an expression, as before: a hash join, or an index MySQL builds on the grouped part. Both are fine, since from_jnts has been read and grouped by then.
- SQLite's plan (S-332.2.3), with and without sender_norm: `SEARCH fj USING INDEX idx_from_jnts_submission_time (submission_time>? AND submission_time<?)`, and fj appears only once. **No MySQL plan was run here.** If MySQL picks a full scan for 31 days, that is one pass over from_jnts instead of one lookup per mapping.

Every place that starts reads of this summary, or marks its days:

| Place | After this change |
|---|---|
| Schedule, `owner-private:warm` every minute (and a manual run) | Reads only ranges asked for in the last wanted_minutes (10): missing days first, then the old ones, newest range first, in runs of up to 7 days (the projection 1 day), and starts no new run after 240 s. With none: no data read, one log line. Before: always the default range first |
| /owner/private open, date change, reload icon, "Try again", and the reloads after its saves (async=1) | Uses saved days. Reads today when older than 120 s, then missing days until inline_seconds (5) have passed since the request began. Asks for the range if a past day was missing or old. Days still missing: 202, "Calculating… (N% ready)" |
| /owner/private polling (every 3 s while it gets 202) | The same request: it continues the missing days if no one else is computing the range, and asks again each time, so the range stays on the list. It stops at 200 or at an error |
| /owner/private forced refresh (refresh=1; also whenever its edit window closes, saved or not) | Marks every day of the range as changed, then as above: the range is asked for and "Calculating…" shows until it is ready |
| /item open, date change, reloads and forced refresh (no async; forced = refresh=1, also whenever its edit window closes, saved or not) | Reads every missing day on the request, as before (J&T in runs of up to 31 days), and serves old days from the cache. Now asks for its range after the reads if a day was missing or old (before: only if old) |
| /item/photo open (no async) | The same as /item |
| An embedded /owner/private (`?item=`) | The same page and request as /owner/private |
| Writers (macro import, Likha import, macro_output edit, live order, ads upload, Meta sync) | Unchanged: they only mark their days as changed. They read nothing and ask for nothing |
| Saves of RTS, COGS, fees, notes and actions | Unchanged: no day is marked; those values are read live |

Seen, not changed: because closing the edit window on /owner/private or /item sends refresh=1, it marks every day of the range as changed, including the 60 J&T days, and they are all read again. On /item all of that happens on the request.

Other reads of the same tables are unchanged and out of scope, such as the daily page's own J&T query (cached for one hour).

**How S-332.1.3 compares with the behaviour before:**
- Missing day read on the request: before, the range was not asked for. Now it is, for every caller. If that read fails for J&T or the projection, the columns are empty on that answer and nothing is kept, as before; the next run now fills it. Before, only the default range's warm did that.
- Day older than fresh_minutes: asked for, as before. At exactly 15 minutes it is still fresh.
- Today older than 120 s is read on the request and does not cause an ask. Days before recheck_days (60) never become old; they are kept until touched. Both as before, and tested.

**4.** qa/stories.md has `## Slice 332 – Owner private load` (S-332.1.1 to S-332.2.4). `git diff 30efeeca --stat`:

```
 app/Console/Commands/OwnerPrivateWarm.php          |  17 +-
 app/Http/Controllers/OwnerPrivateController.php    |  27 +-
 app/Services/OwnerPrivate/SummaryDays.php          |  73 ++---
 config/owner_private.php                           |  10 +-
 docs/specs/332-owner-private-load.md               |  51 ++++
 docs/specs/332-owner-private-load.result.md        | 213 +++++++++++++++
 qa/stories.md                                      |  23 +-
 routes/console.php                                 |   6 +-
 tests/Feature/OwnerPrivate/JntDateFirstTest.php    | 290 ++++++++++++++++++++
 tests/Feature/OwnerPrivate/JntSenderIndexTest.php  |  21 +-
 tests/Feature/OwnerPrivate/SummaryDaysTest.php     |   3 +
 .../Feature/OwnerPrivate/WarmOnlyWhenAskedTest.php | 297 +++++++++++++++++++++
 12 files changed, 951 insertions(+), 80 deletions(-)
```

No migration, no table, no index and no view. OwnerPrivateController.php is in it only for the open request (the ask and the 202 moved below it) and one comment.

**5.** Pushed to origin/fix/332-owner-private-load. The final commit is the one that adds this result; its hash is in the report. The last commit that changes any code is 719085f3 (app) and 5817a790 (tests).

## Story changes

- New slice 332, S-332.1.1 to S-332.2.4.
- S-326.1.1 to S-326.1.4: the meaning and the tests' names and checks stay. The shared `warm()` helper in `SummaryDaysTest` now asks for the default range before running the command, because the warm no longer adds it. Six tests use it, and without the ask all six failed: `test_S_326_1_1_a_30_day_range_...`, `test_S_326_1_2_an_import_that_touches_nov_28_...`, `test_S_326_1_2_a_change_nobody_announced_...`, `test_S_326_1_3_a_cogs_save_...`, `test_S_326_1_3_an_rts_save_...` and `test_S_326_1_4_today_is_recomputed_...`. S-326.1.1's story row says so.
- S-326.2.1: `JntSenderIndexTest::test_S_326_2_1_the_jnt_stats_query_uses_the_sender_index_and_counts_as_the_old_join` is now `..._uses_the_stored_sender_and_counts_as_the_old_join`. It checked a direct join on fj.sender_norm and a plan through the sender index, which is the plan this spec replaces. It now checks that the groups carry the stored sender and are joined on it. The plan check moved to S-332.2.3. Its comparison with the query from before spec 326 is unchanged. The story row is updated.

## Rulings

- Ruling: the `DATE(fj.submission_time) BETWEEN` check is removed. submission_time is DATETIME (migration 2026_01_23_221803), so the two plain bounds choose the same rows, and without a MySQL plan I can't show that keeping it leaves the plan unchanged. Cost if wrong: only if a site still has submission_time as text with odd values. The pre-release check below shows the type.
- Ruling: no index hint. The date range is the only indexable condition on the grouped part, and the spec's estimates already use that index. Cost if wrong: a full scan for long ranges, once per read; the pre-release EXPLAIN shows it.
- Ruling: an open that finds a missing day asks for its range even when it read the day itself. This is the decision in the spec, and it also repairs a failed J&T or projection read. Cost: for up to 10 minutes after the last ask, each run checks that range: cache reads, the small mappings fingerprint, and today at most every 2 minutes if the range includes today.
- Ruling: the open asks after its own reads, not before. /item takes no range lock, so asking first would let the warm repeat a long read that /item is still doing. Cost: if the PHP process is killed during its reads, or a required read (orders or ads) throws an error, that request doesn't ask (as before). The next open does.
- Ruling: `defaultRange()` and `default_days` are removed, as nothing uses them. Cost: spec 334 adds back what it needs.
- Ruling: the cache version stays v1, because the stored rows have the same shape. On MySQL `total` comes from SUM and is stored as a decimal string instead of an integer, like the other three counts already were. The reader converts all four to integers, before and after this change.
- Reading of the spec, unchanged here: "shows saved days, Calculating… for missing days". Today, when any day of the range is missing, the page shows "Calculating… (N% ready)" and no rows until every day is ready. Saved days are reused, not shown on their own. Partial rows would change the totals and the page, so I left this as it is.
- Limit, MySQL only: utf8mb4_unicode_ci treats, for example, "piña" and "pina" as equal. When both spellings fall in one group, MySQL returns either one, and item-summary matches items by that exact text. The old query had the same uncertainty, but the new one may return the other spelling. The group's counts don't change, but the item they match could. Case and outer spaces cannot cause this, because LOWER(TRIM()) makes them the same. SQLite compares the exact text, so the tests can't show it. Pre-release check 4 looks for such spellings.
- Limit, MySQL only: the parcels are grouped by sender with the sender's own collation, and the join compares senders with the collation of both columns. They agree when both columns are utf8mb4_unicode_ci, as expected on production. If SENDER_NAME were a _bin column, the groups could merge senders that the join keeps apart. Pre-release check 1 shows the collations.

## Merge danger

**On release**
- No migration, and no queued job changes. Saved days stay valid (same keys and same rows), so the release doesn't clear anything. A warm already running under the old code finishes its run, including any old J&T query in progress. From the next minute, the new code reads only what pages ask for. If the config is cached, rebuild it with the deploy.
- **First open after the release:** if every day is saved, the numbers show at once. Days older than 15 minutes are shown, and the warm reads them again within about a minute. If any day is missing, the page shows "Calculating… (N% ready)", without rows, until the polling and the warm have read it.
- **A page that isn't opened for some days:** nothing is read in the meantime. The next open finds the new days missing (and every day a writer marked as changed), shows "Calculating…" and fills in by itself. When it is ready, the remaining saved days can still be old values until the warm reads them again; the page doesn't reload by itself, so a later open or reload shows the new ones. After a mapping change, all 60 J&T days are missing and are read again in runs of up to 7 days. Making this first open instant is spec 334.
- **/item and /item/photo:** they used to benefit from the warm's default range. After some days without an open, their first open reads every missing day on the request, with J&T runs of up to 31 days. If that passes 60 s, the page gets a 504. /item then leaves its table without new rows and shows no error; /item/photo continues without the summary's items. Each finished run is kept, so opening again continues from there. Opening /owner/private with the same range first avoids this.

**A J&T run longer than the web server's 60 s limit**
- In the warm: the web limit doesn't apply. The 240 s budget is checked only between runs, so a run that has started continues to its end. Its locks last 15 minutes, as before. A single run longer than that could overlap with another, as before.
- On /owner/private: inline_seconds is also checked only between runs, so one J&T run (up to 7 days) can pass 60 s. The page then gets a 504, shows "Could not load the summary (HTTP 504, …)" with "Try again", and stops polling. If PHP keeps running, it saves that run's days, releases the lock and asks for the range, and the warm reads the rest. "Try again" then continues or shows the result. If the process is killed instead, the range lock stays for up to 15 minutes: during that time opens read no past days of that range and answer 202 (each one asks), and the warm reports it "busy". After that, the warm or the next poll continues. This was already so before.
- On /item: see above.

**Revert:** `git revert` 5817a790, 719085f3 and 19e8a611, in that order (each reverse patch applies cleanly to d937160a, checked with `git apply -R --check`; no revert was run) (and the new test commits, or the new tests fail). There is nothing to undo in the data. The saved days work with both versions, and the old code adds the default range to the warm again (default_days returns with the revert). To go back to only the old J&T query, revert 19e8a611 and expect JntDateFirstTest 2.3 and the updated JntSenderIndexTest check to fail.

**Files the Incepxion cherry-pick touches:** app/Console/Commands/OwnerPrivateWarm.php, app/Http/Controllers/OwnerPrivateController.php, app/Services/OwnerPrivate/SummaryDays.php, config/owner_private.php, routes/console.php (a comment only), tests/Feature/OwnerPrivate/{JntDateFirstTest, WarmOnlyWhenAskedTest, JntSenderIndexTest, SummaryDaysTest}.php, qa/stories.md, docs/specs/332-*. It needs spec 326 there first. Nothing in it is site-specific. qa/stories.md is the likeliest conflict, because the slice is at the end of the file.

**Read-only checks before the release** (both sites, quiet hour, plain SELECT and plain EXPLAIN only: no EXPLAIN ANALYZE, which runs the query, and no CREATE TABLE AS SELECT). I haven't run any of these on MySQL.
1. Types, collations and indexes:
   `SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'from_jnts' AND COLUMN_NAME IN ('submission_time','sender','sender_norm','item_name')) OR (TABLE_NAME = 'page_sender_mappings' AND COLUMN_NAME IN ('PAGE','SENDER_NAME')));` and `SHOW INDEX FROM from_jnts WHERE Key_name = 'idx_from_jnts_submission_time';`
   Expected: datetime, the same collation on sender, sender_norm and SENDER_NAME, and the index present.
2. Plain `EXPLAIN` of the SQL above with real dates, for 1, 7 and 31 days. Expected: fj has type `range`, key `idx_from_jnts_submission_time`, and about as many rows as the range has parcels; one `<derived…>` row for j; a hash join or an automatic key to psm. Stop if fj is looked up once per mapping, or if fj is read more than once. If 7 days (the size the warm and /owner/private use) is type `ALL`, decide before the release.
3. Old against new, one past day D that no tracker is updating at that moment. Add `/*+ MAX_EXECUTION_TIME(15000) */` after the first `select` of the new query, and `/*+ MAX_EXECUTION_TIME(60000) */` to the old one (`JntDateFirstTest::oldQuery`; it takes 33 s or more at normal times, so 15 s would stop it). Run the new query, then the old one once, then the new one again. If the two new results differ, the data changed during the check, so repeat it another time. Save each output without headers, sort it outside the database, and compare the files: they must be the same, including the spelling of page and item. Run each query alone, and if one reaches its limit, don't repeat it at a busy hour.
4. Spellings that MySQL treats as equal (see the limit in Rulings), for the same day D (D1 = the day after D):
   `SELECT /*+ MAX_EXECUTION_TIME(15000) */ LOWER(TRIM(fj.item_name)) AS item, COUNT(DISTINCT HEX(LOWER(TRIM(fj.item_name)))) AS spellings FROM from_jnts fj WHERE fj.submission_time >= 'D' AND fj.submission_time < 'D1' GROUP BY LOWER(TRIM(fj.item_name)) HAVING spellings > 1;`
   `SELECT LOWER(TRIM(PAGE)) AS page, COUNT(DISTINCT HEX(LOWER(TRIM(PAGE)))) AS spellings FROM page_sender_mappings GROUP BY LOWER(TRIM(PAGE)) HAVING spellings > 1;`
   Expected: no rows. Any row is a name that either query may show in either spelling. Check 4 covers only day D; a longer check means more reading, so repeat it one day at a time.

**Read-only check after the release:** with the page closed for more than 10 minutes, `grep 'owner-private:warm' storage/logs/laravel-*.log | tail -5` shows "nothing to do" each minute, and the process list shows no from_jnts read from the warm. Then open /owner/private once: the next warm line names the range, with "0 missing" once it is ready. About 10 minutes after the last ask, the lines say "nothing to do" again.

**Not verified:** MySQL plans, times and results (no server access, and the tests run on SQLite); MySQL's text comparison rules; the full suite; the page in a real browser (the view didn't change, and SummaryLoadingTest runs its `load()` in node). On Postgres the J&T query didn't work before either, because of its backticks, and still doesn't.

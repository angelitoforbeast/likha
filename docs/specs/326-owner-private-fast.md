# 326 — /owner/private opens fast on any date range, even while imports run

**Project:** Likha (Laravel), same code on Incepxion. The owner's daily summary page.
**Shape:** change · **Weight:** bounded · **Risk tier:** medium (owner-only page; heavy queries on large live tables)

## Why
On Incepxion (Nov 29), /owner/private for Oct 30–Nov 28 shows "No data for selected date": /owner/private/item-summary hits nginx's 60 s limit and returns 504. All 4 tries today failed. Two causes, measured read-only:
1. The cache never holds. The one global version key (owner_private:cache_version) is bumped every few seconds by imports and saves, on both sites, so every open recomputes the whole range.
2. The cold compute is heavy: the J&T stats read all of from_jnts (about 2.48M rows on Incepxion) through a LOWER(TRIM()) join that cannot use an index; macro_output about 392k rows for 30 days; ads_manager_reports about 94k. Likha still answers (373 × 200, 0 × 504 in 15 days) because its tables are 0.3–0.6× the size, so it will hit the same wall.
Also, a timeout shows "No data for selected date", which is wrong.

## Decisions already made (settled with the owner; do not reopen)
| Topic | Decision |
|---|---|
| Goal | A full fix, not a longer timeout. |
| Approach | (a) Cache per day: a past day's numbers are computed once and kept; a range is the sum of cached days plus today. (b) An import or save invalidates only the days it touched, not everything. (c) The J&T join uses an indexed, pre-normalised sender match instead of LOWER(TRIM()) on every row. (d) While a range is computing, the page says "Calculating…" and fills in when ready; a timeout never shows "No data". |
| Numbers | Must equal today's results for the same inputs (no change in what the page means). |
| Both sites | Same code on Likha and Incepxion. |

## Stories
Add `## Slice 326 – Owner private fast` to qa/stories.md in the slice 315 format, case IDs S-326.N.M. One failing test per case first, named after its case ID.
- S-326.1.1 happy: a 30-day range with every past day cached answers from cache (no macro_output / from_jnts / ads_manager_reports query on the request) and equals the old full compute on the same seeded data.
- S-326.1.2 happy: an import that touches Nov 28 only recomputes Nov 28; the other days stay cached.
- S-326.1.3 edge: a save that changes a value used on every day (e.g. COGS or RTS of an item) invalidates exactly the days and items it affects, and the result equals the full compute.
- S-326.1.4 edge: today is always recomputed (or cached for at most a few minutes) and matches the full compute.
- S-326.2.1 happy: the J&T stats query uses an index (EXPLAIN on MySQL shows a key, not type ALL on from_jnts) and returns the same counts as the old LOWER(TRIM()) join on seeded data with mixed case and spaces.
- S-326.3.1 happy: when a range is not ready, the page shows "Calculating…" and fills in without a reload.
- S-326.3.2 negative: a server error or timeout shows an error line with "Try again", never "No data for selected date".
- S-326.3.3 edge: a range with truly no orders still shows "No data for selected date".

## Constraints
- Every heavy computation runs bounded (id/date range, index) and off the web request where it can take long (a queued job or scheduled warm, one at a time per range, like spec 317).
- No new table unless nothing fits; prefer cache keys per day. A migration (e.g. an indexed normalised sender column) is allowed if additive; list it under Rulings with its size on a 2.5M-row table and how it is built without locking the live table.
- No change to what any column means.

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin fix/326-owner-private-fast.

## Budget
Attempts: at most 2 tries at the same failing step, then stop and report. Size: medium job.

## Done when
1. A test for every case passes, each named after its case ID. The full suite adds no new failures against 3e244072 (run it there first and state the base count).
2. The result has a red line per slice, watched before the code.
3. qa/stories.md has the slice with "Last run" filled.
4. The result shows, on seeded data of realistic size (or EXPLAIN plans), the request path for a cached 30-day range touching no heavy table.
5. The branch is pushed. Merge danger covers: any migration and how it runs on 2.5M rows; the first warm after release; what the owner sees change; how to revert; the files the Incepxion cherry-pick touches; a read-only check after release (item-summary 200 under 5 s for 30 days on Incepxion).

## Out of scope
The page's columns and formulas; other pages that read the same tables (/jnt/status).

## Report back
Fill in the result, commit it, push the branch, then report what shipped, the full suite base vs branch, every ruling (`Ruling: <decision> — <why> — <cost if wrong>`) and the merge danger.

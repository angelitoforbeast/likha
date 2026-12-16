# 408 result: the four slow site reads (and their pages) read the company's orders through an index

Branch `feat/408-site-read-speed`, built on `1ba46439` (live). Not pushed, merged or deployed.

Commits, oldest first:
- `5c05f55a` docs(specs): the spec;
- `7769a80a` perf: the code (reports, reads, the warm job, the two later/ index migrations, fixture re-records);
- `2e61723a` test: the 408 tests and the base copies they compare with;
- `ae5d997f` test: the schedule fixture with supply:warm and the 381 route-walk entry (and the first draft of this file);
- this result file, final.

Code and tests head: `ae5d997fe7a40b092190081288722d4a6f8c01f9`. This result file is one commit on top of it, with
docs only.

## How the causes were found

No production or local MySQL was reachable from this worktree (no server access by brief, no credentials outside .env),
so there is no EXPLAIN output here. The causes below come from the statements as written, the indexes in the
migrations, MySQL 8.4's documented access methods (range, eq_ref, anti-join, loose index scan), and the slow-log evidence
already recorded in specs 380 and 404: `OrderPages::scope()` puts `EXISTS macro_output_pages ... OR (NOT EXISTS ... AND
LOWER(TRIM(COALESCE(PAGE,''))) IN (...))` inside an OR, which MySQL runs as two dependent subqueries per order and which
kept it off the ts_date index (380: hold statements 15-19 s each, 9.1-9.2M rows examined; 404: 1-9M rows per call, avg
46-200 s). Spec 404 moved the hot callers to `OrderPages::scopeParts()` / `rollup()` and listed the ones it left
("JntSupplyController's other order reads", HoldReport was not in its list). The tests prove the numbers on sqlite, not
the plans; running EXPLAIN / timing on production after release is the open check (end of this file).

## Per read

### 1. `encoding-timetable` (/encoder/timetable, EncodingTimetableReport)

Cause:
- `encoding()`: `staff_events se JOIN macro_output mo ON mo.id = CAST(se.ref ...)` with `OrderPages::scope()` on
  `mo.PAGE` - the per-order OR subqueries, once per Checker 1 event of the window (19 days of events: D-1 to D+3 of the
  14 order days), in two statements (the groups and the finisher).
- The staff_events side reads every event of the 19 days by the created_at index (every route write and login of every
  person) and each event's row for kind, source and ref: no index has `source`/`kind`.
- `oldestDay`: with two companies `MIN(created_at) WHERE user_id NOT IN (...) OR user_id IS NULL` (or `IN (...)`), which
  reads every entry of the (user_id, created_at) index (every event of every person, ~1.6M by spec 405's count).
- No `DATE()` on an indexed column in WHERE: `mo.ts_date` is a plain BETWEEN, the waybill runs a range on `date` (DATE()
  only in GROUP BY), the J&T runs are bounded by created_at first.

Change:
- Both statements through `OrderPages::rollup` / `scopeParts` (each part has its company test at the top level: a join
  to macro_output_pages by its primary key, or an anti-join and the page-name rule). The groups' `COUNT(DISTINCT se.ref)`
  is the sum of the parts' (an event's ref is one order, which is in one part), first/last are MIN/MAX of the parts'. The
  finisher: the parts' events in one UNION ALL ordered by event id. One company: one part, the statements as before.
- Index `staff_events_source_kind_created_idx (source, kind, created_at, ref)` in later/: the groups statement becomes a
  range over the three Checker 1 kinds and the window, read from the index alone (ref is in it); the finisher's
  `created_at IN (...)` is an equality on all three columns.
- `oldestDay` with two companies: `SELECT MIN(created_at) ... GROUP BY user_id` (loose scan of the existing
  (user_id, created_at) index, one dive per person), least in PHP. One company: unchanged (MIN of the created_at index).
- `EncodingTimetableRead::limitMs()` 4,000 -> 12,000.

Expected time: the groups statement reads only the window's Checker 1 events (index-only) plus one primary-key lookup
per event's order and one macro_output_pages lookup; with the old 4.1 s mostly spent on the per-order subqueries and the
event rows, expect around 1-2 s for 14 days, well inside 12 s. Without the index (before it is built) the reads are the
same as before minus the subqueries.

### 2. `checker1-ai-logs` (/encoder/checker_1/ai-checker/logs, AiCheckerLogs)

Cause: `batchesQuery()` is `... WHERE <company> AND batch_id IS NOT NULL [AND created_at >= ?] GROUP BY batch_id ORDER
BY MAX(created_at) DESC LIMIT 100`. The company filter is on `page` and the aggregates need user_name, batch_total,
outcome and duration_ms, so every log row of 90 days is read (rows carry the `detail` JSON), grouped, and the groups
sorted, to keep 100. A (batch_id, created_at) index alone would not change that statement: it still has to read every
row for the other columns.

Change: `AiCheckerLogs::latestBatches()` gives the same rows in the same order in two steps:
1. `SELECT batch_id, MAX(created_at) AS last_at FROM ai_checker_logs WHERE batch_id IS NOT NULL [AND created_at >= ?]
   GROUP BY batch_id` - two index columns, which MySQL reads with a loose index scan of the new index (one dive per
   batch, no table rows);
2. the unchanged summary (company filter, counts) for those batches only, newest first, 200 batch ids a statement
   through the batch_id index, until 100 are found and the 100th finished no earlier than the next batch's newest time
   (the company filter only removes rows, so no batch further down can be newer).
The page (MacroCheckerController::logs) and the read both use it. `batchesQuery()` is kept (same SQL) for comparison.
`Checker1AiLogsRead` now implements PageReadLimits: limitMs 8,000, maxRows 2,000 (the default it had).

Index: `ai_checker_logs_batch_created_idx (batch_id, created_at)` in later/. The old single `batch_id` index becomes a
prefix of it; it is left in place (dropping it is a separate decision).

Expected time: step 1 is a few hundred to a few thousand index dives (one per batch of 90 days), milliseconds; step 2
reads the rows of about 100-200 batches. Under 1 s; without the index, step 1 reads the table as the old statement did.

### 3. `hold` (/jnt/hold, HoldReport)

Cause: six statements on the default view (count, label universe, by item name, by page, within N days, per date), each
with `OrderPages::scope()`'s per-order OR subqueries over the range (default: last month's 1st to today, ~46 days), four
of them with the `from_jnts` anti-join on waybill. The by-page statement ran for every view and was thrown away unless
the view is by page; the count read the same rows as the by-item statement.

Change:
- Every statement through `OrderPages::rollup` (spec 404's form): part 1 joins macro_output_pages by primary key, part
  2 is the anti-join plus the page-name rule, both on the ts_date range index; the outer statement adds the parts' counts
  by the same column. One company: one part, each statement as before.
- The holds count is `SUM(COUNT(mo.waybill))` of the by-item (or by-page) groups (the same rows grouped; the old
  `count('mo.waybill')`), not a statement of its own.
- By page is read only for the page view, by item name only for the other views.
- Default view: 4 statements instead of 6, none with per-order subqueries.

Expected time: two anti-join passes (by item, per date) and one plain pass over ~46 days of the company's orders, plus a
3-day pass. The old page took ~40 s with six passes each doing two subqueries per order; expect a few seconds cold (each
pass an index range plus a primary-key lookup per order), under the 8 s read limit. Not measured on production.

No new index (the ts_date index and from_jnts' waybill index serve it). No precomputed copy.

### 4. `supply` (/jnt/supply, SupplyReport)

Cause:
- Eight order statements through the same `orders()` = `OrderPages::scope()` form.
- Two of them have no date bound at all: the last order date (`MAX(ts_date) GROUP BY ITEM_NAME`) and the first order
  date (`MIN(ts_date) GROUP BY ITEM_NAME`) read every order of the company (~3M rows) twice per page view, each with the
  per-order subqueries. This is what pushed the page to 504.
- The proceed counts filtered `DATE(mo.ts_date) BETWEEN ? AND ?` (no index on an expression of ts_date: every order).
- The ad spend filtered `DATE(day) BETWEEN ? AND ?` on ads_manager_reports (~1.3M rows; `day` leads the table's unique
  index, unused through DATE()).

Change:
- Every order statement through `OrderPages::rollup` (`grouped()` / `countByItem()`); the bot reader's team filter is on
  the query of every part.
- Proceed counts: `mo.ts_date >= from AND mo.ts_date < to + 1 day` (ts_date is a DATE: same orders; DATE() stays in
  SELECT/GROUP BY). Ad spend: `day >= from AND day < to + 1 day` (same rows for a DATE or DATETIME `day`).
- **First and last order dates: a precomputed copy of the closed days plus a live read of the recent days**
  (`SupplyReport::itemDates()`):
  - the copy: `MIN(ts_date), MAX(ts_date)` per item name and page over the company's orders with ts_date before a
    cutoff (yesterday at build time), kept in the cache (`jnt_supply:item_dates:v1:<company host>`, 2 days), built by
    the new scheduled job `supply:warm` every 2 hours (00:25, 02:25, ... Manila; one entry per active company, as
    stock:warm), one build at a time (a cache lock; the job skips when a build runs). A page or read with no copy at all
    builds it once (others wait up to 20 s for it);
  - live: the same MIN/MAX over the orders with `ts_date >= cutoff` or no ts_date (the ts_date index; 2-3 days);
  - joined per item name (MySQL: case and trailing spaces ignored, as its GROUP BY with the tables' collation); a team
    reader keeps the copy's rows of its pages (TeamFilter::keeps) and its own live rows.
  An order is in exactly one of the two parts, so for new orders the dates are exact at once (a first order of a new
  item today counts today). What the copy does not follow until its next build (at most ~2 h): an order older than the
  cutoff deleted, or its item, page or date edited.
  - "Built at" is shown: the page has a line under the filters ("First and last order dates: older orders as of
    <Y-m-d H:i>, recent orders live.") and the read returns `item_dates_built_at`.

Expected time: no statement reads every order any more (the test checks that every macro_output statement of a page
view is bounded by ts_date); the biggest are the hold anti-join over ~46 days and the class/profit windows (the largest
class window). Expect a few seconds cold for the default view, under the 15 s read limit. The full-order read moves to
`supply:warm` (one grouped read of the company's orders every 2 hours, instead of two per page view).

Not changed (noted): with two companies the profit's roster (OwnRoster / SummaryDays, shared with /owner/private, CPP
and the ads output) still uses the scope() form for days not in its per-day cache; past days are kept and warmed by
owner-private:warm, so a page view reads at most the open days.

## New indexes (run by hand, `migrate --path`, not by a plain migrate)

| Migration | Table, columns | Build |
|---|---|---|
| `database/migrations/later/2026_12_16_408000_add_batch_created_index_to_ai_checker_logs.php` | `ai_checker_logs` (`batch_id`, `created_at`) as `ai_checker_logs_batch_created_idx` | `CREATE INDEX ... ALGORITHM=INPLACE LOCK=NONE` (writes go on; fails instead of locking; 5 s metadata-lock wait; skipped if present). One read of the table (90 days of logs with their `detail` JSON): estimate 1-3 minutes for ~1M rows / a few GB. Not measured |
| `database/migrations/later/2026_12_16_408100_add_checker_events_index_to_staff_events.php` | `staff_events` (`source`, `kind`, `created_at`, `ref`) as `staff_events_source_kind_created_idx` | same statement form. ~1.6M narrow rows: estimate 20-60 s. Not measured |

```
php artisan migrate --path=database/migrations/later/2026_12_16_408000_add_batch_created_index_to_ai_checker_logs.php
php artisan migrate --path=database/migrations/later/2026_12_16_408100_add_checker_events_index_to_staff_events.php
```

The code works without them (those two statements then read as before, minus the per-order subqueries). Both sites
(Likha and Incepxion) need them.

## New scheduled job

`supply:warm` (app/Console/Commands/SupplyWarm.php, RunsForCompany): `cron('25 */2 * * *')` Manila,
`withoutOverlapping(30)`, `runInBackground()`, base entry plus `$each` per other active company (routes/console.php).
Its output: "Built the supply item dates in N ms: R item and page rows before <cutoff>." or "Skipped: a build ... is
running." A failed build keeps the copy there (exit 1).

## Numbers shown

None change on the test data. For every company (likha, incepxion), every bot team shape (none, one page, a channel and a
page, empty) and several views/filters, the new hold, supply (cold, from the cached copy, from the warm job's copy, and
with orders after the copy), timetable and AI logs results are identical to the classes of 1ba46439 run on the same rows
(`tests/Feature/Company/408/base/*` are those classes, renamed). The spec 397 page pins (hold, supply) are unchanged byte
for byte (the supply pin only ignores the new `itemDatesBuiltAt`).

Edge cases where MySQL could differ and the sqlite tests cannot show it (no such data in the tests; listed to review):
- Supply first/last dates: two spellings of one item that MySQL's collation treats as equal beyond case and trailing
  spaces (accents: `Café` / `Cafe`) are one group in one statement but two after joining the copy and the live part.
- Supply, team readers: the copy's pages are kept by `TeamFilter::keeps` (case and surrounding spaces folded) where the
  old SQL `PAGE IN (...)` folded case and trailing spaces only (a page name with leading spaces).
- The copy's staleness for edits/deletes of older orders (up to ~2 h), above.
- As in 404: when an item is spelled differently in the two company parts (`Soap` / `soap`), the spelling shown for the
  group is MySQL's pick, as before.
- AI logs: batches with exactly equal newest times keep step 1's order (MySQL's order of equal MAX(created_at) was not
  defined either).

## Tests

- New `tests/Feature/Company/408/SiteReadSpeedTest.php`, 11 tests (267 assertions):
  - S-408.1: hold (7 views x 4 team shapes x 2 companies), supply (3 requests x 4 team shapes x 2 companies, cold and
    cached; the warm command's copy; orders added after the copy: a new item's first order today and a new last date),
    timetable (4 team shapes x 2 companies, finishers and the oldest day per company), AI logs (300 batches, a company's
    later rows on the other's batches, 40 newest batches of one company only, with and without the 90-day bound, and the
    page) all equal to 1ba46439's classes;
  - S-408.2: with two companies no hold, supply or timetable statement has `or (not exists` (scope()'s form) or
    `DATE(ts_date|day) BETWEEN`; the hold default view sends 4 order statements; every supply order statement is bounded
    by ts_date;
  - S-408.3: the read limits (12 s, 8 s; hold 8 s and supply 15 s unchanged); hold and supply answer through the signed
    API within their limits with rows and `item_dates_built_at`; each index migration not scanned by a plain migrate,
    up / rerun / down / down again, its MySQL statement INPLACE LOCK=NONE on the right columns; `supply:warm` scheduled
    `25 */2 * * *` for every entry and skipping while the lock is held.
- Updated: `Company/380/HoldSpeedTest` (at least 4 hold statements, was 5); `SiteReads/Shipping397/ShippingPagePinTest`
  (ignores the new `itemDatesBuiltAt`, asserts it); the one-company SQL fixtures of 368h, 368l and 368m re-recorded: only
  the supply step changed (first/last dates as the copy and live reads, the proceed and ad ranges, the new cache key);
  `Company/scan-allow-381.php` (SupplyReport reads now through grouped(); latestBatches step 1; the warm command);
  `Company/fixtures/schedule-one-company.json` re-recorded: only the new `supply:warm` line and entry added;
  `Company/381/route-allow-381.php` (statements): AI logs step 1 is listed as by design, because it reads batch ids
  and newest times of every company only to pick the order to read candidates in, and each candidate is then read
  with the company predicate. The S408 test proves it with mixed-company batches. This is the exception to "every
  statement has the company predicate" that the route walks of 381 and 385 now allow. Review it.
- Full suite (`likha-prun.sh`, 12 jobs) at `ae5d997f`: 416 units, 11,129 tests. 4 units failed, and every failure is
  also in the `1ba46439` baseline run (415 units, 11,118 tests, 5 units failed):
  - SequencePoolThroughputTest BP_2_H, ExampleTest, ItemTableFitScriptTest and AstraReplayCommandTest S_31_3 are the
    known flaky tests;
  - MarketingSummaryPerfTest S_395_1 and S_395_3 fail on both runs in this environment;
  - BigBroadcastTest S_167_1 failed in the baseline run and passed in this one.
  No new failures. The first run at `2e61723a` failed EveryGetRouteTest (381) and OwnerRouteWalkTest (385) on the AI
  logs step 1 statement. Fixed in `ae5d997f` with the route-allow entry above, and both folders pass.

## Open checks after release

1. Build the two indexes (`migrate --path`, above) on Likha and Incepxion, off-peak.
2. `EXPLAIN` (read-only) on production for: the AI logs step 1 (expect "Using index for group-by"), the timetable groups
   statement (expect a range on `staff_events_source_kind_created_idx`, "Using index"), one hold part (expect a range on
   the ts_date index; part 1 eq_ref on macro_output_pages). If MySQL picks the PAGE index for part 2 the next step is the
   one 404 left open (FORCE INDEX on part 2 only).
3. Time the four reads cold through the gateway (targets: timetable < 12 s, AI logs < 8 s, hold < 8 s, supply < 15 s),
   and the pro pages /jnt/hold and /jnt/supply.
4. Confirm `supply:warm` runs every 2 hours on both sites and its build time.

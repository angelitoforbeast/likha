# Result: spec 357, J&T RTS page (/jnt_rts) answers without a gateway timeout

## Plan

**Status: the plan as written before "go". The rulings are under Rulings; where the build differs from this plan, "Rulings" says so (forced index, R2).**

### What the page runs today (base be241b74)

`rtsView` fills in the default (1st of **last** month → today) and calls `rtsFiltered`, which runs **three** queries over the same `submission_time BETWEEN` range, not one:

| # | Query | Columns it reads |
|---|---|---|
| 1 | the grouped table (`GROUP BY sender, item_name, cod`, COUNT, MIN/MAX, 4 `SUM(CASE …)`) | submission_time, sender, item_name, cod, status, rts_reason |
| 2 | `rtsBreakdown` (the full-range donut): COUNT and the same RTS and delivered `CASE`s | submission_time, status, rts_reason |
| 3 | `itemOptions`: `DISTINCT item_name` for the dropdown | submission_time, item_name |

All three do the ~620 k random row lookups. The fix has to cover all three, or the page stays slow. The cohort projection (`cohortProjection`) is PHP over query 1's rows.

### The key-length problem: a plain covering index does not fit

From the migrations, every column involved is `VARCHAR(255)` (utf8mb4, so 1020 bytes each as a key part): sender, item_name, cod, status (create table), rts_reason (2025_12_10). submission_time is DATETIME (5 bytes, 2026_01_23). None is TEXT.

A plain covering index `(submission_time, sender, item_name, cod, status, rts_reason)` = 5 + 5 × 1020 = **5105 bytes > 3072**. MySQL refuses it.

- **Prefixes don't work here.** MySQL never reads a prefix-indexed column from the index (it always goes back to the row for the full value), so a prefix on any column brings the row lookups back. `LOWER(status) LIKE '%return%'` also needs the whole value.
- **Shrinking the columns** is a table rebuild (COPY). Not allowed.

### The fix: one VIRTUAL generated column with the status buckets, and an index that covers the page

1. **Column `rts_flags` TINYINT UNSIGNED, `GENERATED ALWAYS AS (…) VIRTUAL`.** Its expression is the page's own four `CASE`s, copied character for character, as bits: RTS = 1, delivered = 2, problem = 4, detain = 8. The buckets can overlap (a status can be both "problem" and "return"), and bits keep each one separate, like the four independent `SUM`s today. VIRTUAL means nothing is written into the rows and nothing is backfilled; MySQL adds it as a metadata change (`ALGORITHM=INSTANT`). Precedent: spec 326's `sender_norm`, the same kind of column on this table.
2. **Index `idx_from_jnts_rts_cover (submission_time, sender, item_name, cod, rts_flags)`**, built `ALGORITHM=INPLACE, LOCK=NONE`. Key length = 5 + 3 × 1020 + 1 = **3066 bytes ≤ 3072**. Leading column submission_time, so the range scan stays.
3. **The three queries read `rts_flags` instead of `status`/`rts_reason`:** `SUM(rts_flags & 1)` for RTS, `SUM((rts_flags >> 1) & 1)` for delivered, and so on. Same `WHERE`, same `GROUP BY sender, item_name, cod`, same `COALESCE`s, same MIN/MAX. All three are then index-only ("Using index"). Query 1 keeps "Using temporary" for the grouping, which is fine: it is the row lookups that cost.

**Why the results stay identical:** each bit is the same expression on the same column with the same collation, evaluated by the same MySQL, only stored in the index instead of computed during the query. NULL status still makes every `LIKE` NULL, so the bit is 0, as the `CASE … ELSE 0` gives today. The SUM types are the same (DECIMAL, cast to int in PHP as now).

**Fallback:** the code checks once per request whether `rts_flags` exists (`Schema::hasColumn`) and uses the old `CASE`s if not. That covers the minutes between the code going live and the migration finishing, and any driver the migration skips. Spec 326 did the same.

### The migration (`database/migrations/2026_12_06_…_add_rts_cover_index_to_from_jnts.php`)

Same shape as spec 326's migration, which is already live on both sites:

- MySQL: `SET SESSION lock_wait_timeout = 10` around both steps (put back after), so a step gives up instead of queueing every from_jnts query behind it if a long query holds the table.
  - Step 1: if `information_schema.COLUMNS` has no `rts_flags`: `ALTER TABLE from_jnts ADD COLUMN rts_flags … VIRTUAL, ALGORITHM=INSTANT`, falling back to `ALGORITHM=INPLACE, LOCK=NONE`.
  - Step 2: if `information_schema.STATISTICS` has no index by that name: `ALTER TABLE from_jnts ADD INDEX idx_from_jnts_rts_cover (…), ALGORITHM=INPLACE, LOCK=NONE`.
  - **Before step 2 it reads the real lengths and charsets of sender, item_name and cod from information_schema** and stops with a clear message if the key would pass 3072 bytes (in case a live column differs from the migrations), instead of building a non-covering index.
  - Each step checks first, so a second run finishes what a failed first run didn't, and a run on a database that already has both does nothing.
- SQLite (tests): the same column (`GENERATED ALWAYS … VIRTUAL`) and `CREATE INDEX IF NOT EXISTS`.
- Other drivers: nothing (the code falls back).
- `down()`: drop the index (`INPLACE, LOCK=NONE`), then the column (`INSTANT`), each only if it exists.

### Index size and the old index

- **Estimate:** per entry ≈ 5 (date) + sender + item_name + cod (actual lengths, guessed ~25 + 30 + 4) + 1 (flags) + 8 (PK) + ~9 overhead ≈ 80–110 bytes. For 2.48 M rows: **about 200–300 MB**. I'll measure it on the full-size local copy and put the real number here.
- **`idx_from_jnts_submission_time`: I recommend keeping it (Q2).** The new index has the same leading column, so MySQL could use it for every submission_time range. But many other queries filter on submission_time (status summary, checker, owner pages, imports), and the new index is ~5× wider per entry, so their scans would read more pages, and the optimizer could pick a different index for some of them. Showing that nothing gets worse means profiling every one of those queries, which is out of this spec's scope. Keeping it costs ~50–70 MB and one more index write per insert.

### Defaults, bad input and large ranges

- **JR1:** no `from`/`to` → from = 1st of the current month (Asia/Manila), to = today. On the 1st that is one day. The date inputs show it, as now.
- **Bad dates** (`from=abc`, `2026-02-30`, `from[]=x`): validated with Laravel's `date` rule before anything parses them (today both `Carbon::parse` in the controller and in the blade throw, so it is a 500). On a bad value the page uses the default range and shows "Couldn't read that date, so this shows this month." Status 200.
- **`from` after `to`:** unchanged (the `BETWEEN` finds nothing and the page shows an empty table).
- **JR3, a very large range:** **cap the range at 93 days** (Q3). A longer range runs no query and shows "That range is N days. Pick at most 93 days (about 3 months)." with the dates the user picked in the inputs, status 200. I'll set the number from the local timing: the 3-month worst case at live density must stay well under 60 s; if it doesn't, I'll lower the cap and say so. The cap is testable on SQLite in the normal suite; a MySQL time limit is not (Q4).

### Tests (tests/Feature/Jnt)

- `RtsDefaultRangeTest` (JR1): fixed clock (mid-month and the 1st) → the view gets the right from/to and the page shows them; status 200.
- `RtsSameOutputTest` (JR2 E): a copy of the base `rtsFiltered`/`rtsBreakdown`/`cohortProjection` in `tests/Feature/Jnt/Legacy/RtsBefore357.php` (the pattern of `StatusSummaryBefore350`). The same fixture goes through both, and **every view variable is compared**: `results` (every field, in order), `full`, `projection`, `itemOptions`. The fixture covers: each bucket alone (return, rts, RTS in caps, `rts_reason` set with a non-delivered status, `rts_reason` blank or spaces only, `rts_reason` set with delivered, `rts_reason` set with returned, delivered, problem, detain), statuses that hit two buckets, NULL status, NULL and blank sender/item_name/cod in every combination (NULL and '' are separate groups that both print as ''), rows at exactly 00:00:00 and 23:59:59 of the range ends and one second outside, NULL submission_time, and a group above 300 rows so the projection cut-off is used. Several ranges, including one day and an empty range.
- `RtsRangeLimitTest` (JR3 + bad input): range of 94 days → message, **no from_jnts query is run** (counted with a query listener), 200; exactly 93 days → runs; bad dates → 200 with the note; route still behind the same auth.
- `RtsCoverIndexMigrationTest`: up adds the column and index, a second up does nothing, down removes both, up again works (SQLite).
- **The same output test also runs on MySQL**, because SQLite's `LIKE`/`LOWER` are not MySQL's: `RtsPerfTest` (skipped unless `PERF_357=1` and every `PERF_DB_*` names a throwaway MySQL, the guard `ReturnedQueryPerfTest::perfTarget` that 350 used, never the app's own database) runs the same fixture comparison on MySQL 8.4, the migration up/again/down/up there, and the timing below.

### Local timing (done-when 3)

- **Database:** a throwaway MySQL **8.4** container from the `mysql:8.4` image already on this machine (nothing downloaded), bound to 127.0.0.1 only, deleted afterwards. Not the app's database, no live server.
- **Data:** a seeded from_jnts with every live column and the live index list (spec 350's schema), **2.5 M rows** over ~14 months. Recent months at live density: the spec's EXPLAIN (621 k rows for 36 days) means ~500 k rows a month now, not 100–150 k, so I'll seed older months at ~100–150 k and the last three at ~500 k, and time both kinds of month. Realistic sender/item/cod/status/rts_reason values and lengths, and ~500 bytes of status_logs per row so the table is ~2.7 GB like live.
- **Measured:** the whole `/jnt_rts` request and each of its three queries, base vs head, one-month (150 k and 500 k months), the default range, and 3 months; EXPLAIN (and `EXPLAIN ANALYZE`) before and after; the migration's build time and the index size; the index build again with inserts and updates running beside it, to show writes go on.
- **Buffer pool:** live has 24 GB (spec 350's result), so the table is in memory there. I'll run both cold-ish (small pool) and warm (pool larger than the table) and report both, because with the table in memory the row lookups are cheaper than on disk. **If the warm base timing is far below 60 s, the lookups are not the whole story on live**, and I'll say what else the profile shows (for example the `LIKE`s on ~620 k rows, or three range scans instead of one) before going further.

### Order of the work

1. Confirm the 3 known base failures on be241b74 (full suite).
2. Tests first: same-output (against the legacy copy), defaults, range limit, migration. Watch the new ones fail.
3. Migration, then the controller change.
4. MySQL 8.4 container: same-output on MySQL, migration checks, timings, EXPLAINs, build time, size.
5. Full suite, result file, push the branch (no PR unless asked).

### Questions for the reviewer

- **Q1 (schema):** the plain covering index is 5105 bytes and MySQL's limit is 3072, so I need the VIRTUAL column `rts_flags` (no stored data, no backfill, INSTANT) to make the index fit. It's a column, not a table, but it is more than "an index". OK? The alternatives are a rebuild of the table (not allowed) or an index that doesn't cover (doesn't fix it).
- **Q2:** keep `idx_from_jnts_submission_time` (my recommendation), or should I also profile its other users with a view to dropping it in a later spec?
- **Q3:** cap at 93 days, adjusted down after timing if 3 live-density months aren't well under 60 s?
- **Q4:** also add a MySQL query time limit (`MAX_EXECUTION_TIME` hint, ~20 s per query, with the same friendly message on timeout) as a second guard? It adds code the SQLite suite can't test (only the MySQL perf run can). My recommendation: cap only.
- **Q5 (row order):** query 1 has no `ORDER BY`, so its row order is whatever MySQL's plan gives. The projection donut (server and the page's JS) sorts by start date with a stable sort, so among groups whose first shipment is on the same **second** the order can differ with the new index, and so can the projection if the 300 cut-off falls exactly there. Counts, groups and the table are unaffected. Keep the SQL as is (my recommendation: no behaviour change, edge only), or add `ORDER BY MIN(submission_time), sender, item_name, cod` to make it fixed from now on?
- **Q6 (commands):** the allowed list doesn't name these, which the timing needs: `docker run`/`docker rm` for the throwaway MySQL 8.4 container (local image, 127.0.0.1 only), and `vendor/bin/phpunit` with `PERF_357=1`/`PERF_DB_*` env pointing at it. OK?


## What shipped

Branch `fix/357-jnt-rts-fast`, from `be241b74`. No live server, live data or deploy was touched.

- **Migration `2026_12_06_357000_add_rts_cover_index_to_from_jnts.php`:**
  - **`from_jnts.rts_flags`:** a `TINYINT UNSIGNED … VIRTUAL` column. It holds the page's four bucket `CASE`s, copied character for character, as bits: 1 = RTS, 2 = delivered, 4 = problematic, 8 = detained. Nothing is stored in the rows and nothing is backfilled. It's added with `ALGORITHM=INSTANT`, falling back to `INPLACE, LOCK=NONE`.
  - **`idx_from_jnts_rts_cover (submission_time, sender, item_name, cod, rts_flags)`:** `ALTER TABLE … ADD INDEX …, ALGORITHM=INPLACE, LOCK=NONE` through `DB::statement`. Key: 3066 of 3072 bytes.
  - **Checks before each step:** both steps first look up the name in information_schema (COLUMNS and STATISTICS), so a run on a table that already has them does nothing. Before building the index, it reads the live types of submission_time, sender, item_name and cod. A non-VARCHAR/CHAR column, or a key over 3072 bytes, stops it with the reason.
  - **Lock wait:** `lock_wait_timeout` is 10 s around both steps, then restored.
  - **SQLite** gets the same column and index; other drivers get nothing.
  - **`down()`** drops the index, then the column (online), each only if it's there.
  - **`idx_from_jnts_submission_time` is not touched.**
- **`FromJntController` (`/jnt_rts`):**
  - **Default range:** 1st of **this** month to today (Asia/Manila). One date given keeps the default for the other, as before.
  - **`from`/`to` validation** with Laravel's `date` rule. A value it can't read (text, `2026-02-30`, an array, words like "next monday") shows this month with the note "Couldn't read that date, so this shows this month." It used to be a 500 (Carbon threw in the controller or the view).
  - **Range cap (JR3):** a range over **93 days** (both ends counted) runs no query. It shows "That range is N days. Pick at most 93 days (about 3 months)." with the picked dates in the inputs, status 200. A reversed range is unchanged: an empty table.
  - **The three range queries** (grouped table, full-range donut, item list) go through `rtsRange()`. It adds `forceIndex('idx_from_jnts_rts_cover')` only when that index exists (one `Schema::hasIndex` per request).
  - **Bucket sums:** they come from `rts_flags` bits when the column exists, else from the old `CASE`s, verbatim (`rtsBucketSums()`).
  - **Unchanged:** the `WHERE`, `GROUP BY`, `COALESCE`s, MIN/MAX, PHP mapping, percentages, projection and item list.
- **`jnt_rts.blade.php`:** one notice line under the filter bar, shown only when there's a notice.
- **Tests (`tests/Feature/Jnt`):**
  - `RtsTestCase` and `RtsFixture`: 3,370 rows covering every bucket and odd value, each row in its own second.
  - `Legacy/RtsBefore357`: the base code, copied verbatim.
  - `RtsSameOutputTest` (6), `RtsRangeTest` (14), `RtsCoverIndexMigrationTest` (4).
  - `RtsPerfTest` (MySQL only, skipped unless `PERF_357=1` and every `PERF_DB_*`, behind the guard `ReturnedQueryPerfTest::perfTarget`).
  - `docs/specs/357-timing.json`: the raw timings and EXPLAINs.

## Evidence per done-when item

### 1. Feature tests pass; the full suite adds no new failures

| Test | Result |
|---|---|
| `RtsSameOutputTest` (SQLite) | 6 tests, 120 assertions, OK. Every view variable (`results` with every field in order, `full`, `projection`, `itemOptions`, `from`, `to`) and the whole HTML (CSRF token masked) are identical to the base copy. Six ranges (two months, one month, a day, an empty day, the edges, reversed), each in three states: with the column and index, without the column, and with the column but no index. Plus checks that the fixture reaches every bucket and odd value, that the three queries read `rts_flags` through `indexed by idx_from_jnts_rts_cover`, and that without the column they use the old CASEs and no hint |
| `RtsRangeTest` (SQLite) | 14 tests, 73 assertions, OK. JR1 mid-month (Dec 17 → Dec 1..Dec 17, inputs show it). JR1 on the 1st (17:30 UTC Nov 30 = Dec 1 in Manila → Dec 1..Dec 1). One date given. JR3: 94 days runs no from_jnts query and shows the message; a whole year (365 days) likewise; exactly 93 days runs. Reversed range unchanged. Six bad inputs → 200, this month, note shown, nothing echoed raw. A guest is redirected |
| `RtsCoverIndexMigrationTest` (SQLite) | 4 tests, 16 assertions, OK. up adds both and keeps the rows and the old index; the flags are right and follow a status change. Three runs of up leave one index. down, down again, up. Through `artisan migrate` and `migrate:rollback` |
| `RtsPerfTest::test_same_output_and_migration_on_mysql` (MySQL 8.4.11) | OK, 211 assertions. The fixture plus 60,000 older rows (so base reads the range through `idx_from_jnts_submission_time`, as on live). Base and this code give identical view data in every range: without the column, with it, after down and after up again. `rts_flags` equals the four CASEs on all 63,370 rows. The index columns are in order. EXPLAIN shows all three queries on `idx_from_jnts_rts_cover`, "Using index". up again does nothing. down removes both and keeps `idx_from_jnts_submission_time`; down again is fine. With `cod` widened to VARCHAR(300), up stops with "…over InnoDB's 3072-byte key limit" after adding the column, and a later up finishes the index |
| Existing `/jnt_rts` tests (`tests/Feature/Rts`) | 17 tests OK. Their from_jnts has no `rts_flags`, so they run the fallback path |

**Full suite**, two processes each (`tests/Feature/Chatblast`, then `tests/Unit` and every other `tests/Feature` entry through an uncommitted copy of `phpunit.xml` with an `<exclude>`), `-d memory_limit=-1`, no coverage. Base in a detached checkout of be241b74 with its own `vendor`, run at the same time as head:

| | Chatblast | The rest |
|---|---|---|
| **base be241b74** | 3,034 tests, 156,635 assertions, OK, 2 skipped (18:25) | 5,442 tests, 118,718 assertions, **3 failures**, 19 skipped (14:23) |
| **head** | 3,034 tests, 156,635 assertions, OK, 2 skipped (18:18) | 5,468 tests, 118,927 assertions, **3 failures**, 21 skipped (14:29) |

The 3 failures are the same on both: the known `ExampleTest`, `ItemTableFitScriptTest` and `SharedPagesBasePinTest` for `/owner/private`. Head has 26 more tests: the 24 new SQLite tests (with the bad-date data sets) and the 2 MySQL-only tests of `RtsPerfTest`, which skip without `PERF_357` (hence 21 skipped against 19). **No new failures.**

### 2. The migration is online, idempotent by name, and has a working down()

- Online: `ALTER TABLE from_jnts ADD INDEX idx_from_jnts_rts_cover (…), ALGORITHM=INPLACE, LOCK=NONE` via `DB::statement`. The column uses `ALGORITHM=INSTANT` (or `INPLACE, LOCK=NONE`). Neither copies or locks the table: MySQL fails the statement if it can't do it that way.
- Idempotent by name: information_schema COLUMNS (`rts_flags`) and STATISTICS (`idx_from_jnts_rts_cover`), tested on MySQL and SQLite (up three times, and up after a half-done run).
- `down()`: tested on MySQL and SQLite, including down twice and up again.
- Writes during the build (2.56 M rows, a probe doing 10 single-row updates and 10 inserts a second):

  | | During the build | Outside it |
  |---|---|---|
  | Updates | 76, avg 2.3 ms, max 7.3 ms | avg 2.5 ms, max 7.9 ms |
  | Inserts | avg 0.6 ms | avg 0.7 ms |

### 3. Local timing on a seeded from_jnts, EXPLAIN before and after

**Setup:**
- **Database:** MySQL 8.4.11 from the local `mysql:8.4` image, 127.0.0.1 only, no binlog, removed afterwards. 24 cores, NVMe.
- **Data:** from_jnts with every live column and the live index list, **2,560,000 rows**, 2.36 GB data + 0.83 GB indexes (live: ~2.48 M rows, 2.7 GB data). Density follows the spec's EXPLAIN: Nov 1 – Dec 6 has 612,113 rows (live EXPLAIN ~621,000), a quiet month ~124 k. 2,400 groups per range.
- **What is timed:** the whole page controller (three queries plus the PHP), without rendering the view.
- **Pools:** "warm" = 6 GB buffer pool (everything fits, like live's 24 GB), average of 3 runs after one uncounted run, max within 3%. "Small pool" = 1.5 GB (the smallest this server accepted at 6 instances), one run.

| Range (rows) | Base, warm | **After, warm** | Base, 1.5 GB pool | **After, 1.5 GB pool** |
|---|---|---|---|---|
| Dec 1–6, new default (102 k) | 0.56 s | **0.20 s** | 0.54 s | **0.27 s** |
| Mar, a quiet month (124 k) | 0.67 s | **0.23 s** | 0.92 s | **0.32 s** |
| Nov, a busy month (510 k) | 2.82 s | **0.86 s** | 5.94 s | **0.83 s** |
| Nov 1 – Dec 6, the old default (612 k) | 3.23 s | **1.00 s** | 6.22 s | **1.03 s** |
| Sep–Nov, 3 busy months (1.12 M) | 4.76 s | **1.83 s** | 8.25 s | **2.29 s** |
| Sep 5 – Dec 6, the 93-day cap (1.19 M) | 4.87 s | **1.93 s** | 7.66 s | **1.93 s** |

The base code with the new index present (no hint, so MySQL picks): November 2.35 s warm.

**EXPLAIN, November** (full output in `357-timing.json`):

| Query | Before | After |
|---|---|---|
| grouped table | `ALL`, 2.41 M rows, "Using where; Using temporary" | `range` on `idx_from_jnts_rts_cover`, "Using where; **Using index**; Using temporary" |
| donut | `range` on `idx_from_jnts_submission_time`, "Using index condition" | `range` on `idx_from_jnts_rts_cover`, "Using where; **Using index**" |
| item list | `ALL`, "Using where; Using temporary; Using filesort" | `range` on `idx_from_jnts_rts_cover`, "Using where; **Using index**; Using temporary; Using filesort" |

- **EXPLAIN ANALYZE of the grouped query:** before, "Table scan on from_jnts … rows=2.56e+6", 1.54 s. After, "Covering index range scan on from_jnts using idx_from_jnts_rts_cover … rows=510110", 88 ms for the scan, 620 ms with the grouping.
- **The live plan, forced locally:** base grouped query for Nov 1 – Dec 6 with `FORCE INDEX (idx_from_jnts_submission_time)`, i.e. range plus 612,113 row lookups, "Using index condition; Using temporary". It took **2.05 s** warm.

**What this does and doesn't show:**
- **The 60 s isn't reproduced here.** The same plan took 2 s locally against 60 s+ on live, so this copy is ~30× faster than live on the same plan.
- **Live checks are the reviewer's** (ruling R1). Possible causes, none checked:
  - requests piling up after each 504 (nginx gives up, PHP and MySQL go on);
  - a smaller or CPU-credit-limited server;
  - from_jnts not actually in the pool (EBS reads);
  - far more groups than 2,400.
- **The change is still a clear gain:** 3× faster warm, 3.5–7× in the small pool, and every range up to the cap is under 2.3 s here.

**The cap stays at 93 days (ruling Q3):** the 93 busiest days take 1.9 s after the change, well under 60 s.

### 4. Merge danger names the build time, write impact and rollback

Yes, below.

### 5. Branch pushed

`git push -u origin fix/357-jnt-rts-fast`; the commit with this result is the branch tip. No PR.

## Story changes

- **JR1:** as written.
- **JR2:** as written. Two notes:
  - "Identical" is proven for every view variable and the HTML on SQLite, and for the view data on MySQL.
  - **Row order** (Q5) is the one thing tied to the plan, because the grouped query has no `ORDER BY`. On MySQL, base and this code list groups in the same order when base reads the range through `idx_from_jnts_submission_time` (the live plan, tested). Two cases can differ:
    - **(a) Groups first met in the same second.** The new index orders by sender, item and COD within a second, the old one by id.
    - **(b) Ranges where base would have scanned the whole table.** Locally that happened for wide ranges, where it lists groups in id order.

    Only the order of the table rows and, through its stable sort by start date, the **projection donut** can change, and only when its 300-shipment cut-off falls among groups that start on the same day. Counts, percentages and date ranges per group never change.
- **JR3:** a cap, 93 days, both ends counted. No query time limit (Q4).
- **Bad input** (threat model): a bad date gives this month with a note, not a 500. Relative words like "next monday" used to be accepted through Carbon. Now they are treated as bad input, because the page only ever sends `Y-m-d`.

## Rulings

Given by the reviewer on 2026-12-06:

| # | Ruling | Done |
|---|---|---|
| Q1 | VIRTUAL `rts_flags` plus `idx_from_jnts_rts_cover`, as planned | yes |
| Q2 | keep `idx_from_jnts_submission_time` | kept; the migration never touches it (tested on SQLite and MySQL) |
| Q3 | cap at 93 days, lower it if 3 busy months aren't well under 60 s; state the final number | **93 days** (3 busy months: 1.8 s warm, 2.3 s with the 1.5 GB pool) |
| Q4 | cap only, no `MAX_EXECUTION_TIME` | no time limit added |
| Q5 | keep the SQL as is (no `ORDER BY`); note the same-second edge | kept; noted under Story changes, with the wider case found on MySQL |
| Q6 | throwaway `mysql:8.4` container from the local image, 127.0.0.1 only, removed at the end; phpunit with `PERF_357`/`PERF_DB_*` pointing only at it | done that way; container removed after the timing |
| R1 | base is ~3 s warm here, not 60 s: go on as built (full suite, push); live checks are the reviewer's | done |
| R2 | `forceIndex('idx_from_jnts_rts_cover')` only when the index exists; keep the no-index path tested | done; both no-index paths are tested (no column; column but no index) |

**Not in the plan, said here:**
- **FORCE INDEX (R2):** without the hint, MySQL's estimates for submission_time ranges are about double the real counts. With them it scanned the whole new index for a month, or took the old index with row lookups for a few days.
- **The timing harness took five runs, each failing for a different reason:**
  - a typo in the seed SQL;
  - the buffer-pool size rounding;
  - 768 MB refused at 6 instances;
  - my resize check reading the in-progress codes 5–6 as failure;
  - a faulty write probe. Its `RAND()` in the `WHERE` made every "single-row" update a full scan.

  None of these touched the code under test. The last one became the lock-wait evidence below.
- **The base suite** ran in a detached checkout of be241b74 at `C:\mira\mira\projects\likha-wt357-base`, with its own copy of `vendor` (a linked `vendor` loaded head's `app/`, so I replaced it). It was removed afterwards.

## Merge danger

- **The migration runs on the live 2.5 M-row from_jnts during deploy:**
  - **Steps:** a VIRTUAL column (INSTANT: metadata only), then an index built `INPLACE, LOCK=NONE`.
  - **Build time:** locally, 2.56 M rows warm, **7.5 s for both steps (7.1 s for the index alone)**. On a smaller server with the table in the pool, expect tens of seconds, up to a few minutes if it has to read from disk.
  - **Writes during the build** go on: single-row updates and inserts measured the same during and outside the build. They're logged and applied at the end. If they pass `innodb_online_alter_log_max_size` (default 128 MB), the ALTER fails and nothing changes.
  - **Exclusive lock:** taken twice, briefly, at the start and end of the build. If something holds the table, new queries on from_jnts wait behind the migration for **up to 10 s** (`lock_wait_timeout`), then the migration gives up.
  - **Index size:** **~180 MB** locally (`idx_from_jnts_rts_cover`; `idx_from_jnts_submission_time` is 109 MB). Check free storage on RDS first.
  - **After the build:** each insert, and each change to status, rts_reason, sender, item_name, cod or submission_time, also updates this index. Status updates from the J&T sync are the common case: one more index entry per change.
- **Deploy step, if the migration fails with 1205 "Lock wait timeout exceeded":**
  - **Why it happens:** a long query held from_jnts, for example a stuck `/jnt_rts` or `/jnt/status-summary` request. I saw this locally.
  - **What to do:** run `php artisan migrate` again at a quieter moment. Nothing to roll back: the column may already be there, and the next run only adds what's missing.
  - **Meanwhile:** the page works without the index. It reads `rts_flags`, unhinted, so it's as slow as before but correct.
- **Rollback:**
  - **Normal:** `php artisan migrate:rollback --step=1` (drops the index online, then the column).
  - **By hand:** `ALTER TABLE from_jnts DROP INDEX idx_from_jnts_rts_cover, ALGORITHM=INPLACE, LOCK=NONE;` then `ALTER TABLE from_jnts DROP COLUMN rts_flags, ALGORITHM=INPLACE, LOCK=NONE;`.
  - **Code safety:** the page checks for both every request, so it keeps working at every step of a rollback. It falls back to the old CASEs with no hint.
- **Order of code and migration:** either order is safe.
  - New code without the migration: old SQL, slow.
  - Old code with the migration: the base query can use the new index, 2.35 s warm locally against 2.82 s.
- **Both sites get the same migration.** Its checks read each site's real column types first.
- **Default range:** staff opening `/jnt_rts` now see this month, not since the 1st of last month. Older ranges are still a pick away, up to 93 days at a time.

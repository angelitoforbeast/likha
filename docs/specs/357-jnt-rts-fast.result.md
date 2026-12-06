# Result: spec 357, J&T RTS page (/jnt_rts) answers without a gateway timeout

## Plan

**Status: plan only. No code written. Waiting for "go" and the rulings Q1–Q6 at the end of this section.**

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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger

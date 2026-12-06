# Result: spec 357, J&T RTS page (/jnt_rts) answers without a gateway timeout

## Plan

**Status: the plan as written before "go". The rulings are under Rulings; where the build differs from this plan, the section "Stopped for the reviewer" says so.**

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

## Stopped for the reviewer: the base code is far under 60 s warm here

**Status (2026-12-06): built, SQLite tests green, MySQL same-output green, timed. Paused before the full suite and the push, as asked: on a warm pool the base code answers in 2–5 s locally, not 60 s.** Commits so far: `5151f51c` (spec), `ecd266b3` (plan), `63a5f177` (code and tests), `fbfe4d89` (forced index, MySQL test), `ff8766ce` (harness fixes, `docs/specs/357-timing.json`, this file). Nothing pushed. The throwaway container `likha357-mysql` is still up for any follow-up measurements and will be removed at the end.

**Setup:** MySQL 8.4.11 (local `mysql:8.4` image, 127.0.0.1:3357, no binlog), 24 cores, NVMe. from_jnts with the live columns and indexes, **2,560,000 rows, 2.36 GB data + 0.83 GB indexes** (live: ~2.48 M, 2.7 GB data). The density follows the spec's EXPLAIN: Nov 1 – Dec 6 has 612,113 rows (live EXPLAIN: ~621,000); a quiet month ~124 k. 2,400 groups per range. The whole page controller (the three queries plus the PHP), without rendering the view. Warm = 6 GB pool (everything fits, like live's 24 GB); "small pool" = 1.5 GB (the smallest this server accepted), first run after shrinking.

| Range (rows) | Base, warm | **After, warm** | Base, 1.5 GB pool | **After, 1.5 GB pool** |
|---|---|---|---|---|
| Dec 1–6, new default (102 k) | 0.56 s | **0.20 s** | 0.54 s | **0.27 s** |
| Mar, a quiet month (124 k) | 0.67 s | **0.23 s** | 0.92 s | **0.32 s** |
| Nov, a busy month (510 k) | 2.82 s | **0.86 s** | 5.94 s | **0.83 s** |
| Nov 1 – Dec 6, old default (612 k) | 3.23 s | **1.00 s** | 6.22 s | **1.03 s** |
| Sep–Nov, 3 busy months (1.12 M) | 4.76 s | **1.83 s** | 8.25 s | **2.29 s** |
| Sep 5 – Dec 6, the 93-day cap (1.19 M) | 4.87 s | **1.93 s** | 7.66 s | **1.93 s** |

(Warm: average of 3 after one uncounted run, max within 3%. Per-query split in `357-timing.json`.)

**Plans.** After: all three queries are `range` on `idx_from_jnts_rts_cover`, "Using index" (EXPLAIN ANALYZE: "Covering index range scan … rows=510110", 88 ms for the scan, 620 ms with the grouping). Before, locally, MySQL chose a **full table scan** for the grouped and item queries (its estimate was 1.02 M rows of 2.41 M), not the live plan. **Forced onto the live plan** (range on `idx_from_jnts_submission_time` with 612,113 row lookups, "Using index condition; Using temporary"), the base grouped query for Nov 1 – Dec 6 took **2.05 s** warm (EXPLAIN ANALYZE). On live the same plan timed out at 60 s.

**So the local copy is ~30× faster than live on the same plan, and I can't reproduce the 60 s.** The change is still 3× faster warm and 3.5–7× faster in the small pool, and every range up to the cap stays under 2.3 s here. But if live is slow for a reason this doesn't model, the index may help less than hoped. What could make live 30× slower, none checked (no server access):
1. **Requests piling up.** A request nginx gives up on at 60 s keeps running in PHP and MySQL. Staff retrying (5 × 504 that day) start more copies of the same 600 k-row read, each slower than the last. Spec 350 saw this on `/jnt/status-summary`: with mysqld held to 2 cores, 6 requests at once took 17.6–19.5 s each.
2. **A smaller, slower server.** Fewer and slower vCPUs, or burstable CPU credits used up. The 2 s above is on 24 fast cores.
3. **Storage**, if the pool doesn't actually hold from_jnts (other big tables compete): 620 k random 16 KB page reads on EBS at a few thousand IOPS is minutes. My "small pool" run is on NVMe, so it doesn't show this.
4. **Far more groups than 2,400**, making the PHP and the Blade table heavier. The view render isn't in these timings.

Read-only checks on live that would settle it (for whoever has access): `EXPLAIN ANALYZE` of the grouped query for 2026-11-01..2026-11-30, run alone at a quiet hour (the actual time is the answer); `SHOW FULL PROCESSLIST` / `performance_schema.events_statements_history_long` around a 504 to see whether several copies were running; the number of groups for a month (`SELECT COUNT(*) FROM (SELECT 1 FROM from_jnts WHERE submission_time BETWEEN … GROUP BY sender, item_name, cod) x`); `Innodb_buffer_pool_reads` vs `read_requests`, and the instance class and CPU credit balance.

**Decision needed (R1):** go on as built (full suite, push), or first check live with the above? My recommendation: go on. The change is safe, is the same output, and cuts the read 3–7×. It also helps cause 1, because each copy finishes sooner. If the live `EXPLAIN ANALYZE` shows the read is a few seconds, the 504s are mostly cause 1 or 4, and that would be a follow-up spec (for example, not starting a second copy of the same range while one is running).

### Two things found that change the plan

- **FORCE INDEX was needed (R2).** With the index in place and no hint, MySQL did not use it as intended. Its range estimates are far off (990 k estimated for a month of 510 k). For November it scanned the **whole** covering index (`type: index`, 2.34 M rows); for Dec 1–6 it took `idx_from_jnts_submission_time` with row lookups, i.e. the old slow path. On a small table it also took the narrow index. So `rtsRange()` adds `->forceIndex('idx_from_jnts_rts_cover')` when that index exists (`Schema::hasIndex`, one information_schema read per request). That compiles to `FORCE INDEX` on MySQL and `INDEXED BY` on SQLite. It's safe because the index starts with submission_time: a forced range on it can't be worse than any other plan for these three queries. Without the index (deploy before the migration, or a migration stopped half-way), there's no hint, and that case is tested. **Please confirm the hint is acceptable.**
- **The lock-wait guard works, and it's the main deploy risk.** On my first full run, my write probe was faulty: a `WHERE id = 1 + FLOOR(RAND() * N)`, where RAND() runs per row, so each "single-row" update scanned the whole table for minutes. The migration added the column, waited 10 s for the table, failed with "1205 Lock wait timeout exceeded", and left no index. The next run finished it. That's the intended behaviour. **On live, a long query on from_jnts while the migration runs (for example a stuck `/jnt_rts` or status-summary request) makes it fail the same way; run `php artisan migrate` again later.** While it waits (up to 10 s), new writes to from_jnts queue behind it.

### Migration numbers (2.56 M rows, warm)

- Column (INSTANT) + index (INPLACE, LOCK=NONE): **7.5 s**, with a probe doing 10 single-row updates and 10 inserts a second beside it: 76 updates averaging 2.3 ms (max 7.3 ms) during the build, against 2.5 ms (max 7.9 ms) outside it; inserts 0.6 ms during vs 0.7 ms outside. The index alone: **7.1 s**.
- **Index size: 180 MB** (`idx_from_jnts_rts_cover`), next to `idx_from_jnts_submission_time` at 109 MB. All indexes: 829 → 1,016 MB.

### What is not done yet

- The full suite (base and head). A single-process run of the base suite ran out of PHP's 1 GB memory in a zipstream test. I'll use the two-process, `memory_limit=-1` method of specs 355/356, with base in a detached checkout of be241b74.
- Push of the branch; removing the container.
- The rest of this result (What shipped, Evidence per item, Story changes, Merge danger) in final form. The numbers above are their content.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

Given by the reviewer on the plan (2026-12-06):

| Q | Ruling | Done |
|---|---|---|
| Q1 | VIRTUAL `rts_flags` plus `idx_from_jnts_rts_cover`, as planned | yes |
| Q2 | keep `idx_from_jnts_submission_time` | kept; the migration never touches it (tested on SQLite and MySQL) |
| Q3 | cap at 93 days, lower it if 3 busy months aren't well under 60 s; state the final number | see Evidence 3 |
| Q4 | cap only, no `MAX_EXECUTION_TIME` | no time limit added |
| Q5 | keep the SQL as is (no `ORDER BY`); note the same-second edge | see "Row order" below |
| Q6 | throwaway `mysql:8.4` container from the local image, 127.0.0.1 only, removed at the end; phpunit with `PERF_357`/`PERF_DB_*` pointing only at it | done that way |

## Merge danger

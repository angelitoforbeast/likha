# Result: spec 350, /jnt/status-summary answers well under a minute

**Status: built and tested. Nothing was pushed or released.**
**Date:** 2026-12-02
**Branch:** `fix/350-jnt-status-summary-faster`, from `2de0d30e`. Commits: `e845fd1a` (spec), `289ceb60` (code and tests), and this result.

## In short

- **On a full-size copy (2,538,690 ids), the page went from 9.9 s to 1.8 s (−82%), with the same view data and HTML.** Its two details endpoints went from 4.9 s to 1.4 s each.
- **Almost all of the base time is the database (96%).** Each of the two loops spends ~4.5 s on its first chunk, walking PRIMARY from id 1 to the window. All the PHP together is ~0.4 s, the view 0.03 s.
- **Two changes:** every status-summary query over `status_logs` gets an id range (S-350.2), and the RTS loop is folded into the main loop (S-350.3). Nothing new: no table, migration, cache, job, route or setting. No FORCE INDEX. The view isn't changed.
- **A third change was tried and taken out:** a faster `hasForReturnBefore`. It saved 15 ms of 59 ms. That's too little for the risk, see S-350.3.
- **Live estimate (not measured):** a single request goes from ~8 s to ~2 to 3 s. The live average of 24.1 s would become about 4.5 to 6 s, and the max of 47.9 s about 9 to 12 s.

## How it was measured

- **Database:** a throwaway MySQL 8.0.42 that was already installed here (`mysqld --initialize-insecure` in a scratch folder, port 3350, localhost only, 1.5 GB buffer pool, no binlog). Nothing was downloaded. No live server was touched.
- **Data:** `tests/Feature/Jnt/StatusSummaryFixture.php`, made-up and seeded, **at full size (not scaled)**. It has ids 1 to 2,538,690, and the 60-day window holds 438,779 rows (live: 441,227). For 2026-12-01, **46,960 rows match the date (live 42,719), with ~445 bytes of status_logs each (live ~509) and 4.7 log entries.** The main loop took 47 chunks (live 43), the RTS loop 8 (live 9).
  - The rows have In Transit day by day, Delivering, Delivered, For Return/RTS (also as `RTS`, `FOR RETURN `, `For  Return`), Returned, Problematic Processing, and For Return then Delivered.
  - Odd data comes at low rates: duplicate entries, swapped entries, a missing batch_at, a date-only batch_at, empty/invalid JSON, blank waybills, and odd provinces.
  - Ids follow submission_time with up to 20 h of jitter, so ids at the window's start aren't in order.
  - The schema has every from_jnts column and the spec's 9 indexes. macro_output has one row per window waybill, as the migrations leave it.
  - The table is 2.7 GB of data and 0.8 GB of indexes, so **it doesn't fit the 1.5 GB buffer pool**. The live pool size isn't known.
- **The profile:** `tests/Feature/Jnt/StatusSummaryPerfTest.php` (skipped unless `PERF_350=1` and every `PERF_DB_*` is set, with the same guard as `ReturnedQueryPerfTest`).
  - It runs base (`Legacy/StatusSummaryBefore350.php`, a verbatim copy of base lines 16–948) and head in turns. There's 1 uncounted run, then 3 counted ones, and base and head alternate going first. Every value is **average / max**.
  - Each query's time comes from Laravel's query events. "PHP after X" is the time between the end of query X and the start of the next one, and the view is timed by `render()`.
  - Each run also checks that base and head give **identical** view data (`assertSame`), here on full-size MySQL.
- The machine runs PHP 8.4.16 (Herd) on a Core Ultra 9 275HX. **These aren't live times.**

## S-350.1 Profile of the base (full size, date 2026-12-01, ms, average / max of 3)

| Part | Base | Head |
|---|---|---|
| id range query (new) | – | 52.8 / 54.6 |
| Main loop, first query (walks PRIMARY to the window) | **4,432.0 / 4,435.6** | 949.8 / 971.5 |
| Main loop, other 46 queries | 253.7 / 255.1 | 440.5 / 444.1 |
| Main loop, PHP | 257.6 / 260.4 | 281.3 / 284.3 (now includes the RTS work) |
| Delivered times query | 11.0 / 11.8 | 11.0 / 11.7 |
| PHP after it (bucketing by Carbon) | 9.5 / 10.0 | 9.3 / 9.7 |
| Schema lookups for macro_output (2 queries) | 1.7 / 2.0 | 1.6 / 2.1 |
| PHP after them (in-transit regions; the macro lookup is skipped) | 7.8 / 8.5 | 7.6 / 8.0 |
| Delivered rows query (RTS table) | 11.2 / 11.9 | 10.7 / 11.0 |
| PHP after it (base: delivered groups; head: also the merge of RTS hits) | 2.4 / 3.1 | 10.0 / 10.8 |
| RTS loop, first query (walks PRIMARY to the window) | **4,492.9 / 4,518.7** | – (gone) |
| RTS loop, other 7 queries | 337.2 / 348.6 | – |
| RTS loop, PHP | 73.6 / 78.1 | – |
| View render | 30.7 / 31.1 | 31.1 / 31.9 |
| **Total** | **9,921.5 / 9,946.8** | **1,806.2 / 1,832.6** |

So, **base: database 9.55 s (96%), PHP 0.35 s, view 0.03 s.**

**Inside the main loop's PHP** (`test_php_parts_of_the_main_loop`, the base code with a clock around each step, on the 46,960 rows in memory, ms, average / max of 3):

| Step | Time |
|---|---|
| `json_decode` | 145.1 / 149.9 (live measured 130 ms for 42,719 rows: the same) |
| Day filter + `usort` | 28.6 / 29.9 |
| Day logs with base helpers (`hasForReturnBefore` 10,836 calls, `isForReturnStatus` 112,499 calls) | 59.4 / 62.1 |
| The same with a faster helper (tried, not kept) | 44.6 / 46.7 |

Per row, the helpers take 0.6 µs at 1–3 log entries, 1.3 µs at 4–6, and 2.3 µs at 7–10 and at 11+. That grows with the entries, but it's tiny.

**Other requests** (ms, average / max of 3):

| Request | Base | Head |
|---|---|---|
| Details, in_transit, the busiest batch (1 query, no chunks) | 4,896.1 / 4,961.5. The query is 4,718 / 4,776 (a full table scan) | 1,368.7 / 1,384.0. The query is 1,144.8 / 1,154.6, and the range 53.9 / 57.1 |
| RTS details, for_return, the biggest group | 4,876.2 / 4,914.1. The first chunk is 4,533.6 / 4,576.5 | 1,389.5 / 1,407.2. The first chunk is 981.1 / 999.9 |
| The page for 2026-11-01 (30 days earlier) | 10,640.0 / 11,024.7 | 2,162.1 / 2,232.8 |

**What grows fastest with rows:** I ran the same profile on a quarter-size copy (634,672 ids, 1.5 GB pool, so it fits).

| Part (ms average) | ¼ size | full | Growth for 4× rows |
|---|---|---|---|
| Base: each loop's first query | 557 / 562 | 4,432 / 4,493 | **×8** |
| Base: main loop PHP | 65.5 | 257.6 | ×3.9 |
| Base: page total | 1,322 | 9,922 | ×7.5 |
| Head: main loop first query | 293.6 | 949.8 | ×3.2 |
| Head: page total | 489 | 1,806 | ×3.7 |

**The first-chunk walk grows fastest.** It reads every row before the window, so it grows with the whole table every day, whatever the date's activity. Once the table no longer fits the buffer pool, it grows faster than the rows (×8 here). Everything else grows with the window's rows, about linearly.

## Where the live time goes (the 3 to 6 times)

- **Not the PHP of this page.** Here all its PHP is 0.35 s against 9.6 s of database work, and live's `json_decode` (0.13 s) matches mine (0.145 s). For the PHP to explain 16 s, the live CPU would have to be ~40× slower.
- **Probably several requests at once, all scanning the whole table.** Each base request reads ~2 × 2.1 M rows of PRIMARY. A request that hit 504 or 499 keeps running in PHP and MySQL after nginx gives up. With **mysqld held to 2 cores** (to stand in for a small server):

  | Requests at once | Base, each | Head, each |
  |---|---|---|
  | 1 | 10.5 s | 2.1 s |
  | 3 | 11.5 to 12.4 s | 1.9 to 3.0 s |
  | 6 | 17.6 to 19.5 s | 2.4 to 5.4 s |

  On all 24 cores, 6 at once took 11.3 to 11.8 s (base) and 2.2 to 2.3 s (head).
- **A buffer pool smaller than the table** makes each walk read from disk, and concurrent walks push each other's pages out.
- **These are measured on this PC only.** The live server's cores, buffer pool and concurrent load are not known. A read-only check of `innodb_buffer_pool_size`, the from_jnts size and the slow query log on the live server would settle it.

## S-350.2 The id range, and why no row is lost

`statusSummaryIdRange($from, $to)` runs `SELECT MIN(id) AS lo, MAX(id) AS hi FROM from_jnts WHERE submission_time BETWEEN ? AND ?`. It takes 53 ms at full size: an index-only range scan, which MySQL ran as a skip scan on `(sender_norm, submission_time)`. Every status-summary query over `status_logs` gets `id BETWEEN lo AND hi`:

- the main loop
- the RTS details for_return loop
- the details candidates query

If the window has no rows, those queries are skipped. Their base result was empty too.

**Safety:** every one of those queries has exactly the same `submission_time BETWEEN windowStart AND windowEnd` condition, with the same values. So every row they can return is one of the rows `MIN`/`MAX` is taken over, and it has `lo ≤ id ≤ hi`. This holds whatever the order of ids and submission_time. Nothing assumes ids are monotonic, so the bound doesn't need a margin. An old row with a high id, or a new row with a low id, only makes the range wider (slower), never wrong.

- `test_ids_out_of_submission_order_lose_no_row`:
  - id 1 has a new submission (Dec 1), id 950 is at exactly the window start, id 900 is an old one (May), and ids 100–104 are older ones.
  - All three window rows are counted, and the main query is sent `id between 1 and 950`.
  - The page and all details are the same as base.
- `test_the_id_range_also_drops_rows_past_the_window` checks the upper bound (range 10..10).

**The plan on MySQL (EXPLAIN, full size):**

| Query | Plan |
|---|---|
| Base main loop chunk | `index` on PRIMARY, the walk from id 1 |
| Base details candidates | `ALL`, a full table scan (in id order) |
| Head with the range | `range` on PRIMARY, from `lo` |

**One thing not covered:** rows inserted *during* a request (an import at that moment), with an id above `hi`, aren't read. Base might have read them if they arrived before its loop got there. Both were already non-atomic across chunks.

## S-350.3 The biggest remaining cost, and what changed

After the range, the RTS loop was the biggest part left that could go. With a range it would still cost ~1.4 s: the RTS-details loop, which has the identical WHERE, measured 981 ms + 344 ms of queries, and the page's RTS loop PHP is 74 ms.

**The change:** the main loop selects `sender`, `item_name` and a flag, `CASE WHEN (status_logs LIKE '%For Return%' OR … '%rts%') THEN 1 ELSE 0 END AS rts_match`.

- That is the RTS loop's own filter, worked out by the same database, with the same column and collation. That matters, because MySQL's LIKE isn't PHP's: `For\nReturn` or `For Return` in the raw JSON don't match it, but `isForReturnStatus` says yes after decoding.
- For rows with the flag set, the RTS loop's body runs **verbatim**, on the same decoded logs and sorted day logs.
- Hits are kept per group key, in first-hit order. Each keeps the first row's sender and item, the label as the original string, and the count.
- After the delivered rows, they're added to `$rtsAgg` in the order the old loop created its keys. That keeps the order of rows with equal volume (PHP's `usort` is stable) and string labels such as `"123"`.

**Measured saving: 1.94 s at full size** (the RTS loop's 4.90 s with no range, or ~1.4 s with a range). It costs **+187 ms** of main-loop query time (the flag and two more columns) and **+24 ms** of PHP.

**The id range itself** saved 3.48 s on the main loop's first query (4,432 → 950 ms) and the whole 4.49 s RTS first query.

**Tried and taken out:** I remembered the For Return answer per text and kept each row's For Return times once instead of walking all logs on every call. That saved **15 ms** (59.4 → 44.6 ms). It also needed a fallback for odd logs so errors stay the same, so I dropped it. `json_decode` (145 ms) is the biggest PHP step, and it's needed.

**What's left in head** (1.81 s):
- the main loop's first query, 0.95 s. It scans the window rows before the first row with a log on the date: rows with a log on a date are mostly the last ~2 weeks' submissions.
- the other chunks, 0.44 s
- PHP, 0.31 s
- the range, 0.05 s

Going lower would need a new index or table (stop point), so I didn't.

## What changed, per file

- `app/Http/Controllers/FromJntController.php`:
  - **`statusSummary`:** the id range on the main loop; the merged RTS work in that loop (flag, two columns, the verbatim RTS body, `$rtsHits`); and the merge of hits after the delivered rows instead of the second loop. The other parts are unchanged: the helpers, delivered queries, macro lookup, regions, totals and view data.
  - **`statusSummaryRtsDetails`:** the id range on its for_return loop.
  - **`statusSummaryDetails`:** the id range on the candidates query, plus `orderBy('id')`. Base had no ORDER BY, and MySQL gave id order because it scanned the table (EXPLAIN `ALL`). The range makes MySQL use PRIMARY, so the order stays id order, and `orderBy('id')` makes that explicit.
  - **New private `statusSummaryIdRange()`.**
  - Inputs and defaults are untouched.
- `tests/Feature/Jnt/Legacy/StatusSummaryBefore350.php`: a verbatim copy of the three base methods (checked with `diff` against `2de0d30e`).
- `tests/Feature/Jnt/StatusSummarySameOutputTest.php`: the comparison tests (below).
- `tests/Feature/Jnt/StatusSummaryFixture.php`: the made-up data generator.
- `tests/Feature/Jnt/StatusSummaryPerfTest.php`: the gated MySQL profile, the PHP steps, and one timed request for concurrency runs.
- The view and the routes are unchanged.

## S-350.4 and S-350.5 Comparison tests

`StatusSummarySameOutputTest` runs on SQLite in memory. Each check runs base (the copy) and head on the same data and asserts `assertSame` on the status, **the whole view data (order and types included)** and the rendered HTML.

| Test | What |
|---|---|
| `test_edge_rows_give_the_same_page_and_details` | ~70 edge rows (the list below), all 4 `rts_group` values, then **every** details link the page shows: delivering, in_transit, for_return and delivered (with its range) for every batch, and delivered and for_return for every RTS row in the 3 modes. It also checks that the data reaches every part (batches, all totals, the RTS rows and all 3 regions) |
| `test_edge_rows_on_other_dates` | The same, for the day before, the day after, exactly the window start, a day outside it, an old date and a future date |
| `test_generated_rows_give_the_same_page_on_many_dates` | 4,000 generated rows with 20× the odd-data rates, 13 dates × 3 modes |
| `test_generated_rows_give_the_same_details` | 2,500 other generated rows: the page and every details link on 2 dates |
| `test_the_macro_province_lookup_gives_the_same_breakdown` | macro_output with a `jnt_mailno` column (so the lookup runs): missing, blank, odd, padded and duplicate macro rows |
| `test_dates_with_no_rows_and_an_empty_table` | Both cases, for the page and both details endpoints |
| `test_an_array_in_a_log_fails_the_same_way` | An array in batch_at, to or from: base and head throw the same error |
| `test_ids_out_of_submission_order_lose_no_row` | S-350.2, above |
| `test_the_id_range_also_drops_rows_past_the_window` | S-350.2, above |
| `test_the_default_date_is_today_in_manila_and_inputs_are_handled_the_same` | S-350.5: the default is today in Manila (16:30 UTC → the next day), and a blank date. Odd dates (`2026-12-1`, `12/01/2026`, a time, `%`, `_`) and odd `rts_group` values (blank, `SENDER`, a quote). 7 details inputs and 10 RTS-details inputs, missing or invalid. Each gives the same output or the same error |

**Edge rows:**
- logs out of order
- duplicate entries, and the same waybill in two rows
- a For Return before, on and after the date
- Returned after For Return, two For Returns at the same time, and Delivering after a For Return
- `RTS`, `rts`, `FOR  RETURN`, `Not for return`, `Return to sender`, and escaped For Return text the LIKE doesn't see
- a missing, empty or date-only batch_at, a number as batch_at, and non-array entries
- `''`, `[]`, `{}`, `null`, `"x"`, cut and invalid JSON, and a NULL status_logs
- blank, spaces-only and NULL waybills
- 9 odd provinces
- rows at exactly the window start, at end of day, and one second outside each, plus a NULL submission_time
- numeric group names (`"123"`, `"007"`)
- batch times not in `Y-m-d H:i:s` form
- signingtime on the day's edges, the next day, `Undelivered` and `Returned`

**Results:**
- **Head:** 10 tests, 1,290 assertions, all pass.
- **Base:** the same file passes 8 of 10. Only the two id-range tests fail, because they check that the query uses the range.
- **Full-size MySQL:** the perf test also asserts identical view data for the page, the page 30 days earlier and both details endpoints, on every run.

**The SQLite test table has no submission_time index,** so SQLite reads the base details query in id order, as MySQL does. With the index, SQLite listed it in submission_time order. That isn't what MySQL does on this data.

## Deliberate breaks (one at a time, in a scratch git worktree with its own vendor copy, restored after each)

| # | Break | Caught by |
|---|---|---|
| B1 | Range lower bound one too high (`MIN(id)+1`) | 5 tests, incl. the id-order test |
| B2 | Range upper bound one too low | 6 tests |
| B3 | Lower bound = id of the earliest submission (assumes id order) | 5 tests, incl. the id-order test |
| B4 | A one-row window treated as empty | 2 tests |
| B5 | Main loop window ends at the start of the day | 8 tests |
| B6 | RTS flag ignored (every row checked) | 3 tests (the escaped For Return rows) |
| B7 | RTS flag uses `%Return%` | 3 tests |
| B8 | RTS hit without the "first ever For Return" check | 3 tests |
| B9 | RTS hits counted once per group | 5 tests |
| B10 | RTS groups added in reverse order | 6 tests (equal volumes keep their order) |
| B11 | RTS label taken from the array key (int for `"123"`) | `test_edge_rows_give_the_same_page_and_details` |
| B12 | RTS row sender/item taken from the group key instead of the hit row | 7 tests |
| B13 | Details range starts one id late | 2 tests |
| B14 | RTS details range starts one id late | `test_ids_out_of_submission_order_lose_no_row` |
| B15 | Details listed newest id first | 3 tests |

**All 15 were caught.** The unbroken scratch copy passes (10 tests). The runner is a scratch script, not in the repo.

## Tests

| Run (Herd PHP 8.4.16, one file at a time) | Result |
|---|---|
| `tests/Feature/Jnt/JntCheckerLettersTest.php` | OK (21 tests, 64,245 assertions) |
| `tests/Feature/Jnt/JntCheckerTest.php` | OK (21 tests, 212 assertions) |
| `tests/Feature/Jnt/JntHoldHeadingTest.php` | OK (3 tests, 9 assertions) |
| `tests/Feature/Jnt/JntLabelsAheadTest.php` | OK (18 tests, 131 assertions) |
| `tests/Feature/Jnt/JntQueuesTest.php` | OK (12 tests, 56 assertions) |
| `tests/Feature/Jnt/JntTrackSyncAutoTest.php` | OK (20 tests, 105 assertions) |
| `tests/Feature/Jnt/JntUploadAccessTest.php` | OK (14 tests, 82 assertions) |
| `tests/Feature/Jnt/StatusSummarySameOutputTest.php` (new) | OK (10 tests, 1,290 assertions) |
| `tests/Feature/Jnt/StatusSummaryPerfTest.php` (new, gated) | 3 skipped without `PERF_350`. It passed with it on MySQL, at full and quarter size |
| No other test uses FromJntController or these routes | (searched `tests/`) |
| Full suite (on `289ceb60`) | **8,307 tests, 273,532 assertions: 3 failures, 18 skipped, no new failures.** The 3 are the known base failures: `ExampleTest` (302 instead of 200), `ItemTableFitScriptTest` (0 instead of 45) and `SharedPagesBasePinTest` for `/owner/private` only. The 18 skipped are the usual ~15 plus the 3 gated `StatusSummaryPerfTest` tests |

## Live estimate (an estimate, not measured)

**From the live numbers** (database 7.7 s: main loop 3.72 s, of which the first chunk is 3.2 s; RTS loop 3.91 s; others 0.1 s), with my measured ratios:

| Part | Live estimate | How |
|---|---|---|
| id range | ~0.05–0.1 s | – |
| Main loop, first chunk | ~0.7 s | 3.2 s × 950/4,432 |
| Main loop, other chunks | ~0.9 s | 0.52 s × 1.73: the flag and two columns |
| RTS loop | 0 | – |
| Others | 0.1 s | unchanged |
| **Database** | **~1.8 s instead of 7.7 s** | – |
| PHP and view | ~0.3 s here | up to ~1 s if the live CPU is 3× slower |

- **A single request on live: about 2 to 3 s instead of ~8 s.**
- **With the live load:** the requests averaged 24.1 s, or 3.1× the database time. If that factor stays, the average would be **~5 to 6 s**, and the 47.9 s max about **11 to 12 s**. The same ratio as here (head/base 18%) gives 4.4 s and 8.7 s.
- **It's probably better than that.** Each request reads ~0.4 M window rows instead of ~2 × 2.1 M, so concurrent requests slow each other far less. Here, 6 at once on 2 cores took 2.4 to 5.4 s each, against 17.6 to 19.5 s for base.
- **Well under nginx's 60 s.**

## Left open

1. **Not released.** Both sites need it: Incepxion's live `fe345487` has the same controller and views for this page.
2. **The live plan isn't checked.** A read-only `EXPLAIN` of the head main query on live would confirm `range` on PRIMARY. Likewise, `innodb_buffer_pool_size` and the from_jnts size would tell whether the walk reads from disk.
3. **The macro province lookup never runs on a schema built by the migrations,** because macro_output's waybill column is `waybill`, which isn't one of the names it looks for. If live has a `jnt_mailno`-type column, the lookup runs. Whether that column has an index then matters, and I didn't measure that. `SHOW COLUMNS FROM macro_output` on live would answer it. The behaviour is unchanged either way.
4. **The details list order is now always by id.** That's the order base gave on MySQL when it scanned the table, as EXPLAIN shows for current data. For a much older date, where MySQL might have used the submission_time index, base would have listed by submission_time. The rows and counts are the same either way.
5. **If two different bad rows would both fail the request,** the error raised first can differ. For example, an array in a log seen only by the old RTS loop, plus a batch time that Carbon can't read. Both versions fail with a 500, as before.
6. **The throwaway MySQL (port 3350) is stopped. Its data is still in my scratch folder,** and isn't part of the repo. The scratch worktree for the breaks was removed.

# After QA

QA found no wrong output and no lost row. It found two test gaps. Both are closed by tests only; the controller didn't change.

## The two test gaps

1. **No test put the window's highest id at exactly 23:59:59 of the window end.** QA's scratch test caught three breaks mine missed.

   **New test:** `test_the_highest_window_id_at_the_last_second_of_the_window_is_kept`.
   - id 1 is submitted at 09:00 and id 2 at 23:59:59, both For Return. id 3 is at 00:00:00 the next day, just past the window.
   - The page counts both window rows and not id 3, and its main query is sent `id between 1 and 2`.
   - The details for_return and in_transit lists, and the RTS details for that group, all list the 23:59:59 row.
   - The page and every details link are the same as base.
2. **Nothing checked the SQL of the details query.** New test `test_the_details_list_is_read_in_id_order`: its list query has `"id" between ? and ?` and ends with `order by "id" asc`.

**The breaks, one at a time in a scratch git worktree with its own vendor copy, each run against the test file before QA and the one now:**

| # | Break | Before QA | Now |
|---|---|---|---|
| W1 | Main range end 1 s early | not caught | caught (`test_the_highest_window_id_…`) |
| W2 | Details range end 1 s early | not caught | caught (same test) |
| W3 | Range end exclusive (`< $to`) | not caught | caught (same test) |
| W4 | RTS-details range end 1 s early | not caught | caught (same test) |
| W5 | Details query without `orderBy('id')` | not caught | caught (`test_the_details_list_is_read_in_id_order`) |

`StatusSummarySameOutputTest` now has **12 tests and 1,377 assertions, all passing**. Together with B1–B15 above, that makes 20 breaks, all caught.

## Live check (read-only, done by the coordinator)

- **The buffer pool is 24 GB on both sites,** so from_jnts fits in memory. My local copy used 1.5 GB and didn't fit, which is why its base walk grew ×8 for 4× the rows. Live doesn't have that effect.
- **The id-bounded first chunk:**

  | Site | First chunk with the id range | Before (from id 1) |
  |---|---|---|
  | Incepxion, warm | ~1.8 s | ~3.2 s |
  | Incepxion, cold (once) | 13 s | – |
  | Likha | 0.84 s | – |

- **macro_output has a `waybill` column (indexed) and no `jnt_mailno`.** So the page's macro province lookup never runs on live, and the in-transit regions come from from_jnts' own province, as before. Item 3 of "Left open" is answered.

## Updated live estimate (an estimate, not measured)

**The database part of one Incepxion request is ~2.3 to 2.5 s warm, instead of ~7.7 s.** It's made of:
- the id range, ~0.05 to 0.1 s
- the bounded first chunk, ~1.8 s
- the other chunks, ~0.5 to 0.9 s. The flag and two more columns cost ~1.7× the old 0.52 s here.
- the other queries, ~0.1 s

The RTS loop is gone. **A cold first run can still be ~13 s or more**, because that first chunk then reads the window's pages from disk. That's still well under 60 s. With PHP and the view, a warm request should take about 3 s, and the load from several staff opening it at once drops by about the same factor.

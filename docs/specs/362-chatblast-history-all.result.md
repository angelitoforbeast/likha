# Result: spec 362, Chatblast History answers for "All" pages without a gateway timeout

**Branch:** `fix/362-chatblast-history-all` from `origin/main` 9ac409c6. Not merged, no PR, nothing deployed, no server touched.

## Plan (as sent before building) and what changed in the build

The plan: split the History filter by date column (`status = 'sent'` on `sent_at`, the other History statuses as an
explicit list on `updated_at`); counts as two grouped queries added in PHP; rows as `UNION ALL` for the Sent chip;
indexes `(status, sent_at)` and `(status, updated_at)`; a covering count index only if the numbers showed it was needed.

They showed it, so the build differs from the plan in three places (all measured below, "First try"):

1. **Covering indexes instead of narrow ones.** With `(status, sent_at)` / `(status, updated_at)`, MySQL did a row
   lookup for every counted row, and for 7 days or more it went back to a full table scan: cold, the new count read
   3.6 GB from disk for 7 and 31 days, the same as the old one. The indexes are now
   `(status, sent_at, id, kind, page_name)` and `(status, updated_at, id, kind, page_name)`: the counts read the index
   alone (`GROUP BY status, kind, page_name`), and `id` right after the date keeps, for one status, the `date DESC,
   id DESC` order of the list, so a page of rows reads only its first entries backwards.
2. **Rows: one part per status.** The Failed chip is two statuses (`failed`, `field_mismatch`); in one query MySQL
   fetched and sorted every row it matched (cold, 31 days: 1 GB and 13 s with the live indexes, 350 MB and 5 s with
   the first try's). Each status
   is now its own part in index order, merged with `UNION ALL` (each part limited to offset + 100, ordered and cut
   once more outside). Same page, same order.
3. **`FORCE INDEX` on the counts with Page = All (MySQL only, and only when the index exists).** For 31 days MySQL's
   estimate sent the sent count to `(status, created_at)` with a row lookup per row (~1 s warm) although the covering
   index was there; forced, it reads the index alone (0.26 s warm, 0.57 s cold). With a page picked, MySQL chooses
   (it takes `(page_name, status, date)`, the narrower range). Spec 357 needed the same kind of hint (its R2).

**Redundant indexes:** none of the existing indexes becomes redundant, and none is dropped. No existing index starts
with the new indexes' columns; `sent_at` alone, `status_created_at`, and the `page_name_*` indexes serve other queries
(the sending state's last-hour count, the build and sender paths, and History with one page, which still uses
`page_name_status_sent_at` / `page_name_status_updated_at`).

## What changed

| File | Change |
|---|---|
| `app/Services/ChatblastHistory.php` (new) | The History queries: `queries()` one per date column, `grouped()` / `countQueries()` the counts (with the index hint), `rows()` / `rowsQuery()` one part per status, `UNION ALL` read as a derived table so the returned columns are exactly the old ones. |
| `app/Http/Controllers/ChatblastController.php` | `list()` uses `historyOf($request)` for the History count and rows; `retryFailed()` uses the same filter (one `updated_at` query, same rows); `filtered()` keeps only the To send view (unchanged behaviour); `ordered()` moved into the service. The `light=1` poll still runs no count. Validation, the 92-day cap, chips, totals and paging are untouched. |
| `database/migrations/2026_12_08_362000_add_history_indexes_to_botcake_messages.php` (new) | The two indexes, the 357 pattern: `ALTER TABLE … ADD INDEX …, ALGORITHM=INPLACE, LOCK=NONE` via `DB::statement`, session `lock_wait_timeout = 10` (put back after), skip when an index of that name **or any index with the same columns in the same order** exists (information_schema), key size checked on the live column types (refuses a TEXT column or a key over 3072 bytes, with the reason), `down()` drops only these names; SQLite/pgsql `CREATE INDEX IF NOT EXISTS` / `DROP INDEX IF EXISTS`. |
| `tests/Feature/Chatblast/Legacy/ChatblastHistoryBefore362.php` (new) | The base History queries, copied (the old side of the comparison). |
| `tests/Feature/Chatblast/Support/HistoryFixture362.php` (new) | The comparison fixture and filter list. |
| `tests/Feature/Chatblast/ChatblastHistoryAllPagesTest.php` (new) | CH1 E / CH2 (SQLite, normal suite). |
| `tests/Feature/Chatblast/ChatblastHistoryIndexMigrationTest.php` (new) | The migration on SQLite. |
| `tests/Feature/Chatblast/ChatblastHistoryPerfTest.php` (new) | MySQL only, opt-in (`PERF_362=1` and every `PERF_DB_*`, behind the `ReturnedQueryPerfTest::perfTarget` guard): same output on MySQL, migration checks, timing, EXPLAIN, cold runs. Skipped in the normal suite. |
| `docs/specs/362-timing.json` (new) | Every measurement below, raw. |

## Evidence per done-when item

### 1. Feature tests (CH1 with the old-vs-new regression test, CH2) pass; the full suite adds no new failures

**Identical results, old vs new side by side** (`ChatblastHistoryAllPagesTest`, SQLite, 5 tests, 2,843 assertions, pass):

- Fixture: 2,772 rows. Every History status (`sent`, `unknown`, `failed`, `field_mismatch`, `skipped`, `no_psid`,
  `no_config`) and two outside History (`ready`, `queued`), each with `sent_at` and `updated_at` at every position
  around the range edges (one second before the start, the start, the middle, the end, one second after, NULL), so
  rows are in the range by one date column and out of it by the other. Four copies over three pages (one non-ASCII)
  and three sequences (broadcast among them), shared timestamps (the `id` tie-break is used), fb_name with NULL, `%`
  and `_`; 180 more sent/unknown rows interleaved so each part of the Sent union has more than a page of rows.
- Filters (457 list calls): six ranges (3 days, one day, default today, from after to, over 92 days so capped, a bad
  date) × every chip (and a bogus one) × page (All, two pages, an unknown page) × sequence; each page × sequence alone
  (the grouped counts cell by cell); search (prefix, exact waybill, `%`, `_`, padded, no match); pages 2–5 and bad
  `p` values.
- Compared each time: `counts`, `total`, `page`, and the listed rows' ids **in order**; the grouped rows (status,
  sequence, page, n) cell by cell; and the ids Retry failed hands to the sender.
- **The same comparison on MySQL 8.4** (`ChatblastHistoryPerfTest::test_same_output_and_migration_on_mysql`, 1,392
  assertions, pass), without the new indexes, with them, and after down/up, on the fixture plus 60,000 older rows.
- **The tests catch a wrong split** (each break made in the final code, the tests run, the code restored): each part
  limited to 100 instead of offset + 100 → 1 test fails (page 2 of the Sent chip); `unknown` left out of the
  updated_at side → 2 fail; the start of the updated_at range made exclusive → 3 fail. (The first fixture had no part
  with more than 100 rows and missed the paging break; the 180 extra rows were added for that.)
- Structure (`test_CH1_each_history_query_reads_one_date_column_with_an_explicit_status_list`): no History query uses
  `<>`, and no query part reads both date columns.
- `light=1` (`test_the_light_poll_runs_no_count`): no `GROUP BY` query; the rows are still read; `counts`/`total` null.
- CH2 (one page): covered by the same comparisons with a page picked; timing below (one page is as fast as before or
  faster in every case).

**Full suite, base 9ac409c6 against this branch (code commit 6927427e), `vendor/bin/phpunit`, junit logs compared test by test:**

| | Tests | Failures + errors | Skipped |
|---|---|---|---|
| Base 9ac409c6 | 8,768 | 28 | 23 |
| This branch | 8,779 | 28 | 27 |

The 28 are **the same tests on both** (no test fails on one side only): the three known (`ExampleTest`,
`ItemTableFitScriptTest`, `SharedPagesBasePinTest`) and 25 in `SpeedPrewarmTest` (10), `ResponseSpeedTest` (10),
`SpeedMemoryTest` (4) and `SpeedPrecomputedTest` (1). Those four files pass when run on their own, on base (66
tests) and on this branch (with the new migration tests, 68): they fail only inside a full run, on both sides alike,
so they are not from this change. **No new failures.** The 11 more tests are the 7 new SQLite tests and the 4 MySQL-only
ones of `ChatblastHistoryPerfTest`, which skip without `PERF_362` (hence 27 skipped against 23).

### 2. The migration is online, idempotent by index name, and has a working down()

- MySQL (in `test_same_output_and_migration_on_mysql`): an index of another name with the same five columns
  (as one added by hand on a server) → up adds only the other index; down leaves the hand-made one; up adds both;
  a second up does nothing; the session `lock_wait_timeout` is back to its old value afterwards; down, a second down,
  up again; a `page_name` widened to VARCHAR(740) (key 3,178 bytes) → up refuses with "over InnoDB's 3072-byte key
  limit" and adds nothing; back to VARCHAR(255) → up builds it.
- On the 1.15 M-row table, with a second process inserting and updating rows the whole time: the two indexes built in
  **4.5 s**; **270 writes went through, 0 errors**, slowest write 754 ms (the start and end of each build take a short
  metadata lock; on this laptop the slowest write also shares the disk with the build). A second up took 7 ms.
- SQLite (`ChatblastHistoryIndexMigrationTest`): up adds both with the right columns and nothing else, a second up
  does nothing, down removes only them, a second down is fine, up again; no table → nothing.

### 3. Local timing on 1,150,000 seeded rows: EXPLAIN before/after, timings

**Setup.** A throwaway MySQL **8.4.11** container from the local `mysql:8.4` image, bound to 127.0.0.1 only, removed at
the end; never the app's database, no server. `botcake_messages` with the live columns and the 12 live indexes the spec
lists. **1,150,000 rows** over 92 days (2026-09-08 → 2026-12-08), 12,500 a day over 250 pages and 6 sequences;
statuses: sent 70 %, unknown 3 %, failed 5 %, field_mismatch 1 %, skipped 8 %, no_psid 8 %, no_config 3 %, ready 1.5 %,
queued 0.5 %; sent 0–2 h after being built; 3 % of the other rows change again 1–5 days later; ~2.7 KB a row (text,
vars, a steps log), so the table is **3.6 GB data + 0.62 GB indexes** (live: 3.12 GB + 0.81 GB). "One page" is
`Shop Page 123` (~50 rows a day). "Today" is 2026-12-08.

**Two kinds of timing, because the table's size against the server's memory decides it:**

- *Warm*: 4.5 GB buffer pool, the whole table in memory, local NVMe. Median of 3 after one unmeasured run.
- *Cold*: one query on a server restarted just before it (empty buffer pool, the pool dump turned off; InnoDB reads
  with O_DIRECT, so the OS cache holds nothing either). MB = bytes InnoDB read from disk for that query.

Warm, the old All-pages count takes only 0.6–1.1 s here, so on this laptop it never reaches 60 s. Cold, it reads the
**whole table, 3.6 GB, every time** (4–5.4 s on a local NVMe). On a server where the table does not stay in memory
and disk reads are slower (RDS storage is far slower than a local NVMe, and there are concurrent queries), that full
read is what reaches the 15 s and 60 s limits in the spec. The new queries read 1–18 MB.

**The other chips were a second cause** (the spec asked to check them): cold, the old rows query of Failed, Skipped,
No PSID and No config reads **every row of that status ever stored** (via `status_created_at`, then a sort), whatever
the range: 7.5–17 s and 0.5–1.3 GB from disk, even for today. Their counts and rows each had to fit in the same 60 s.

**Cold, Page = All (one query each, ms / MB read from disk):**

| Query | Base (live indexes) | First try (narrow indexes) | This branch |
|---|---|---|---|
| Count, today | 5,198 ms / 3,596 MB | 652 ms / 46 MB | **48 ms / 1 MB** |
| Count, 7 days | 5,296 ms / 3,598 MB | 5,286 ms / 3,622 MB | **137 ms / 4 MB** |
| Count, 31 days | 4,804 ms / 3,596 MB | 6,026 ms / 3,624 MB | **570 ms / 18 MB** |
| Rows, Sent chip, today | 97 ms / 4 MB | – | – |
| Rows, Sent chip, 31 days | 57 ms / 4 MB | 126 ms / 6 MB | 93 ms / 6 MB |
| Rows, Failed chip, today | 13,135 ms / 1,032 MB | – | **68 ms / 4 MB** |
| Rows, Failed chip, 31 days | 13,345 ms / 1,032 MB | 5,018 ms / 349 MB | **67 ms / 4 MB** |
| Rows, Skipped chip, today | 16,909 ms / 1,320 MB | – | – |
| Rows, Skipped chip, 31 days | 17,253 ms / 1,320 MB | 43 ms / 2 MB | **43 ms / 2 MB** |
| Rows, No PSID chip, 31 days | 16,893 ms / 1,320 MB | – | **47 ms / 2 MB** |
| Rows, No config chip, 31 days | 7,484 ms / 546 MB | – | **42 ms / 2 MB** |

(Base: the old queries with only the live indexes; the 7-day count is from a run with the first try's indexes in
place, where the old count's plan is the same full scan. "–": not run. With the new indexes in place, the old rows
queries of the single-status chips would also use them; the old count would not, it stays a full scan.)

**Warm, ms, median of 3. Count = the chip counts (runs once per list, the same for every chip); Rows = the 100 rows
of that chip.** Base = the old queries on the live indexes; head = this branch with its indexes.

| Range | Page | Count base → head | Rows base → head: Sent / Failed / Skipped / No PSID / No config |
|---|---|---|---|
| today | All | 576 → **16.5** | 2.7→2.9 / 164→2.6 / 183→1.6 / 173→2.1 / 75→1.7 |
| 7 days | All | 652 → **65** | 2.6→9.4 / 170→3.1 / 185→1.8 / 184→2.9 / 85→2.0 |
| 31 days | All | 789 → **258** | 3.5→3.0 / 154→3.3 / 178→3.3 / 175→2.1 / 78→2.7 |
| 92 days (cap) | All | 1,112 → **744** | 3.3→3.1 / 187→3.9 / 208→2.6 / 198→4.1 / 81→2.3 |
| today | one page | 12.3 → 2.6 | 7.6→1.8 / 2.4→1.4 / 2.6→1.0 / 2.6→0.8 / 1.4→1.1 |
| 7 days | one page | 8.9 → 4.2 | 5.1→4.2 / 1.7→1.6 / 2.1→1.1 / 1.1→1.1 / 2.0→1.6 |
| 31 days | one page | 15.4 → 7.4 | 10.0→4.1 / 1.3→1.4 / 2.5→1.1 / 1.7→0.9 / 2.2→2.1 |
| 92 days (cap) | one page | 15.0 → 16.3 | 13.2→2.7 / 1.9→1.4 / 1.2→1.1 / 1.6→1.3 / 2.3→1.9 |

Base columns are from the run before the migration; head columns from the run after it (`docs/specs/362-timing.json`,
`final_covering_indexes.warm`). CH2: one page stays in the same few milliseconds (the 92-day count 15.0 → 16.3 ms is
run-to-run noise; its plan is the same `page_name_status_*` range as before). The first try's warm numbers (narrow
indexes, count 31 days 1,170 ms, 92 days 1,759 ms, Failed rows 31 days 56 ms) are in the JSON under
`first_try_narrow_indexes_status_date`.

**EXPLAIN, every chip, today / 7 / 31 days, Page = All and one page** (`test_explain_every_chip`, which also asserts
after the migration: no `type ALL` on botcake_messages, and with Page = All each count on its own new index with
"Using index"). The key, the estimated rows, and the rows actually read (the session's `Handler_read_*` counters, index
entries included: an index-only entry is far cheaper than a 2.7 KB row, which is why the cold MB above is the better
measure of cost). The count query is the same for every chip; it is repeated per row for completeness.

**Before** (base code, live indexes):

| Range / page / chip | Count query (base) | Rows query (base) | Rows read: count / rows |
|---|---|---|---|
| today · All · sent | ALL – ~920,100 | index sent_at ~175 (backward) | 1,164,196 / 461 |
| today · All · failed | ALL – ~920,100 | range status_created_at ~139,542 (filesort) | 1,164,212 / 69,002 |
| today · All · skipped | ALL – ~920,100 | ref status_created_at ~171,210 (filesort) | 1,164,212 / 92,001 |
| today · All · no_psid | ALL – ~920,100 | ref status_created_at ~153,868 (filesort) | 1,164,212 / 92,001 |
| today · All · no_config | ALL – ~920,100 | ref status_created_at ~59,914 (filesort) | 1,164,212 / 34,501 |
| today · one page · sent | range page_name_status_updated_at ~2,329 | range page_name_status_sent_at ~1,176 (filesort) | 2,393 / 1,178 |
| today · one page · failed | range page_name_status_updated_at ~2,329 | range page_name_status_sent_at ~2 (filesort) | 2,393 / 2 |
| today · one page · skipped | range page_name_status_updated_at ~2,329 | ref page_name_status_updated_at ~1 (backward) | 2,393 / 1 |
| today · one page · no_psid | range page_name_status_updated_at ~2,329 | ref page_name_status_updated_at ~1 (backward) | 2,393 / 1 |
| today · one page · no_config | range page_name_status_updated_at ~2,329 | range page_name_status_updated_at ~11 (backward) | 2,393 / 12 |
| 7 days · All · sent | ALL – ~920,100 | index sent_at ~175 (backward) | 1,237,671 / 477 |
| 7 days · All · failed | ALL – ~920,100 | range status_created_at ~139,542 (filesort) | 1,237,671 / 69,002 |
| 7 days · All · skipped | ALL – ~920,100 | ref status_created_at ~171,210 (filesort) | 1,237,671 / 92,001 |
| 7 days · All · no_psid | ALL – ~920,100 | ref status_created_at ~153,868 (filesort) | 1,237,671 / 92,001 |
| 7 days · All · no_config | ALL – ~920,100 | ref status_created_at ~59,914 (filesort) | 1,237,671 / 34,501 |
| 7 days · one page · sent | range page_name_status_sent_at ~2,479 | range page_name_status_sent_at ~1,325 (filesort) | 2,842 / 1,327 |
| 7 days · one page · failed | range page_name_status_sent_at ~2,479 | range page_name_status_sent_at ~2 (filesort) | 2,842 / 2 |
| 7 days · one page · skipped | range page_name_status_sent_at ~2,479 | ref page_name_status_updated_at ~1 (backward) | 2,842 / 1 |
| 7 days · one page · no_psid | range page_name_status_sent_at ~2,479 | ref page_name_status_updated_at ~1 (backward) | 2,842 / 1 |
| 7 days · one page · no_config | range page_name_status_sent_at ~2,479 | range page_name_status_updated_at ~88 (backward) | 2,842 / 89 |
| 31 days · All · sent | ALL – ~920,100 | index sent_at ~175 (backward) | 1,531,647 / 477 |
| 31 days · All · failed | ALL – ~920,100 | range status_created_at ~139,542 (filesort) | 1,531,647 / 69,002 |
| 31 days · All · skipped | ALL – ~920,100 | ref status_created_at ~171,210 (filesort) | 1,531,647 / 92,001 |
| 31 days · All · no_psid | ALL – ~920,100 | ref status_created_at ~153,868 (filesort) | 1,531,647 / 92,001 |
| 31 days · All · no_config | ALL – ~920,100 | ref status_created_at ~59,914 (filesort) | 1,531,647 / 34,501 |
| 31 days · one page · sent | range page_name_status_sent_at ~3,079 | range page_name_status_sent_at ~1,925 (filesort) | 4,642 / 1,927 |
| 31 days · one page · failed | range page_name_status_sent_at ~3,079 | range page_name_status_sent_at ~2 (filesort) | 4,642 / 2 |
| 31 days · one page · skipped | range page_name_status_sent_at ~3,079 | ref page_name_status_updated_at ~1 (backward) | 4,642 / 1 |
| 31 days · one page · no_psid | range page_name_status_sent_at ~3,079 | ref page_name_status_updated_at ~1 (backward) | 4,642 / 1 |
| 31 days · one page · no_config | range page_name_status_sent_at ~3,079 | range page_name_status_updated_at ~388 (backward) | 4,642 / 100 |

**After** (this branch, with its indexes):

| Range / page / chip | Count queries (sent_at; updated_at) | Rows query | Rows read: count / rows |
|---|---|---|---|
| today · All · sent | range history_sent ~16,534 (index only); range history_updated ~3,500 (index only) | range history_sent ~16,534 (backward) + range history_updated ~376 (filesort) | 26,088 / 778 |
| today · All · failed | range history_sent ~16,534 (index only); range history_updated ~3,500 (index only) | range history_updated ~611 (backward) + range history_updated ~126 (backward) | 26,088 / 501 |
| today · All · skipped | range history_sent ~16,534 (index only); range history_updated ~3,500 (index only) | range history_updated ~1,006 (backward) | 26,088 / 100 |
| today · All · no_psid | range history_sent ~16,534 (index only); range history_updated ~3,500 (index only) | range history_updated ~1,003 (backward) | 26,088 / 100 |
| today · All · no_config | range history_sent ~16,534 (index only); range history_updated ~3,500 (index only) | range history_updated ~378 (backward) | 26,088 / 100 |
| today · one page · sent | range page_name_status_sent_at ~26; range page_name_status_updated_at ~29 | range page_name_status_sent_at ~26 (backward) + range page_name_status_updated_at ~14 (filesort) | 120 / 123 |
| today · one page · failed | range page_name_status_sent_at ~26; range page_name_status_updated_at ~29 | ref page_name_status_updated_at ~1 (backward) + ref page_name_status_updated_at ~1 (backward) | 120 / 3 |
| today · one page · skipped | range page_name_status_sent_at ~26; range page_name_status_updated_at ~29 | ref page_name_status_updated_at ~1 (backward) | 120 / 1 |
| today · one page · no_psid | range page_name_status_sent_at ~26; range page_name_status_updated_at ~29 | ref page_name_status_updated_at ~1 (backward) | 120 / 1 |
| today · one page · no_config | range page_name_status_sent_at ~26; range page_name_status_updated_at ~29 | range page_name_status_updated_at ~11 (backward) | 120 / 12 |
| 7 days · All · sent | range history_sent ~122,724 (index only); range history_updated ~40,835 (index only) | range history_sent ~122,724 (backward) + range history_updated ~2,631 (filesort) | 173,006 / 3,033 |
| 7 days · All · failed | range history_sent ~122,724 (index only); range history_updated ~40,835 (index only) | range history_updated ~8,124 (backward) + range history_updated ~884 (backward) | 173,006 / 501 |
| 7 days · All · skipped | range history_sent ~122,724 (index only); range history_updated ~40,835 (index only) | range history_updated ~13,254 (backward) | 173,006 / 100 |
| 7 days · All · no_psid | range history_sent ~122,724 (index only); range history_updated ~40,835 (index only) | range history_updated ~13,318 (backward) | 173,006 / 100 |
| 7 days · All · no_config | range history_sent ~122,724 (index only); range history_updated ~40,835 (index only) | range history_updated ~2,624 (backward) | 173,006 / 100 |
| 7 days · one page · sent | range page_name_status_sent_at ~175; range page_name_status_updated_at ~179 | range page_name_status_sent_at ~175 (backward) + range page_name_status_updated_at ~87 (filesort) | 718 / 476 |
| 7 days · one page · failed | range page_name_status_sent_at ~175; range page_name_status_updated_at ~179 | ref page_name_status_updated_at ~1 (backward) + ref page_name_status_updated_at ~1 (backward) | 718 / 3 |
| 7 days · one page · skipped | range page_name_status_sent_at ~175; range page_name_status_updated_at ~179 | ref page_name_status_updated_at ~1 (backward) | 718 / 1 |
| 7 days · one page · no_psid | range page_name_status_sent_at ~175; range page_name_status_updated_at ~179 | ref page_name_status_updated_at ~1 (backward) | 718 / 1 |
| 7 days · one page · no_config | range page_name_status_sent_at ~175; range page_name_status_updated_at ~179 | range page_name_status_updated_at ~88 (backward) | 718 / 89 |
| 31 days · All · sent | range history_sent ~460,050 (index only); range history_updated ~218,608 (index only) | ref history_sent ~460,050 (backward) + range history_sent ~72,202 (backward) | 760,958 / 882 |
| 31 days · All · failed | range history_sent ~460,050 (index only); range history_updated ~218,608 (index only) | range history_updated ~40,066 (backward) + range history_updated ~7,160 (backward) | 760,958 / 501 |
| 31 days · All · skipped | range history_sent ~460,050 (index only); range history_updated ~218,608 (index only) | range history_updated ~63,244 (backward) | 760,958 / 100 |
| 31 days · All · no_psid | range history_sent ~460,050 (index only); range history_updated ~218,608 (index only) | range history_updated ~63,666 (backward) | 760,958 / 100 |
| 31 days · All · no_config | range history_sent ~460,050 (index only); range history_updated ~218,608 (index only) | range history_updated ~22,620 (backward) | 760,958 / 100 |
| 31 days · one page · sent | range page_name_status_sent_at ~775; range page_name_status_updated_at ~779 | range page_name_status_sent_at ~775 (backward) + range page_name_status_updated_at ~387 (filesort) | 3,118 / 789 |
| 31 days · one page · failed | range page_name_status_sent_at ~775; range page_name_status_updated_at ~779 | ref page_name_status_updated_at ~1 (backward) + ref page_name_status_updated_at ~1 (backward) | 3,118 / 3 |
| 31 days · one page · skipped | range page_name_status_sent_at ~775; range page_name_status_updated_at ~779 | ref page_name_status_updated_at ~1 (backward) | 3,118 / 1 |
| 31 days · one page · no_psid | range page_name_status_sent_at ~775; range page_name_status_updated_at ~779 | ref page_name_status_updated_at ~1 (backward) | 3,118 / 1 |
| 31 days · one page · no_config | range page_name_status_sent_at ~775; range page_name_status_updated_at ~779 | range page_name_status_updated_at ~388 (backward) | 3,118 / 100 |

Reading the tables: before, every All-pages count is `ALL` (full scan, ~1.2–1.5 M rows read), and every All-pages
non-Sent chip sorts all rows of that status (`filesort`, 35–92 k rows read for 100 shown). After, the counts are
index-only ranges on the new indexes; each rows part reads backwards in index order (`backward`) and stops after its
first entries (100–501 rows read). The only sort left is the `unknown` part of the Sent chip, which is ordered by
`sent_at` but selected by `updated_at` (3 % of rows; a few thousand index entries for a week, 93 ms cold for 31 days),
and the final sort of at most 2 × (offset + 100) merged rows.

### 4. This file. Merge danger below.

### 5. Branch pushed

Pushed to `origin/fix/362-chatblast-history-all`; no PR. The head is the commit that adds this file (its sha is reported to the reviewer). Commits: `af308381` spec, `a3d9ed09` code and tests, `6927427e` migration file name, then this result with `362-timing.json`.

## Index sizes and build time

| | Measured locally (1.15 M rows) | Live Incepxion (1.13 M rows, spec) | Live Likha |
|---|---|---|---|
| `botcake_messages_history_sent_index` | **61.7 MB** | ~60–100 MB | not measured |
| `botcake_messages_history_updated_index` | **62.7 MB** | ~60–100 MB | not measured |
| Build, both, writes running | **4.5 s** (warm pool, local NVMe) | estimate below | not measured |

- **Per row** each index is ~54 bytes here (status, a 4-byte timestamp, the 8-byte id, kind, page_name, row
  overhead). Live page names and sequence names may be longer than the seed's (13 and ≤ 11 characters), so the live
  size can be higher: each extra 10 characters of an average page name adds ~11 MB per index at 1.13 M rows. The
  upper estimate assumes ~30-character names.
- **Likha:** I don't know how many rows live Likha's `botcake_messages` has and did not look (no server access in this
  job). The sizes and the build time scale with the row count: about **55 MB per index per million rows** (more with
  longer page names), and the build about the time to read the table once per index.
- **Build time on live, an estimate, not a measurement:** building reads the whole table (the clustered index, 3.1 GB
  on Incepxion) once per index and sorts the entries. Here, with the table in memory, that took 4.5 s for both. If
  the table is not in memory, it is bounded by disk reads: at 50–200 MB/s that is roughly 15 s – 1 min per index, so
  **about 0.5–2 minutes for both on Incepxion**, less on a smaller Likha table.

## Incepxion

Incepxion is the second site from the spec (the 1.13 M-row table). Its latest release branch, `release/incx-361a`
(6e1bc1a6), has the same `ChatblastController`, `BotcakeMessage` model, `botcake_messages` migrations, `Broadcast`,
`ChatblastSender`, Chatblast view, routes, `phpunit.xml` and test base classes as base 9ac409c6, byte for byte. A
dry-run three-way merge of 9ac409c6..6927427e (the code of this branch) onto `release/incx-361a`
(`git merge-tree --write-tree --merge-base`, nothing written to that branch) is clean, and every other file in the
change is new. **The change applies there
unchanged and needs the same migration, which is the same indexes.** The timing above is at Incepxion's size.

## Merge danger

- **The migration builds two indexes on a live 1.1 M-row, ~3 GB table.** Online (`INPLACE`, `LOCK=NONE`): reads and
  writes go on during the build; locally 270 writes in 4.5 s went through with no error. MySQL takes a short metadata
  lock at the start and the end of each build; if a long query or an open transaction holds the table, the step waits
  at most 10 s (`lock_wait_timeout`) and **the migration fails instead of blocking the table**; run it again later
  (it skips what is done). Expected build time on Incepxion: 0.5–2 minutes for both (estimate above). Changes made
  during the build go to InnoDB's online log (128 MB default); the site's write rate is far below that.
- **Disk:** +~125 MB here (up to ~200 MB with longer page names) for Incepxion; the build also needs temporary sort
  space of about the index size.
- **Writes after the build:** 14 secondary indexes instead of 12. Every insert writes two more index entries; every
  update moves the row's entry in the `updated_at` index (Laravel sets `updated_at` on each save), and a change of
  `status` or `sent_at` also moves it in the `sent_at` index.
- **Other queries may now choose the new indexes.** Both start with `status`, so the optimizer may take them for other
  `botcake_messages` queries that filter on `status` (the sending state's last-hour sent count, the sender and build
  paths). For those they are an equal or narrower range than `status_created_at`; I did not profile each of them.
  The reviewer may want to watch the slow-query log after release.
- **Deploy order.** Either order works. Code without the indexes: no hint is added (the code checks information_schema
  first), the queries run as split queries on the old indexes, and History with Page = All is about as slow as today
  until the migration finishes. Indexes without the code: the old code does not use them.
- **One small extra query** per counted History list (not on the 4 s `light` poll): an information_schema lookup of
  the two index names, so the hint is never sent for an index that is not there.
- **Release needs the owner's yes for each exact commit;** this build does not release.

**Rollback:** revert the code commits first (`a3d9ed09`, and `6927427e` which only renames the migration file), then
drop the indexes (the code checks for them on every counted list, so dropping first is also safe; at worst one request
in flight at that instant fails):

```sql
SET SESSION lock_wait_timeout = 10;
ALTER TABLE botcake_messages DROP INDEX botcake_messages_history_sent_index, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE botcake_messages DROP INDEX botcake_messages_history_updated_index, ALGORITHM=INPLACE, LOCK=NONE;
```

or `php artisan migrate:rollback --step=1` when it is the last migration run (its `down()` does exactly that, and
drops nothing else). Dropping a secondary index is quick and online.

## Not done / follow-ups

- The search box (`q`) with Page = All still reads every row of the range (it needs `waybill` / `fb_name`, which are
  not in the new indexes): bounded by the range now instead of the whole table, but not index-only.
- The History page itself (`/chatblast/history`) lists the page names with `SELECT DISTINCT page_name … ORDER BY
  page_name` over the whole table on every load; not part of this spec, not measured.
- Not measured on a live server, and Likha's table size is unknown to me.

# 453 — result

## What changed
- `app/Http/Controllers/SummaryOverallController.php`, `data()`, the two-company (`$byId`) path only:
  - The MIN/MAX bounds read and the fixed id windows (`AND mo.id > ? AND mo.id <= ?`, one SELECT per `$moNormBatch` ids of
    the span) are gone, and so is the date-only clause that fed the bounds read.
  - The ids are now read by keyset paging over the matching rows:
    `SELECT mo.id FROM macro_output mo <date, page, company clauses> AND mo.id > ? ORDER BY mo.id LIMIT <$moNormBatch>`,
    cursor starting at 0, then the last id of each page; it stops on an empty page or a page shorter than the batch.
  - Each page is inserted into `_mo_norm` exactly as before (`INSERT ... SELECT ... WHERE mo.id IN (...)`). The company
    clause (`macro_output_pages`) is still read only in the plain id SELECT, never in CREATE ... SELECT / INSERT ... SELECT.
  - The cursor and all filter values are bound. The LIMIT is the code constant `$moNormBatch` cast to int and written
    into the SQL (it is never a request value; this avoids `LIMIT '2000'` under MySQL emulated prepares).
  - The comment above it describes the new way.
  - The one-company path (one CREATE ... SELECT) is unchanged.
- Tests:
  - New: `tests/Feature/Company/453/SummaryOverallIdBandsTest.php`, 5 tests. Orders sit in two id bands (around 10 and
    around 1,000,000,010). A DB::listen counter stops the request after 200 id reads, so the old walk fails fast instead
    of running for ages.
  - Changed: `tests/Feature/Company/368i/BeforeSecondCompanyTest.php`, the I3 test. It pinned the old window walk (one
    MIN/MAX read, the window bindings, no LIMIT). It now checks the same totals with a batch of 2, no bounds read, the
    cursor bindings `[0, 2nd id, 4th id]` over incepxion's 5 orders, and 3 inserts. It was renamed to
    `test_i3_summary_overall_reads_the_range_s_ids_in_pages_with_the_same_totals`.
- No migrations, indexes, routes or UI changed.

## Story 1: id SELECT counts, before and after
Test fixture: 7 matching incepxion orders (ids 10–12 and 1,000,000,010–1,000,000,013) plus 4 likha orders in the same bands.
- Before:
  - Batch 2000: one MIN/MAX read, then one id SELECT per 2000 ids of the span 10..1,000,000,023, which is about 500,001
    reads.
  - Batch 2: about 500 million reads.
  - In the test, the cap stopped it at 201 reads with a 500.
- After:
  - Batch 2000: 1 id SELECT.
  - Batch 2: 4 id SELECTs (ceil(7/2)), with cursors 0, 11, 1,000,000,010 and 1,000,000,012.
  - With 4 rows and a batch of 2 there are 3 reads: when the last page is full, one more empty read follows.
- Live estimate for the 30-day range (383,453 orders, ids 2,037,483..1,001,428,539):
  - Before: about 499,696 window SELECTs.
  - After: 192 id SELECTs (and 192 inserts, as before).

## Proof the new test fails on the old code
I ran `t453.sh tests/Feature/Company/453` with the controller at 54869df4. All 5 tests failed:
- 4 tests returned 500 after more than 200 id reads.
- The empty-range test expected 1 id read and the old code made 0.

The same 5 pass with the change.

## Test commands and counts
All commands ran through `t453.sh` (APP_BASE_PATH plus this worktree's bootstrap).

| Folder or file | Result |
|---|---|
| `tests/Feature/Company/453` | OK, 5 tests, 32 assertions |
| `tests/Feature/Company/368i` | OK, 14 tests, 91 assertions |
| `tests/Feature/Company/368h` | OK, 15 tests, 62 assertions |
| `tests/Feature/Company/368g` | OK, 22 tests, 113 assertions |
| `tests/Feature/Company/368b/B` | OK, 28 tests, 156 assertions |
| `tests/Feature/SummaryOverall` | OK, 18 tests, 840 assertions |
| `tests/Feature/Company/ControllerSmokeTest.php` | OK, 37 tests, 144 assertions |

Full suite: a scratch copy of `C:\tools\likha-prun.sh` with `--bootstrap` and `APP_BASE_PATH` added. The stock script runs
plain phpunit, which would load the junctioned worktree's classes. It used 12 jobs and took 12 min 15 s.
- Totals: 461 units, 12,025 tests, 15 red in 9 units. None of the red units are in SummaryOverall or Company, and none
  reference the controller.
- Baseline: the same 9 units with the controller at 54869df4 gave 13 red. All 13 are also red with the change.
- Two were red only in the new run:
  - `Chatblast\SequencePoolThroughputTest::test_BP_2_H_...`
  - `NightRun\AstraAddressRulesTest::test_S_26_18_...`

  Both pass when run alone on the new code (OK, 2959 and 13 assertions). They are timing or load sensitive under 12
  parallel jobs, not new failures.
- The 13 that are red before and after are in Chatblast (ChatbotDataSpeed, CopyValuesServer, CopyValuesScreen),
  ExampleTest, Item (ItemTableFitScript), NightRun (AstraReplayCommand), OwnerPrivate (MarketingSummaryPerf x2,
  Read395Pin x2) and SiteRead (Limits, Replay, Results).

## Risk on the live MySQL (not checked: no server access in this spec)
The id SELECT is
`WHERE mo.ts_date BETWEEN ? AND ? AND (<company clause>) AND mo.id > ? ORDER BY mo.id LIMIT 2000`. MySQL can plan it in
two ways.

- **Plan A: PRIMARY (id order) scan.** MySQL walks the primary key from the cursor and stops after 2000 matches. Across all
  pages that is one pass over every row from the range's first id to its last, whatever its date. That includes rows of
  other dates, and the jump from the ~2M band to the ~1e9 band. The total work is about the rows above the range's first
  id, read once. That is fine if the range starts recently. It is slow for an old range, because it reads most of the
  table.
- **Plan B: ts_date index range plus filesort.** Each page re-reads the whole date range and sorts the top 2000. With the
  30-day range that is 383,453 index entries per page, times 192 pages, about 73M entries. The company clause's
  side-table lookup also runs for every row that passes the id test. This plan could again pass 60 s.

Before release, run `EXPLAIN` of one id SELECT on the live server for a 30-day range (any cursor) and time one page. If it
shows Plan B, there is a better keyset: page on `(ts_date, id)` with
`AND (mo.ts_date > ? OR (mo.ts_date = ? AND mo.id > ?)) ORDER BY mo.ts_date, mo.id LIMIT n`. It follows the ts_date
index order, so each page starts where the last stopped and the whole range is read once. That is a change from the spec
as written, so it was not built.

## Left
- The live EXPLAIN and timing above.
- Release (push and deploy) waits for the go.

# 453 — result

## What changed (final, with amendment 453-1)
- `app/Http/Controllers/SummaryOverallController.php`, `data()`, the two-company (`$byId`) path only:
  - The MIN/MAX bounds read and the fixed id windows (`AND mo.id > ? AND mo.id <= ?`, one SELECT per `$moNormBatch` ids of
    the span) are gone, and so is the date-only clause that fed the bounds read.
  - The ids are read by keyset paging over the matching rows, on (ts_date, id):
    - First page: `SELECT mo.id, mo.ts_date AS page_day FROM macro_output mo <date, page, company clauses> ORDER BY mo.ts_date, mo.id LIMIT <$moNormBatch>`.
    - Later pages add `AND (mo.ts_date > ? OR (mo.ts_date = ? AND mo.id > ?))` with the last row's ts_date and id.
    - The reads stop on an empty page or a page shorter than the batch.
  - Each page's ids are inserted into `_mo_norm` exactly as before (`INSERT ... SELECT ... WHERE mo.id IN (...)`). The
    company clause (`macro_output_pages`) is still read only in the plain id SELECT, never in CREATE ... SELECT / INSERT ...
    SELECT.
  - The cursor values and all filter values are bound. The LIMIT is the code constant `$moNormBatch` cast to int and
    written into the SQL (it is never a request value; this avoids `LIMIT '2000'` under MySQL emulated prepares).
  - The comment above it describes the new way.
  - The one-company path (one CREATE ... SELECT) is unchanged.
- Tests:
  - New: `tests/Feature/Company/453/SummaryOverallIdBandsTest.php`, 6 tests. Orders sit in two id bands (around 10 and
    around 1,000,000,010). A DB::listen counter stops the request after 200 id reads, so the old window walk fails fast.
  - Changed: `tests/Feature/Company/368i/BeforeSecondCompanyTest.php`, the I3 test. It pinned the old window walk. It now
    checks the same totals with a batch of 2, no bounds read, a first page with no cursor then cursors after the 2nd and
    4th id, `ORDER BY mo.ts_date, mo.id LIMIT 2`, and 3 inserts. It was renamed to
    `test_i3_summary_overall_reads_the_range_s_ids_in_pages_with_the_same_totals`.
  - Changed (amendment 1): `tests/Feature/Company/368h/ReviewFixesCompanyTest.php` `test_h8_summary_overall_fills_mo_norm_by_id`.
    It found the id read by the prefix `SELECT mo.id FROM macro_output mo`. The read now starts
    `SELECT mo.id, mo.ts_date AS page_day FROM macro_output mo`, so the test matches `SELECT mo.id, ` plus
    `FROM macro_output mo` plus the side table. Its assertions are unchanged.
- No migrations, indexes, routes or UI changed.

## Amendment 453-1: page on (ts_date, id)
The reviewer ran a live EXPLAIN on the first cut. `AND mo.id > ? ORDER BY mo.id LIMIT n` walks the PRIMARY key: the first
page took over 15 s and a middle page 9.55 s, so about 192 pages would take 30 to 48 min. The (ts_date, id) keyset uses
`macro_output_ts_date_index` and takes 0.01 to 0.07 s a page. Built as described in the amendment.

**Which date column the cursor uses.** The page's date expression `$dateExpr` is plain `mo.ts_date` whenever macro_output
has the ts_date column (`mo_has_ts_date`), which is true on the live server and in the tests. Only on a database without
that column does it fall back to a computed expression (COALESCE of STR_TO_DATE of TIMESTAMP and DATE(created_at), or the
pgsql equivalent). The code uses `$dateExpr` in the date WHERE, the SELECT, the ORDER BY and the cursor, so the cursor is
always on the same expression the WHERE uses. On the fallback this is correct but has no index.

**NULL dates.** The request always has a date clause (no dates means the last 30 days), so NULL ts_date rows stay
excluded and no cursor key is NULL.

**New test:** `test_amendment_1_a_day_split_over_two_pages_with_ids_out_of_date_order_loses_no_row_and_reads_none_twice`.
- Fixture: Shop L (likha) orders by (ts_date, id) are (12-01, 40), (12-01, 41), (12-02, 10), (12-02, 30),
  (12-02, 1,000,000,005), (12-03, 5). Dec 2 straddles a page boundary, and Dec 3's id 5 is lower than every id before it.
  Two incepxion orders are mixed in.
- Batch 2: 4 id reads (three full pages, then an empty one). Cursors are none, (12-01, 41), (12-02, 30), (12-03, 5).
- Batch 4: 2 reads, with the boundary inside Dec 2.
- In both cases the ids inserted into `_mo_norm` are exactly the 6 orders, each once.
- The Shop L rows are identical to the one-company path. The test switches the server to one company (incepxion page rows,
  side-table rows and user mappings removed, onlyDefault) and checks that no id reads run.
- On the first-cut (id-only) controller this test fails on the cursor shape. The id-only keyset was not losing rows; the
  test guards the new composite cursor.

## Story 1: id SELECT counts, before and after
Test fixture: 7 matching incepxion orders (ids 10–12 and 1,000,000,010–1,000,000,013, all on one day) plus 4 likha orders
in the same bands.
- Before:
  - Batch 2000: one MIN/MAX read, then one id SELECT per 2000 ids of the span 10..1,000,000,023, about 500,001 reads.
  - Batch 2: about 500 million reads.
  - In the test, the cap stopped it at 201 reads with a 500.
- After (amendment unchanged the counts):
  - Batch 2000: 1 id SELECT.
  - Batch 2: 4 id SELECTs (ceil(7/2)): the first with no cursor, then after (12-01, 11), (12-01, 1,000,000,010) and
    (12-01, 1,000,000,012).
  - With 4 rows and a batch of 2 there are 3 reads: a full last page is followed by one empty read.
- Live estimate for the 30-day range (383,453 orders, ids 2,037,483..1,001,428,539):
  - Before: about 499,696 window SELECTs.
  - After: 192 id SELECTs (and 192 inserts, as before). At the reviewer's 0.01 to 0.07 s a page, the id reads take about
    2 to 13 s.

## Proof the new tests fail on the old code
- Controller at 54869df4, first cut: I ran `t453.sh tests/Feature/Company/453` and all 5 tests failed. Four returned 500
  after more than 200 id reads. The empty-range test expected 1 id read and the old code made 0.
- Controller at 9eab0dc9 (id-only keyset): the amendment test fails on the cursor.

All 6 pass with the final code.

## Test commands and counts
All commands ran through `t453.sh` (APP_BASE_PATH plus this worktree's bootstrap).

Final, after amendment 1:

| Folder or file | Result |
|---|---|
| `tests/Feature/Company/453` | OK, 6 tests, 51 assertions |
| `tests/Feature/Company/368i` | OK, 14 tests, 91 assertions |
| `tests/Feature/Company/368h` | OK, 15 tests, 62 assertions (after the h8 prefix fix below) |
| `tests/Feature/Company/368g` | OK, 22 tests, 113 assertions |
| `tests/Feature/Company/368b/B` | OK, 28 tests, 156 assertions |
| `tests/Feature/SummaryOverall` | OK, 18 tests, 840 assertions |
| `tests/Feature/Company/ControllerSmokeTest.php` | OK, 37 tests, 144 assertions |

Full suite: run once on the first cut and not re-run for the amendment, which the amendment allows.
- It used a scratch copy of `C:\tools\likha-prun.sh` with `--bootstrap` and `APP_BASE_PATH` added. The stock script runs
  plain phpunit, which would load the junctioned worktree's classes. 12 jobs, 12 min 15 s.
- Totals: 461 units, 12,025 tests, 15 red in 9 units. None of the red units are in SummaryOverall or Company, and none
  reference the controller.
- Baseline: the same 9 units with the controller at 54869df4 gave 13 red, all of which are also red with the change.
- Two were red only in the new run: `Chatblast\SequencePoolThroughputTest::test_BP_2_H_...` and
  `NightRun\AstraAddressRulesTest::test_S_26_18_...`. Both pass alone, so they are load-sensitive, not new failures.
- The 13 that are red before and after are in Chatblast (ChatbotDataSpeed, CopyValuesServer, CopyValuesScreen),
  ExampleTest, Item (ItemTableFitScript), NightRun (AstraReplayCommand), OwnerPrivate (MarketingSummaryPerf x2,
  Read395Pin x2) and SiteRead (Limits, Replay, Results).

## Risk on the live MySQL
- The first cut's PRIMARY-key walk was confirmed by the reviewer's EXPLAIN, and the amendment replaces it.
- The (ts_date, id) keyset with `OR` in the cursor: MySQL can turn `ts_date > ? OR (ts_date = ? AND id > ?)` into an
  index range on `macro_output_ts_date_index`. InnoDB secondary entries carry the id, so the order is (ts_date, id) and
  no filesort is needed. The reviewer measured 0.01 to 0.07 s a page.
- If a later MySQL plan ever chose differently, a later-page EXPLAIN would show it. One worth checking before release is
  a page whose cursor sits mid-range.

## Left
- Release (push and deploy) waits for the go.
- `handoff/` could not be added to `.git/info/exclude` (the edit was blocked). `handoff/453-summary-overall-ids/AMENDMENT-1.md`
  is untracked and kept out of every commit.

# 455 — result

## What changed

### 1. Cold path (`app/Http/Controllers/SummaryOverallController.php`)
- `data()` is now a thin wrapper: access check, cache read, `compute()`, cache write. `compute()` is the old body, given the
  request values (`params()`) and the viewer's CEO flag instead of reading the request and `Auth` itself.
- **(a) Ids one day at a time (two or more companies, the `macro_output_pages` path).**
  - One `SELECT mo.id FROM macro_output mo WHERE mo.ts_date = ? [AND <page>] AND (<company clause>)` per calendar day of
    the range. No ORDER BY and no cursor. Spec 453's (ts_date, id) pages are gone.
  - A day's ids (at most one day's worth in PHP) are inserted in chunks of `$moNormBatch` with
    `INSERT ... SELECT ... WHERE mo.id IN (...)`.
  - The company clause is still read only in the plain id SELECT (368h rule). No CREATE or INSERT reads
    `macro_output_pages`.
  - The days come from `rangeDays()`. Two plain `Y-m-d` dates (what the page sends) give their calendar days, with no
    extra statement, and none when start is after end. Any other range gets its days from
    `SELECT DISTINCT <date> FROM macro_output mo WHERE <same date clause>`. That covers one open end, another date
    spelling, or a range over 3,700 days. It is a plain SELECT on the date index, with no company clause.
- **(b) The shipped aggregate runs once.**
  - All Pages runs one statement at the (day, page, waybill) → (day, page) level.
  - Window functions over the (page, waybill) rows mark each waybill's first day of the page (`first_of_page`) and carry
    its range-wide highest COD (`page_cod`) and smallest delay (`page_delay`).
  - The same statement returns the per-day numbers, used for the Estimated RTS as before, and the "page share" columns
    (`p_shipped`, `p_delivered`, ..., `p_gross`, `p_all_cod`, `p_delay_sum`, `p_delay_n`). PHP adds the share columns up
    per page.
  - So a waybill on two days of one page is counted once per page, as the old per-page query counted it. The fixture
    has one (WDUP), and the answer is byte-for-byte the old one.
  - Money is added exactly by `exactSum()`: MySQL DECIMAL text is summed as whole cents, so the result equals the old
    single SUM.
  - The page delay is `sum / count` over the same waybills, the weighted average with the same denominator as the old
    `AVG`. On MySQL it is rounded to 4 places as MySQL's AVG of whole numbers is.
  - The page label is the smallest of its days' MIN labels.
  - No page-level number needed the old query kept.
  - One page (not All Pages): the one day-level query, as before.
- **(c) COD is cast once.**
  - `_mo_norm` has `cod_num`, the same `$castMoney` cleaning (peso sign, commas, spaces, then `DECIMAL(18,2)`), computed
    as the table is filled. The orders, shipped, items and COD-mode reads use `n.cod_num`. `cod_raw` is gone.
  - Strict-mode safety: `_mo_norm` is created empty and filled with **`INSERT IGNORE`** on MySQL (plain `INSERT` on
    sqlite/pgsql). The create copies the column types only: `... LIMIT 0` with one company, `... WHERE 1 = 0` with two,
    as before 455. `1 = 0` is the empty read the 381 route walk knows, and the one-company checks forbid it.
  - A CAST of dirty text inside INSERT ... SELECT is an error in strict mode. IGNORE turns it back into the warning a
    SELECT gives, with the same value: the leading number, or 0.
  - So every COD number is exactly what the old per-read CAST produced, and a dirty COD never stops the page.
  - I chose this over a REGEXP-guarded cast: that would cost a regex per row and would differ from the old values for
    forms like `1e3`.
  - The one-company path is the same shape: create empty, then one `INSERT [IGNORE] ... SELECT` with the date and page
    clauses, still without any company SQL.

### 2. Warm (cache)
- The whole answer is cached for `CACHE_SECONDS` (600) in the default cache store.
- The key is `summary_overall.data:<company>:sha1(...)` over the company's fee host, the CEO flag, today's date (Manila;
  it feeds the "Today" label) and `params()`.
- `params()` holds every request parameter except `fresh`, key-sorted, with the dates and page resolved as `data()`
  reads them. No dates means the last 30 days, so "no dates" and the page's own default dates share one entry.
- `$isMarketingOIC` (in `index()`) is not read by `data()`, so it is not in the key. The CEO flag is: it picks `cogs_ceo`
  or `cogs`.
- `checkAccess()` runs before any cache read, so a non-CEO gets 403 and never an entry.
- `fresh=1` computes and stores.
- Cache errors fall back to computing, so the page never fails because of the store.
- The answer carries `X-Summary-As-Of` (ISO 8601, +08:00), the time the numbers were computed. The JSON body is
  unchanged.
- Page (`resources/views/summary/overall.blade.php`): Refresh calls `reload(true)`, which adds `fresh=1`. A small
  "As of HH:MM" note sits beside it. Every other reload (presets, page pick, date pick, first open) uses the cache.

### 3. Pre-warm
- `app/Console/Commands/SummaryWarm.php`, `summary:warm`:
  - Runs `Company::forEachActive`, so each pass is inside `Company::runAs` (`Company::as`).
  - Calls `SummaryOverallController::warmDefault()`: `defaultParams()` (last 30 days, All Pages; the item filter is
    client-side) as a CEO, stored under the same `cacheKey()` the page reads, kept `WARM_SECONDS` (660: the 10-minute
    cycle plus a minute, so there is no gap between runs).
  - Logs one `SUMMARY_WARM` line per company (company, ms, rows, KB) and prints `<company>: <ms> ms, ...`.
  - A failing company is logged (`SUMMARY_WARM failed` plus `COMPANY_RUN_FAILED`), the others still run, and the exit
    code is 1.
- `routes/console.php`: `summary:warm`, `cron('8-59/10 * * * *')` (Manila; :08, :18, ..., away from the :02/:05/:10
  jobs), `withoutOverlapping(15)`, `onOneServer()`, `runInBackground()`. One entry only: the command loops over the
  companies itself, as `bookings:remind` does.

## Tests
New: `tests/Feature/Company/455/SummaryOverallFastTest.php`, 16 tests.
- Fixture: 30 days, two companies, a cross-day duplicate waybill (WDUP), dirty CODs (`abc`, `499php`, `₱ 2,000`,
  ` 1,250.00`) and non-integer delay averages.
- `fixtures/*.json` are the old code's (11c9bfe6) answers on it, recorded with `S455_RECORD_FIXTURE=1` before the change.

| Test | On old code |
|---|---|
| 1 answer byte-for-byte the old one (likha all pages, likha one page, incepxion all pages) | pass (guard) |
| 1 same answer with insert chunks of 1 | pass (guard) |
| 1a one id SELECT per day (30), each day once in order, `ts_date = ?`, no ORDER BY in the id step, chunks ≤ batch, every likha order once and none of incepxion | **fails** (49 reads with batch 2) |
| 1b one shipped aggregate, day + page level | **fails** (2) |
| 1c no `cod_raw`, no money cast on `_mo_norm` reads, `cod_num` filled with the same cleaning | **fails** |
| 2 second open reads no order, same body and As-Of; Refresh reads and stores; other range/page is its own entry; expires after 10 min | **fails** |
| 2 page sends fresh only on Refresh and shows As of | **fails** |
| 2 no dates and the default dates share an entry | **fails** |
| 2 two companies never share an entry (and neither holds the other's page) | **fails** |
| 2 non-CEO roles get 403 after a CEO's entry exists, with and without fresh | pass (guard) |
| 2 key holds company, CEO flag and every parameter; fresh and parameter order do not matter | **fails** (no method) |
| 3 summary:warm logs one line per company with ms; the page's first open reads nothing and equals the fixture | **fails** |
| 3 summary:warm scheduled once, every 10 min, overlap lock, one server | **fails** |
| 4 each company's warm entry holds only its own page | **fails** |

The old-code run: the controller, blade and console at 11c9bfe6, the command file removed, and this branch's tests. 16
tests: 3 errors and 8 failures, so 11 failed and 5 passed (the guards).

Changed existing tests (they pinned the shapes this spec replaces):
- `Company/453/SummaryOverallIdBandsTest.php`: counts one id read per day and the insert chunks, not the 453 keyset
  pages and cursors. The bands, isolation and empty-range checks are kept.
- `Company/368i/BeforeSecondCompanyTest.php` I3: `Cache::flush()` before the batched read (the first answer is now
  cached). It checks one id read for the one day with no ORDER BY and inserts of 2, 2 and 1.
- `Company/368h/ReviewFixesCompanyTest.php` h8: the id read prefix is now `SELECT mo.id FROM macro_output mo`.
- One-company SQL fixtures re-recorded with their own switches (`S368G_RECORD_FIXTURE`, `S368H_RECORD_FIXTURE`,
  `S368I_RECORD_FIXTURE`):
  - `368g/fixtures/one-company-order-sql.json`, `368h/fixtures/one-company-sql.json`,
    `368i/fixtures/one-company-sql.json`.
  - Only the `summary_overall` step changed in each, checked by diffing every step against HEAD: create empty plus one
    INSERT, `cod_num`, one shipped statement, plus the new cache key in 368i's cache list. Still no company SQL.
- `Company/fixtures/schedule-one-company.json`: the one new `summary:warm` line and entry, nothing else.
- `Company/scan-allow-381.php`: the controller's four reviewed reads moved from `data@` to `compute@` (the reads moved
  there), plus `rangeDays@macro_output`. That one is the DISTINCT order dates of an open or odd range; the ids are then
  read per day through `OrderPages::scope`.

Related folders (all with `t455.sh`):

| Folder or file | Result |
|---|---|
| tests/Feature/SummaryOverall | OK, 18 tests, 840 assertions |
| tests/Feature/Company/455 | OK, 16 tests, 484 assertions |
| tests/Feature/Company/453 | OK, 6 tests, 41 assertions |
| tests/Feature/Company/368b/B | OK, 28 tests, 156 assertions |
| tests/Feature/Company/368g | OK, 22 tests, 113 assertions |
| tests/Feature/Company/368h | OK, 15 tests, 62 assertions |
| tests/Feature/Company/368i | OK, 14 tests, 92 assertions |
| tests/Feature/Company/ControllerSmokeTest.php | OK, 37 tests, 144 assertions |
| tests/Feature/Company/BackgroundPerCompanyTest.php | OK, 8 tests, 130 assertions |

Full suite:
Ran with a scratch copy of `prun453.sh` (`prun455.sh`: `--bootstrap` plus `APP_BASE_PATH` for this worktree), 12 jobs, on
the committed code (head before this doc).
- Totals: 462 units, 12,042 tests, 16 red in 10 units.
- None of the red tests are in SummaryOverall, Company or anything that reaches the controller. The run before the last
  fix had 4 Company reds from this change (CompanyScan, the 381 route walk, the 385 owner route walk, 368f chat). The
  scan-allow keys and the `1 = 0` create fixed them, and they pass in this run.
- 13 of the reds are the same ones that were red in 453's baseline, before and after its change: Chatblast
  ChatbotDataSpeed, CopyValuesServer and CopyValuesScreen; ExampleTest; Item ItemTableFitScript; NightRun
  AstraReplayCommand; OwnerPrivate MarketingSummaryPerf x2 and Read395Pin x2; SiteRead Limits, Replay and Results.
- 3 are load-sensitive and pass alone:
  - `Chatblast\BigBroadcastTest::test_S_167_1_...` (OK alone, 10 tests).
  - `Chatblast\SequencePoolThroughputTest::test_BP_2_H_...` (OK alone, 18 tests; 453 saw it too).
  - `NightRun\AstraAddressRulesTest::test_S_26_18_...` (OK alone; 453 saw it too).
- No new failures.

## Statements of one 30-day All Pages request (test fixture, likha, default batch 2000)

| Step | Before (11c9bfe6) | After |
|---|---|---|
| sign-in, settings, schema reads | 18 | 18 |
| fee settings | 3 | 3 |
| ads aggregate | 1 | 1 |
| drop temp tables | 4 | 4 |
| CREATE _mo_norm | 1 | 1 (empty, LIMIT 0) |
| id SELECT | 1 (keyset page, ORDER BY ts_date, id) | 30 (one per day, `ts_date = ?`, no ORDER BY) |
| INSERT INTO _mo_norm | 1 | 27 (one per day with orders; chunks of 2000) |
| CREATE _jnt_agg | 1 | 1 |
| COGS lookup | 1 | 1 |
| order aggregate | 1 | 1 |
| shipped aggregate per page | 1 | 0 (rolled up) |
| items aggregate | 1 | 1 |
| shipped aggregate per day + page | 1 | 1 (with the page-share columns) |
| **total, cold** | **35** | **89** |
| **second open within 10 min** | 18 (all of the above again, minus sign-in reads) | **0** |

The fixture holds about 100 likha orders, so the old keyset needed one page. On the live 30 days (spec table: 49 pages)
the old id step was 49 keyset SELECTs plus 49 inserts. The new one is 30 SELECTs (one per day) plus about one or two
inserts per day. The statement count is not the point: each new id read is an equality lookup with no sort and no
cursor OR. The shipped step drops one of its two passes over the join, and the five money casts per row drop to one.

## Risks on the live MySQL
- **Per-day id SELECT plan.**
  - `WHERE mo.ts_date = ? AND (EXISTS(mop by id) OR (NOT EXISTS ... AND LOWER(TRIM(COALESCE(PAGE,''))) IN (...)))` can use
    `macro_output_ts_date_page_idx` (ts_date, PAGE). It covers the page expression, and the primary key in the index
    feeds the side-table lookups, so it should be index-only plus primary-key probes of `macro_output_pages`.
  - The 453 keyset, ordering by (ts_date, id), could not use that index for its order.
  - Worth an `EXPLAIN` of one day on the server before release. If it picks `macro_output_ts_date_index` instead, it
    still reads one day by equality but with row lookups for PAGE.
  - Empty days cost one index probe. A multi-year range is one probe per day (a 3,700-day cap, then the DISTINCT-days
    fallback).
- **Inserts.**
  - The chunk is still `$moNormBatch` (2000), now per day.
  - A day of ~3,300 likha orders is 2 inserts, so ~60 inserts a month against 49 before. ~24 ms each in the spec's
    numbers.
- **The cast (`INSERT IGNORE`).**
  - This relies on MySQL's documented IGNORE behaviour: strict-mode conversion errors become warnings with the adjusted
    value. That is the value a SELECT CAST gives, so the numbers equal the old reads.
  - IGNORE would also hide any other insert error into `_mo_norm`. The columns are derived from the same expressions, so
    none is expected.
  - Warnings pile up per statement and are harmless.
  - I could not run MySQL here (no local credentials); this path is covered on sqlite only.
- **Window functions** (`ROW_NUMBER`/`MAX`/`MIN OVER (PARTITION BY page_key, wb)`):
  - MySQL 8.4 supports them. The statement reads `_mo_norm` and `_jnt_agg` once each, which MySQL requires for
    temporary tables.
  - It adds one sort of the (day, page, waybill) rows, in place of the second join-and-group of `_mo_norm` × `_jnt_agg`.
- **Average delay** on MySQL is rounded to 4 places to match `AVG` of whole numbers at `div_precision_increment` = 4, the
  default. A server with another value would differ in the 5th decimal.
- **Page label among collation-equal spellings:** when one page key is spelled differently on different days (case, or
  accents under a `_ci` collation), MIN was already arbitrary among them on MySQL. The roll-up takes the byte-smallest.
- **Cache size per entry** (serialized; the fixture's rows run ~1.3 KB each):
  - All Pages ≈ 1.3 KB × pages with ad spend, plus a total row. 2.7 KB in the fixture (1 page). About 80–200 KB for
    60–150 pages.
  - One page, 30 days ≈ 41 KB.
  - With the database store each entry is one row in `cache`, rewritten on every miss or Refresh. Expired entries of
    ranges nobody opens again stay as dead rows until read, as for the app's other cached screens.
- **Warm load.** `summary:warm` runs the full cold path for every active company every 10 minutes (144 times a day each).
  Each run is the cost of one cold open. If that load matters, the cron can be narrowed to working hours later.

## Left
- Release (push and deploy) waits for the go. Check an `EXPLAIN` of one day's id SELECT on the live server first.

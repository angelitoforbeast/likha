# 410 Hold and the live Idle Summary under their limits: result

Branch `feat/410-hold-idle-under-limits`, from d3abd4b1 (409, live). Code head: see the end of this file.

## How the times were measured and estimated

- The production-sized local copy of spec 409 (Docker `likha409-bench`, MySQL 8.4.11, 2.4 GB buffer pool): 3.40 M
  macro_output rows (7,500 a day to 2026-12-16, Likha and Incepxion pages), 2.04 M macro_output_pages rows, 2.27 M
  from_jnts rows, 409's indexes applied. Its rows are narrow (686 MB for 3.4 M rows) and the whole table fits in memory,
  so a row lookup is far cheaper here than on production. The buffer pool could not be shrunk to imitate production
  (MySQL refused the resize below its current size), and the rows were not widened (that would rewrite 409's copy).
- Each read: the d3abd4b1 class (copied under `tests/Feature/Company/410/base/`) and the new class, same process, same
  data, "now" 2026-12-16 12:00 Manila, 2 runs averaged, default filters (hold: 2026-11-01 to 2026-12-16, by item
  name, per date, within 3 days). Both answers compared as exact JSON on every run: identical.
- Production estimate, two ways:
  1. 409's ratio rule: local new time x (production base / local base). For hold this over-estimates the indexed
     version, because the work it removes (reading each wide order row) is the part that costs most on production.
  2. A per-row model from production's own numbers: spec 409 measured, for the 46-day hold window (~550 K orders, both
     companies), ~8.8 s to read each order's row and 0.15 s from an index alone; the idle warm build, which walked the
     primary key from the table's first order (~3.5 M rows), took 46 s (cold) and 16 s (right after), i.e. ~13 us and
     ~4.6 us per wide row.

## Per read

| Read | Limit | Production before | Local before / after (Likha) | Local before / after (Incepxion) | Production expected |
|---|---|---|---|---|---|
| hold, default view | 8 s | 9.5 s avg, 9.5 s max | 2.2-2.8 / 0.93-1.28 s (index); 1.21-1.36 s without it | 2.17 / 0.79 s (index); 1.16 s without | ~1.5-5 s with the index (medium confidence); ~5-9 s without it (low): the migration is needed |
| hold, other views (page + blank, item per date, search, team) | 8 s | - | 0.47-2.3 / 0.12-0.88 s | 0.47-1.9 / 0.12-0.59 s | under the default view |
| idle summary live, whole company, 7 days | 12 s | `too_slow` (>12 s) | 6.4-7.3 / 1.8-2.1 s | 5.9-6.9 / 1.3-1.7 s | ~3-6 s (medium) |
| idle summary live, one team (3 pages), 7 days | 12 s | `too_slow` | 6.3-6.5 / 0.57-0.58 s | 5.8-6.3 / 0.44-0.50 s | ~1-3 s (medium) |
| idle summary live, whole company, 31 days (the maximum) | 12 s | `too_slow` | 6.3-7.0 / 2.2-2.8 s (capped) | 6.2-6.6 / 2.2 s (capped) | ~5-9.5 s cold worst case, less when warm (low-medium) |
| idle summary live, one team, 31 days | 12 s | `too_slow` | 6.9-7.0 / 1.1-1.2 s | 6.0-6.3 / 0.8 s | ~2-4 s (medium) |
| `checker1:idle-warm` (every 10 min) | - | 46 s (server's company), 16 s (likha) | 6.2-6.8 / 1.8-1.9 s | 5.9-6.2 / 1.3-1.5 s | ~3-6 s (the whole-company 7-day read) |

Ranges are over the runs of this session (the machine was busier in some); "before" is the d3abd4b1 class on the same
data in the same process. The live idle numbers of before are 5.4-6.5 s locally (under 12 s) only because the copy's
narrow table fits in memory; on production the same id walk read the whole table of wide rows.

How the production figures were made:
- hold with the index: ratio rule 9.5 s / ~2.5 s local base = ~3.8, x 0.93-1.28 s = 3.5-4.9 s (an upper bound: the
  removed row reads are what costs most on production). Per-row model: what is left is index-only reading of the
  range (409: 0.15 s for 550 K orders on production), the macro_output_pages and J&T key lookups and the grouping
  (~0.75 s locally for 345 K orders, x 1.6 for production's 550 K) = ~1.5-3 s.
  Without the index: ratio rule 4.6-5.2 s; per-row model up to ~9 s (the wide-row reads stay). So: run the migration.
- idle: the old ratio does not carry over (the old read walked ~3.4 M rows from the table's first order; the new one
  reads only the company's window rows, 171 K locally for Likha's 38 days). Per-row model: CPU per row as measured
  locally (~4.7 us: the LIKE tests and the company test) plus production's wide-row read (~3 us warm to ~11 us cold
  more than here), for the company's window rows at ~12 K orders a day on production (550 K / 46 days, both companies,
  409); the server's company's ~70 % share of that (its warm build saw 7,867 rows against likha's 3,274) is ~320 K rows
  for 38 days, ~520 K for 62 days (a 31-day range plus its 31-day look-back), plus the ids statement (0.4 s locally;
  index-only) and PHP. A busier production scales these linearly. Confirm with the timing script after the release.

## 1. hold

Where the time went (EXPLAIN ANALYZE on the copy, Likha default view, d3abd4b1 statement, 2.56 s): the ts_date range
with a lookup of each order row (345 K rows, 0.43 s), then a SORT of all 345 K orders by item and day (0.85 s; MySQL
sorts every order first because of COUNT(DISTINCT order id)), a LEFT JOIN of from_jnts per order (0.70 s; an order gets
one row per J&T row of its waybill, which is why the distinct count was needed), the macro_output_pages lookup (0.45 s)
and the grouping. On production the order-row lookups dominate (409: ~8.8 s of reading wide rows vs 0.15 s index-only).

Changes (`app/Services/Jnt/HoldReport.php`):
- The J&T test is a semi-join per order, `EXISTS (SELECT 1 FROM from_jnts fj WHERE fj.waybill_number = mo.waybill)`,
  evaluated once per order inside `CASE WHEN <no waybill by the blank rule> THEN 0 WHEN EXISTS ... THEN 0 ELSE 1 END`;
  no LEFT JOIN, so each order is one row: the "within N days" count is a plain SUM, MySQL groups through a temporary
  table (no sort of every order), and the J&T lookups are made only for the company's orders (the join ran before
  the company test). With include_blank, the holds add the orders with no waybill at all (NULL never matched a J&T row,
  so the LEFT JOIN made each a hold too). The groups get `ORDER BY` the grouping, the order the sort-based grouping
  gave them, so every list and map keeps its order (recentMap included).
- New covering index `idx_macro_output_hold_cover (ts_date, PAGE, ITEM_NAME, waybill, TIMESTAMP)` (later/ migration):
  every column the hold statements read, so no order row is read. MySQL does not pick it by itself (it prefers the
  narrower ts_date index, as it cannot see that the rows are wide), so the statement names it with FORCE INDEX on
  MySQL once it exists (`HoldCoverIndex`, through the new `App\Support\IndexHint`: the index's presence is asked once
  per connection from information_schema; no hint before the migration runs or off MySQL).
- A saved copy of past days was not used: not needed for the limit, and a closed day still changes.
- Statements: 1 (default view), as in 409.

## 2. checker1-idle-summary live and checker1:idle-warm

Where the time went: each chunk was `... AND id > last ORDER BY id LIMIT 2000`; MySQL runs that along the primary key,
so the FIRST chunk read every order from the table's first one until it found 2000 matches in the ts_date window: on
the copy 5.6-6.1 s for that one statement, the other chunks ~10 ms each. On production that first chunk reads the whole
table of wide rows: the 46 s warm build, and the live read over its 12 s (`too_slow`).

Change (`Checker1IdleSummaryRead::collectRange`): the rows are those of the same statement as before (`$base`), in id
order, the first MAX_ROWS of them, `capped` when there are that many (before: capped after the 2000-row page that
reached MAX_ROWS; MAX_ROWS is a whole number of pages, so the same rows and the same flag), read in two steps:
1. `candidateIds()`: the ids of the company's orders in the ts_date window (and the team's pages), from the existing
   `macro_output_ts_date_page_idx` (ts_date, PAGE, and the id) alone, with the same company test (OrderPages::scope)
   and the same team filter, so every row `$base` returns is among them. FORCE INDEX names that index on MySQL when it
   is there. The ids come back through a cursor as integers (`PageQuery::ids()`), sorted in PHP.
2. `$base` for 5,000 of those ids at a time (`id IN (...)`, primary-key lookups of the window's own orders only), in id
   order, each statement under the read's remaining time.
The warm build uses the same code. No index, no schedule change.

The live read was made fast enough, so no team views are warmed.

## New indexes, migrations, schedules

| Table | Index | Columns | Key | Build | Expected on production |
|---|---|---|---|---|---|
| macro_output | `idx_macro_output_hold_cover` | ts_date, PAGE, ITEM_NAME, waybill, TIMESTAMP | 2,843 B (limit 3,072) | `CREATE INDEX ... ALGORITHM=INPLACE LOCK=NONE` (orders are written meanwhile; fails instead of locking; 10 s metadata-lock wait) | 11-12 s locally for 3.4 M rows (~240 MB of index, with the FULLTEXT index present); production reads its wide table once: a few minutes (estimate 2-6 min), online; ~0.3-0.5 GB more disk |

Migration `database/migrations/later/2026_12_17_410000_add_hold_cover_index_to_macro_output.php`, run by hand:
`php artisan migrate --path=database/migrations/later/2026_12_17_410000_add_hold_cover_index_to_macro_output.php`
on each site (Likha and Incepxion: same setup). It checks the column types and key size first, skips when the index is
there, down drops it. Hold works without it (ts_date index, as before), only slower.

Other reads on the same copy with and without the index (timing script, Likha): rts, timetable, hold-download, supply
and the idle summary unchanged within noise; supply's closed item dates statement now reads this index instead of the
table (index-only scan), which can only be cheaper. Each insert/update of an order maintains one more index.

No new schedule. No other schema change.

## Timing script

`scripts/409-site-read-timings.php` now runs hold at least 3 times, says whether the hold index is there, and times
the idle summary live for one team's reader (`SITE_READ_TEAM_USER=<id>`, else the first user of the company whose team
sees only some pages):
`SITE_READ_CO=likha SITE_READ_RUNS=3 php artisan tinker scripts/409-site-read-timings.php`
Run it after the release and after the migration to replace the estimates above.

## Numbers that could differ

None. One order difference that is not shown: with the index forced, the hold view whose "within N days" window lies
outside the range (its own GROUP BY statement, unchanged and with no ORDER BY, as before) returns its groups in another
order, so the keys of `recentMap` come in another order (same keys, same counts). `recentMap` is only read by key (the
page's `$recentMap[$label]`, HoldRead::shape's `$recent[$label]`); its order was MySQL's group order before too (409
saw the same). Every other hold view and every idle range was identical as exact JSON on the local MySQL copy.

S-410.1 compares the d3abd4b1 classes and the new ones as exact JSON (order included) on sqlite, both
companies, four team settings, twelve hold views (blank waybills, a waybill with several J&T rows, search, include_blank,
the recent window outside the range, no range), the hold index built and not; idle summary seven ranges (default,
reversed, one day, 31 days, old, future) for the whole company and the teams, the warm copy, and the row cap at
MAX_ROWS+, exactly MAX_ROWS and MAX_ROWS-1.

## Tests

- New `tests/Feature/Company/410/HoldIdleSpeedTest.php` (6 tests) with the d3abd4b1 copies under
  `tests/Feature/Company/410/base/` (BaseHoldReport, BaseChecker1IdleSummaryRead): S-410.1 same numbers (hold, idle
  live and warm, the row cap), S-410.2 statements (hold: one statement, no J&T join, the EXISTS once, no
  COUNT(DISTINCT), ordered by its grouping; idle: the ids statement then `id IN` statements, no id walk, one statement
  per ID_CHUNK ids), S-410.3 the later migration (not run by a plain migrate, up/down/rerun, its SQL, no hint off MySQL).
- 409's SiteReadSpeedTest, the Checker 1 tests, 380 HoldSpeedTest, 408 SiteReadSpeedTest, CompanyScanTest: pass.
- Full suite (parallel runner, 418 units, 11,151 tests; 409's branch had 11,145): failures were ExampleTest,
  ItemTableFitScriptTest, SequencePoolThroughputTest BP_2_H, MarketingSummaryPerfTest S_395_1/S_395_3 (409's known
  list), AstraAddressRulesTest S_26_18 (timing under load: passes alone on this branch and on d3abd4b1),
  Read395PinTest S_395_1 "daily-ceo" (fails alone on d3abd4b1 too), and CompanyScanTest
  `test_no_new_unfiltered_read_of_a_company_table` (the new ids statement put its company scope on a variable the scan
  could not follow): fixed in 9a701c18 (scope in the same expression), passes. No new failure against d3abd4b1.

## Local copy state

`likha409-bench` now has `idx_macro_output_hold_cover` (built by the migration, as production will after the release).
Nothing else in it was changed. Bench scripts are outside the repo.

## Head

Code head (last code commit; this file is committed on top of it): 9a701c18875694c282aed6e082295d52c42645ab

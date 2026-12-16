# 409 Site reads under their limits: result

Branch `feat/409-site-reads-under-limits`, from 2f116172 (live). Code head: see the end of this file.

## How the times were measured and estimated

- Local MySQL 8.4 (Docker), seeded like production in shape: 3.40 M macro_output rows (7,500 a day, 2025-09-19 to
  2026-12-16, 40 Likha pages, 25 Incepxion pages, one shared page), 2.04 M macro_output_pages rows, 2.27 M from_jnts
  rows (host_scope NULL or incepxion), 2.99 M staff_events rows, 408's later/ staff_events index applied. The whole data
  fits in the buffer pool, so row lookups are cheaper here than on production.
- Each read: the 2f116172 class (copied under tests/Feature/Company/409/base/) and the new class, in the same process,
  same data, 2 runs averaged; Likha (default company) and Incepxion. "Cold" = new process, empty cache.
- Production estimate: where production's own number is known, the local time scaled by (production base / local base)
  for the statements that are left. This over-estimates the new code, because the work removed (full scans of
  macro_output_pages, wide-row lookups) costs more on production than here. Where the spec measured the new statement
  shape on production, that number is used.
- The seed is harsher than production in one way: every page sells every item and COD varies per order, so rts has
  38-67 K groups and supply's by-date pass 126 K groups; their PHP time is inflated here, the same for base and new.
- `scripts/409-site-read-timings.php` (read-only, tinker) times the six reads for one company on production; run it
  after the release to replace these estimates:
  `SITE_READ_CO=likha SITE_READ_RUNS=3 php artisan tinker scripts/409-site-read-timings.php`

## Per read

| Read | Limit | Prod before | Local before / after (Likha) | Local before / after (Incepxion) | Prod expected |
|---|---|---|---|---|---|
| rts | 8 s | 2.55 s | 2.13 / 2.10 s (PHP-bound seed) | 1.54 / 1.46 s | ~1 s without the index, under 0.5 s of SQL with it |
| encoding-timetable | 12 s | 6.5 s | 1.03 / 0.76 s | 1.93 / 1.17 s | ~4-5 s (scaled) |
| hold | 8 s | 21.1 s | 6.71 / 2.45 s | 8.65 / 3.55 s | ~4 s (the spec's production test of the same shape: 3.9 s) |
| hold-download | 8 s | >15 s | 18.2 / 0.91 s | 18.1 / 0.84 s | ~1-3 s |
| supply | 15 s | 29.6 s | cold 9.4 / 5.7 s; cached 7.3 / 3.0 s | cold 4.7 / 2.5 s; cached 4.1 / 2.2 s | ~7-8 s (roster days cached), up to ~13 s fully cold |
| checker1-idle-summary | 4 s, now 12 s | >4 s | served copy 5 ms; live 7 days 6.2 s | copy 6 ms; live 6.3 s | default view: milliseconds |

Targets the spec set and the estimates do not reach: timetable <2 s cold, supply <3 s cold. Both are under their limits
by the estimate; see "Not done" for why the closed-day copies were left out.

### 1. OrderPages::rollup (every caller)
- Change: new `OrderPages::scopeJoin()`: macro_output_pages LEFT JOINed by its primary key (macro_output_id), the company
  test at the top level (row there: its host_scope; no row: the page rule of `Company::scope`). `rollup()` now sends ONE
  statement, `$inner(scopeJoin(...))`, so MySQL starts from macro_output by ts_date and looks up each order's page row
  by key (EXPLAIN: `mo range ts_date index`, `mop eq_ref PRIMARY`). One company / no table: `scope()`, SQL unchanged.
- Before: part 1 (orders with a page row) full-scanned macro_output_pages, part 2 (no row) separately, UNION ALL, outer
  regroup. After: one statement.
- `OrderPages::groupKey()`: when a report adds finer groups (item and day) up in PHP, it folds names the way MySQL's
  GROUP BY would have: on MySQL the primary-strength collation key (case and accent blind, trailing spaces ignored, as
  utf8mb4_unicode_ci) when intl is loaded, else lower-cased; sqlite (tests) the exact value.

### 2. rts
- Change: one grouped statement (`RtsReport::grouped()`); totals and the item list come from its rows in PHP.
  Without the new index: the 397 covering index forced, one statement (before: three, each ranging the same index).
  With the index: by part, index-only for the default company's rows (`host_default = 1`); Likha = UNION ALL of
  `host_default = 1` and `host_default = 0 AND host_scope = 'likha'`, regrouped; other companies one part
  (`host_default = 0 AND host_scope = co`).
- Statements: 3 -> 1.
- The spec's index (host_scope, submission_time, sender, item_name, cod, rts_flags) is 3,146 bytes, over InnoDB's
  3,072-byte key limit, so it cannot be built. Instead a 1-byte virtual column `host_default` (host_scope NULL or '').
- Local EXPLAIN (Likha, 30 days): part 1 `range idx_from_jnts_rts_host, Using index`; part 2 range on the same index.
- Expected: production's 2.55 s was three statements of ~420 K row lookups each. One statement without the index
  ~0.85 s; with the index the default company's rows need no lookup.

### 3. encoding-timetable
- Change: Checker 1 events grouped by ref first (MIN/MAX created_at per order inside the window), then each order joined
  once (`/*+ JOIN_ORDER(se, mo) */`), both company parts through `scopeJoin` in the same join; the finishers read through
  the same derived table. Groups ordered by date and page, as before (each day's page map keeps its order).
- Statements on macro_output: before, the groups through 408's rollup (company parts: every Checker 1 event joined to
  its order, per part) and the finishers as a UNION ALL of the parts; after, one groups statement and, when a day has
  encoding, one finishers statement, each joining every order once.
- Expected: ~25-40 % less locally; production ~4-5 s scaled (limit 12 s).

### 4. hold
- Change: one pass grouped by label (+ day for the per-date view) with SUM(CASE) for holds and waybills and
  COUNT(DISTINCT CASE) for the recent window; a separate recent statement only when the recent window lies outside
  the range. Through `scopeJoin`.
- Statements: 4 -> 1 (default views).
- Index: a covering index (ts_date, waybill, ITEM_NAME, TIMESTAMP, PAGE) on macro_output was built and tested locally
  (10.5 s for 3.4 M rows): 2.16 s on it vs 2.01 s on the ts_date index, no gain (the per-order J&T and page-row lookups
  dominate). Not added.

### 5. hold-download
- Change: base query through `scopeJoin`. Total and pages dropdown from ONE statement grouped by PAGE (date and search
  filters, as the dropdown always was; `on_page` sum when a page is chosen); the paginator gets that total instead of
  counting again. With a date range on MySQL that statement uses the ts_date index (`TsDateIndex::force`): MySQL chose
  the STATUS index (STATUS = 'PROCEED' is most rows): 3.1 s -> 0.9 s locally. The list (newest 100 by id) keeps its plan.
- Statements: 4 (count, distinct pages, paginator count, list) -> 2 (groups, list). CSV unchanged apart from scopeJoin.

### 6. supply
- Change: one pass over the macro_output rows from the earliest window needed to the as-of date, grouped by
  (ts_date, page key, item), with order, proceed and search-match counts; velocity, recent, previous, class and proceed
  per page/day are added up in PHP from it (velocity/recent/previous/class by item through `groupKey`). Holds by item
  get an upper bound `mo.ts_date <= (SELECT MAX(ts_date) FROM macro_output)` (one dive into the ts_date index, "Select
  tables optimized away"; it keeps every order the open range kept). All parts through `scopeJoin`.
- Statements reading macro_output: five fewer (velocity, recent, previous, class, proceed -> one pass); 41 -> 32 in total
  locally (cold, Likha, with the settings reads), the slow ones being the holds (0.95 s), the pass (0.7 s) and the profit roster (1.6 s, `SummaryDays`, cached
  per day by its own cache once built).

### 7. checker1-idle-summary
- Evidence on staff_events: the status-change times there are not the same as status_logs (bulk updates and imports
  write status_logs without a Checker 1 event), so the summary is not built from staff_events.
- Change: `checker1:idle-warm` builds the default 7-day result for the whole company under a lock
  (`checker1_idle_summary:default:v1:<co>:lock`, 600 s) and caches it (30 min); the read serves the copy when the
  request is the default view (default range, no team) and the copy's range matches, with `copy_built_at`; any other
  request is built live. Limit 4 s -> 12 s (`LIMIT_MS`), the live build's own budget too.

## New indexes

| Table | Index / column | Columns | Key | Build | Est. on production |
|---|---|---|---|---|---|
| from_jnts | virtual column `host_default` TINYINT UNSIGNED AS (host_scope IS NULL OR host_scope = '') | | | INSTANT (INPLACE fallback) | seconds |
| from_jnts | `idx_from_jnts_rts_host` | host_default, submission_time, sender, item_name, cod, rts_flags | 3,067 B | `ALGORITHM=INPLACE, LOCK=NONE` | 7 s locally for 2.27 M rows; production tens of seconds to a few minutes, online |

Migration `database/migrations/later/2026_12_16_409000_add_host_rts_index_to_from_jnts.php` (run by hand with
`migrate --path=database/migrations/later/...`): 10 s lock wait, key-size check before building, down drops index and
column. rts works with or without it.

## Scheduled jobs

- New: `checker1:idle-warm`, `2-59/10 * * * *` Asia/Manila, withoutOverlapping(15), in the background, base entry and
  per company.
- Changed: `stock:warm` (every 10 min, `5-59/10`) no longer sends the hold read while warming.

## The ~10-minute job

`stock:warm` (`5-59/10`): `ItemStockService::warmInputs()` -> `build()` -> `holdByBase()` -> `HoldService::liveHoldByItem`,
the same statement as supply's holds by item (no J&T row, last month's 1st to today). Its result was thrown away while
warming. `build()` now skips it when warming (`$this->warming !== null`); a page call still reads it.

## supply:warm concurrency fix

`SupplyReport::buildLocked()` takes the company lock (`<key>:lock`, 1800 s) and then a server-wide build lock
(`jnt_supply:item_dates:build`, 900 s) that every company and entry shares, so only one item-dates build runs at a time.
A page waits up to 90 s for a build in progress and then reads the copy; `supply:warm` waits up to 600 s and otherwise
reports busy. Covered by S-409.3 (two builds, one runs).

## Numbers that could differ

None. Compared side by side with the 2f116172 classes, both companies, several filters (S-409.1, sqlite) and on the
local MySQL (exact JSON): rts, timetable, hold-download, supply identical. Hold identical except the key order of
`recentMap`, a lookup map read by key (its order was MySQL's group order before too). As before, when MySQL groups
names that differ only in case, the spelling shown is the one MySQL picks. The PHP folding of item names follows
utf8mb4_unicode_ci through ICU's root collation; a character those two Unicode versions weigh differently could in
theory fold differently (none found in the data used).

## Not done, and why

- Closed-day copies for timetable, hold and supply (spec items 3, 4, 6): closed days still change (a hold clears when
  its J&T row arrives, a status turns to proceed, an order moves page), and a timetable day's event window depends on
  the requested range, so a copy would show different numbers until rebuilt. Left out to keep the numbers unchanged.
- The macro_output covering index: no gain locally (above).

## Tests

- New `tests/Feature/Company/409/SiteReadSpeedTest.php` (16 tests): same numbers as the 2f116172 classes for both
  companies and several filters; statement shapes and counts; limits; the migration up/down/rerun; the idle warm
  schedule and copy; the supply build lock.
- Updated for the new statements: 380 HoldSpeedTest, 408 SiteReadSpeedTest, EncoderTimetable performance, Jnt
  RtsRange/RtsSameOutput, 368h ReviewFixesCompanyTest, 404 OrderScopeSpeedTest, the one-company SQL fixtures of 368h/l/m
  (re-recorded: supply's changed statements), the one-company schedule fixture (checker1:idle-warm).
- Full suite (parallel runner, 11,145 tests on this branch, 11,129 on 2f116172): failures on this branch are only
  the known ones: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest and
  MarketingSummaryPerfTest S_395_1/S_395_3 (the last two also fail on 2f116172). No new failure.

## Head

Code head (last code commit; this file is committed on top of it): 186604639f0e5a8402080cd89b4a2c19ddbe1708

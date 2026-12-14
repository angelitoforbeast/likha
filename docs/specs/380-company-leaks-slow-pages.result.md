# 380 result

Branch `fix/380-company-leaks-slow-pages`, based on `e53f4590` (live). Nothing was pushed or deployed. The head SHA is
the commit that adds this version of the file (`git log -1`).

Rounds:
- **1. The spec.** The plan was approved, along with the reviewer's answers: join the Catalog table list with the old
  list; `Company::host()`/`current()` counts as a scope only as the operand of a `host_scope` predicate; the collation is
  case-insensitive; build the index; the `macro_output` aggregate goes to the follow-up; leave `later/…369440` unreleased.
- **2. The scan, strict (per statement everywhere).** It flagged 733 sites, so I stopped and reported. The reviewer
  chose option B for this branch.
- **3. Fixes and the scan, option B.** All the fixes are built. Option B also flags more than 30 sites (304, or 209
  with the narrowest trigger), so the scan rework is **not committed**; I stopped and report it here (see "Scan rework").
- **4. The reviewer's ruling.** S-380.9 moves to the follow-up spec. No unreviewed site is allow-listed (that would bless
  it). The two-company route test (S-380.10) is this branch's guard.

## Story changes

- **S-380.9 moved to the follow-up spec.** Option B still flags 209–304 unreviewed sites, and the strict scan flags 733.
  On this branch, the two-company route test (S-380.10) guards the routes of this spec instead. The follow-up also covers
  `rts:daily-estimate` running only for the default company (see accepted findings).

## Changes

### Leaks (A1–A7)

| # | Where | Fix | Commit |
|---|---|---|---|
| A1 | `JntRemittanceController@index` (three `from_jnts` sums) | `JntRows::scope()` on each statement | `fedb7a5a` |
| A2 | `JntSupplyController@index` ad spend per (day, page key) | `CompanyView::ads(…, Company::current())`. It could mix: two companies keeping the same page name added up each other's spend | `3db2238e` |
| A3 | `JntOrderUiController` status gate (`index`) and `batchPage`'s gate and orders | one helper `pageOrders()` = `OrderPages::scope(…, 'PAGE', $co)` + day + page. It could mix: `ensurePageName()` allows the company's own order channels, and a shared channel name carries the other company's orders (their `macro_output_pages` row); the batch would have shipped them | `768aaca2` |
| A4 | `ItemController@index` page filter | `CompanyView::adPageNames()` (below) | `08c1e2e2` |
| A6 | `LikhaOrderImportController@view` list and page filter | `Company::scope(…, 'page_name')`, the rule `deleteAll` in the same method already used | `84431556` |
| A7 | `ItemTypeMappingController` `grouped` (unmapped names) and `inline` (item list) | `OrderPages::scope()` on both. The unmapped query moved into `unmapped()` (its page uses MySQL `GROUP_CONCAT … SEPARATOR`, which SQLite can't run) | `53b45467` |
| found | `AnalystRts::all`, `AnalystRtsDaily::dayRowsSince` / `pctRows` (page_settings, provider `analyst`) | `PageRows::table('page_settings')` (host_scope, NULL = the default company), through the new `AnalystRts::rows()` | `250040c9` |

### Slow pages

| Page | Statement | Cause | Change | Commit |
|---|---|---|---|---|
| `/jnt/remittance` | the three `from_jnts` aggregates | `DATE(col) BETWEEN`, `LOWER(status)` | `col >= 'start 00:00:00' AND col < 'end+1 00:00:00'`; `status LIKE 'delivered%'` (collation below); `DATE()` stays in SELECT / GROUP BY | `fedb7a5a` |
| `/jnt/hold` | count, label universe, by item / page, "within N days", per date | `STR_TO_DATE(mo.TIMESTAMP)` in every WHERE | `mo.ts_date >= first day AND mo.ts_date < last day + 1` (the trigger-set, indexed column). The per-date `GROUP BY` keeps `DATE(STR_TO_DATE(…))` over the range's rows | `e135445e` |
| `/owner/private/item-summary` | `AnalystRts::all()` page_settings reads | `LIKE 'rts_pct:%'`: `_` is a wildcard, so the range on `(provider, key, active)` stops at `rts` (every `rts_day:` row), and the active read had no key at all | escaped prefixes (`rts\_pct:%`, `rts\_reason:%`, `rts\_day:%`; SQLite adds `ESCAPE '\'`). No index | `250040c9` |
| `/owner/private` (and `/item`) | `SELECT DISTINCT TRIM(page_name) … WHERE host_scope …` | no index on `host_scope`; `TRIM()` blocks a loose index scan | `CompanyView::adPageNames()`: inner `SELECT DISTINCT host_scope, page_name` (index columns only), outer `TRIM`, `DISTINCT`, `ORDER BY` on a few hundred rows; plus the index migration | `08c1e2e2`, `677e6d1b` |

### Index migrations (released separately)

| Migration | Table | Rows / size | Online | Expected build time |
|---|---|---|---|---|
| `database/migrations/later/2026_12_15_380000_add_host_scope_page_name_index_to_ads_manager_reports.php` (`ads_report_host_page_idx (host_scope, page_name)`) | `ads_manager_reports` | about 1.27M rows, 792 MB data, 513 MB index | `CREATE INDEX … ALGORITHM=INPLACE LOCK=NONE`; fails instead of locking; waits at most 5 s for the metadata lock; skipped when present | estimate about 1 minute (one read of about 800 MB, then a sort of 1.27M short keys). Not measured |

It is in `later/`, so a plain `migrate` does not run it. Run it with
`php artisan migrate --path=database/migrations/later/2026_12_15_380000_add_host_scope_page_name_index_to_ads_manager_reports.php`.
The code works without it; until it exists, the page lists are as slow as before.

### Scan rework (S-380.9): moved to the follow-up spec, not committed

- **Strict, per statement everywhere:** 733 new sites in 522 methods (362 direct table reads, 371 model reads), and 165
  allow keys go stale. The full list is
  `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\2fb52c53-4be0-43eb-aa8a-499578a21e95\scratchpad\scan-380-new-sites.txt`.
  It **seeds the follow-up spec**.
- **Option B:** the method-level check of before stays exactly; methods that also call Company without a row scope
  get the statement-level check.
  - With every non-row call as the trigger, it flags 304 new sites in 185 methods (164 table reads, 140 model reads).
    The triggers by method: `current` 98, `single` 46, `ofPage` 22, `as` 21, `host` 13, `cacheSuffix` 13,
    `allPages` 13, …
  - With only `host()` / `current()` / `CompanySetting::` / `CompanyConfig::` as triggers, it flags 209 sites in 114
    methods.
  - Both are over 30, so nothing was allow-listed and the rework is not committed.
  - Lists: `scan-380-optionB-sites.txt` and `scan-380-optionB-host-current-sites.txt`, same folder.
  - Patch: `scan-380-optionB.patch`. It keeps the method check byte for byte, adds the statement check, the
    Catalog-built table list and the model list.
  - The strict scan's patch, `scan-380-wip.patch`, is in the same folder. Both patches and all three lists are kept there
    for the follow-up spec.
- The 165 stale keys were not dropped: option B keeps the old method-level check, under which they are not stale.
- Every fix above is caught by the option-B scan before its fix. In the strict list: `JntRemittanceController::index@from_jnts`,
  `ItemController::index@ads_manager_reports`, `LikhaOrderImportController::view@LikhaOrder`, `ItemTypeMappingController::inline@macro_output`,
  `JntSupplyController::index@ads_manager_reports`, the `JntOrderUiController` methods, and `AnalystRts::all@page_settings`.

## EXPLAIN before and after

Production, read-only, run by the reviewer on 2026-12-15 about 02:55 Manila:

| Statement | Before | After |
|---|---|---|
| remittance delivered (signingtime) | full scan / half-table scan of 3.6M | `range` on `idx_from_jnts_signing_status`, about 453k rows, Using index |
| … with the host filter | | `range` on `idx_from_jnts_signingtime`, about 382k rows, filtered 9.5% |
| remittance pickups / anomalies (submission_time) | full scan / half-table scan of 3.6M | `range` on `idx_from_jnts_submission_time`, about 437k rows |
| … with the host filter | | `range` on `rts_cover`, about 421k rows |
| hold count, 2026-11-30 to 2026-12-14 | 9.2M examined | `range` on `macro_output_ts_date_index`, about 376k rows, plus `fj` `ref` on waybill (rows 1) |
| `page_settings` analyst `rts_pct:` | `type=index` on PRIMARY, 720,178 rows | `range` on `provider_key_active`, about 15,060 rows (filesort) |
| `DISTINCT page_name WHERE host_scope='incepxion'` | full index scan of 1.27M | **pending**: run after the index is built (statement below) |

`ts_date` against the parsed `TIMESTAMP` (the reviewer, production, read-only):
- Over the last 400k ids (280,398 rows): 0 NULL, 0 different from `DATE(STR_TO_DATE(TIMESTAMP))`.
- Over all of `macro_output` (about 3.3M rows, ids up to 1,001,326,319): 0 rows where `ts_date` differs from the parsed
  `TIMESTAMP`.
- `ts_date` NULL with a non-empty `TIMESTAMP`: 37 rows, all text no format reads (`"2026-08- 10"` ×36, and one
  sentence). `STR_TO_DATE` with the page's format gives NULL for them too, so the old filter left them out as the new
  one does: the hold page's result is unchanged. `HoldSpeedTest` seeds one such row (`"2026-08- 10"`, `ts_date` NULL)
  inside the range; it passes on the new code and on the e53f4590 controller (both leave it out).

**To run after the index is built:**
`EXPLAIN SELECT DISTINCT host_scope, page_name FROM ads_manager_reports WHERE page_name IS NOT NULL AND host_scope = 'incepxion';`
Then the same with `AND (host_scope = 'likha' OR host_scope IS NULL)` in place of the `host_scope` test, for the default
company. Expected: "Using index for group-by".

The test database shows the same in SQLite `EXPLAIN QUERY PLAN`. The remittance and hold tests assert
`SEARCH … USING INDEX` for every statement, and fail on the old SQL with `SCAN`.

## Collation check (`LOWER(status)`)

`from_jnts.status` is `varchar(255) utf8mb4_unicode_ci` (case-insensitive), so `LOWER()` was dropped. PostgreSQL keeps `ILIKE`.

## Tests

| Case | Test | Red line before the fix |
|---|---|---|
| S-380.1 | `RemittanceCompanyTest::test_S_380_1_…` | likha totals `[2, 350.0, 3, 112.0, 1]` instead of `[1, 100.0, 1, 36.0, 0]` |
| S-380.2 | `RemittanceCompanyTest::test_S_380_2_…` | green before and after (e53f4590's numbers: 2 delivered, COD 1,200, 3 pickups, SF 109, remittance 1,064.12) |
| S-380.3 | `RemittanceCompanyTest::test_S_380_3_…` | `420.0` instead of `170.0` |
| S-380.4 | `RemittanceCompanyTest::test_S_380_4_…` | green before and after (the same rows as `DATE()`) |
| S-380.5 | `AdPageListTest::test_S_380_5_…` (A4) | likha list `Shop B, Shop I, Shop I2, Shop L` |
| | `LikhaOrdersListTest` (A6) | `Buyer L, Buyer I, Buyer I2` |
| | `ItemTypeListsTest` (A7, 2 tests) | `Soap I, Soap I2, Soap L` for likha, on both screens |
| | `SupplyAdSpendTest` (A2) | the ad spend statement has no `host_scope` |
| | `OrderChannelGateTest` (A3, 2 tests) | gate `[2, 1, false]` instead of `[1, 0, true]` |
| S-380.6 | `RemittanceCompanyTest::test_S_380_6_…` | `SCAN from_jnts \| USE TEMP B-TREE FOR GROUP BY` |
| S-380.7 | `HoldSpeedTest` (2 tests) | numbers (with an unparseable `TIMESTAMP` row): green before and after; plan: `SCAN mo \| SEARCH fj …` |
| S-380.8 | `AnalystRtsCompanyTest` (3), `AdPageListTest::test_S_380_8_…`, `AdsPageIndexMigrationTest` (2) | likha keys `shop s, shop i`; daily est `50` instead of `12.5`; the active read has no key prefix; the page list SQL had no inner `DISTINCT host_scope, page_name` |
| S-380.9 | moved to the follow-up spec (Story changes) | |
| S-380.10 | `TwoCompanyRoutesTest` | on the e53f4590 app code, 18 statements without a company predicate: remittance ×3 per company, `/item`, `/likha_order/view` ×3, the item-type inline list, `/jnt/supply` |

The one-company SQL fixtures of 368i and 368m were re-recorded (`3b2de5ab`). The diff is only the 380 statements (the
analyst key prefixes and the ad page list); every other recorded statement and cache key is unchanged.

## Head and tests

| Run | Tests | Assertions | Failing | Skipped |
|---|---|---|---|---|
| Full suite on `0751d5aa` (`likha-prun.sh`, 396 units, 12 at a time) | 10,344 | 270,294 | 16 tests in 8 units | 28 |

No new failure. Each failing test, rerun:
- **The 3 known ones** (372 result): `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- **Chatblast speed (2):** `BigBroadcastTest` S_167_1 and `SequencePoolThroughputTest` BP_2_H, timing under load.
  `BigBroadcastTest` fails alone too, and the same way with the e53f4590 app code checked out (3,720 of 5,000). No
  Chatblast file is changed by this branch.
- **Parallel collisions (11), all pass when rerun:**
  - `AdPagesUploadTest` ×4 and the MetaAds upload tests ×3 hit "Permission denied" on the shared test-disk file
    `uploads/ads_manager_reports/t.xlsx`, which two units wrote at once. Rerun: `tests/Feature/Company/368c` OK (121
    tests), `tests/Feature/MetaAds` OK (372 tests).
  - `AstraAddressRulesTest` S_26_18 is a timing bound (30.6 s against 25 s); `AstraReplayCommandTest` S_31_3 also
    failed in the parallel run. Both files pass alone (100 and 19 tests).

Every PHP file the branch changes passes `php -l`. The new tests (`tests/Feature/Company/380/`, 21 tests) pass, and so do
`CompanyScanTest` and the re-recorded one-company SQL fixtures.

## Accepted findings

- **Known scan gap:** a row scope on one table of a statement covers the other tables of the same statement (a join, a
  `whereExists` subquery). For example, `ItemTypeMappingController::grouped` read `macro_output` beside a scoped
  `item_type_mappings` subquery (fixed here anyway), and the hold page's `from_jnts` join rides on the orders' scope.
- **S-380.10 can't see A3:** `where PAGE = ?` counts as a page predicate, so the shared-channel case is tested in
  `OrderChannelGateTest`.
- **`rts:daily-estimate` runs once, as the server's default company.** It is not in the per-company schedule loop, and its
  projection rows are the current company's, so the second company gets no daily Mira RTS estimate. This was already
  so before this branch; with this branch, its reads of the analyst rows are that same company's, consistent with its
  projection. The follow-up spec covers it.
- **`/jnt/item-types/grouped` reads all of `macro_output`** for distinct item names (no date range). Slow but not in this
  spec. Follow-up.
- **The item-summary `macro_output` aggregate** (5.6–7.8 s) goes to the follow-up (reviewer's answer 5).

## Merge danger

- **Code** (`fedb7a5a` … `0751d5aa`, everything but `677e6d1b`):
  - Door type: two-way.
  - Blast radius: what the remittance, hold, owner private, item, Likha order, item-type, supply and J&T order pages
    show. With one company on the server every changed statement returns the same rows (S-380.2, S-380.4, S-380.7, the
    one-company fixtures). With two companies each page shows only the viewer's company, as intended.
  - Revert: `git revert` the commits; no data is written differently.
- **Index migration** (`677e6d1b`):
  - Door type: two-way.
  - Release: its own run, off-peak, with `--path` (above).
  - Revert: `migrate:rollback --path=…` (drops the index online), or leave it; an unused index is harmless.

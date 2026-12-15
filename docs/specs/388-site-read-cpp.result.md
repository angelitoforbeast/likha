# Spec 388 result: a signed, view-only read of the CPP table

Branch `feat/388-site-read-cpp`, base `af861555`. The bot's side is spec 091 in the Forbeast repo.

## What changed

| Commit | What |
|--------|------|
| `f6f9b938` | The spec, saved as given. |
| `570b7885` | Pin of `/ads_manager/cpp` and `/ads_manager/cpp/data` for a CEO and a marketer, recorded on `af861555` before any change (`tests/Feature/CPP/CppPagePin388Test.php`, fixture `tests/Feature/CPP/fixtures/388-pin.json`). |
| `22854955` | `CPPController::buildData` read its statements through a `rowsOf()` hook so the read could cap them. Undone by `cafd301b`. |
| `edfdd1bb` | The read: `GET /api/gateway/site/reads/cpp` (`SiteReadController::cpp`, `App\Services\SiteRead\CppRead`, `CppReadRefused`), its signing path, and the tests. |
| `1b41d270` | The page scope maps Page ids through `BotcakeChat::pickerPages()` (the company's own pages) instead of the all-company map. `CompanyScanTest` gets the reasons for the read's two statements. |
| `4430eda9` | This result and qa slice 388. |
| `cafd301b` | **Grouped read, sized for live volume.** Orders are counted in SQL instead of loaded row by row (see "How the read counts"). `CPPController` is back to the base file plus `cellOf()`, the cell math the page and the read now share; the page's statements are unchanged. Caps: 200,000 ad rows, 200,000 order groups; budget 4 s. |
| (this commit) | This result and the qa rows, updated for `cafd301b`. |

## API contract

`GET /api/gateway/site/reads/cpp` sits behind `SiteReadGuard`, exactly like Replies and Results (spec 357):
- the same headers, signature, nonce, actor list and company choice (spec 378);
- every refusal happens before any CPP query.

Allowed query parameters:

| Param | Rule |
|-------|------|
| `from`, `to` | Both or neither. Each must be a real `Y-m-d` day with `from ≤ to ≤ today` (Manila), and the range is 1 to 31 days. With neither, the range is the page's default: the 7 days ending today. |
| `item` | Optional. 1–200 characters, no control characters, no leading or trailing space. It is an exact match on the item name, like the page's item filter. |
| `pages` | Spec 360: strictly ascending Facebook Page ids, comma-separated, at most 200. A `gateway:*` actor must send it; an exact pair may send it or not. Unknown ids are ignored. A list of only unknown ids gives an empty table. Another company's ids give 404 `company` (from the guard). |

Any other parameter, an array value, or a broken rule gives **422** `{"v":1,"error":"filters"}`.

Other answers:
- 401 `refused`, 403 `actor`, 404 `not_enabled` / `company`, 405 `method` (POST, HEAD, PUT, PATCH, DELETE), 413 `body` and 429 `slow_down` work as in spec 357.
- 503 `too_large` is returned for:
  - over 200,000 ad rows in the range;
  - over 200,000 order groups (one group is one day, page, item, price and status);
  - over 500 pages;
  - an answer over 1 MiB.
- 503 `too_slow` is returned when the 4 s budget runs out (one budget across the statements; each statement's MySQL limit is the time left).
- 503 `unavailable` is returned for anything else; it is logged.
- A refused read never returns part of the table.

Success is **200**, following the page's own script (`refreshAll`, Summary of ads with TOTAL, Performance by Date, and `dailyModeLines`):

```json
{
  "v": 1,
  "site": "likha",
  "generated_at": "2026-12-05T10:00:00+08:00",
  "data": {
    "from": "2026-12-01", "to": "2026-12-05", "item": null,
    "rows": [
      {"page": "Shop A", "spent": 150, "orders": 4, "cpp": 37.5, "cpi": 50, "cpm": 10, "tcpr_pct": 25,
       "main_items": [{"date": "2026-12-02", "items": ["Lamp"], "prices": ["350"], "tie": false},
                      {"date": "2026-12-01", "items": ["Tripod"], "prices": ["499"], "tie": false}]},
      {"page": "Shop B", "spent": 200, "orders": 4, "cpp": 50, "cpi": 50, "cpm": 10, "tcpr_pct": 0,
       "main_items": [{"date": "2026-12-02", "items": ["Fan"], "prices": ["899"], "tie": false}]}
    ],
    "by_date": [
      {"date": "2026-12-01", "spent": 100, "orders": 3, "cpp": 33.333333333333336, "cpi": 50, "cpm": 10, "tcpr_pct": 33.33333333333333},
      {"date": "2026-12-02", "spent": 250, "orders": 5, "cpp": 50, "cpi": 50, "cpm": 10, "tcpr_pct": 0}
    ],
    "total": {"pages": 2, "spent": 350, "orders": 8, "cpp": 43.75, "cpi": 50, "cpm": 10, "tcpr_pct": 12.5,
              "main_items": [{"date": "2026-12-02", "items": ["Fan"], "prices": ["899"], "tie": false},
                             {"date": "2026-12-01", "items": ["Tripod"], "prices": ["499"], "tie": false}]}
  }
}
```

The data above is made up; it is what the tests' Likha line returns.

- **`rows`** holds one row per page that spent anything in the range, in the page's order.
  - A page with no spend is left out, as on the page.
  - `cpp`, `cpi`, `cpm` and `tcpr_pct` are `null` where the page prints "—".
  - Numbers are unrounded; the page writes them with `toFixed(2)`.
  - JSON writes `150.0` as `150`.
- **`by_date`** holds only the days with spend, oldest first.
- **`total`** is the TOTAL row for all the pages returned, whatever their number.
  - The page shows TOTAL only when 2 or more pages are picked. The read always returns it, so the caller decides whether to show it.
- **`main_items`** holds the page's Item Names / Item Price lines: per day, latest first.
  - A line has the main items, their CODs as written, and `tie` when more than one item is the day's main item.

## Release steps

1. Merge `feat/388-site-read-cpp` into main and deploy to both sites the usual way.
   - There is no migration, no setting, no cache clear and no command.
2. Release order: the site goes **first**, then the bot (spec 091).
   - A bot released first gets a plain 404 from this route and shows its "can't use the answer" error state (tested on the bot).
3. Switches: none new. The read uses the existing `site_read.actors` / `company.<co>.site_read.actors` rows (spec 357/378/360). A site where the row is off answers `not_enabled`.
4. Check after the deploy:
   - Sign one read from the bot's Sites → CPP screen for each site.
   - Open `/ads_manager/cpp` as CEO and as Marketing; it should look as before.

**Way back:** revert `cafd301b`, `1b41d270`, `edfdd1bb` and `22854955`, then deploy. The route is gone, so the bot shows its error state; nothing to undo in data. The pin test (`570b7885`) can stay. `cafd301b` alone cannot be reverted to go back to the row-by-row read: that read refused live volume.

## How the read counts

The page (`CPPController::buildData`) loads every ad and order row of the range into PHP. Live has about 13,000 orders a day (410,740 in the last 31 days, both companies), so the first version of the read, which loaded the same rows with a 60,000-row cap, refused even the default 7 days. The read now asks MySQL for the orders already counted:

- **Orders:** one statement per company scope part (`OrderPages::scopeParts`), grouped by the exact bytes of `ts_date`, `PAGE`, `ITEM_NAME`, `COD` and `STATUS` (`GROUP BY BINARY …`, so "Lamp", "lamp" and "Lamp " stay apart as in the page's PHP), with `COUNT(*)` and `MIN(id)` per group.
  - The parts: with one company on the server, or no 368d side table, one statement with the page's name rule. With the side table and two companies, two: orders with a `macro_output_pages` row of the company (a join), and orders without a row whose page name is the company's (an anti-join). Every order is in exactly one part, so the counts add up; `test_S_388_A_1_with_the_368d_side_table…` checks this against `buildData`.
  - On MySQL the part without a join is read by the `ts_date` index (`FORCE INDEX`, only if the index exists). Without it MySQL picked a full table scan for 31 days, which grows with the whole table.
  - Rows are streamed with a cursor and added into the cells as they come; PHP holds the cells, not the rows.
- **Ads:** few rows (one per ad and day), so the read runs the page's own ad statement and sums it row by row, in the page's row order. The spend is then the page's float to the last bit. (`SUM()` in SQL is exact decimal; the page adds floats one by one, and a cost of exactly half a cent then rounded differently in 22 of 3,100 test cells. Summing as the page does removes that.)
- **The cell:** `CPPController::cellOf()`, now used by both the page and the read: counts from the status groups; item names and (item, price) pairs from the item groups in order of each one's first row id, which is the order the page meets them.
- **The page name** of a cell is its first ad row's (page order), else its first order's (lowest id). The page uses its first order row in its statement order; for a page spelled two ways on the same day with no ads those could differ in spelling only, and the page itself gives no order for that case.

**Same numbers on live-sized data (local MySQL, below):** the read's matrix and the page's `buildData` matrix for 31 days, 7 days and 1 day were compared as JSON: all 3,100 cells (100 pages x 31 days) identical, every field, every float. The Node test (`CppReadSameNumbersTest`) still runs the page's real script against the read.

## Tests

| File | Tests | Stories |
|------|-------|---------|
| `tests/Feature/SiteRead/SiteReadCppTest.php` | 35 | A.1, A.3, A.4, A.6, and "writes nothing" |
| `tests/Feature/SiteRead/SiteReadCppCompaniesTest.php` | 4 | A.1, A.2, A.4 (two companies; with and without the 368d side table) |
| `tests/Feature/CPP/CppReadSameNumbersTest.php` | 1 (14 comparisons) | A.1: the real page script in Node and the read compare cell for cell (every page; every page picked with TOTAL; item Tripod; item Lamp; a page list) |
| `tests/Feature/CPP/CppPagePin388Test.php` | 1 | A.5: status, view data and HTML hash for CEO and marketer, 4 requests each, against the base recording |

- `tests/Feature/CPP`: 146 tests pass.
- `tests/Feature/SiteRead`: 207 tests pass (the 357/360/378 read tests unchanged).

Full suite (`likha-prun.sh`, 403 units, 10,718 tests, on `cafd301b`): 4 failures in 4 units.
- Known on main: `ExampleTest` and `ItemTableFitScriptTest`.
- Parallel-only, each passes when run alone on this branch:
  - `AstraReplayCommandTest` (19 pass), known parallel-only;
  - `GatewaySendStallsTest` "100 rows" drive-gap timing (14 pass).
- No new failures.

The earlier run on `1b41d270` (10,715 tests) had 8 failures in 6 units, all known or parallel-only: `SequencePoolThroughputTest`, `AdPagesUploadTest` (`Company/368c`), `OneCompanySqlTest` (368d C) and `AdsDataHealthAfterUploadTest` (`MetaAds`), each passing alone.

The first run, before `1b41d270`, also failed `CompanyScanTest`. That was this change's: the two new reads had no reason in `scan-allow.php`, and it is fixed.

## Timings and EXPLAIN (local MySQL 8.0.42, made-up data)

A throwaway MySQL 8.0.42 on this PC (1 GB buffer pool), `utf8mb4_unicode_ci`, the site's indexes, strict `ONLY_FULL_GROUP_BY`:

- `macro_output`: 1.56 M orders over 120 days, 13,000 a day; **403,000 in the 31 days** 2026-11-15..12-15. 100 pages, half Likha's, half Incepxion's; 4 items, 3 price spellings, 5 statuses.
- `macro_output_pages` (368d side table): rows for 30% of orders (468,000), `host_scope` likha or incepxion.
- `ads_manager_reports`: 72,000 rows, 600 a day (18,600 in 31 days).

**End to end in the app** (`CppRead::read()`, real statements, one company on the server, so all 403,000 orders in one statement, the biggest case), 3 runs each:

| Range | Read | Groups | PHP peak | Answer | Page's `buildData` on the same rows |
|-------|------|--------|----------|--------|------------------|
| 31 days | 1.62–2.27 s (with the `ts_date` index forced: 1.71–1.86 s) | 45,365 | 81 MB | 45 KB | 9.1–11.9 s, 724 MB |
| 7 days | 0.28–0.39 s | | 51 MB | 39 KB | |
| 1 day | 26–37 ms | | 43 MB | 22 KB | |

**Each statement, per company with the side table** (`EXPLAIN ANALYZE`, the app's SQL with Likha's name list as `Company::scope` writes it; 2 runs):

| Statement (31 days) | Plan | Rows | Time |
|---------------------|------|------|------|
| ads, the page's statement | table scan on this small table (on live it is the same statement the page already runs) | 18,600 | 16–26 ms |
| orders, one company on the server | range on `macro_output_ts_date_index`, aggregate in a temporary table | 403,000 read, 45,365 groups | 1.48–1.58 s |
| orders, Likha by name list (no side table) | range on `ts_date`, filter on the name list | 24,180 groups | 1.00–1.05 s |
| orders, Likha part 1: side-table rows with `host_scope = 'likha'` | scan of `macro_output_pages`, eq_ref on `macro_output` PRIMARY | 40,300 orders, 4,960 groups | 0.35–0.53 s |
| orders, Likha part 2: no side-table row, name list | range on `ts_date`, anti-join on the materialized side table | 161,200 orders, 19,220 groups | 1.53 s |

So one company with the side table is about **2.0–2.1 s of SQL** for 31 days, and Incepxion the same. The 4 s budget leaves about 2x margin and stays under the bot's 5 s transport timeout. Times on this PC varied up to ±30% between runs; without the forced index, part 2 took 2.35–2.5 s (full table scan).

Other shapes measured and not used: the page's `EXISTS … OR …` scope in one statement (5.4–8 s, once over the limit); one `LEFT JOIN` statement grouping `host_scope` too (3.3–3.5 s); separate item and status statements (each a full pass, about 2x the work).

- **Time limit in the app on MySQL:** the order statement with 50 ms left was stopped by MySQL and answered `too_slow` after 100 ms.
- **Byte grouping on MySQL:** in a `utf8mb4_unicode_ci` column, a plain `GROUP BY` made "Lamp", "lamp", "Lamp ", "Lamp" and "Lámp" one group of 5; the read's `GROUP BY BINARY` gave four groups (Lamp 2, lamp 1, "Lamp " 1, Lámp 1), as the page's PHP does.
- **Growth:** part 1 reads the whole side table (it has no `host_scope` or date index); it grows with the side table, not the range. At 468,000 rows it is 0.35–0.53 s. If the side table grows several times over, an index on `(host_scope, macro_output_id)` would be the next step; not added here (no migration in this spec).

## Not decided by the spec (decisions made)

- **Range rules.** The read takes 1–31 days ending today or earlier, and refuses anything else with 422. The page instead accepts any range and swaps reversed dates.
  - 31 days is the bot's limit too.
  - The default with no dates is the page's own: the 7 days ending today.
- **`item` is an exact name**, as the page's item filter. Surrounding spaces are refused rather than trimmed.
- **Page scope** maps 360's Page ids to page names through the company's own Page list. It then keeps rows by the CPP page's own key (spaces and case ignored), so "shop  a" in the data counts as Shop A.
- **Left out of the answer:**
  - Days running: computing it can queue work through `SummaryDays::want`, and the read must write nothing.
  - Ad group rows, data freshness, charts, "other items" and the single-page layout extras.
- **Caps:** 200,000 ad rows, 200,000 order groups, 500 pages, 1 MiB, and one 4 s budget for all statements (constants in `CppRead`).
  - Groups, not orders, are capped: 31 days of live volume are about 45,000 groups on the test data (100 pages, 4 items, 3 prices, 5 statuses); live may have more items, prices and statuses per page, so the cap is about 4x that. Groups grow with variety, not with order count.
  - The budget is 4 s, up from 3 s: one company is about 2 s of SQL for 31 days at live volume. The bot's transport timeout is 5 s, unchanged.
  - The statement limit stays at most the budget (well under the 15 s query cap).
- **`/ads_manager/cpp/data` answers 500 at base:** `CPPController::data()` does not exist, and spec 381's route list already names it.
  - The spec says it should answer "as before", so the pin records the 500 and the route is left as is.
  - This is a spec/code mismatch to note, not fixed here.

## Spec review

- A.1–A.6 each have passing tests (table above). A.5 is pinned against a recording made on the base commit.
- The contract, release order, switches and way back are listed above.
- View only: the "writes nothing" test sees only the nonce row written, as for Replies.

## Correctness review

- **Same numbers.** The read counts orders in SQL and rebuilds the page's table in PHP. Four checks show the two give the same numbers:
  - the Node test runs the page's real script on the same data;
  - the read's output is compared cell by cell, formatted with the page's own functions;
  - the two-company tests equal `buildData` + `CppRead::table` under `Company::as`, with and without the side table;
  - on local MySQL with 403,000 orders, the read's matrix equals `buildData`'s for 31, 7 and 1 days, every cell and float.
- **Company.** The read's statements use the page's scopes (`Company::scope` for ads, `OrderPages::scopeParts` for orders: the same rows as the page's `OrderPages::scope`), and the guard runs the read as the signing company.
  - The page-name map is the company's own (`1b41d270`).
  - Another company's rows never appear in the tests.
- **Bounds.** Each statement is capped at cap + 1 rows, streamed; going over refuses the whole read, never part of it. The time budget is shared: a statement starting with less than 1 ms left is refused as `too_slow`, and each statement's MySQL limit is the time left.
- **Not tested:**
  - Two companies end to end in the app on MySQL: the per-company statements were timed directly (the app's SQL, table above), and the two-part sum is tested on sqlite.
  - Postgres (the live sites are MySQL). The grouping there is by value without `BINARY`, which is already byte-exact.
- **Parallel-only failures.** Both full-suite runs had a few failures that change from run to run and pass alone; none is in this change's area. The first run had `BigBroadcastTest` and `AdsDataRefusalTest`; the later ones are listed under Tests.

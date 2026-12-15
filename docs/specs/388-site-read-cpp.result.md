# Spec 388 result: a signed, view-only read of the CPP table

Branch `feat/388-site-read-cpp`, base `af861555`. The bot's side is spec 091 in the Forbeast repo.

## What changed

| Commit | What |
|--------|------|
| `f6f9b938` | The spec, saved as given. |
| `570b7885` | Pin of `/ads_manager/cpp` and `/ads_manager/cpp/data` for a CEO and a marketer, recorded on `af861555` before any change (`tests/Feature/CPP/CppPagePin388Test.php`, fixture `tests/Feature/CPP/fixtures/388-pin.json`). |
| `22854955` | `CPPController::buildData` reads its 5 statements (ads, and the 4 order branches) through `rowsOf()`. The page passes nothing, so it still calls `->get()`. The new `matrixForRead()` lets the read put a row cap and a time limit on each statement. The page's numbers, HTML and data are unchanged (the pin and the 145 CPP tests pass). |
| `edfdd1bb` | The read: `GET /api/gateway/site/reads/cpp` (`SiteReadController::cpp`, `App\Services\SiteRead\CppRead`, `CppReadRefused`), its signing path, and the tests. |
| `1b41d270` | The page scope maps Page ids through `BotcakeChat::pickerPages()` (the company's own pages) instead of the all-company map. `CompanyScanTest` gets the reasons for the read's two statements. |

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
  - over 20,000 ad rows or 60,000 order rows in the range;
  - over 500 pages;
  - an answer over 1 MiB.
- 503 `too_slow` is returned when the 3 s budget runs out (one budget across the statements).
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

**Way back:** revert `1b41d270`, `edfdd1bb` and `22854955`, then deploy. The route is gone, so the bot shows its error state; nothing to undo in data. The pin test (`570b7885`) can stay.

## Tests

| File | Tests | Stories |
|------|-------|---------|
| `tests/Feature/SiteRead/SiteReadCppTest.php` | 33 | A.1, A.3, A.4, A.6, and "writes nothing" |
| `tests/Feature/SiteRead/SiteReadCppCompaniesTest.php` | 3 | A.1, A.2, A.4 (two companies) |
| `tests/Feature/CPP/CppReadSameNumbersTest.php` | 1 (14 comparisons) | A.1: the real page script in Node and the read compare cell for cell (every page; every page picked with TOTAL; item Tripod; item Lamp; a page list) |
| `tests/Feature/CPP/CppPagePin388Test.php` | 1 | A.5: status, view data and HTML hash for CEO and marketer, 4 requests each, against the base recording |

- `tests/Feature/CPP`: 146 tests pass.
- `tests/Feature/SiteRead`: 204 tests pass (the 357/360/378 read tests unchanged).

Full suite (`likha-prun.sh`, 403 units, 10,715 tests, on `1b41d270`): 8 failures in 6 units.
- Known on main: `ExampleTest` and `ItemTableFitScriptTest`.
- Parallel-only, each passes when run alone on this branch:
  - `SequencePoolThroughputTest` (18 pass);
  - `AdPagesUploadTest` (2), as part of `Company/368c` (121 pass);
  - `OneCompanySqlTest` (368d C, 7 pass);
  - `AdsDataHealthAfterUploadTest` (2), as part of `MetaAds` (372 pass).
- No new failures.

The first run, before `1b41d270`, also failed `CompanyScanTest`. That was this change's: the two new reads had no reason in `scan-allow.php`, and it is fixed.

## EXPLAIN (local MySQL 8.0.42, made-up data)

The data was 200,000 ad rows and 1,000,000 orders over 400 days and 60 pages, with the indexes of the site's migrations. The statements are the read's own, with the `MAX_EXECUTION_TIME(3000)` hint and the `LIMIT cap+1`.

| Statement | Key | Rows read | Time |
|-----------|-----|-----------|------|
| ads, 7 days, one company | `day…` unique (range) | 3,499 | 29 ms |
| ads, 31 days, 10 pages (several companies) | `(page_name, day)` (range) | 2,590 | 48 ms |
| orders, 7 days, one company | `ts_date` (range, MRR) | 17,499 | 43 ms |
| orders, 31 days, 10 pages | `ts_date` (range) + filter on `PAGE` | 12,920 kept of 77,500 | 169 ms |

- Every statement is a range scan; there are no full scans.
- A 1 ms hint on a full scan stops with MySQL error 3024. `ReplyRows::TIMEOUT_CODES` turns that into `too_slow`.
- The page's sqlite and "no `ts_date`" fallback branches are bounded by the time limit only (the live sites have `ts_date`).

## Not decided by the spec (decisions made)

- **Range rules.** The read takes 1–31 days ending today or earlier, and refuses anything else with 422. The page instead accepts any range and swaps reversed dates.
  - 31 days is the bot's limit too.
  - The default with no dates is the page's own: the 7 days ending today.
- **`item` is an exact name**, as the page's item filter. Surrounding spaces are refused rather than trimmed.
- **Page scope** maps 360's Page ids to page names through the company's own Page list. It then keeps rows by the CPP page's own key (spaces and case ignored), so "shop  a" in the data counts as Shop A.
- **Left out of the answer:**
  - Days running: computing it can queue work through `SummaryDays::want`, and the read must write nothing.
  - Ad group rows, data freshness, charts, "other items" and the single-page layout extras.
- **Caps:** 20,000 ad rows, 60,000 order rows, 500 pages, 1 MiB, and one 3 s budget for all statements.
  - These are constants in `CppRead`, raised in code if needed.
  - With about 2,000 orders a day across the company, 31 days goes over 60,000 and answers `too_large`; the bot then asks for a shorter range.
  - **Check the live order volume before release** and raise `MAX_ORDER_ROWS` if 31 days should fit. The rows are summed per page, so the 1 MiB answer does not grow with orders.
- **`/ads_manager/cpp/data` answers 500 at base:** `CPPController::data()` does not exist, and spec 381's route list already names it.
  - The spec says it should answer "as before", so the pin records the 500 and the route is left as is.
  - This is a spec/code mismatch to note, not fixed here.

## Spec review

- A.1–A.6 each have passing tests (table above). A.5 is pinned against a recording made on the base commit.
- The contract, release order, switches and way back are listed above.
- View only: the "writes nothing" test sees only the nonce row written, as for Replies.

## Correctness review

- **Same numbers.** The read rebuilds the page's aggregation in PHP. Three checks show the two give the same numbers:
  - the Node test runs the page's real script on the same data;
  - the read's output is compared cell by cell, formatted with the page's own functions;
  - the two-company test equals `buildData` + `CppRead::table` under `Company::as`.
- **Company.** `buildData`'s statements are scoped by `Company::scope` / `OrderPages::scope`, and the guard runs the read as the signing company.
  - The page-name map is the company's own (`1b41d270`).
  - Another company's rows never appear in the tests.
- **Bounds.** Each statement is capped at cap + 1 rows; going over refuses the whole read, never part of it. The time budget is shared: a statement starting with less than 1 ms left is refused as `too_slow`.
- **Not tested:**
  - `too_slow` on MySQL inside the app. Only the hint and error 3024 were checked on local MySQL; sqlite has no time limit.
  - The Postgres order branch (the live sites are MySQL).
- **Parallel-only failures.** Both full-suite runs had a few failures that change from run to run and pass alone; none is in this change's area. The first run had `BigBroadcastTest` and `AdsDataRefusalTest`; the second is listed under Tests.

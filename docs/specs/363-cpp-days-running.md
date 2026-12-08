# 363 — CPP page: "Days running" of each page's main item

## Why
On `/ads_manager/cpp` (`CPPController::index` → view `resources/views/ads_manager/cpp.blade.php`, table `#summaryOfAdsTable`), each page row shows its main item(s) in "Item Names" (the daily most-ordered item + COD pairs, latest first, built in the browser by `dailyModeLines`/`modeItemsText`). The owner wants to see, per page, how long the page has been running its current main item, to judge whether an item is new or established when reading CPP.

The data exists already: `daily_page_primary_item` (migration `2026_04_24_000009_create_daily_page_primary_item_table.php`) has one row per `(ts_date, page_key)` with `primary_item`, `primary_item_key` (normalized item family), `primary_orders`, `total_orders_all`, filled by `App\Services\DailyPrimaryItemService` on every order import (rules in that class's doc comment). Indexes: unique `(ts_date, page_key)`, `(page_key, ts_date)`, `(ts_date)`, `(primary_item_key)`. `page_key` = LOWER(TRIM(page_label)); note that CPPController's own `$normalize` strips all whitespace, so match page names carefully (test a page name with inner spaces and mixed case).

## Stories and cases
**DR1 (P1).** As the owner, on `/ads_manager/cpp?start=…&end=…`, each page row has a "Days running" column showing how many **consecutive days, ending at the anchor day,** the page's main item has been its main item.
- H: page's primary item is "Item A" on every day Dec 1–Dec 8 and "Item B" on Nov 30; end = Dec 8 → **8**.
- Anchor day: the range's End date if the page has a `daily_page_primary_item` row that day; otherwise the page's latest row on or before End (e.g. today's orders not imported yet). The streak counts back from the anchor through days where `primary_item_key` is the same as the anchor's.
- A calendar day with no row for the page (no orders that day) **ends the streak** (it is "consecutive days").
- A day the item was the main item only through a tie (`is_tie`-style flag, if the table has one) still counts as that item's day.
- E: page with no row at all in the look-back window → "—".
- E: streak longer than the look-back window (use 120 days) → "120+".
- E: the start date of the range does not limit the count (a one-day range of Dec 8 still shows 8 in the example).

**DR2 (P1).** The cell explains itself: a hover title like "Item A · main item since Dec 1 (8 days)" using the table's `primary_item` label. If the table's item for the anchor day is not among the row's Item Names lines (the CPP lines are per item + COD and computed differently), the title says so ("main item by orders: Item A") so the owner is not misled; the number still comes from the table.

**DR3 (P2).** The column sorts like the other numeric columns (the table's existing sorter), "—" sorts last; "Copy Table" includes it; ad-group rows under an Ad-based page and the TOTAL row leave it blank. The "Show other items" checkbox and the multi-page filter behave as before.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| "Days running" = consecutive days the page's main item has been its main item, counted back from the End date | The owner picked this meaning (2026-12-08) over "days since first order of the item" and "days with ad spend" |
| Source is `daily_page_primary_item`, not a new scan of `macro_output` | It is already computed per day and indexed; a grouped scan of macro_output takes many seconds on production |
| Same change ships to both sites | Same code on both |

## Constraints
- One bounded query for all pages: `daily_page_primary_item` rows with `ts_date` between End − 120 days and End (uses `dppi_date_idx`), only the columns needed; compute the streaks in PHP. No N+1 per page. Do not touch `macro_output`.
- No migration, no new table, no change to `DailyPrimaryItemService` or how the table is filled.
- Don't change any existing column's values, order of rows, or the TOTAL math.
- Pass the values to the view the way `freshness` is passed (a page => value map); escape everything shown (the view already has `esc`).
- Laravel conventions of this repo; feature tests in `tests/Feature`. If the CPP view has render-pinning tests (e.g. a byte-for-byte base pin), update them deliberately and say so in the result.
- Known base test failures on main: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest`. Confirm them on base 075b1bea and add no new failures. Run the full suite with nothing else heavy running.
- Commit messages and anything committed name no person, no assistant and no session; no `Co-Authored-By`, `Claude-Session` or "Generated with" lines.
- No customer names or phone numbers in tests or screenshots; use made-up page and item names.

## Threat model and risk
- Untrusted: the `start`, `end` and `pages` query params (a bad date must not 500; keep the existing handling).
- Trusted: logged-in staff with access to the page.
- Risk tier: low. Read-only, one small indexed query.

## Allowed commands
- `composer install`, `php artisan test` (with filters), `vendor/bin/phpunit`, `php artisan route:list`, `php artisan serve` for a local look
- `git add`, `git commit`, `git push -u origin feat/363-cpp-days-running`

## Done when
1. Feature tests for DR1 (every case above, including the page-name matching), DR2 and DR3 pass; the full suite adds no new failures compared with base 075b1bea.
2. A screenshot of the CPP table with the new column on seeded data, in `docs/specs/363-*.png`.
3. `docs/specs/363-cpp-days-running.result.md` with what changed, the query and its row count/timing on a seeded table of ~300 pages × 120 days, the full-suite comparison, and a Merge danger section (blast radius, how to revert).
4. Branch pushed; no PR. Tell the session that started you when it is pushed, with the head sha.

## Out of scope
Other Ads Manager pages, the timeline pages, the daily output page, changing how the main item is chosen.

## Budget
Small-to-medium job. At most 2 attempts at the same failing step; then stop and report what you tried and what you need.

# 461 result: net profit per date for All Pages, and filters in the address

Base f6ee0b45. Branch feat/461-overall-per-date. Not pushed. No migration, no new table or index, no new route.

## What changed

`app/Http/Controllers/SummaryOverallController.php`
- 182-184 `params()`: `view=date` is kept only with All Pages; any other value is dropped, so the default view's cache key is
  the one it had.
- 294-310 `byDay()`: the (day, page) values of the pages with ad spend, by day.
- 443-444 the flag; 466-473 ad spend per (day, page); 493-507 the pages with ad spend over the range.
- 858-873 shipped, delivered, returned, gross, COD and delay from the "page share" columns the query of 455 already returns.
- 908-927 the items pass per date; 959-962 its unit costs.
- 1005-1023 the Estimated RTS of a page, moved out of the All Pages loop so both views use the same one (same rule).
- 1025-1053 the days added up; 1087-1088 which dates are shown; 1161-1162, 1264-1265, 1470-1471 labels and order;
  1316-1333 the projection of a day.

`resources/views/summary/overall.blade.php`
- 1-3 `x-init` removed: Alpine already calls `init()`, so every open asked for the data twice.
- 90-95 the page list (names passed as script values); 105-106 the item filter; 152-161 the switch; 287 the line above the table.
- 17-20 and 325 a narrower minimum for the item column of a single page, so the added column stays inside 1366 px.
- 450 the Net Profit column; 489-490 what the address may name; 495-513 `loadOrder()`; 554-564 the columns shown;
  627-650 moving a column by its key.
- 920-1025 the address: `addressQuery()`, `writeAddress()`, `readAddress()`, `changeView()`, `pickPage()`, `setView()`.
- 1027-1090 `reload()` and `init()` (Back and Forward).

Address: `page`, `start` + `end`, `view=date`, `item` (one per item) or `items=all`, `columns=all`, `rows=total`, `sort`, `dir=desc`.

Tests: `tests/Feature/SummaryOverall/PerDateTest.php` (6), `tests/Feature/SummaryOverall/AddressTest.php` (31) with
`tests/js/overall-address.cjs`, `tests/Feature/Company/461/SummaryPerDateCompanyTest.php` (6). No existing test was changed.

## Cases

On the old code 5 of 6, 31 of 31 and 4 of 6 of the new tests failed. The three that passed are guards (403, other values of
`view`, the reads of the live tables). All 43 pass now.

| Case | Test | Result |
|---|---|---|
| 1 hand-computed fixture, every column | `PerDateTest::test_case_1_...` | pass |
| 2 equal totals, unit costs unchanged (with a waybill on two days, on two pages, with two items) | `PerDateTest::test_case_2_the_totals_...`; for each company, in small chunks and with one company: `SummaryPerDateCompanyTest::test_case_2_...` | pass |
| 2 a unit cost that changes | `PerDateTest::test_case_2_when_a_unit_cost_changes_...` | pass, the difference is 20.00 = one parcel x (420 - 400) |
| 3 spend on one date, delivery on another | `PerDateTest::test_case_3_...` | pass |
| 4 orders without spend, spend without orders, nothing | `PerDateTest::test_case_4_...` | pass |
| 5 the existing views unchanged | `SameNumbersTest`, `SettledTest`, `Company/455` (byte for byte), all unchanged; `PerDateTest::test_case_5_...` | pass |
| 6 company and role | `SummaryPerDateCompanyTest::test_case_6_...` (2) | pass |
| 7 cache and Refresh | `SummaryPerDateCompanyTest::test_case_7_...` (2) | pass |
| 8 speed | `SummaryPerDateCompanyTest::test_case_8_...` | pass |
| 9 address | `AddressTest::test_case_9_...` | pass |
| 10 saved column order | `AddressTest::test_case_10_...` | pass |
| 11 1366 and 390 px | `docs/specs/461-screens/`: per-page, per-date (1366 and 390), single-page (1366) | the switch and filters fit |

Also checked by hand:
- Old and new `compute()` side by side on 60 made-up days: All Pages and four page names over four ranges, 20 answers, all the
  same JSON.
- The page clicked through in Chrome on made-up data: each filter, five times Back, Forward, a browser refresh, Refresh, page
  names with a quote, `&`, `#` and "ñ", wrong values. One data request per open.

## Case 2: why the two totals can differ
Per page costs every delivered parcel of an item at the unit cost of its last delivered day in the range. Per date costs each
parcel at its own day's cost. When a cost changed inside the range, COGS and Net Profit differ by exactly that change, and
Expected by the same cause. Every other column is equal.

## Case 8: queries and indexes
Per date runs the same number of statements as Per page (16 against 16 in the made-up run), and the statements on the orders
and the J&T table are the same ones. Only the ad spend read (grouped by day and page) and two reads of the page's own temporary
tables group differently. No temporary table was added.

| Read | Index |
|---|---|
| order ids, one read per day | `macro_output_ts_date_page_idx` (ts_date, PAGE), or `macro_output_ts_date_index` |
| orders by id | primary key |
| J&T rows by waybill | `from_jnts_waybill_number_index` |
| ad spend by day | the unique index that starts with `day` |

These are the indexes the migrations define. No plan was read on MySQL: there is no MySQL here and no access to the live one.

## Suite
`C:\tools\likha-prun.sh`, 10 at a time, with this worktree's own `vendor/`. The loaded class path was checked:
`C:\mira\mira\projects\likha-wt461\app\Http\Controllers\SummaryOverallController.php`.

| | Tests | Red |
|---|---|---|
| Base (f6ee0b45 + the spec) | 12,114 | 12 |
| This branch | 12,157 (+43) | 14 |

The 12 base reds are red in both runs. The two others are not from this change:
- `NightRun\AstraAddressRulesTest` S_26_18: a 25-second limit on a busy PC (26.8 s). Run alone on the base code it failed twice
  too (25.04 s and 25.32 s).
- `Org417\MakeTeamTest` S_417_4: fails now and then. A box id is 12 random hex digits; about 1 in 280 has digits only, and PHP
  turns such an array key into a whole number, so the chart takes the box for another one and refuses its own page
  (`pages_held`). Repeated 300 times it failed twice on this branch, both times with such an id, and not once on the base code.
  The org chart code is the same in both (no file of it is in this branch). It is a real fault of the org chart and needs its
  own fix.

## Rulings
- A waybill encoded on two days of a page counts once, on its first day, as Per page counts it once. The single-page view
  counts it on both days, as before, so for such a waybill the two by-date views differ.
- A day's Expected is the sum of its pages' projections, each with the page's own Estimated RTS from Per page. The day's
  Est. RTS% is the rate that projection used. It depends on the range, as on a single page: a short recent range has few
  settled days to estimate from.
- A picked or preset range is always written as dates, also when it equals the last 30 days. Otherwise the link would show other
  dates the next day. Only the untouched default is left out.
- Net Profit joins the limited columns only where a row is a date. Per page keeps its columns.
- The item filter is off per date, because a day lists no items. Picking a single page sets the switch back to Per page.
- Refresh keeps the picked items (it cleared them before); another page, range or view clears them, as before.
- An answer that comes late for an older view is dropped, and a failed request clears the rows, so no row stands under filters
  it does not belong to.

## Risks
- The per-date items query uses a window function in a grouped query. MySQL 8 supports it, but it ran on sqlite only here. Open
  Per date once right after release.
- Per date is not warmed: its first open in ten minutes is computed.
- Very many items picked one by one, but not all, make a long address, which a server may refuse on a refresh. All items is
  written as `items=all`.
- On a phone the table is wider than the screen, as before: Net Profit is off to the right.

## Way back
Release f6ee0b45 again. There is no data to undo. Cached per-date answers expire in ten minutes, and saved column orders are
read by the old page as before or replaced by its default order.

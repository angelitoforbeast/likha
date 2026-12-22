# 461 result: net profit per date for All Pages, and filters in the address

Base f6ee0b45. Branch feat/461-overall-per-date. Not pushed. No migration, no new table or index, no new route.

## What changed

`app/Http/Controllers/SummaryOverallController.php`
- 182-184 `params()`: `view=date` is kept only with All Pages; any other value is dropped, so the default view's cache key is
  the one it had.
- 295-310 `byDay()`: the (day, page) values of the pages with ad spend, by day.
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
- 450 the Net Profit column; 489-490 what the address may name; 495-512 `loadOrder()`; 554-564 the columns shown;
  627-650 moving a column by its key.
- 954-1025 the address: `addressQuery()`, `writeAddress()`, `readAddress()`, `changeView()`, `pickPage()`, `setView()`.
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

## Amendment 461-1: the top, the column header and the Total row stay in view

Base 95e85171 (fast-forward). View only: no change to the controller, the numbers or another page.

### What it does
- The page is as high as the window. The title bar, the filter card, a single page's cards and its Page Summary, the "Daily Ad
  Spend" line with its note and the column header stay; the Total row stays at the bottom. Only the rows between them move.
- With all columns, the header, the rows and the Total row move sideways together inside the table's box. Its sideways scrollbar is
  at the bottom of the window, always in reach.
- The Total row is the table's own last row, not a copy.

### Where the switch lies
The top stays when the window (without the browser's own bars) is at least 1024 px wide and at least this high:

| Width | Per page, Per date | A single page |
|---|---|---|
| 1200 px or more | 600 px | 720 px |
| 1024 to 1199 px (the buttons take two lines) | 660 px | 780 px |

Below that, and on every phone, the whole page scrolls: the top scrolls away and only the column header and the Total row stay.
So on a 1366x768 laptop, where the browser leaves about 650 px, Per page and Per date keep the top and a single page does not: its
cards and Page Summary leave no room for three rows. A window zoomed in counts as a smaller one.

### Whole rows on the screen (made-up data, 30 rows)
"Opened" is right after opening; "scrolled" is the least and the most while the rows move. Before, the Total row was not on the
screen, and scrolling took the filters away.

| View | 1366x768 before | 1366x768 now | 1366x650 before | 1366x650 now |
|---|---|---|---|---|
| Per date | opened 4, scrolled 5-7 | opened 7, scrolled 6-7 | opened 3, scrolled 4-6 | opened 5, scrolled 4-5 |
| Per date, all columns | 3, 3-6 | 5, 5-6 | 2, 2-4 | 3, 3-4 |
| Per page | 3, 4-5 | 6, 6-7 | 2, 3-4 | 4, 4-5 |
| Per page, all columns | 3, 3-4 | 5, 5-6 | 2, 2-3 | 4, 3-4 |
| Single page | 0, 4-5 | 4, 3-4 | 0, 3-4 | 0, 2-4 (page scrolls) |
| Single page, all columns | 0, 3-5 | 4, 3-4 | 0, 2-4 | 0, 2-3 (page scrolls) |

A page or date with many items has a taller row, so fewer fit.

### Lines (`resources/views/summary/overall.blade.php`)
- 6 the phone's smallest zoom; 26-32 the sticky header and Total row; 33-63 the frozen layout, for the screen only.
- 96-97 the class on the page, the window's size and the keys; 99-110 title bar, main and filter card; 250-316 the single page's
  cards; 320-329 the table's card, its title line with the note, and the table's box; 333, 362, 383, 412 header and Total row.
- 598-613 `frozen()` and `scrollKey()`; 1117 the size at the start.

Removed: `sticky top-16` on the header, the sticky title bar and `overflow-x: hidden` on the page.

### Tests
`AddressTest`: `test_461_1_the_total_row_...`, `test_461_1_the_frozen_layout_...`, and `test_461_1_the_top_stays_only_...` (11 window
sizes). All 13 fail on the page before.

| Folder | Result |
|---|---|
| tests/Feature/SummaryOverall | OK, 68 tests |
| tests/Feature/Company/461 | OK, 6 |
| tests/Feature/Company/453 | OK, 6 |
| tests/Feature/Company/455 | OK, 16 |

### Checked in Chrome (made-up data, 30 dates, 30 pages, and a table of three dates)
- 1366x768, 1366x650, 1366x560, 1024x768, 1024x600 and 390x844, at the top, middle and end. Where a table is wider, the sideways end
  too: every header cell and Total cell in line, and with the frozen top the window itself has nothing to scroll.
- The Total row's top edge has the same pixels in its normal place and when it stays at the bottom.
- After scrolling: sorting, dragging a column (the row stays equal to its data and in line), the item filter, Show all rows.
- Page Down, arrows, Home and End move the rows: right after opening, after a click on a button and on a checkbox. In a text field
  the keys stay with the field.
- The page list, item list, date picker and column window lie on top and inside the window.
- Printing: all 30 rows and the Total row, the header repeated on each sheet, as a normal page.
- Loading, no data and a failed request.

### Rulings
- The rows got lower too, only while the top stays: less space around the values, and a minimum width for the date and for Realized →
  Expected, so they break into fewer lines. With the top tightened alone, a single page showed one row at 1366x768. Text sizes are
  the same.
- While the top stays, a single page's three cards stand in a column beside its Page Summary, not above it. One under the other
  they left no room for the rows.
- Where the whole page scrolls, the title bar scrolls away as well: only the header and the Total row stay.
- On a phone the page can no longer be zoomed out below its normal size. Without that limit a phone takes the wide table as the
  window's size, and the bottom of that "window" is far below the screen. In return the columns to the right can now be reached by
  swiping, which replaces the last risk above.

### Open
- Ctrl+F itself was not tried: Chrome without a window has no find bar. The rows are all in the page, and a row brought into view by
  the browser stops between the header and the Total row.
- The phone was Chrome's phone mode at 390 px, not a real one, and Safari was not tried.
- Where the whole page scrolls, the Total row shows once the table itself reaches the screen, not while only the cards above it are
  on the screen.

Screenshots in `docs/specs/461-screens/`: `461-1-all-columns-top-1366x768.png`, `461-1-all-columns-middle-1366x768.png`,
`461-1-all-columns-sideways-1366x768.png`, `461-1-per-page-middle-1366x768.png`, `461-1-per-date-middle-1366x768.png`,
`461-1-single-page-middle-1366x768.png`, `461-1-per-date-middle-390.png`.

Way back: revert the commit "feat(summary): 461-1 ..."; nothing is stored.

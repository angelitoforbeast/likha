# 461: Overall Summary: net profit per date for All Pages, and filters in the address

Weight: bounded. Risk: medium (the owner reads profit from this page; the numbers must stay right).

## Why

/summary/overall gives one row per page when "All Pages" is chosen, and one row per date only when a single page is
chosen. The owner wants net profit per date for the whole company. The address also never changes with the filters, so a
refresh, a bookmark, the back button or a shared link always opens the default view.

## Behaviour

### A. Per date for All Pages
- With All Pages, a two-button switch "Per page | Per date" near the date range. Default "Per page": as today.
- "Per date": one row per date of the range, newest first, all pages together, with the total row at the bottom.
  Net Profit and Net Profit(%) are visible without "Show all columns". The other columns hold the day's sums or rates; the
  Page column shows "All Pages"; Items shows a dash (a day holds too many).
- Net Profit is the page's existing formula, by order date: gross of delivered − ad spend − shipping − COD fee − its VAT −
  COGS. "Realized → Expected" (with its settled percent) and Projected Net Profit(%) stay beside it, because the parcels of
  a recent date are still in transit and its Net Profit is not final. One short line above the table says that.
- With a single page chosen the switch is hidden: that view is already per date. Net Profit is visible there too without
  "Show all columns".

### B. Filters in the address
- Every filter change updates the address without a reload: page, start and end date, the switch, selected items, Show all
  columns, Show all rows, sort column and direction. A value at its default is left out; the plain address is the default view.
- Opening an address with values shows exactly that view, on the first load (one data request, not two). Back and Forward
  move between views and reload the data.
- A preset (Today, This Month and so on) writes its dates, so a link always shows the same dates.
- A wrong value (unknown page, bad date, start after end, unknown sort) falls back to its default without an error.
- Refresh's `fresh` is never written to the address.

## Decisions already made

| Decision | Why |
|---|---|
| Same address, query string through the browser history; no new route | The page and its access rule stay one |
| CEO and Owner only, as today, on the page and its data | Profit is theirs |
| The default view's numbers, cache key and warm-up do not change | It opens fast today (455) |
| Per date counts the same pages as Per page: those with ad spend in the range, with all their dates | The two views must describe the same business |
| COGS of a day uses that day's unit cost | More exact than the range's last cost |

## Cases (done-when)

1. Per date, two pages, three dates: every column equals a hand-computed fixture, Net Profit included.
2. The totals of Per date and Per page for the same range are equal in ad spend, orders, proceed, shipped, delivered,
   returned, in transit, gross and shipping. COGS and Net Profit are equal when unit costs don't change in the range; when
   they do, the difference is only that cost change (a test shows it), and the result file explains it.
3. A page with spend on one date and deliveries on another: neither is lost.
4. A date with orders but no spend, a date with spend but no orders, and a date with nothing: shown, shown, left out.
5. Per page, single page and the default view: same JSON as before the change (existing tests pass unchanged).
6. Another company's pages never enter a day's sums. A non-CEO gets 403 on both views.
7. The cache keeps the views apart; Refresh computes the one shown.
8. Speed: Per date for 30 days adds no query over the whole table. Name the indexes used and the number of queries against Per page.
9. Address: each filter writes and restores; defaults are left out; Back and Forward work; wrong values fall back; page
   names with `&`, `#`, `+`, spaces, quotes and "ñ" survive; items restore after the first load and only those that exist.
10. A saved column order from before the change still loads and shows the Net Profit columns.
11. 1366 px and 390 px wide: the switch and filters fit; screenshots of both views in docs/specs/461-screens/ with made-up data.

Also done when the whole suite adds no new failure against the base commit.

## Out of scope

Other summary pages, the formula itself, fee settings, export, the bot, release.

## Constraints

- Base commit f6ee0b45 (live). Work only in this worktree. Conventional Commits. Page text in English.
- The live order and J&T tables are very large: keep the day-by-day id reading of 453 and 455; no temporary table beyond what the page uses now.
- No names of people and no decision ids in code, comments, commits, spec or result; say "the owner".
- No Co-Authored-By, Claude-Session or "Generated with" lines.
- Never read or print `.env`, tokens or secrets. No access to live servers or databases.
- Test with this worktree's own code: a linked `vendor/` can load another worktree's classes. Prove the loaded path.
- Two tries at the same failing step, then stop and report.

## Report back

`docs/specs/461-overall-per-date.result.md`: files with line numbers, each case with its test name and output, suite totals
against the base, rulings made on the way, risks and the way back.

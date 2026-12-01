# Result: spec 346, the prices of the other items on the CPP page

**Status:** built and tested. Not reviewed, not pushed, not released. The full test suite hasn't run; it's left for after the review.
**Date:** 2026-12-01 to 2026-12-02
**Branch:** `feat/346-cpp-other-prices`, from 33b4ef99 (spec 345, not live yet). The code is final at 3ac78ecd, and the tests at 24c965dd. The commit after 3ac78ecd only adds this result, the stories and the screenshots.

## Plan

1. **Tests first.** New tests run the page's own script in Node (`tests/js/cpp-page.cjs`, the one from 342) and must fail on the base. The fixtures of 342 and 345 already hold what the page showed with the checkbox off.
2. **The prices:** the function that finds the other names also collects each name's prices from the same pairs. `fmtPrice()` writes them, as in the main lines. Two CODs that are written the same way count as one price.
3. **Where they go:** a second list in the Item Price cell, made of elements with `textContent`. It's added and taken out together with the names, after the sort is attached, so the sort and both copies don't see it. It uses the names' CSS rule, including the width that doesn't make a column wider.
4. **Level lines:** names and prices are in different table cells, and either can wrap. CSS can't give a line in one cell the height of a line in another without changing the table. So both lists are grids, and a small script gives each name and its price the same row height. A `ResizeObserver` runs it before the browser paints, and again when a line changes size. It only watches while the checkbox is on. It also lines up where the lists start: the server keeps line breaks inside an item name, so a main name can have more lines than its price.
5. Break the important rules one at a time in a separate copy, run all of `tests/Feature/CPP`, and measure in the installed Chrome on 127.0.0.1 with made-up data.

**Changed after the first version (36875fb8),** because of what the Chrome check showed:

- **Prices were split inside the number (fixed in 2f83cc65).** In the narrowest Item Price column (49.5 px), ₱1,299 became "₱1,29" and "9". With ordinary data, this happened to every price of ₱1,000 or more at all three widths: 8 of 10 prices. Each price is now its own `<span>`, and the list only wraps between prices. A price can use the empty padding of the two cells on its left, where it may cross the line between the columns, but never the names' space. The column doesn't get wider.
- **The unticked table was slower to draw (fixed in 24c965dd).** With 200 rows, it took 99 ms instead of the base's 35 ms. `toLocaleString()`, in `fmtPrice()`, ran about 5,200 times for 13 CODs. The new code now remembers each COD's text. It also sets heights only in rows where a name and its prices have different heights. `fmtPrice()` didn't change.

## What changed

| File | Change |
|---|---|
| `resources/views/ads_manager/cpp.blade.php` | The prices, their style, the levelling, and the checkbox's tooltip (it said "Names only"). It's the only app file that changed |
| `tests/Feature/CPP/CppOtherPricesTest.php` | New: 13 tests |
| `tests/js/cpp-page.cjs` | Lets a test read the prices, see which lines are watched, and say that sizes changed. Nothing that was there changed |
| `CppOtherItemsTest`, `CppSafeTextTest` | One comparison changed in each (below) |
| `docs/specs/346-*`, `qa/stories.md` | The spec, this result, 5 screenshots and the stories |

**The two older tests:** `test_S_342_3_1_and_3_2_*` and `test_S_345_3_1_*` compare the ticked table with one that has only names. Spec 346 adds prices to it, so both failed. They now first take out the list of prices, only at the end of a row's last cell and only if every price is plain price text. Everything else must still be exactly the same. No check was removed, and the fixtures didn't change.

**Details the spec doesn't give:** if a blank or unusable COD has as many orders as a real price, the real price is first. CODs written the same way (such as 499 and 499.00) are one price, and their orders are added up.

## Checks

PHP is Herd's `php84/php.exe`, with a copy of likha-wt342's `vendor` (its `composer.lock` is the same).

| Check | Result |
|---|---|
| `vendor/bin/phpunit tests/Feature/CPP` on 33b4ef99, before any change | 105 tests, 1,045 assertions, OK |
| The first version of the new tests, with the base's view (6c071b3b) | **12 of 13 failed:** there were no prices. The other one (`test_S_346_4_2_*`) checks that nothing else changed, so it should pass |
| The final new tests, with the base's view, in the separate copy | The same 12 of 13 failed |
| All CPP tests with the first version of the view | 118 tests, 2 failed: the two older tests above |
| `vendor/bin/phpunit tests/Feature/CPP` on 3ac78ecd (the final code) | **118 tests, 1,195 assertions, OK:** the same 105 and the 13 new ones |

While the tests were being written, two had mistakes of their own (fixed before 6c071b3b), and one expected the wrong number of lines: 12 instead of 20 (fixed before 36875fb8).

**Broken on purpose, in Node:** 13 ways, one at a time, in a separate copy of 3ac78ecd with `CppOtherPricesTest`. The view was restored after each, and all 13 were caught.

| Break | Tests that failed |
|---|---|
| 1. The price order ignores the orders | 6 |
| 2. Ties go to the higher price | 6 |
| 3. Prices aren't written like the main prices | 8 |
| 4. An ad group uses the page's orders | 4 |
| 5. Only dates with spend count | 7 |
| 6. Pairs with no orders count | 1 (S-346.2.2) |
| 7. Prices are written as HTML | 1 (S-346.5.1) |
| 8. Copying and unticking leave the prices | 3 |
| 9. The lines are still watched when unticked | 1 (S-346.3.2) |
| 10. Prices go in the Item Names cell | 9 |
| 11. The space set before is counted again | 1 (S-346.3.1) |
| 12. Only one list gets the row heights | 1 (S-346.3.1) |
| 13. The lists are added before the sort is attached | 1 (S-346.4.3) |

**Broken on purpose, in Chrome:** 7 layout rules, one at a time, in a copy of the rendered page. All 7 were caught.

| Break | Failed checks |
|---|---|
| L1. Nothing is levelled | 12 (gap average 59.4 px, max 163.2 px) |
| L2. The lists can start at different heights | 6 (gap average 6.7 px, max 40 px, with a line break in a main name) |
| L3. The lists use their own width | 2 (the price column went from 123 to 175 px) |
| L4. A price can be split | 3 |
| L5. The prices have another size | 15, with the corrected check (below) |
| L6. The prices are aligned to the left | 15 |
| L7. Levelled only the first time (full check) | 5. The 3 printed ones are two window resizes and a font that loads late (max gap 158.3 px) |

**A mistake in the check:** at first, L5 was caught by 3 failed checks, but not by the one for style. That check read the line around the price, not the price itself. It now reads each price, and fails with L5. After this, L5 and the whole check on the good page were run again; the other six breaks weren't.

## Browser check

Run in the installed Chrome (headless, with its own empty profile), with pages the server rendered from the base and from 3ac78ecd, made-up data put in, and real clicks. A small local server sent the pages, `cpp-sort.js` and a made-up snapshot answer. Chrome could only reach 127.0.0.1, and it asked for nothing else. Copies went to a stand-in, not the PC's clipboard. The scripts aren't committed.

**The last run had 197 checks: all passed.** All the gaps below are between the top of a name's first line of text and the top of its price's first line.

| Level check | Pairs | Gap: average, then max |
|---|---|---|
| All 51 level checks together | 2,362 | 0.0001 px, 0.0156 px |
| 1600, 1280 and 1024 px, each ticked twice, with three sets of data | 103 per tick, 37 in ad groups | 0 px, 0 px |
| 200 rows with 6 other items each (from the speed check) | 1,200 | 0 px, 0 px |

- **Level lines** were also checked after these:
  - sorting by 4 columns, two item filters, going back to All Items, and both Copy buttons
  - window resizes between 1900 and 1024 px, also with data where the columns change
  - hiding the table at 800 px and showing it again
  - a date change, with the box already ticked when the page opened
  - picked pages with TOTAL
  - a font that loaded late, for the whole page and for the lists only. Both changed how lines wrap
  - page styles that loaded late
  - screen scales of 1.1, 1.25 and 1.5

  The data has several main lines, ties, main names with a line break, long names with and without spaces, up to 25 prices for one item, and ad groups. After the resizes, the tables were as tall as newly opened ones.
- **Each level check** also checked that the prices are below the main lines, end where the main prices end (within 4.5 px, the limit of this check), and never overlap each other, go past the space allowed for them, or touch a name. Names and prices all had one style: 12 px, weight 400, `rgb(107, 114, 128)`, 17.6 px lines.
- **Unticked**, with each set of data and at each width: the same HTML, column widths, sideways scroll, and place and size of every cell as the base. Unticked again: the same HTML and cells as before.
- **Ticked:** every column and the table are exactly as wide as unticked. In a window tall enough for the whole page, so is the sideways scroll. A click asks for nothing and draws no chart.
- **Sort and copy:** the same order as an unticked page after each of 3 clicks on all 9 headers. Both Copy buttons copy the same text as an unticked page, with one snapshot each. TOTAL and the one-page view don't change.
- **Whole prices:** at all three widths, no price of up to 8 characters was split (₱1,499.5 is 8). In the narrowest column, two made-up ones were: ₱9,171,234,567 and ₱1,234,567.89.
- **No script errors**, and none from the `ResizeObserver`.

**The styles:** Tailwind's base styles, and the classes that are in it, are real Tailwind v3 rules from Laravel's error page in this worktree's `vendor`. The page's other classes were written by hand from Tailwind v3's definitions. The page's and the layout's own `<style>` rules are real. Chart.js was a stand-in. Alpine and the icon font weren't loaded, and the page's real Tailwind script wasn't run. That script makes its styles in the browser; here, one check loads the styles after the table is drawn.

**Earlier runs:**

- **The first full run had 4 failures out of 137 checks.** Three were the width check, with short pages: the columns were the same, but ticking made the page taller than the window. Its own vertical scrollbar appeared and took 10 px from the panel. The check now compares the columns on their own, and the sideways scroll in a tall window. The fourth was the late font, which the test had loaded too early.
- **First screenshots:** taking them resized the page, which moved the content under the sidebar. That didn't happen when the page opened or after a click.
- **Screenshots:** the L7 break's full check replaced them with ones from the broken page. They were deleted, and the last run took the ones committed here.

### Not new, but it can show

- **When ticking makes the page taller than the window,** the page's own vertical scrollbar takes 10 px from the panel. In both cases where this happened at 1024 px, the panel already scrolled sideways, and it scrolled 10 px more: from 24 to 34 px, and from 431 to 441 px. The base does the same when its names make the page tall enough: it also went to 34 px in the first case, but stayed at 431 px in the second. So the prices can make this happen on pages where the names alone don't. **If a table only just fits its panel, the 10 px could also start new sideways scrolling.** This wasn't seen.
- **The table's panel ends about 24 px past the window** (9 px with the vertical scrollbar at 1600 px), because the layout puts a 24 px gap between columns of 1/3 and 2/3. The base does the same with these styles. Check this on the real page. For the screenshots, the test scrolled the panel and the page to the right, so the prices show. Staff can't scroll the page itself that way.

Screenshots: `346-1-ticked-1600.png`, `346-2-ticked-1280.png`, `346-3-ticked-1024.png`, `346-4-unticked-1280.png`, and `346-5-narrow-price-column-1024.png`, where the last item is the made-up 10-digit COD.

## Speed with 200 rows

Chrome at 1600 px, 12 runs of each, in alternating order. Times are in milliseconds from the action until it's painted, as average, then max. For the resize, it's the browser's main-thread work. Other work was running on this PC. The code measured is 24c965dd: 3ac78ecd only changes a comment.

| Action | Heavy data: base | Heavy data: new | Ordinary data: base | Ordinary data: new |
|---|---|---|---|---|
| Draw the table, unticked | 34.9, 40.3 | 41.9, 49.6 | 29.6, 34.7 | 34.0, 40.3 |
| Tick | 29.9, 51.8 | 99.0, 113.3 | 23.2, 33.4 | 33.5, 48.5 |
| Draw the table, ticked | 47.5, 57.1 | 130.0, 175.1 | 35.2, 45.4 | 45.2, 51.5 |
| Sort, ticked | 39.6, 61.5 | 72.1, 89.0 | 32.4, 45.0 | 41.9, 56.9 |
| Resize from 1600 to 1300 px, ticked | 25.4, 54.8 | 67.1, 90.3 | 19.1, 22.3 | 27.0, 33.3 |
| Untick | 22.8, 36.7 | 25.9, 34.2 | 24.4, 33.2 | 19.9, 36.4 |

- **Heavy data:** 4 dates and 6 other items in each row (1,200 in all), at up to 3 prices each. **Ordinary data:** one date and 2 other items in each row (400 in all), at one price each. How many the real page has wasn't checked.
- `levelOtherItems()` alone took 2.8 to 4.4 ms in the first heavy run, and 4.0 to 8.0 ms in the second, with the final code (1,200 pairs). With ordinary data, it took 1.0 to 1.8 ms. These are ranges of 10 calls each.
- A test on 2f83cc65, with the heavy data, showed that most of a tick's extra time is the browser laying out more text. Levelling was about 35 of the 94 ms of main-thread work. That includes a second layout.
- **With ordinary data,** each action except unticking took 4 to 10 ms more on average, which staff shouldn't notice. **With the heavy data,** a tick took about 70 ms more and a ticked draw about 83 ms more. A ticked draw is the one that could be noticed.

## Evidence for each story

| Story | Evidence |
|---|---|
| S-346.1 | `test_S_346_1_1_*`; Chrome (style, alignment, place) |
| S-346.2 | `test_S_346_2_1_*` to `test_S_346_2_4_*` (the last with the server's own data) |
| S-346.3 | Chrome (the table above); `test_S_346_3_1_*` and `test_S_346_3_2_*`. Limit: the sideways scroll case above |
| S-346.4 | `test_S_346_4_1_*` to `test_S_346_4_5_*`; the 342 and 345 fixtures; Chrome |
| S-346.5 | `test_S_346_5_1_*`, also with a price function that lets the COD through. In Chrome, a name with tags was in the data and drawn, but no name with code that could run was tried. |

## Not tested

- The full suite, real data, a real sign-in, the live site's styles and outside scripts, the live page's speed, other browsers, and printing.
- In Chrome: names with code that could run (Node only), the page picker's Apply and the quick dates (their code didn't change), and Copy Table on the one-page view.
- Below 1,024 px, the table is hidden, as in the base (checked at 800 px). Phones weren't checked.

## Different from the spec

- **Sideways scroll:** S-346.3 says no new sideways scrolling. No column or table gets wider. But a page that becomes taller than the window can lose 10 px to its own scrollbar, as explained above.
- **Very long prices:** one that's too long for the space (such as a 10-digit COD) is still split inside its number, because the column can't get wider.

## Release branches

Run `git merge-tree` again with the final commit before a release. This is done after this result is committed, so the results are in the final report.

## Way back

Nothing is released, so for now, leave the branch unmerged. After a release, revert this spec's code and test commits, newest first (3ac78ecd, 24c965dd, 2f83cc65, 36875fb8 and 6c071b3b), as a new release. The code and the two older tests then go back to spec 345's version. There's no migration, setting or new stored data. The saved choice `likha.cpp.otherItems` keeps its meaning.

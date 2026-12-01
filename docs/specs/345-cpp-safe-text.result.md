# Result: spec 345, text from data can't run as code on the CPP page

**Status:** built and tested, with one exception to S-345.4 (below). Not reviewed, not pushed, not released. The full test suite hasn't run; it's left for after the review.
**Date:** 2026-12-01
**Branch:** `fix/345-cpp-safe-text`, from e93c7d86 (spec 342). The product code is final at 768acabb, and the tests at 30654005. The other commits after 768acabb only change this result and the stories.

## Plan

1. **List every place** in `cpp.blade.php` that puts data into the page, including the server's `{{ }}` and `@json`. Check in `CPPController` and the framework what each value can hold.
2. **Tests first.** `tests/js/cpp-page.cjs` will also keep a list of every element the script draws from HTML, even ones replaced right away. The tests allow only the page's own tags and attributes, and compare each shown, copied and chosen name with the original. They must fail on the base for every unsafe place. The fixture from 342 already compares ordinary text with the code before 342.
3. **Tables and titles:** the page's own `esc()`, where each value is put into the HTML. The HTML is still read the same way, so spaces, sort and copied text don't change for ordinary text.
4. **Item filter:** build the choices as elements, with `textContent` and `setAttribute`, so the saved value is the exact name. The order, classes and text stay the same.
5. **Addresses inside the script:** `@json`, because `{{ }}` is for HTML and turns `&` into `&amp;` there.
6. Undo each fix on purpose, run all of `tests/Feature/CPP`, and check in the installed Chrome with made-up data and no outside connection.

**Added to the plan:** a second fixture, `345-base.json`, recorded with the base's view. It has ordinary names with accents, `&`, quotes and emoji, and adds the one-page copy, every column's sort and "Show other items".

## What changed

| File | Change |
|---|---|
| `resources/views/ads_manager/cpp.blade.php` | The 11 fixes below and one comment. It's the only app file that changed |
| `tests/Feature/CPP/CppSafeTextTest.php`, `fixtures/345-base.json` | New: 20 tests, and the record of the base |
| `tests/js/cpp-page.cjs` | More for tests to use. What it did before is the same |
| `docs/specs/345-*`, `qa/stories.md` | The spec, this result and the stories |

No existing test changed. `public/js/cpp-sort.js` doesn't have the problem: it reads text and moves rows, and never writes HTML.

## Every place (S-345.1)

Lines are in `cpp.blade.php` at 768acabb.

### Fixed here

| # | Line | What it shows | Fix |
|---|---|---|---|
| 1 | 569–579 | Item filter: each item's text and `data-value` | Elements with `textContent` and `setAttribute`, no HTML. Before, the exact name was also lost if it had text like `&amp;` |
| 2 | 627 | Table title, with the chosen item | `esc()` |
| 3 | 687 | Page row: page name | `esc()` |
| 4 | 694 | Page row: main items | `esc()` |
| 5 | 758 | TOTAL: main items | `esc()` |
| 6 | 854 | One-page title: page name (from the address or the picker) | `esc()` |
| 7 | 896 | One page: items | `esc()` |
| 8 | 897 | One page: CODs | `esc()` |
| 9 | 897 | One page: the CODs' tooltip (`title`) | `esc()` inside the quotes |
| 10 | 539 | The page's address inside the script | `@json`. Laravel already encodes quotes and tags in `route()`, so this wasn't a way in, but `&` was read as `&amp;` |
| 11 | 1105 | The snapshot's address inside the script | The same |

### Already safe: shown as text, or escaped for where it's used

| Line | What it shows | Why it's safe |
|---|---|---|
| 124, 127 | Picked pages (from the address) and the picker's label | `{{ }}`, as an attribute in quotes and as text |
| 142, 144 | Each page in the picker: value and name | `{{ }}`, as an attribute in quotes and as text |
| 164, 169 | Start and end dates (from the address) | `{{ }}`, as attributes in quotes |
| 204, 232 | The timeline link and the sort script's address and version | `{{ }}`, as attributes in quotes. They're addresses of this app, and the version is a file hash |
| 236–238, 239, 241, 244 | `rawData`, `allDates`, `srvStart`, `srvEnd`, `adGroupRows`, `freshness` | `@json` turns `<`, `>`, `&`, quotes and the Unicode line separators into `\u` codes, so nothing ends the script. One exception is below |
| 332 | The "Ads spend as of" line | `textContent`. `className` (333) is one of two fixed values |
| 470–473 | "Show other items": names | `textContent`. The class is fixed |
| 572 | Item filter: the choice's class | One of two fixed values |
| 583–584, 1340–1341 | Chosen item: hidden value and label | `.value` and `textContent` |
| 688–689, 715–716, 891–892 | Tooltips of Amount Spent and Orders | `esc()` inside the quotes. They only have digits from a strict date pattern and fixed words |
| 713, 714, 721 | Ad group rows: kind, name and main items | `esc()`. The server only sends fixed kinds today |
| 1117, 1145 | Snapshot message, and the failure message | `textContent`. The style (1134–1144) is fixed |
| 1240–1243, 1250–1253 | Picker: count, hidden value and label | `textContent` and `.value` |
| 540–547 | Dates and pages in the new address | `searchParams.set` encodes them, and the address starts with the app's own |
| 975–998, 953 | Charts: labels, values, tooltips and value labels | Chart.js draws them on a canvas, not as HTML. The labels are the server's dates and the values are numbers |
| 1097, 1123, 1163 | Errors, only in the browser's console | Not part of the page |
| 1162 | Alert after a copy | Fixed text, and not HTML |
| 1110 | The page's CSRF token | A request header, not shown |
| 1084, 1157 | Copied text | `textContent`, put on the clipboard as plain text |

### Can't carry outside text

| Line | What it shows | Why |
|---|---|---|
| 818, 890 | Table dates, as text and as `data-sort` | `allDates` comes from Carbon's `format('Y-m-d')`, not from the address text. `fmtISO` also only accepts digits. `CppSortTest` needs `data-sort="${date}"` exactly twice, so it wasn't changed |
| 620–621, 854 | Dates in the titles | `fmtISO` returns a date or `Invalid Date` |
| 694, 721, 758 | Dates in the main item lines | `fmtShort` returns a date or nothing (the whole line is also escaped) |
| 695, 722, 759 | Item Price | `fmtPrice` returns `—`, or `₱` and a number made by `Number()` and `toLocaleString` |
| 688–693, 715–720, 751–757, 819–824, 891–895, 898, 923–927 | Spend, orders, CPP, CPI, CPM, TCPR, PROCEED, totals and the page count | The server makes them with `(float)`, `(int)`, `round()` and `count()`. The script only calculates with them. `tcprBadge` (1484–1498) has fixed classes and a number |
| 694, 721 | `data-other-items` | The row's number, counted in the script |
| 137, 143 | `checked` | Fixed text |
| 484, 487 | The saved "Show other items" choice | Only compared with `1`, and saved as `1` or `0` |
| 839, 1032 | Clearing a panel, and the "No data" message | Fixed HTML |
| 1187, 1195, 1321, 1328, 1402–1403, 1462–1463 | Menu states and the date boxes | Fixed values, or dates from the script or server put in `.value` |

The layout around this view (menu, page header) is outside this spec and wasn't checked. The view only gives it fixed titles.

## Checks

PHP is Herd's `php84/php.exe`, with a copy of likha-wt342's `vendor` (its `composer.lock` is the same).

| Check | Result |
|---|---|
| `vendor/bin/phpunit tests/Feature/CPP` on e93c7d86, before any change | 85 tests, 753 assertions, OK |
| The first 19 tests of `CppSafeTextTest` with the base's view (1f778d35) | **15 of 19 failed:** all 9 unsafe places, the server's own data in every view, the item filter's exact names, the search, the page picker (its one-page title), the copies and sort, and the addresses inside the script. The other 4 passed, as they should: the address (S-345.1.5), spaces around a name (S-345.2.4), ordinary text (S-345.3.1) and the data in the script (S-345.4.1) |
| `CppSafeTextTest` on 30654005, with nothing else running there | **20 tests, 292 assertions, OK** |
| `vendor/bin/phpunit tests/Feature/CPP` on 30654005, with nothing else running there | **105 tests, 1045 assertions, OK:** the same 85 and the 20 new ones |

**The 20th test** (S-345.1.6, the ad group kind) was added after the fix. It wasn't run with the base's view, where that attribute was already escaped. The last break below shows that it works.

**The fixture** was recorded with the view, scripts and app code of e93c7d86, checked with `git diff`, by a line added to the test for that one run and then removed. Part of that line stayed behind after the first clean-up and caused a syntax error, so it was removed before the tests were committed.

**Broken on purpose:** 29 ways, one at a time, and **all 29 made a new test fail.** The first 28 ran with the first 19 tests. They started from a clean 768acabb, and the view was restored after each one. The last one, the ad group kind, ran with all 20 tests in a separate copy of 30654005. There, the new test passed before the break, and it was the only one that failed after it. Overlapping runs of these breaks were thrown out and repeated.

| Break | New tests that failed |
|---|---|
| Item filter: the old code / text as HTML / value not exact | 6 / 6 / 3 |
| Table title, TOTAL items | 2 each |
| Page name | 4 |
| Page row items, one-page title, one-page items | 3 each |
| One-page CODs, and their tooltip | 4 each |
| Each address inside the script | 1 each |
| Older protections: ad group name, ad group items, other items | 2, 2, 1 |
| Older protections: each of the 6 `@json` values | 1 each |
| Older protections: hidden pages, picker label, picker value, picker name | 4, 3, 3, 2 |
| Older protections: start date, end date | 1 each |
| Older protections: ad group kind (`data-ag-kind`) | 1 |

## Browser check

Run in the installed Chrome (headless, 1600 × 900), with the pages the server rendered from made-up data at 768acabb, and real clicks. A small local server sent the pages, `cpp-sort.js` and a made-up snapshot answer. Chrome could only reach 127.0.0.1, and the copies went to a stand-in, not the PC's clipboard. The script isn't committed.

- **67 checks passed and none failed.** They cover opening the page (all pages, picked pages, each of the 7 unsafe names as one page, and an unknown page in the address), opening and searching both filters, choosing every name, "Show other items", sorting, moving the mouse over cells, and every Copy button. The test flag was never set, there were no script errors, and no elements came from a name. The choices, titles, items, CODs, tooltip and copied text had the exact names.
- **The check can fail:** on a copy of the same pages with the base's filter and table code put back, the flag was set when the page opened. That run had 3 passes and 8 failures, then stopped because it couldn't find a choice with the exact name.
- **Not the real setup:** Tailwind, Alpine and the icon font weren't loaded, and Chart.js was a stand-in. Phone width, dates and the page picker's Apply weren't checked in Chrome; the Node tests check Apply and a date change.

## Not met, or different from the spec

- **S-345.4 has one exception.** A page named exactly `__proto__` is lost when the script reads `rawData`, so it isn't shown, the same as on the base. JavaScript treats that name in a special way. No code runs. Every other value tested reads back the same. Fixing it needs a different way to send the data, and that would also make the next point happen for this page. See follow-up 1.
- **S-345.2, spaces at the start or end of a name:** the choice has the exact name, but the filter still takes those spaces off and goes back to All Items, the same as on the base. Page names also lose them in the address, and a comma in a page name still splits it in two. Spaces inside a name are exact. The spec asks for exact values and also for filters that work as they do today. These two disagree here, so this part wasn't changed. See follow-up 2.

## Not tested

- The full suite, other browsers, real data, the real styles and outside scripts, and a real sign-in.
- Whether someone outside the company can get such a name into an order, and whether any real name has HTML. Both are outside this spec.

## Incepxion

`git merge-tree --write-tree --merge-base=e93c7d86 1372303e 30654005` ends with exit code 0 and no conflicts. The CPP view, controller, sort script, CPP tests, both test helpers and `composer.lock` are the same on e93c7d86 and 1372303e; only `qa/stories.md` is different. The tests weren't run there, and no branch was built. Run this again with the final commit before a release.

## Follow-ups (not changed here)

1. **Names that mean something in JavaScript:** a page named exactly `constructor` stops the table from being drawn, and an item named exactly `__proto__` isn't in the filter. These were tried on the new page in Node. The lines that cause them are the same on the base. No code runs, but the first one hides the table from everyone.
2. Decide if the filters should keep the spaces around names, and commas in page names. Page names also need a server change.
3. Copied names stay exactly as they are (S-345.3). A spreadsheet may read a pasted name that starts with `=` as a formula. This wasn't tested.
4. The timeline and other pages weren't searched, and no problem of this kind was found in them by chance.

## Way back

Nothing is released, so for now, leave the branch unmerged. After a release, revert 768acabb as a new release (this brings the problem back). The tests from 1f778d35 would then fail, so also revert 30654005 and then 1f778d35, in that order. There's no migration, setting or stored data.

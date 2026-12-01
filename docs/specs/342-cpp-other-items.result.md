# Result: spec 342, the other items on the CPP page

**Status:** built and tested. Not reviewed, not pushed, not released. The full test suite hasn't run; it's left for after the review.
**Date:** 2026-12-01
**Branch:** `feat/342-cpp-other-items`, from e6a12a31. The code is final at 89b22796; the commit after it only adds this result, the stories and the screenshots.

## Plan

1. **Tests first.** `tests/js/cpp-page.cjs` reads the page as the server sends it and runs the page's whole script and `cpp-sort.js` in Node. It only replaces the data, the browser storage and the calls that would leave the page. What the base draws, copies and sorts is saved as a fixture, so "off is the same as the base" is compared with the base itself.
2. **The names** come from a new function in `cpp.blade.php`. It uses the row's own `item_pairs` on every date in the selected range, including dates with no ad spend, because the spec says any selected date. It leaves out names that are already main items in that row, and blank names.
3. **The names are added after the table is drawn and its sort is attached**, as elements whose text is set with `textContent`. `cpp-sort.js` doesn't change, and names can't become HTML. The checkbox only adds or removes these elements.
4. **Copy** takes the names out while it reads the table, then puts them back, in the same step.
5. **The choice** is saved in this browser as `likha.cpp.otherItems`. Reading and saving it are both allowed to fail.
6. Check it in the installed Chrome, with made-up data and no outside connection.

**Changed from the plan:** the first version matched names to rows before the sort was attached. `CppSortTest` requires the sort to be attached right after the tables are drawn, so that version failed it (fixed in 2870a40a; the test wasn't changed). Now each Item Names cell has a number (`data-other-items`) while it's drawn. The script reads the number after the sort is attached and removes it, so **the HTML it first writes has this extra attribute, and the finished table is the same as the base.**

## What changed

| File | Change |
|---|---|
| `resources/views/ads_manager/cpp.blade.php` | The checkbox, its style and its script. It's the only app file that changed |
| `tests/Feature/CPP/CppOtherItemsTest.php`, `fixtures/342-base.json`, `tests/js/cpp-page.cjs` | New: 14 tests, the record of the base, and what runs the page in Node |
| `docs/specs/342-*`, `qa/stories.md` | The spec, this result, 3 screenshots and the stories |

No existing test changed. `data-sort-fixed` and `data-sort="${date}"` still appear exactly twice each, as `CppSortTest` requires.

- **Selected dates:** the main lines skip a date when the shown pages had no ad spend that day. The other names don't, because the spec says any selected date. So a name can come from a date that has no main line.
- **Blank names** aren't shown. The server already leaves them out. Each spelling is its own name.
- **Width:** the names use only the width their cell already has, so in narrow columns they wrap more.
- **On the one-page view** the checkbox shows but does nothing, as the spec says.

## Checks

PHP is Herd's `php84/php.exe`, with a copy of likha-wt339's `vendor` (its `composer.lock` is the same).

| Check | Result |
|---|---|
| `vendor/bin/phpunit tests/Feature/CPP` on e6a12a31, before any code or tests | 71 tests, 628 assertions, OK |
| The new tests with the base's view (4d3f5012) | **13 of 14 failed:** there was no checkbox. The comparison with the base passed, as it should |
| `vendor/bin/phpunit tests/Feature/CPP` on 2f36a2d3 (the first version) | 85 tests, **1 failed** (`CppSortTest`), fixed as described above |
| The same on 89b22796 (the final code) | **85 tests, 753 assertions, OK:** the same 71 and the 14 new ones |

**The fixture** was recorded with the view, scripts and app code of e6a12a31, checked with `git diff`, by a line added to the test for that one run and then removed. It covers six views: all pages, one day, a day with no spend, one page, picked pages with TOTAL, and the item filter. For each, it has the finished HTML of the tables, the item filter's choices, the chart data, the requests and, where there's a main table, both copied texts and the sort orders.

**Broken on purpose**, one way at a time, with the view restored after each:

| Version | Break | New tests that failed |
|---|---|---|
| 2870a40a | The number stays on the cell | 1 (the comparison with the base) |
| 2870a40a | Names matched by the sorted order | 2 |
| 2870a40a, and 2f36a2d3 | Copy keeps the names | 1 |
| 2870a40a, and 2f36a2d3 | Names added as HTML | 2 |
| 2870a40a, and 2f36a2d3 | Names added before the sort is attached | 1 |
| 2f36a2d3 only | Only dates with spend | 7 |
| 2f36a2d3 only | Ad groups use the page's orders | 4 |

After 2870a40a, only the style of the names and its comment changed.

## Browser check

Run in the installed Chrome (headless), with the page as the server rendered it and made-up data, at 1600 × 900, 1024 × 768 and 390 × 844. The page was saved on 2870a40a. Then its one changed style line was replaced with the final one; the comment above it is the only other difference from 89b22796. A small local server sent the page, `cpp-sort.js` and a made-up snapshot answer. Chrome could only reach 127.0.0.1, and the page's copies went to a stand-in, not the PC's clipboard. The script stayed in the scratch folder and isn't committed.

**The last run printed 60 passes and no failures, but only 52 are real checks.** Six are notes that always say PASS, and two measure a table that's hidden at 390 px (all zeros).

- **Checked:** real clicks on the checkbox; no request or new chart from a click; the same cells without the names; the same column widths; no extra sideways scroll; prices level with the main lines; long names wrap; the colour and size of the names (grey `rgb(107, 114, 128)` at 12 px; main lines black at 14 px, smaller in ad group rows); reload; the one-page view; no script errors. At 1600 px only: sort, both Copy buttons and their snapshots.
- **Not the real styles:** Tailwind was replaced by a few hand-written rules for this page. Chart.js was a stand-in, and Alpine and the icon font weren't loaded. Compare the look and widths once with the real styles.
- **Blocked:** a search in AppData (npm cache and Temp), the plugins folder and other projects for local copies of Tailwind, Alpine and Chart.js was refused: `PreToolUse:Bash hook error: [command hook 2]: Permission denied.` (from `workspace-policy@blackbox-plugins`). The search wasn't tried another way. An earlier search, up to 7 folders deep in the workspace and one temp folder, had found none.
- **The first run** had 33 passes and 2 failures, both "no script or image from a name". The cause was the old item filter (follow-up 1), which ran the test name's HTML **before** the checkbox was clicked. That check was replaced with one that uses a name only the new code can show: it didn't run, and the table had no images. The old problem is a note in the output, not a pass.
- **The first run's screenshot and widths** also showed long names making other columns narrower (Page Name went from 150 to 119 px). This is fixed in 89b22796, and the same-width check was added.
- **On a phone, the main table doesn't show, so ticking the box shows no names.** The base hides this panel below 1,024 px, unless one page is picked. Not changed here. To measure the table at 390 px, the test showed the panel itself: the columns and sideways scroll stayed the same. The real page doesn't show it.

Screenshots: `342-1-desktop-ticked.png`, `342-2-phone-table-hidden-as-before.png`, and `342-3-phone-table-shown-by-the-test.png` (shown only by the test).

## Not tested

- The full suite, the real styles, other browsers, real data, and a real sign-in.
- In Chrome, quick dates and the page picker's Apply. The Node tests check them: they read the address the page goes to, then open a page with the same saved choice. For Apply and the date change, that page is the server's own page for the same pages or dates. For a quick date, it's a page for 28 November.
- The timeline and the server's snapshot code, beyond the existing CPP tests. Neither changed.

## Incepxion

`git merge-tree --write-tree --merge-base=e6a12a31 17d6826e 89b22796` ends with exit code 0 and no conflicts, with all the commits as one change. The CPP view, sort script, controller, CPP tests and `dom-stub.cjs` were the same on both before this change. The tests weren't run there, and no branch was built. Run this again with the final commit before a release.

## Follow-ups (not changed here)

1. **Fix first:** the item filter (`populateItemDropdown()`) writes item names into the page as HTML. In Chrome, with the box unticked, the HTML in a made-up item name ran when the page loaded. It's the same line in the base. Anyone who can put text in an order's item name may be able to run a script for staff who open this page. Whether an outsider can do that, and whether any real name has HTML, wasn't checked.
2. The page names, the main items of page rows and TOTAL, the item in the table's title, and the one-page view's items and CODs are also written without escaping. This comes from reading the code.
3. Decide if the main table should show on phones.

## Way back

Nothing is released, so for now, leave the branch unmerged. After a release, revert this spec's commits, newest first, as a new release. There's no migration, setting or stored server data. The saved choice `likha.cpp.otherItems` stays in each browser, and the old page doesn't read it.

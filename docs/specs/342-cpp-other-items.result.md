# Result: spec 342, the other items on the CPP page

**Status:** plan only. Not released.
**Date:** 2026-12-01
**Branch:** `feat/342-cpp-other-items`, from e6a12a31 (not pushed)

## Plan

1. **Tests first.** `tests/js/cpp-page.cjs` reads the page as the server sends it and runs the page's whole script and `cpp-sort.js` in Node. It only replaces the data, the browser storage and the calls that would leave the page. What the base draws, copies and sorts is saved as a fixture, so "off is the same as the base" is compared with the base itself.
2. **The names** come from a new function in `cpp.blade.php`. It uses the row's own `item_pairs` on every date in the selected range, including dates with no ad spend, because the spec says any selected date. It leaves out names that are already main items in that row, and blank names.
3. **The names are added after the table is drawn and its sort is attached**, as elements whose text is set with `textContent`.
   - The table HTML that the script writes stays the same as the base.
   - `cpp-sort.js` reads its sort values before the names are added, so it doesn't change.
   - Names can't become HTML.
   - Turning the checkbox on or off only adds or removes these elements. Nothing else on the page is drawn again.
4. **Copy** takes the names out while it reads the table, then puts them back, in the same step.
5. **The choice** is saved in this browser as `likha.cpp.otherItems`. Reading and saving it are both allowed to fail.
6. Check it in the installed Chrome, with made-up data and no outside connection.

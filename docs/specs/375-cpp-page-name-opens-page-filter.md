# 375 — CPP page: a page name opens that page's own CPP, last 7 days

## Why
The owner asked: on `/ads_manager/cpp` (for example `?start=2026-12-13&end=2026-12-13`), clicking a page name should
open the filter for that page, with a default range of 7 days. Today the name in the by-page table is only text, so
seeing one page's last week takes the Select Pages dropdown plus two date changes.

Screen: `CPPController::index` → `resources/views/ads_manager/cpp.blade.php`. The by-page table
(`#summaryOfAdsTable`) is drawn in the browser by `renderTables()`; each page row is a `tr.cpp-page-row`, ad group
rows under it are `tr.cpp-ag-row`, and with two or more picked pages a TOTAL row (`data-sort-fixed`) closes the table.

## What to build
**L1 (P1).** In the by-page table, the page name of every page row is a normal link (`<a href>`) to the same CPP
screen, filtered to that page only, for the 7 days ending on the End date shown: `start` = End − 6 days, `end` = End.
Example: End 2026-12-13 → `start=2026-12-07&end=2026-12-13`.
- The link uses the screen's existing address parameters, `?pages=<name>&start=…&end=…`, so the page opens in the
  one-page view and the Select Pages filter shows that page checked.
- The page name is percent-encoded in the address. Names can have spaces, `&`, `'` and non-ASCII letters.
- Plain click: same tab. Ctrl-click or middle-click: new tab (it is a real link, no click handler).
- Hover title: "Show only this page, last 7 days".

**L2 (P1).** Nothing else changes:
- Ad group rows, the TOTAL row and the one-page view's table get no link.
- Sorting by Page Name still sorts by the name; Copy Table copies the name as text; the Days running cell stays.
- If the name already does something on click (expand a row, for example), that keeps working; only the name text
  becomes the link.

**L3 (P2).** Opening `?pages=<name>&start=…&end=…` pre-selects that page in Select Pages (this may already work).

## Decisions
| Decision | Reason |
|---|---|
| 7 days ending on the End date shown, not on today | The owner's "default date is 7 days" is read against the range being looked at |
| The link address is built on the server (`route()`, a page => URL map passed like `freshness`) | Laravel encodes the query string; one place to test it |
| Reuse `?pages=` and the existing multi-select | No new parameter, the filter already reads it |

## Constraints
- Escape everything put into the HTML (`esc()`), the address included.
- No migration, no new query, no change to the numbers.
- Leave `cpp_timeline.blade.php` alone even if it lists page names; mention it in the result.
- If a byte-for-byte pin of the drawn table breaks, update it deliberately and say so.
- Commit messages carry no attribution lines and no person names. No push, merge or deploy.

## Tests
- A feature test that renders the CPP screen and checks the page-name link's address, with a name that has a space
  and `&` (plus `'` and non-ASCII), for an End date that crosses a month.
- The drawn row has the link, with the title, only on page rows.
- `?pages=<name>&start&end` pre-selects that page.
- CPP tests, then the full suite: base aa30903f has 3 known failures (ExampleTest, ItemTableFitScriptTest,
  SharedPagesBasePinTest /owner/private). Add none.

## Done when
1. The tests above pass and the full suite adds no failure.
2. `docs/specs/375.result.md` says what changed, how the name was drawn before, the test counts and anything unclear.

## Out of scope
The timeline screens, the one-page view's table, any other Ads Manager page.

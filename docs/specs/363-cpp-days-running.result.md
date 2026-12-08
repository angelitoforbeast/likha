# 363 result: "Days running" of each page's main item on the CPP page

Branch `feat/363-cpp-days-running`, from `origin/main` `075b1bea`. Pushed to `origin` only. No PR, not merged,
not deployed, no server touched, no `.env`.

Commits, oldest first:
- `7d975e62` the spec;
- `22c64ae6` the feature and its tests (`CppDaysRunningTest`);
- `4be9e9cc` the deliberate update of the CPP base pins (see "Pin tests");
- `ffd5be30` the header wraps (column 104 → 69 px), and the screenshot;
- this result file.

## What changed
**`app/Http/Controllers/CPPController.php`**
- New `DAYS_RUNNING_WINDOW = 120` and a private `daysRunning(array $pageNames, string $end)`.
- `index()` passes `daysRunning` to the view beside `freshness`. It is a map of page name => `{days, plus, text, item, key, since, anchor}`. A page with no row in the window is left out, and the view shows "—" for it.
- How the number is counted:
  - **One query** for all pages: `select ts_date, page_key, primary_item, primary_item_key from daily_page_primary_item where ts_date between End − 120 and End`.
  - The streaks are counted in PHP. No per-page query, and `macro_output` is never read for this.
  - **Anchor:** the page's latest row on or before End. That is End itself when End has a row.
  - **Count:** back from the anchor through consecutive calendar days whose `primary_item_key` equals the anchor's. A day without a row ends the streak. A tie day (`is_tie`) counts like any other, because the query does not filter on it. The Start date plays no part.
  - **Cap:** a streak that reaches the window's first day (End − 120) may go on before it, so `plus` is set. The text is then `120+` when the anchor is End. From an earlier anchor it is the days counted plus "+": for example, `116+` when the last row is 5 days before End, because only 116 days of that streak are inside the window. Exactly 120 days (End − 120 was another item) shows `120`.
  - **Page names:** `page_key` is `LOWER(TRIM(label))`, while CPP rows are keyed with all whitespace removed. A CPP page name first matches the `page_key` equal to its own `LOWER(TRIM)`. Failing that, it matches the `page_key` that is equal once all whitespace is removed. If two `page_key`s differ only in spaces, the exact one wins, then the one with the latest day.
  - **Errors:** no table, or an End that is not a real `Y-m-d` date (`2026-02-30`, `2026-13-45`, text), gives an empty map. The method never throws.
- No migration, no new table, and `DailyPrimaryItemService` is untouched.

**`resources/views/ads_manager/cpp.blade.php`** (the by-page table `#summaryOfAdsTable` only)
- `const daysRunning = @json((object) …)`, passed the same way as `freshness`. Laravel's `@json` hex-encodes `<`, `>`, `&` and quotes.
- A new **last** column, "Days running", after Item Price, so every existing column keeps its index and values.
- Page rows: the number with `data-sort` = days, so the existing `CppSort` sorts it as a number and `120+` sorts as 121. A page with no row shows "—" with no `data-sort`, so it sorts last both ways.
- Ad group rows and the TOTAL row get an empty cell.
- Every text is `esc()`-ed. The cell is plain text, and the hover text is a `title` attribute.
- **Hover title (DR2):**
  - `Item A · main item since Dec 1 (8 days)`;
  - `… since Aug 10 or earlier (120+ days)`;
  - `… (2 days, up to Dec 6)` when the anchor is before End.
  - When the table's item is not among the row's Item Names lines, the title is `main item by orders: Item A (not in Item Names) · since Dec 1 (8 days)`. The check compares item keys (lower case, no spaces, `-` or `_`), so another spelling of the same family counts as listed.
  - A page with no row: `No main item in the 120 days up to Dec 8`.
- The one-page view (`singlePageTable`) and the per-date table are unchanged. "Show other items", the multi-page filter, the TOTAL math, and the row order are untouched.
- Copy Table and Copy with ad groups copy the new column as the last field: blank for ad groups and TOTAL.

**Width.**
- The column is 69 px with its header wrapping like "Page Name" and "Amount Spent". It was 104 px on one line, and `ffd5be30` changed that.
- On the screenshot data at a 1366 px viewport, the table is 752 px in a 735 px container, so the container (`overflow-x: auto`) scrolls 17 px.
- Without the column the same table is 683 px. With real page and item names the table may already scroll there.

## Screenshot
`docs/specs/363-cpp-days-running.png`:
- **Data and page:** the real page with made-up pages and items, sorted by Days running, descending.
- **Rendering:** rendered by the app, served from a scratch folder on 127.0.0.1, and captured with headless Edge at 2× scale. Only the table wrapper is kept in the frame.
- **Shown:** `120+`, 45, 21 (and its blank ad group row), 12, 8, 2, then "—" last.
- **Hover titles, read from the same page in the built-in browser:**
  - Sample Pet Page: `main item by orders: Pet Bed (not in Item Names) · since Nov 27 (12 days)`. Its Item Names line is Pet Bowl, because the Pet Bed orders split over two CODs.
  - Sample Tools Page: `Drill Kit · main item since Aug 10 or earlier (120+ days)`.
  - Sample New Page: `No main item in the 120 days up to Dec 8`.

## Tests per case
All in `tests/Feature/CPP/CppDaysRunningTest.php` (19 tests). The page tests run the server's HTML and the page's own
script in Node (`tests/js/cpp-page.cjs`), as the 342–346 tests do.

| Case | Test |
|---|---|
| DR1 H (Item A Dec 1–8, Item B Nov 30 → 8) | `test_DR1_H_eight_days_of_item_a_after_a_day_of_item_b` |
| DR1 anchor = latest row on or before End | `test_DR1_the_anchor_is_the_latest_row_on_or_before_end_when_end_has_none` |
| DR1 a day without a row ends the streak | `test_DR1_a_day_without_a_row_ends_the_streak` |
| DR1 tie day counts | `test_DR1_a_tie_day_still_counts_as_the_items_day` |
| DR1 same family, other spelling | `test_DR1_the_same_item_family_under_another_spelling_counts` |
| DR1 E no row in window → "—" | `test_DR1_no_row_in_the_look_back_window_shows_a_dash`, `test_DR1_a_page_without_a_row_shows_a_dash_without_a_sort_value` |
| DR1 E longer than 120 → "120+" (and exactly 120 → "120") | `test_DR1_a_streak_longer_than_the_window_shows_120_plus` |
| DR1 E earlier anchor reaching the window → "116+" | `test_DR1_a_streak_reaching_the_window_from_an_earlier_anchor_says_at_least` |
| DR1 E start date does not limit (one-day range → 8) | `test_DR1_the_start_date_does_not_limit_the_count` |
| DR1 page names: inner spaces, mixed case, prefix, near-duplicate keys | `test_DR1_page_names_match_with_inner_spaces_and_mixed_case` |
| Constraint: one bounded query, four columns, window bindings | `test_DR1_one_bounded_query_with_only_the_needed_columns` |
| Untrusted input: bad End, odd `pages`, no table | `test_DR1_a_bad_end_or_no_table_leaves_the_column_empty` |
| DR1 + DR2 cell, title, sort value, column last | `test_DR1_and_DR2_the_cell_shows_the_days_and_explains_itself` |
| DR2 item not in Item Names; `up to`; `or earlier`; `1 day` | `test_DR2_an_item_not_in_the_item_names_lines_is_said_so` |
| DR2 escaping (title, no elements, no `<>&` in the script data) | `test_DR2_text_from_the_table_is_only_text` |
| DR3 numeric sort, "—" last both ways, third click restores | `test_DR3_sorts_as_a_number_and_the_dash_sorts_last` |
| DR3 Copy Table / Copy with ad groups; ad group and TOTAL blank; multi-page filter | `test_DR3_copy_table_has_the_column_ad_groups_and_total_leave_it_blank` |
| DR3 "Show other items" unchanged; one-page view unchanged | `test_DR3_show_other_items_and_the_one_page_view_behave_as_before` |

**Bad dates on the page (threat model).** A bad `start` or `end` already gives a 500 on the base. `Carbon::parse` in
the date loop of `buildData()` throws, before this column is read; this was checked from the exception trace
(`CPPController.php:311`, the existing loop). The spec says to keep the existing handling, so that is unchanged.
`daysRunning()` itself returns an empty map for every bad End it was tested with, and adds no new failure. A fix for
the existing 500 is a separate change (see "Follow-ups").

## Pin tests (updated deliberately)
The page's base pins compare the drawn table HTML and the copied text byte for byte, so a new column changes them.
They were updated so that they still pin everything else:
- `tests/js/cpp-page.cjs`:
  - new `noDaysRunning()` removes each `data-days-running` cell and the line break before it from drawn HTML, or the last field of every line from a copied text (only when the header ends with "Days running");
  - new `daysRunningCells()` counts those cells.
- `CppOtherItemsTest` (`fixtures/342-base.json`):
  - `look()` strips the column, and the base fixture is **unchanged** and still matched byte for byte;
  - `test_S_342_1_2_off_is_the_same_as_the_base` also checks that exactly one cell per row plus the header was taken out, per view;
  - `test_S_342_6_1`: 9 → 10 cells per row.
- `CppSafeTextTest` (`fixtures/345-base.json`):
  - `test_S_345_3_1` strips the column from the HTML and the copies and does not click its header. The fixture is **unchanged**, matched byte for byte, with the same one-cell-per-row check;
  - `data-days-running` is added to the allowed attribute list (it never carries a value);
  - `test_S_345_1_6`: 9 → 10 cells.
- `CppOtherPricesTest`:
  - `test_S_346_1_1`: the cell-shape list gains `''`, the blank Days running cell of an ad group row;
  - `test_S_346_4_3`: the header list gains "Days running", so that sort is also checked the same with the checkbox on and off;
  - `test_S_346_5_1`: 9 → 10 cells.

`tests/Feature/CPP`: 137 tests, OK (1,300 assertions) on `ffd5be30`.

## Query: rows and timing
A throwaway MySQL 8.0.42 in a scratch folder on 127.0.0.1:3361 (`--initialize-insecure`, no binlog), stopped and its
data deleted afterwards. The table was built by the repo's own two migrations, with made-up rows:
- **Pages:** 300; every 10th has double inner spaces and mixed case on the CPP side.
- **Days:** one row per page per day over a year, except a random 3% of days (no orders that day).
- **Items:** each page changes item every 3–60 days, from 60 made-up items. 4% of rows are ties.

Timed with the controller's own `daysRunning()` (by reflection), End 2026-12-08, 7 runs each:

| Table | Plan (EXPLAIN) | Rows read in window | Query alone | `daysRunning()` for 300 pages |
|---|---|---|---|---|
| 106,187 rows (1 year) | `ALL` (full scan) | 35,231 | median 36.8 ms (31.7–39.0) | median 46.3 ms (41.2–77.1) |
| 318,561 rows (3 years) | `range` on `dppi_date_idx` | 35,231 | median 45.5 ms (38.5–65.5) | median 61.3 ms (53.1–75.9) |

- All 300 pages matched, including the 30 with odd spacing. Peak memory was 98–120 MB for the whole PHP script, including the seeding.
- **The plan:**
  - with a year of rows the window is a third of the table, and MySQL chooses a full scan over `dppi_date_idx`;
  - forcing the index there was slower (53–70 ms against 39–46 ms), so the query has no hint;
  - with more history it chooses `dppi_date_idx` on its own;
  - the read stays bounded by the date range either way.
- For reference, production has had the table since 2026-04-24, about 7½ months. That is similar to the 1-year case.

## Full suite
Run per test folder with JUnit and summed (one `phpunit` process per folder, `memory_limit=2G`). A single-process
full run ran out of the 1 GB memory limit on the base.

| | Tests | Failures | Errors | Skipped |
|---|---|---|---|---|
| Base `075b1bea` (a clean copy from `git archive`, its own `vendor`) | 8,779 | 3 | 0 | 23 |
| Branch `ffd5be30` | 8,798 | 3 | 0 | 23 |

- **Same three failures on both** (the known base failures), none in a touched area:
  - `ExampleTest::test_the_application_returns_a_successful_response`;
  - `Item\ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`;
  - `OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_…` with data set `/owner/private`.
- The 19 extra tests are `CppDaysRunningTest`: `tests/Feature/CPP` has 118 on the base and 137 on the branch.
- **A first base attempt was discarded.** Its `vendor` was a junction to the worktree's, so Composer resolved `App\` and `Tests\` classes from the worktree, not from the base copy. That showed up as the base copy's CPP pins failing on the new column, and a "cannot redeclare class" in OwnerPrivate. The base above was run again with a real copy of `vendor`, after checking that the classes load from the base copy.

## Incepxion
Incepxion runs the same code from this repository through `release/incx-*` branches. The newest is
`origin/release/incx-361b` (`626d8fa3`, 2026-12-08). Which release is live on Incepxion was not checked (no server was
touched).
- **Same page and table.** The route `/ads_manager/cpp` is the same. Every file this change touches or relies on is **byte-identical** on `incx-361b` and on base `075b1bea`:
  - `CPPController.php`, `cpp.blade.php` and `public/js/cpp-sort.js`;
  - `tests/js/cpp-page.cjs` and `dom-stub.cjs`;
  - the three pinned CPP tests and their two fixtures;
  - both `daily_page_primary_item` migrations, `DailyPrimaryItemService`, `AdGroups` and `ChatblastTestCase`.
- **Dry run.**
  - **Method:** `git diff --binary 075b1bea ffd5be30` was applied with `git apply --cached --check` to a throwaway index file holding `incx-361b`'s tree, kept in a scratch folder. Nothing was written to a branch, a worktree, or the repo's index.
  - **Result:** all 9 files apply unchanged, with no conflicts (exit 0).
  - **Caveat:** the result file, added after the dry run, is a new file, so it applies the same way.
- So the same commits can be cherry-picked onto the Incepxion release as they are.

## Merge danger
- **Blast radius:**
  - the `/ads_manager/cpp` page's by-page table only (one more column and one more read-only query per page view);
  - the snapshot (`saveSnapshot`), timeline, hourly views and the per-date and one-page tables are unchanged.
  - The query reads `daily_page_primary_item` only and writes nothing.
  - A missing table or a bad date gives an empty column, not an error.
- **What could surprise:**
  - the copied text has one more tab-separated field at the end. A sheet that pastes Copy Table into fixed columns gets one more column on the right; the existing columns keep their positions;
  - on narrow screens the table may scroll sideways slightly earlier (see "Width").
- **Load:** one indexed, date-bounded select per CPP page view, about 35k rows for 300 pages, about 40–60 ms locally.
- **Revert:** `git revert ffd5be30 4be9e9cc 22c64ae6` (newest first). There are no migrations or data to undo, and no cache, queue, or config. Same for Incepxion.

## Follow-ups (not done here)
- A bad `start`/`end` on `/ads_manager/cpp` gives a 500 from `buildData()`'s date loop. This is unchanged and exists on the base; the spec said to keep the existing handling.

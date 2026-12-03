# Result: spec 351, Video and the ad set's results on /ads_manager/daily-output

**Status: built and tested on both bases. Pushed only `feat/351-ads-daily-output-video`. Nothing was merged, released or deployed, and no live server was used.**
**Date:** 2026-12-04
**Branches:** Likha `feat/351-ads-daily-output-video` from `23c32a21`: `f83a6099` (spec), `f91688ed` (feature and tests), `edc7f6db` (MySQL timing test), `7700135d` (FORCE INDEX), and this result. Incepxion `test/incx-351` from `68ac0568`: the same four cherry-picked as `b7d76e88`, `ad88c9ac`, `3d207481`, `0aa5a050`, plus this result (not pushed). The 13 files the code commits touch are byte-identical on both branches.

## What shipped

| File | Change |
|---|---|
| `app/Http/Controllers/AdsDailyOutputController.php` | Every row now carries `ad_set_id`, `ad_ids` (the ads it lists), `set_ads` (the ad set's ads), `day` and `life`. New `withResults()`, `adReports()`, `adOrders()`, `ratios()`; `ORDER_AD_SINCE = '2026-10-17'`. Nothing else in the page's logic changed |
| `resources/views/ads_manager/daily_output.blade.php` | A "▶ Video" button in the Ad set cell (only when the row has an `ad_set_id`), the "Araw (day)" and "Lifetime (hanggang D)" header groups of 7 columns each, the "since Oct 17" mark, the note under the lists, the modal's styles (copied rules), and the Alpine scope `adsDailyOutputVideo()` |
| `resources/views/ads_manager/_creative_preview_modal.blade.php` | New: /owner/private's creative modal markup, moved unchanged |
| `resources/views/ads_manager/_creative_preview_alpine.blade.php` | New: the modal's state (`creativeModal`) and its four helpers (`openCreativePreview`, `pageInitial`, `avatarColor`, `fbEmbedSrc`), moved unchanged |
| `resources/views/owner/private.blade.php` | Uses the two partials (2 lines in, 272 out). No visible change, see below |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputResultsTest.php` | New, 12 tests (S-351.1 to S-351.7) |
| `tests/Feature/OwnerPrivate/CreativeModalSharedTest.php` + `fixtures/creative-modal-before-351.json` | New, 3 tests: /owner/private's modal markup, state and helpers equal the base render |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputPerfTest.php` | New, the MySQL timing (skipped unless `PERF_351=1` and every `PERF_DB_*`) |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputTestCase.php` | `ads_manager_reports` gets `messaging_conversations_started` and `purchases`; a `macro_output` table with the live `ts_date` and `macro_output_botcake_ad_id_idx` indexes; `orders()` helper |
| `AdsDailyOutputPageTest.php`, `AdsDailyOutputPerformanceTest.php` | Two row checks compare only the keys from before 351; the query count is 8 → 10 for that test's tables, and the old day-range checks skip the new read by ad id (checked in the new file) |
| `qa/stories.md` | Slice 351 |
| `docs/specs/351-columns.png`, `351-video-buttons.png`, `351-video-modal.png` | Screenshots |

No route, table, column, migration, cache, setting or Meta call. The Video button uses the existing `GET /ads_manager/creative-preview?level=adset&id=…`.

## The numbers, and the rules used

- **Day** = the list's own day: D, or D-1 for "Turned off". **Lifetime** = every day ≤ D (for "Turned off" too), so it never goes past D.
- **Spend, Messages, Purchases (Meta)** = SUM of `amount_spent_php`, `messaging_conversations_started`, `purchases` (NULL = 0).
- **Orders** = `macro_output` rows whose `botcake_ad_id` is one of the ad set's ads, every status, dated by `ts_date` (as `AdDeliveryStatus` does). No ad id, an empty one, or no `ts_date` → in no row.
- **CPP (Orders)** = spend ÷ orders, **CPP (Meta)** = spend ÷ purchases, **CPM** = spend ÷ messages (tooltip "Cost per message = spend ÷ messaging conversations started"). A zero or missing divisor shows "—". A 0 spend over a real divisor is ₱0.00.
- **The day group has its own Spend column.** "Spend kahapon" and "Spend ngayon" are unchanged, but they add only the ads the row lists, and for "Turned off" "Spend ngayon" is D (₱0). The ratios need the spend of the same ads and day as their divisors, so the Araw group shows the ad set's spend on its day. This is my reading of S-351.2 and S-351.4 together; say if the day spend should instead be "Spend ngayon".
- **The "since Oct 17" mark:** the ad set's first day is the earliest of its ads' first report day ≤ D and their `ad_catalog.first_started` ≤ D. Before 2026-10-17 → the mark.
- **A row with no `ad_set_id`:** no button, and its numbers are of the ads it lists (there's no ad set to look up).

## S-351.4: which ads are "the ad set's ads"

**The union of two sources, the same set for the day and the lifetime:**

1. `ad_catalog` rows `WHERE ad_set_id IN (the rows' ad sets)` (index `ad_set_id`). It has one row per ad on every day it ran, filled by the uploads and the Ads sync import, so it has the ads that didn't change that day and the ads that no longer run.
2. The ads with a report row on D-1 or D under that ad set, already read by the page (no extra query). This covers an ad the catalog doesn't have yet.

Why not `ads_manager_reports` by `ad_set_id`: its only index with `ad_set_id` starts with `campaign_id`, and the spec allows only `day` or `ad_id IN` on the reports. Why not only the listed ads: S-351.4 says the numbers must be of the whole ad set. Test: Kettle set has k1 (back on, the only listed ad), k2 (running both days, not listed) and k3 (only in `ad_catalog`, one older row); the row's day and lifetime numbers are of all three.

## S-351.6: queries

Three new read-only grouped queries for all rows of the page, none when no list has a row:

| Query | Bound | Plan (SQLite test) | Plan (MySQL, perf data) |
|---|---|---|---|
| `ad_catalog` ad_id, ad_set_id, first_started `WHERE ad_set_id IN (…)` | index `ad_set_id` | SEARCH … USING INDEX ad_catalog_ad_set_id_index | range on `ad_catalog_ad_set_id_index`, 109 ids, 1.2–1.4 ms |
| `ads_manager_reports` `FORCE INDEX (ads_report_adid_idx) WHERE ad_id IN (…) GROUP BY ad_id`, with SUM(CASE day = D / = D-1 / ≤ D) and MIN(day ≤ D) | `ads_report_adid_idx` | SEARCH … USING INDEX ads_report_adid_idx | range, 373 ids, est. 7,623 rows, 12–15 ms |
| `macro_output` `FORCE INDEX (macro_output_botcake_ad_id_idx) WHERE botcake_ad_id IN (…) GROUP BY botcake_ad_id`, with SUM(CASE ts_date = D / = D-1 / ≤ D) | `macro_output_botcake_ad_id_idx` | SEARCH … USING INDEX macro_output_botcake_ad_id_idx | range, 366 ids, 22–23 ms |

The day and lifetime sums of each table are one query (conditional sums) instead of two: the same rows, read once. With 10× the ad sets the page runs the same 11 queries (test).

**Why FORCE INDEX (found by the timing, fixed in `7700135d`).** Without it, MySQL read the orders query as `type: index` over the whole `macro_output_botcake_ad_id_idx` (198,561 rows, 132 ms of a 280 ms page). With more than 200 ids (`eq_range_index_dive_limit`) it estimates from the index statistics, and the many orders with no ad id make each id look ~5× bigger than it is. Forced, it's a range read: 22 ms, the same rows. The reports query was already a range; it's forced too so that its bound can't change with the statistics. Each hint is only added when the index exists (`Schema::hasIndex`, as `ChatEchoes` does). Live `macro_output` is about 10× bigger, so the unforced plan would have cost far more there.

**Timings** of `GET /ads_manager/daily-output?day=2026-12-01` through the app kernel (made-up data, local MySQL 8.0.42 started with `mysqld --initialize-insecure` in a scratch folder, port 3351, localhost only, 1 GB buffer pool; nothing downloaded; PHP 8.4.16 on this PC, not live times). Data (`AdsDailyOutputPerfTest`): 66 pages, 689 ads running on D, 67,636 report rows over 120 days (60 days of the D window plus 60 older days of other ads), 3,000 `ad_catalog` rows, 200,000 `macro_output` rows over 120 days (53,665 with an ad id, from 10-17). On D: 25 new, 37 off, 38 back on, 57 budget up, 11 down, so 138 ad set rows. One uncounted run, then 5 counted runs, base and head taking turns three times (15 counted runs each):

| | Page, average | Page, max | Database, average | Database, max | Queries |
|---|---|---|---|---|---|
| Base `23c32a21` | 131.9 ms | 140.9 ms | 111.4 ms | 121.1 ms | 15 |
| Head `7700135d` | 176.3 ms | 185.2 ms | 151.2 ms | 159.7 ms | 24 (3 new reads, the rest schema checks) |
| Head before FORCE INDEX (`edc7f6db`, 2 × 5 runs) | 282.0 ms | 303.1 ms | 255.4 ms | 278.0 ms | 22 |

So the new columns cost about 45 ms on this data (+34%), almost all in the three reads.

## /owner/private is unchanged

- `CreativeModalSharedTest`: the modal markup, the `creativeModal` state and the four helpers rendered by /owner/private (CEO and Marketing) equal the base render (fixture taken from `23c32a21`), each exactly once, and the embed still returns only `https://www.facebook.com/plugins/video.php?href=` or `…/post.php?href=`.
- The whole rendered /owner/private, base against head, CEO and Marketing, whitespace collapsed and CSRF tokens masked: **identical except that the `creativeModal: {…}` member moved** from after `savingSnapshot:false,` to just before `openCreativePreview` in the same object literal. Order of members in an object literal doesn't change behaviour.
- Its CSS is untouched. The daily output page has its own copy of the few rules the modal needs.

## Tests

**Related files, one at a time, on both sites** (44 files: every `tests/Feature/AdsDailyOutput/*Test.php`, `tests/Unit/AdsDailyOutputPromoTest.php`, every `tests/Feature/OwnerPrivate/*Test.php` (including `CreativePerAdReadersTest` for the creative preview and the new `CreativeModalSharedTest`), and `tests/Feature/MetaAds/AdsHookHoldRatesTest.php`). Likha `7700135d` and Incepxion `0aa5a050`: the same result, **494 tests, 7,769 assertions: 42 files OK, `AdsDailyOutputPerfTest` skipped (by design), and `SharedPagesBasePinTest` 1 failure, `/owner/private` only**, the known base failure (the same hash mismatch on the base run). The new and changed files: `AdsDailyOutputResultsTest` 12 tests / 186 assertions, `CreativeModalSharedTest` 3 / 30, `AdsDailyOutputPageTest` 6 / 66, `AdsDailyOutputPerformanceTest` 2 / 465, `AdsDailyOutputAccessTest` 10 / 32, `AdsDailyOutputItemTest` 3 / 36.

**Full suite, Likha** (in-memory SQLite, one run at a time):

| | Tests | Failures | Skipped | Assertions |
|---|---|---|---|---|
| Base `23c32a21` | 8,320 | 3 | 18 | 273,926 |
| Head `edc7f6db` | 8,336 | 3 | 19 | 274,152 |
| Head `7700135d` | 8,336 | 3 | 19 | 274,158 |

The 3 failures are the known ones, on base and head: `ExampleTest` (200 vs 302), `ItemTableFitScriptTest` (the catalog column ids), `SharedPagesBasePinTest` for `/owner/private` only. +16 tests = 12 + 3 new + the skipped timing test. Incepxion ran the related files only, as asked.

## Deliberate breaks (scratch copy of the head, one at a time, then restored)

| # | Break | Caught by |
|---|---|---|
| 1 | Turned off reads its day as D instead of D-1 | `test_S2_S3_turned_off_…`, `test_S1_every_ad_set_row_…` |
| 2 | Lifetime stops before D (`day < D`) | `test_S4_…`, `test_S2_S3_turned_off_…`, `test_S3_the_same_page_for_a_day_in_the_past_…` |
| 3 | The set is only the listed ads | 5 tests (`test_S4_…` first) |
| 4 | Lifetime orders also count orders after D | 4 tests |
| 5 | A zero divisor gives 0 instead of "—" | `test_S2_zero_…`, `test_S2_S3_turned_off_…` |
| 6 | No "since Oct 17" mark | `test_S5_…` |
| 7 | Video button also on a row without `ad_set_id` | `test_S1_every_ad_set_row_…` |
| 8 | Ad set name printed unescaped in the data attribute | `test_S1_stored_names_are_escaped` |
| 9 | One orders query per row | `test_S6_a_fixed_number_…` |
| 10 | CPP (Orders) shows CPP (Meta) | 3 tests |
| 11 | First day from `ad_catalog` only (report rows ignored) | `test_S5_…` |
| 12 | The Video button asks for `level=campaign` | `test_S1_every_ad_set_row_…` |
| 13 | /owner/private loses the shared helpers include | `CreativeModalSharedTest` (3) |
| 14 | `fbEmbedSrc` returns the raw link for posts | `CreativeModalSharedTest` (3) |
| 15 | The Lifetime header says "Araw" | `test_S2_S3_headers_…` |

One more change was tried and **not** caught: also selecting orders with a NULL ad id (`orWhereNull`). It isn't a break: they're grouped under a NULL id, which no row's set contains, so no number changes.

## Screenshots

Made-up data (`Sample Kitchen`, …), the page rendered by a test and opened in local headless Chrome; the creative preview answer was stubbed in the scratch copy because no app server ran (the modal opens from the real button click):

- `docs/specs/351-columns.png`: the lists with the Araw and Lifetime groups, the "since Oct 17" mark (Turned off) and the note.
- `docs/specs/351-video-buttons.png`: the Video buttons in the Ad set cells.
- `docs/specs/351-video-modal.png`: the modal open, 2 creatives, "No ad link saved yet" state, Messenger preview.

## Merge danger

- `resources/views/owner/private.blade.php` loses 272 lines into two partials. Any open branch that edits the creative modal or its helpers in /owner/private will conflict and must move its change into `resources/views/ads_manager/_creative_preview_*.blade.php`.
- `AdsDailyOutputTestCase` gains columns and a `macro_output` table; another branch adding a `macro_output` table to it would conflict.
- `resources/views/item/index.blade.php` still has its own copy of the modal (out of scope, unchanged).

## A file written outside this work

The session that started this work found a copy of this spec's Blade view (241 lines) written at 00:49 into another project's worktree, as `forbeast-wt074/app/Http/Controllers/AdsDailyOutputController.php`. At 00:46–00:49 my deliberate-break script saved and restored files through shared names in `/tmp` (`/tmp/b351.orig`, `/tmp/c.orig`, `/tmp/v.orig`) with paths relative to the scratch copy, and `/tmp/b351.orig` held this view at 00:49; that is the likely cause, though I couldn't confirm how it landed there. I didn't touch that file. Checked afterwards: the view and controller in `likha-wt351` are the committed versions (no uncommitted change under `app/` or `resources/`), the scratch copy matches them, and the Incepxion worktree is clean at its cherry-picks. The `/tmp` files are deleted, and the rest of the work used absolute paths only.

## Not verified

- No live data: whether live `botcake_ad_id` values carry spaces (adDelivery trims; this query uses the raw column to keep the index). Live MySQL plans and timings.
- The FB embed itself with a real ad link (the screenshot shows the "No ad link" state).
- The page in a real browser session against a running app (the screenshots are of a rendered copy).

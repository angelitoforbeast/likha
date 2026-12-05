# Result: spec 356, Daily output: Lifetime counts up to the latest day, not the day picked

**Status: built and tested. Nothing was pushed, merged, released or deployed. No live server or live data was used.**
**Date:** 2026-12-05
**Branch:** `fix/356-daily-output-lifetime-to-date`, from `3b62b709`. Commits: `fcca71c6` (spec), `fcf3b7e0` (code and tests), and this result with the screenshots.

## In short

- **Lifetime** (the gray line under every result value, in all five lists) is now the ad set's whole life up to the
  latest day that has data, whatever day D is picked. Before, it stopped at D, so a New ad set's Lifetime always equalled its day.
- **Araw** is unchanged: D, or D-1 for Turned off.
- **The header** reads "Lifetime (hanggang <latest day>)" with the real end date. The note under the lists says the same
  ("every day of the ad set up to Nov 12 (the latest day with data)").
- **Ratios** (CPP (Orders), CPP (Meta), CPM) are still worked out from the summed lifetime totals; a zero divisor is still "—".
- **No new query.** The two existing grouped reads (reports by `ad_id IN`, orders by `botcake_ad_id IN`, both on their
  forced ad id index) only change their lifetime `CASE` bound from `<= D` to `<= today`, and each adds one
  `MAX(CASE …)` for the last day. They already read every row of those ads (the bound was inside the `CASE`, not in
  the `WHERE`), so they read the same rows as before. The page still runs 11 data queries (spec 351's `S6` test, unchanged, passes).

## Rules used

| Item | Rule |
|---|---|
| Lifetime window | every report row and order of the ad set's ads dated `<= today` (or `<= D` if D is a future day typed in the URL). The start is the ad set's first row, as before |
| "Latest day" in the label | the latest report day or order `ts_date` among the ads the page read (the listed ad sets' ads), never before D and never after today |
| Turned off | Araw = D-1. Lifetime = its whole life to the latest day: normally its spend ends the day it last spent, but an order that came in after it stopped still counts (tested) |
| A row dated after today | not counted (bad data; the old 351 seed has such rows and they stay out) |

**My reading, say if you want it otherwise:** the label's "latest day" is the latest day of the data being summed
(the ad sets on the page), not a separate global `MAX(day)` of the whole reports table. In practice they are the same
day, since some ad set on the page almost always ran today. They differ only when none of the listed ad sets has a row
or order after some earlier day; then the label shows that earlier day, which is the true end of every lifetime on the page.
A global `MAX(day)` would be one more query (cheap, on the unique index that starts with `day`); I kept to "reuse the
existing one-pass query".

## Before and after, one real-shaped fixture (the Dec 2-like case, made-up data)

"Sample new set", created on Nov 9 (D), spends ₱774.77 on Nov 9, ₱800.00 on Nov 10, ₱650.23 on Nov 11 and ₱100.00 on
Nov 12 (today); 30 / 35 / 25 / 10 messages; 3 / 4 / 2 orders; 2 / 3 / 1 / 0 purchases. Page `?day=2026-11-09`:

| | Araw (Nov 9) | Lifetime before (`3b62b709`) | Lifetime after |
|---|---|---|---|
| Label | | hanggang Nov 9 | **hanggang Nov 12** |
| Spend | ₱774.77 | ₱774.77 | **₱2,325.00** |
| Messages | 30 | 30 | **100** |
| Orders | 3 | 3 | **9** |
| Purchases (Meta) | 2 | 2 | **6** |
| CPP (Orders) | ₱258.26 | ₱258.26 | **₱258.33** |
| CPP (Meta) | ₱387.39 | ₱387.39 | **₱387.50** |
| CPM | ₱25.83 | ₱25.83 | **₱23.25** |

Screenshots (the repo's browser-check method: `AdsDailyOutputLifetimeToDateTest::test_S_356_render_for_the_browser_check`
writes the page with `RENDER_356_DIR` set, then `tests/browser/ads-daily-output-fit-352.mjs` opens it offline in local
headless Chrome with the built CSS, 1512×795):

- `docs/specs/356-lifetime-before-1512.png`: base `3b62b709`, Lifetime = Araw, "hanggang Nov 9".
- `docs/specs/356-lifetime-after-1512.png`: this branch, Lifetime ₱2,325.00, "hanggang Nov 12".

The same script's width check still passes at 1512 and 1366 (the lifetime numbers are a little wider; narrowest fit for this data 1,272 px).

## Changed files

| File | Change |
|---|---|
| `app/Http/Controllers/AdsDailyOutputController.php` | `index()`: `$until = max(today, D)`; `withResults()` takes it and returns `[lists, lifeEnd]`; `lifeEnd` goes to the view. `adReports()` / `adOrders()`: lifetime sums `<= $until`, plus `last_day`. The first day (for the "since Oct 17" mark) is `<= $until`. Docblocks |
| `resources/views/ads_manager/daily_output.blade.php` | The header and the note use `$lifeEnd` instead of `$day`; a comment |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputLifetimeToDateTest.php` | New, 7 tests + the render hook (skipped unless `RENDER_356_DIR`) |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputResultsTest.php` | `test_S3_the_same_page_for_a_day_in_the_past_ends_the_lifetime_at_that_day` pinned the old rule; renamed `…_counts_the_lifetime_to_the_latest_day`, now expects the Nov 5 page's Lifetime to be 450 / 45 / 4 / 6 (was 140 / 14 / 1 / 2) and "hanggang Nov 12" (was Nov 5). Three seed comments "after D" now say "after today". No other assertion changed |

No route, input, table, column, migration, index, cache or setting. The `day` parameter keeps its validation.

## Per story

| Case | Test (`AdsDailyOutputLifetimeToDateTest`) | On `3b62b709` |
|---|---|---|
| S-356.1 main: started on D, ran to D+2; Lifetime = D..D+2, label "hanggang <D+2>" (nothing synced today yet: Nov 11); then today's row arrives → Lifetime and label move to Nov 12. Araw unchanged. HTML cells and every list header checked | `test_S_356_1_1_a_new_ad_set_that_kept_running_counts_d_to_d_plus_2_and_the_label_says_d_plus_2` | fails |
| S-356.1 edge: data only on D → Lifetime = Araw, label = D | `test_S_356_1_2_an_ad_set_with_data_only_on_d_shows_the_same_lifetime_as_its_day` | passes (unchanged behaviour, as it should) |
| S-356.1 edge: viewing today → "hanggang Nov 12" in every header; a row/order dated after today is not counted; an older day's page counts to today | `test_S_356_1_3_viewing_today_shows_lifetime_up_to_today_and_a_row_dated_after_today_is_not_counted` | fails |
| S-356.2 Turned off: Araw = D-1 (and its header "Araw (Nov 7)"), Lifetime = its whole life + a late order, label = latest day | `test_S_356_2_a_turned_off_ad_set_counts_its_whole_life_to_the_latest_day_and_its_araw_stays_d_minus_1` | fails |
| S-356.3 ratios from sums: CPP (Orders) 1000 ÷ 3 = ₱333.33 (the average of the days would be ₱275); 0 purchases → "—"; 0 messages on the day ("—") but 30 over the life (₱33.33) | `test_S_356_3_ratios_come_from_the_lifetime_sums_never_averaged_and_a_zero_divisor_shows_a_dash` | fails |
| S-356.4 Back on, Budget up, Budget down rows count to the latest day; all three headers "hanggang Nov 12" | `test_S_356_4_back_on_and_budget_rows_follow_the_same_rule` | fails |
| S-356.5 later days arriving change only `life` and the label: tiles, the 14-day table, every list and every Araw value identical | `test_S_356_5_later_data_changes_only_the_lifetime_line_and_its_label` | fails |

Also still passing unchanged: every other `AdsDailyOutput*` test, including spec 351's query-count and index-plan test
(`test_S6_…`, 11 queries, `ads_report_adid_idx` and `macro_output_botcake_ad_id_idx`), and the access, item, promo,
new-by-created-day and fit-width tests.

## Tests

| Run (Herd PHP 8.4.16, in-memory SQLite) | Result |
|---|---|
| New file on base `3b62b709` (clean scratch worktree) | 8 tests: 6 fail, 1 pass (S-356.1 edge), 1 skipped (render hook) |
| `tests/Feature/AdsDailyOutput` on the branch | OK, 54 tests, 943 assertions, 3 skipped (by design) |
| `tests/Feature/AdsDailyOutput` on Incepxion `7e5d0058` + `fcf3b7e0` cherry-picked (scratch worktree) | OK, 54 tests, 943 assertions, 3 skipped |
| Full suite on the branch, two processes (`-d memory_limit=-1`): `tests/Feature/Chatblast`, then everything else (`tests/Unit` + `tests/Feature` without Chatblast, via an uncommitted copy of `phpunit.xml` with an `<exclude>`) | **8,393 tests: 5 failures, 21 skipped.** Chatblast: 2,951 tests, 125,897 assertions, 1 failure, 2 skipped (28:57). The rest: 5,442 tests, 118,718 assertions, 4 failures, 19 skipped (23:52) |
| The 5 failures | The known 3: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` for `/owner/private`. Two time limits, under load (other workers' suites were running): `BigBroadcastTest::test_S_167_1_5000_messages_…` ("all 5,000 handed to the pool at once": 2,600) and `AstraAddressRulesTest::test_S_26_18_…` (26.19 s, limit 25 s) |
| Those two re-run alone | `BigBroadcastTest` (10 tests) and `AstraAddressRulesTest::test_S_26_18` pass on the branch and on base `3b62b709`. Neither touches this page. **No new failures** |

## Parity with Incepxion (`7e5d0058`)

`git diff 3b62b709 7e5d0058 -- <file>`:

| File | Same on both? |
|---|---|
| `app/Http/Controllers/AdsDailyOutputController.php` | yes |
| `resources/views/ads_manager/daily_output.blade.php` | yes |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputResultsTest.php` | yes |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputTestCase.php` (read, not changed) | yes |
| `tests/browser/ads-daily-output-fit-352.mjs` (used, not changed) | yes |
| `tests/Feature/AdsDailyOutput/AdsDailyOutputLifetimeToDateTest.php` | new on both |

`fcf3b7e0` cherry-picks cleanly onto `7e5d0058` and the folder passes there (above).

## Speed

No new query and the same rows read: both reads were already bounded only by the ad id lists (`WHERE ad_id IN` /
`WHERE botcake_ad_id IN`, forced index), with the day limits inside `CASE`. The change moves the lifetime `CASE` limit
from D to today and adds one `MAX(CASE …)` per read, so the work per row is about the same. I did not re-time it on
MySQL (the spec 351 timing test, `PERF_351=1`, needs a scratch MySQL that was not set up for this job).

## Not done / not verified

- No push, merge, release or deploy.
- Not checked against live data or a signed-in browser; the screenshots are of the rendered page offline, made-up data.
- `qa/stories.md` has no Slice 356 (not asked in this spec).

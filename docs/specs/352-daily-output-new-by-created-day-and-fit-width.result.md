# Result: spec 352, "New" by the day the ad was created, and the tables fit the screen

**Status: built and tested on both bases. S-352.5's stop point (1,792 px) is settled by amendment 352-1
(`docs/specs/352-amendment-1.md`): Araw and Lifetime are one group, the lifetime value under the day value; the lists now
fit at 1512×795 and 1366×768 with the sidebar open (narrowest fit 1,359 px). Pushed only
`feat/352-daily-output-new-by-created-day`. Nothing merged, released or deployed; no live server, live site or Meta was
contacted (every Meta answer is faked).**
**Date:** 2026-12-04
**Branches:** Likha `feat/352-daily-output-new-by-created-day` from `2b9d1a67`: `d8b6a572` (spec), `1816c687` (failing tests),
`53b13a5a` (S-352.1–.4, .6), `f590f4f4` (S-352.5 fit), `2d735d5e` (test tweaks, perf data), `9823e8b5` (result),
`51c96846` (amendment 1, word for word), `e17896ca` (the stacked group), and this update. Incepxion
`test/incx-352` from `1a3f7f23`: the same five cherry-picked as `011836aa`, `2c9546bf`, `bd0c3400`, `8d319ca5`, `1e99fc47`,
plus this result (not pushed). The 20 files those commits touch are byte-identical on both branches; none of them differed
between the sites at base. `qa/stories.md` differs between the sites (as before); the same 352 slice is appended to both.

## What shipped

| File | Change |
|---|---|
| `database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php` | New. One nullable `DATE` column `ad_catalog.ad_created_day` (after `first_spend_day`) and its index `ad_catalog_ad_created_day_index`. `down()` drops both |
| `app/Services/MetaAds/CreatedDay.php` | New. Meta `created_time` → Unix time / Manila day (only an ISO time with an offset is accepted), the column check, `store()` for the created-ads list, and `withoutCreatedOnly()` for the other readers |
| `app/Services/MetaAds/Insights.php` | `AD_FIELDS` + `created_time`, + `name` inside `adset{}` and `campaign{}`. `map()` carries the Manila day as a non-column key. New `createdAds()` (the created-time list, paged, checked) and `createdRows()` (catalog rows; page by `pageNames()`) |
| `app/Services/MetaAds/Sync.php` | Per account, once per run: the created-ads list before the days (its details seed the run's ad cache), its rows written after the days. Best effort: a failure or an ignored filter is logged, the report sync goes on |
| `app/Jobs/ProcessAdsManagerReportsUpload.php` | `upsertAdCatalogForChunk` keeps the day: MySQL `ad_created_day = COALESCE(ad_catalog.ad_created_day, VALUES(ad_created_day))`, the other path fills only a missing day. Uploads (no day) never blank it |
| `app/Console/Commands/BackfillAdCreatedDay.php` | New `ads:backfill-created-day` (S-352.4) |
| `app/Http/Controllers/AdsDailyOutputController.php` | New = `ad_created_day = D`, or `first_started = D` when there is no creation day (`new_day`); the 14-day table counts the same `new_day`. The catalog read adds `ad_created_day BETWEEN` to its OR (each part has its own index) |
| `app/Http/Controllers/AdsManagerCatalogController.php`, `app/Services/Chatbot/AdGroups.php` (`kindOf`, `levels`) | Leave out "created-only" rows (`first_started IS NULL AND ad_created_day IS NOT NULL`), so their numbers stay as before until the ad's first report row (S-352.6) |
| `resources/views/ads_manager/daily_output.blade.php` | The New note: "ginawa sa Ads Manager ngayon, gumastos man o hindi (…)". S-352.5: see below |
| Tests | New `AdsDailyOutputNewByCreatedDayTest` (7), `MetaAdsCreatedDayTest` (10), `BackfillAdCreatedDayTest` (5), `AdCatalogCreatedOnlyRowTest` (2), `AdGroupsCreatedOnlyRowTest` (1), `AdsDailyOutputFitWidthTest` (3 + 1 render step, skipped by default), `tests/browser/ads-daily-output-fit-352.mjs`. `AdsDailyOutputTestCase` migrates the new column; `AdsDailyOutputPerfTest` seeds creation days when the column exists |

No new table, route, setting or cache. The only new Meta use: `created_time` (and the two names, see "Decisions") on the
existing detail call, and the created-ads list.

## The Meta created-time filter (S-352.2)

`GET act_<account>/ads` with the detail fields, `limit=100`, and
`filtering=[{"field":"ad.created_time","operator":"GREATER_THAN","value":<start of from, Manila, Unix − 1>},{"field":"ad.created_time","operator":"LESS_THAN","value":<start of the day after to, Manila, Unix>}]`,
following `paging.next` (graph.facebook.com only) for at most 20 pages, one try per page (no waiting on a busy Meta).

**Not verified against Meta (I may not contact it).** The `ad.<field>` form is the one the sync already uses for
`ad.id IN`. Because I could not confirm that Meta applies a created-time filter on this edge, the list checks every answer
instead of trusting it: each ad's own `created_time` must fall inside the bounds. An ad outside them means Meta ignored
the filter: that ad is dropped, the in-range ones are kept, and **no further page is read**, so the list can never become a
broad list of the account's ads (at most one page of 100). Meta refusing the filter (error 100) is logged and the sync goes
on. **To confirm at release:** after the first sync, the log has no "answered ads created outside the asked days" warning and
no "created ads list failed" line. If Meta does not support the filter, the spec's stop point applies and the list should be
switched off (one line in `Sync::runAccounts`) before anything broader is added.

**Meta calls per sync:** + 1 per selected ad account (+ 1 per extra 100 ads created in the sync's days). Ads returned by the
list are not asked again by the day's `ad.id IN` detail call, so a newly created ad that spends in the same run costs no
extra call. Test: 1 account, 2 days, one created ad that spends → `act_111/insights` 2, `act_111/ads` 2 (list + one detail
call for the older ad), as against 2 + 1 before.

## Decisions to check

- **Names in the detail fields.** A created ad with no insights row has no ad set or campaign name, so `name` is added inside
  `adset{}` and `campaign{}` (the same request; no extra call). Without it, New would show "Ad set <id>" / "Campaign <id>".
  The catalog's ad name stays the headline (creative title), as the upload writes it.
- **"Existing rows only get the creation day if it's missing"**: a known row (e.g. AdGroups' ids-only row) gets only the day;
  its other empty fields are not filled from the list.
- **A created ad whose page is not a Likha page** (by `pageNames()`) is not written, as the sync skips its report rows.
- **S-352.6 readers.** `ad_catalog` is read by /ads_manager campaigns (`MIN(first_spend_day)`, names by ad id: a created-only
  row changes nothing), the `/ads_manager/catalog` viewer (row counts) and AdGroups (`levels()`: the ads under a grouped ad
  set or campaign; `kindOf`). The last two would count the new rows, so they now leave out created-only rows. AdGroups'
  parent lookups (`knownParents`, `parentsMany`) are unchanged: a created-only row gives the same ad set and campaign that the
  Meta lookup would, so the Botcake ad mapping answers the same, just without that lookup.
- **Created-only = inserted by the created-ads list** (review fix-up 4): `first_started IS NULL AND account_id IS NOT NULL`.
  Only that list writes `account_id` on a row without first_started; an AdGroups ids-only row that gets its creation day
  (from the list or the backfill) keeps no account, so the catalog viewer, `kindOf` and `levels()` keep counting it as
  before (tests `…an_ids_only_row_that_gets_its_creation_day…` in `AdGroupsCreatedOnlyRowTest` and
  `AdCatalogCreatedOnlyRowTest`). Such a row is listed under New on its creation day, with the ad set id as its name.
- **351 orders and created-only ads (accepted):** a created-only ad joins its ad set's ads (`ad_catalog` by `ad_set_id`),
  so the Araw/Lifetime Orders of that ad set row can now include orders carrying its ad id from before its first report
  row. That is accepted: they are real orders of the ad set's ads.

## S-352.5 after amendment 352-1 (settled)

One group of 7 columns (Spend, Messages, Orders, Purchases (Meta), CPP (Orders), CPP (Meta), CPM), labelled once:
"Araw (Nov 12) / Lifetime (hanggang Nov 12)". Each cell: the Araw value (13 px) on the first line, the Lifetime value under
it (12 px, gray `#6b7280`); the "since Oct 17" mark stays on the lifetime orders line; the CPM tooltip stays on its header.
Values and formats are the 351 ones (same helpers). To close the last 65 px at 1366, cell padding is 2×3 px and the
text columns' minimum widths are a little lower (Page 4 rem, Campaign 5 rem, Item and Promo 4.5 rem, Ad set 5.5 rem).

Measured the same way as below (same made-up long data, offline headless Chrome, sidebar open):

| Window | Lists' box | Widest list (Budget up/down) | New / Off / Back on | Page | Smallest text | Fits |
|---|---|---|---|---|---|---|
| 1512×795 | 1,168 | 1,168 | 1,168 / 1,168 / 1,168 | 1,512 / 1,512 | 12 px | **yes** |
| 1366×768 | 1,022 | 1,022 | 1,022 / 1,022 / 1,022 | 1,366 / 1,366 | 12 px | **yes** |

Narrowest window where everything fits: **1,359 px** (was 1,792 before the amendment, base never). The margin at 1366 is
7 px for this data: a lifetime spend of ₱1,000,000+ or a longer budget amount would widen the number columns by a few
pixels, and live uses Tailwind's v3 CDN, not the built v4 CSS used here (not verified in a real signed-in browser).

**Tests changed for the stacked form** (`AdsDailyOutputResultsTest`; the 351 values asserted are unchanged):

| Where | Old | New |
|---|---|---|
| `test_S2_S3_turned_off_…` | `'#data-list="off".*?data-group="day"[^>]*>\s*Araw\s*<span[^>]*>\(Nov 11\)</span>#s'` (and `"on"`, `Nov 12`) | the same with `data-group="day-life"` |
| `test_S2_S3_headers_…` | `'#<th[^>]*colspan="7"[^>]*data-group="day"[^>]*>\s*Araw#'` and `'#<th[^>]*colspan="7"[^>]*data-group="life"[^>]*>\s*Lifetime#'`, plus `assertStringContainsString('(hanggang Nov 12)', …)` | one header: `'#<th[^>]*colspan="7"[^>]*data-group="day-life"[^>]*>\s*Araw\s*<span[^>]*>\(Nov 12\)</span>\s*/\s*<span[^>]*>Lifetime\s*<span[^>]*>\(hanggang Nov 12\)</span>#'` and `assertSame(1, substr_count($section, 'colspan="7"'))` |
| same | sub-headers `data-sub="(day\|life)"` = the 7 labels twice | `data-sub="day-life"` = the 7 labels once |
| same | `assertSame(2, …CPM tooltip…)` | `assertSame(1, …)` |
| same | `'…>Spend ngayon</th>.*data-group="day"#s'` | `'…>Spend ngayon</th>.*data-group="day-life"#s'` |
| helper `cells()` | `'#<td[^>]*data-col="'.$group.'-'.$col.'"[^>]*>(.*?)</td>#s'` | `'#<td[^>]*data-res="'.$col.'"[^>]*>\s*<div[^>]*data-col="day-'.$col.'"[^>]*>(.*?)</div>\s*<div[^>]*data-col="life-'.$col.'"[^>]*>(.*?)</div>\s*</td>#s'`, taking line 1 for Araw, line 2 for Lifetime |

Unchanged and still passing: the value assertions (e.g. `['₱400.00', '40', '4', '0', '₱100.00', '—', '₱10.00']` and
`['₱550.00', '45', '5', '0', '₱110.00', '—', '₱12.22']`) and the "since Oct 17" regex on `data-col="life-orders"`.
`AdsDailyOutputResultsTest` goes from 186 to 185 assertions (two header regexes became one). New:
`test_S_352_5_a1_each_result_cell_stacks_the_lifetime_value_under_the_araw_value` (`AdsDailyOutputFitWidthTest`).

**After the amendment, one file at a time** (AdsDailyOutput files, the promo unit test, /owner/private's
`CreativeModalSharedTest`): Likha 10 files, 55 tests, 923 assertions, all OK (2 skipped by design); Incepxion the same
(see below). The full suite was not run again.

**Breaks on the stacked layout** (scratch copy, one at a time, restored and hash-checked):

| # | Break | Caught by |
|---|---|---|
| A1 | Araw line shows the Lifetime value | `ResultsTest` (2: `test_S4_…`, `test_S2_S3_turned_off_…`), `FitWidthTest` (`…a1_each_result_cell…`) |
| A2 | Lifetime line not smaller or gray | `…a1_each_result_cell…` |
| A3 | "since Oct 17" moves to the Araw line | `test_S5_the_note_and_the_since_oct_17_mark…` |
| A4 | Group header without "Araw (day)" | `test_S2_S3_turned_off_…`, `test_S2_S3_headers_…` |
| A5 | CPM tooltip dropped | `test_S2_S3_headers_…` |

Screenshots replaced: `352-fit-1512.png`, `352-fit-1366-new-not-spending.png` (stacked; New has an ad created today with
₱0.00 and "—"). `352-base-1366.png` is the base for comparison.

## S-352.5 before the amendment: the stop point (kept for the record)

The page itself never scrolls sideways (the layout hides overflow); the lists do. Measured in local headless Chrome
(offline: the rendered page with the built CSS, made-up long names: a 32-character page, 80-character campaigns, 64-character
ad sets, a 90-character promo that wraps to 3+ lines, six-figure lifetime spends), sidebar open:

| Window | Content area | Lists' box | Widest list (Budget up/down) | New / Off / Back on | Fits |
|---|---|---|---|---|---|
| Base, 1512×795 | 1,264 | 1,168 | 2,868 | 2,647 / 2,692 / 2,692 | no |
| Base, 1366×768 | 1,118 | 1,022 | 2,868 | 2,647 / 2,692 / 2,692 | no |
| Head, 1512×795 | 1,264 | 1,168 | 1,448 | 1,368 / 1,380 / 1,374 | **no** |
| Head, 1366×768 | 1,118 | 1,022 | 1,448 | 1,368 / 1,380 / 1,374 | **no** |

**Narrowest window where the page and every list fit: 1,792 px** (head; base: not even at 2,560). Smallest text in the lists:
12 px (base: 10 px, the "since Oct 17" badge).

Why it can't fit: the 17 number columns alone (Spend kahapon/ngayon, Budget, Ads, and the 14 Araw/Lifetime columns) take
about 975 px at 12 px with 4 px padding, nearly the whole 1,022 px box at 1366; the six text columns need ~470 px more even
when wrapped hard (Campaign at 6 rem, Promo already breaking inside "NATIONWIDE"). Fitting would need removing or merging
columns (e.g. stacking Araw over Lifetime in one cell) or shorter number formats, which the spec rules out. Owner's call.

What the fit commit (`f590f4f4` / `8d319ca5`) does, all within the spec's allowed means: this page alone drops the layout's
`max-w-7xl` (`main > div:has([data-page-352])`, no change to the shared layout file, which differs between the sites);
the lists are 12 px with 2×4 px cell padding; Page, Campaign, Item, Promo and Ad set wrap (`overflow-wrap:anywhere`)
within set widths; headers wrap to two lines; numbers stay on one line with tabular figures; the picture is 40 px (was 56);
the budget cell may wrap at the arrow; the "since Oct 17" badge is 12 px on its own line. No column, number or format
changed. Each list keeps its own scroll box. It halves the lists' width (2,868 → 1,448 px). If the owner prefers the old
look until a layout decision, drop that commit; the New change doesn't depend on it.

Screenshots (made-up data): `352-fit-1512.png`, `352-fit-1366-new-not-spending.png` (New lists an ad created today with
₱0.00 and "—" ratios beside a spending one), `352-base-1366.png` (base, same data).

## Tests

Written first and failing (`1816c687`): with only the migration in place, 6 new files failed (New 5/7, sync 9/10, backfill
5/5, readers 1/2, AdGroups 1/1, fit 3/4); green after `53b13a5a` / `f590f4f4`.

**Related files, one at a time, both sites** (in-memory SQLite): every `tests/Feature/AdsDailyOutput/*Test.php`,
`tests/Unit/AdsDailyOutputPromoTest.php`, every `tests/Feature/MetaAds/*Test.php` (the Meta sync, the upload job,
uploads), every `tests/Feature/OwnerPrivate/*Test.php` (/owner/private, the campaigns data, the creative modal),
`Chatblast/AdGroup*Test.php`, `ButtonsWithoutWaitEditorTest`, `CommentRepliesTest`, `PagesListFastTest`,
`PagesListTimerTest`, `TestFromAdTest` (the other ad_catalog readers) and `AdAccount/CampaignAccountNameTest`
(/ads_manager campaigns).
- Likha `2d735d5e`: 91 files, **1,053 tests, 12,397 assertions**; all OK except `SharedPagesBasePinTest` 1 failure
  (`/owner/private` only, the known base failure) and the two skipped-by-design steps (`AdsDailyOutputPerfTest`, the fit
  render step).
- Incepxion `1e99fc47`: the same 91 files with the same results, plus its own `AdsDataHealthUploadOnlyTest` (OK): 92 files,
  1,056 tests, 12,403 assertions.
- New files: `AdsDailyOutputNewByCreatedDayTest` 7 / 47, `MetaAdsCreatedDayTest` 10 / 61, `BackfillAdCreatedDayTest` 5 / 58,
  `AdCatalogCreatedOnlyRowTest` 2 / 25, `AdGroupsCreatedOnlyRowTest` 1 / 1, `AdsDailyOutputFitWidthTest` 3 + 1 skipped / 30.
  Existing files changed: `AdsDailyOutputTestCase` (migration path), `AdsDailyOutputPerfTest` (creation days); no existing
  assertion was changed.

**Full suite, Likha** (one run, head `f590f4f4`; the later commit only changes two test files):

| | Tests | Failures | Skipped | Assertions |
|---|---|---|---|---|
| Base (`7700135d` = `2b9d1a67` code, from the 351 result) | 8,336 | 3 | 19 | 274,158 |
| Head `f590f4f4` | 8,365 | 3 | 20 | 274,393 |

The 3 failures are the known ones on both: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` for
`/owner/private`. +29 tests = the new files; +1 skipped = the fit render step. Incepxion ran the related files only.

## Deliberate breaks (scratch copy of the head, one at a time, file restored and hash-checked after each)

| # | Break | Caught by |
|---|---|---|
| 1 | New uses first_started before the creation day | 4 tests of `AdsDailyOutputNewByCreatedDayTest` |
| 2 | The 14-day table counts New by first_started | 3 tests (`…three_days_before…`, `…never_spent…`, `…14_day_table…`) |
| 3 | The catalog read leaves out the creation-day range | 5 tests |
| 4 | Creation day taken in UTC, not Manila | `MetaAdsCreatedDayTest` (2), `BackfillAdCreatedDayTest` (1) |
| 5 | The detail call no longer asks `created_time` | `test_S_352_1_the_existing_ads_call_asks_created_time…` |
| 6 | The upsert replaces a stored creation day, even with null | `test_S_352_1_a_stored_creation_day_is_never_overwritten…` |
| 7 | The created list keeps ads outside the asked days | `test_S_352_2_if_meta_ignores_the_filter…` |
| 8 | The created list's details are asked again by `ad.id` | `test_S_352_2_extra_meta_calls_per_sync…` |
| 9 | A known row's creation day is replaced | `test_S_352_2_a_created_ad_already_known…` |
| 10 | A created ad of a non-Likha page is written | `test_S_352_2_untrusted_answers…` |
| 11 | AdGroups counts created-only rows under ad sets | `test_S_352_6_a_created_only_row_under_a_grouped_ad_set…` |
| 12 | The catalog viewer counts created-only rows | `test_S_352_6_a_created_only_row_changes_no_number…` |
| 13 | The backfill writes in a dry run | `test_S_352_4_dry_run_by_default…` |
| 14 | The backfill ignores `--after` | `test_S_352_4_resumes_after_a_stop_by_row_id` (not caught at first: a rerun skips written rows anyway; the test now has ads Meta doesn't know, which only `--after` keeps from being asked again) |
| 15 | The backfill pauses before the first call too | `test_S_352_4_pauses_between_calls…` |
| 16 | The backfill asks 100 ads per call | 3 backfill tests |
| 17 | The Campaign cell kept on one line | `test_S_352_5_long_text_columns_wrap…` |
| 18 | The page keeps the layout's max-width | `test_S_352_5_this_page_alone_drops…` |

Restored copy: all six new files pass. The MySQL branch of the catalog upsert (not reached by the SQLite tests) was run once
against the local scratch MySQL inside a rolled-back transaction: a stored day kept against a null, a missing day filled,
a created-only row's day kept when its first report arrives, an upload row left without a day.

## Timing

`GET /ads_manager/daily-output?day=2026-12-01` through the app kernel, local MySQL 8.0.42 (the 351 scratch server, port
3351, localhost only, 1 GB buffer pool), PHP 8.4.16 on this PC, made-up data from `AdsDailyOutputPerfTest`: 66 pages, 689
ads running on D, 67,636 report rows over 120 days, 3,300 `ad_catalog` rows (90% with a creation day 0–3 days before their
first report, 10% without, plus 300 created-only rows, 5 a day), 200,000 `macro_output` rows. Seeded once by the head; the
base reads the same rows and ignores the column. One uncounted run then 3 counted, base and head taking turns 3 times:
9 counted runs each.

| | Page, average | Page, max | Database, average | Database, max | Queries |
|---|---|---|---|---|---|
| Base `2b9d1a67` | 349.7 ms | 403.5 ms | 293.5 ms | 338.2 ms | 24 |
| Head `2d735d5e` | 322.6 ms | 368.3 ms | 270.9 ms | 308.0 ms | 26 (+2: the column check, `hasTable` + `hasColumn`) |

No measurable cost (the head is within noise of the base; its New list on this data is shorter, 5 rows against 25). Both
are slower than the 351 numbers (176 ms) on the same server: this PC was busier this session; compare base with head only.

## Release notes

- **Migration** (both sites, before or with the code): `php artisan migrate` adds `ad_catalog.ad_created_day DATE NULL` (last
  column, no `AFTER`) and its index in **one** `ALTER TABLE … ADD COLUMN …, ADD INDEX …, ALGORITHM=INPLACE, LOCK=NONE`
  (Laravel's schema builder would send two ALTERs, so MySQL gets a raw statement; checked on the scratch MySQL 8.0.42 on
  a copy of the table). `LOCK=NONE` keeps writes going; MySQL would refuse rather than block. **Run it outside the sync's
  :48 minute** (the sync's catalog upsert holds ad_catalog locks while it runs). On MySQL 8 the build is online; ad_catalog is small (~10k rows when the
  catalog was made in May). **Back:** `php artisan migrate:rollback --path=database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php`
  (drops the index and the column). The code checks the column (`CreatedDay::enabled()`): without it the page, the sync and
  the readers behave as before 352.
- **Before the backfill:** an ad without a creation day uses the old rule, so older days look as before. The first sync after
  release (its 7 days) fills the creation day of every ad that delivered in those days (the detail call) and adds the ads
  created in those days that haven't spent. From then on New is by creation day; an ad whose creation day is filled moves
  from its first report day to its creation day (it may drop out of a past day's New, or appear on an earlier one).
- **Backfill** (owner's yes, as a release step): `php artisan ads:backfill-created-day` (dry run: prints rows to fill, found,
  not found, Meta calls), then `--write`. Options `--limit=5000 --after=<row id> --pause=1000`. Estimate from a count: run
  `SELECT COUNT(*) FROM ad_catalog WHERE ad_created_day IS NULL` after the first sync. Calls ≈ rows ÷ 50 × the accounts asked
  per batch (rows without `account_id` ask the selected accounts in turn until all are found; ads no account has ask all of
  them). At 1 s pause + ~1 s per call: **10,000 rows ≈ 200 batches ≈ 7 min with 1 account, ≈ 13–25 min with 3–6 accounts** (more if many ads are not found),
  in two runs at the default `--limit`. A rate limit stops it with the `--after` to resume. Deleted or archived ads stay
  "not found" (the `/ads` edge may not return them) and keep the old rule.
- **Merge danger:** `Insights::AD_FIELDS`, `Sync::runAccounts`, `ProcessAdsManagerReportsUpload::upsertAdCatalogForChunk`
  (its MySQL statement), `AdGroups::levels`/`kindOf`, `AdsManagerCatalogController` and the list table markup of
  `daily_output.blade.php` (heavily changed by the fit commit) conflict with any open branch editing them;
  `AdsDailyOutputTestCase` gains a migration path. The fit commit can be left out without touching the rest.
- `pint --test`: the new files pass. The edited files (`Insights`, `Sync`, the upload job, `AdGroups`, the catalog
  controller) already fail it at base (their one-line `if` style); I kept their style. The new tests keep the story ids in
  their names (`test_S_352_…`), which pint's method casing rule flags, as for the 351 tests.

## Review fix-ups (after `b6b78787`)

1. Migration: one ALTER on MySQL, no `AFTER` (above).
2. `Insights::createdAds` reports when it stops at the 20-page cap; the sync logs a warning with the account, the pages
   read and the ads kept (ids and counts only). Test `test_S_352_2_the_created_list_stops_at_the_page_cap_with_a_warning`.
3. The backfill skips an account that answers a permanent error (e.g. 200, 10 no permission) for the rest of the run,
   with a warning, and goes on; only a rate limit or an expired token (190) stops it with the `--after` to resume. Tests
   `…a_permanent_error_on_one_account_skips_it…`, `…an_expired_token_stops_the_run`. (190 is Graph's token code, so it
   stops the run, as the review's "only a rate limit or an expired token stops" says.)
4. Created-only rows are the list's own inserts (above).

Affected files, one at a time, Likha and Incepxion alike: `BackfillAdCreatedDayTest` 7 / 67, `MetaAdsCreatedDayTest`
11 / 67, `AdGroupsCreatedOnlyRowTest` 2 / 4, `AdCatalogCreatedOnlyRowTest` 3 / 37, `AdsDailyOutputNewByCreatedDayTest`
7 / 47, `AdsDailyOutputResultsTest` 12 / 185, `AdsDailyOutputPageTest` 6 / 66, `AdsDailyOutputPerformanceTest` 2 / 477,
`MetaAdsSyncTest` 20 / 96, `MetaAdsSyncPerDayTest` 13 / 93, `AdGroupsTest` 11 / 66: 94 tests, 1,205 assertions, all OK.
The four new tests failed first (`89b53c30`).

## Not verified

- Whether Meta applies `ad.created_time` filtering on `act_<account>/ads` (see above), and the live sync's extra calls.
- The live ad_catalog row count (the estimate assumes ~10k), the live MySQL plan of the new `ad_created_day BETWEEN`
  branch (index added; SQLite plan only), and live timings.
- The page in a real signed-in browser: the width check and screenshots use the rendered page offline with the built
  Tailwind v4 CSS, while live loads Tailwind's v3 CDN; widths may differ by a few pixels, not by the 400–650 px gap.

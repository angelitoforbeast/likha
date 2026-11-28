# Result: spec 323 The ads sync runs every hour from the last sync, and the CPP page shows when it last synced

**Status:** done (pending the reviewer's check; nothing deployed)
**Date:** 2026-11-29
**Branch / PR:** `fix/323-ads-sync-interval-and-cpp-freshness` (cut from 0c9c0cce, pushed) / PR: not opened (the spec asks for none)

## Plan

1. Base: full suite on 0c9c0cce first (in this worktree, before any code change), counts and red tests recorded.
2. Red tests first, one per case, named after the case ID:
   - `tests/Feature/MetaAds/MetaAdsSyncIntervalTest.php`: S-323.1.1 to S-323.1.10 at the command (`meta-ads:sync --scheduled`, frozen Carbon clock, upload_logs rows as the "last sync", the fake Graph), and S-323.1.8, S-323.2.1, S-323.2.2 at the page (`POST /ads_manager/meta/write-mode`, `GET /ads_manager/report`).
   - `tests/Feature/CPP/CppLastSyncTest.php`: S-323.3.1 to S-323.3.7 at the controller view data (`freshness`) and the rendered page's freshness block run in Node (as `CppFreshnessTest` does).
   - Commit the red tests with the red lines.
3. Code:
   - `Sync`: `INTERVAL = 'meta_ads.interval_minutes'`, `interval(): ?int` (null = off: empty, 0, not an integer, or outside 15–1440), `setInterval(?int)`, `lastRun()` (newest ads_manager_api row by created_at), `due(Carbon $now): bool` (minute of the last start + interval <= the tick's minute, and no run still queued/processing younger than 120 min), `nextRun(): ?Carbon`.
   - `MetaAdsSync --scheduled`: interval set → `Sync::due()` replaces the time-list check; otherwise the list check as today. Write mode and accounts checks, the run and the spec 284 account read after it are unchanged.
   - `MetaAdsController::writeMode`: optional `interval_minutes` (empty or 0 = off, else an integer 15–1440; refused with a message, nothing saved); `panel()` gives `interval` and `next_run`.
   - `_meta_ads.blade.php`: the interval field next to the schedule (CEO), its error, and the "Every N min from the last sync · next ~HH:MM" line (CEO and the others).
   - `CPPController::freshnessByKey`: for a (date, page) whose page has an ad account checked for the sync (`ad_campaign_creatives.page_name` → `account_id` in `Sync::accounts()`), the newest finished run covering that date (its "from to to" range) that read it: done, or partial without the page's accounts in its `act_` lines. Its finished_at becomes the ads time when it is later than MAX(updated_at), with `sync` set; a newer failed run covering the date gives `failed`. Other pages keep MAX(updated_at) and the same two keys as today.
   - `cpp.blade.php` freshness block: "(last sync)" when the shown time is the sync's, "(last sync failed HH:MM)" when a newer run failed; the tooltip and the lag warning read the same time.
   - `routes/console.php`: the comment of the meta-ads:sync entry (the entry itself unchanged).
4. Stories in `qa/stories.md`, targeted runs, full suite on the branch, result, push.

(As built, the plan's `due()` is `Sync::intervalDue()`, with `Sync::nextDue()` under it.)

## What shipped

Commits: ff6a0af4 (spec, template), b1f2b59e (plan), b34457e5 (red tests), f9a821de (fix), then this result and the stories.

**Interval sync.** New setting `meta_ads.interval_minutes` (`Sync::INTERVAL`), read with `Sync::interval()` and written with `Sync::setInterval(?int)` like the other `meta_ads.*` settings. Off by default (no row = empty = off).
- `meta-ads:sync --scheduled`: with an interval set, `Sync::intervalDue()` replaces the schedule-time check. It is due when the tick's minute is at or past the minute of the last sync's start plus the interval. "The last sync" is `Sync::lastRun()`, the newest `upload_logs` ads_manager_api row by `created_at`, whatever its status or who started it. No row yet = due now. No sync starts while a run is still `queued`/`processing` (no `finished_at`) and younger than `Sync::OVERLAP_MINUTES` (120, the entry's `withoutOverlapping`, which now reads the same constant). Write mode, the accounts check, the run and the spec 284 account read after it are unchanged. With the interval empty or 0, the code path is the old `in_array(H:i, schedule())`.
- `/ads_manager/report` (CEO form): the field "Every N min from the last sync (15–1440, empty = the times)" next to the schedule. `writeMode` takes `interval_minutes` as whole minutes, 0/empty = off, else 15–1440. A bad value refuses the whole form with "Interval: whole minutes from 15 to 1440 (empty or 0 = use the schedule times)." shown under the form. Nothing is saved, so the old interval, write mode and schedule all stay. A form without the field keeps the interval. The audit line adds " every N min from the last sync" only when an interval is set.
- The card shows "Every 60 min from the last sync (Sync now or scheduled) · next ~06:40 Manila." to the CEO and to the others when an interval is set (or "(when write mode is on)" when write mode is off). Without an interval, the page is as today. The "Last sync" box is unchanged ("· scheduled" or the name of who pressed Sync now).

**CPP freshness.** `CPPController::freshnessByKey` now also returns `lastSyncByKey()`. It covers each (date, page) key that has spend rows and whose page has an ad account checked for the sync (`ad_campaign_creatives.page_name` → `account_id` in `Sync::accounts()`, with or without `act_`). For each such key it finds the newest finished ads_manager_api run whose "Meta API from to to" range covers the date and that read the page: `done`, or `partial` unless every one of the page's accounts has an `act_<id>:` line. Its `finished_at` (minute, Manila wall clock as stored) is `sync`. When `sync` is later than MAX(updated_at), it becomes `ads`. A `failed` run, or a partial one that skipped the page's accounts, newer than that is `failed`. Pages that are not synced keep exactly `{ads, order}` as in spec 250. The runs read: since the view's first day, newest 1000. In the page's freshness block, `cppFreshLatest` also takes the latest `sync` and `failed`, and `cppFreshSyncNote` adds " (last sync)" when the line's ads time is the sync time, and " (last sync failed HH:MM)" when a failure is newer than the sync. The line, the Amount Spent / Orders tooltips (`cppFreshTip`) and the "behind orders" warning all use that ads time.

Files: `app/Services/MetaAds/Sync.php`, `app/Console/Commands/MetaAdsSync.php`, `app/Http/Controllers/MetaAdsController.php`, `app/Http/Controllers/CPPController.php`, `resources/views/ads_manager/_meta_ads.blade.php`, `resources/views/ads_manager/cpp.blade.php`, `routes/console.php`; tests `tests/Feature/MetaAds/MetaAdsSyncIntervalTest.php` (21 tests with data sets), `tests/Feature/CPP/CppLastSyncTest.php` (10 tests).

## Evidence per done-when item

**1. A test for every case passes, named after its case ID; no new failures against 0c9c0cce.**
- The 2 new files: 31 passed. `tests/Feature/MetaAds` + `tests/Feature/CPP`: OK (376 tests, 2207 assertions), including the unchanged `MetaAdsSyncTest::test_S_154_7_*` schedule tests (S-323.1.7) and every `CppFreshnessTest` spec 250 test.
- Full suite (`php -d memory_limit=4G vendor/bin/phpunit --log-junit <file>`, Herd PHP 8.4, the same worktree and vendor):

| Run | Tests | Assertions | Failures | Skipped | Time |
|-----|-------|------------|----------|---------|------|
| Base 0c9c0cce (this worktree, started before any test or code of 323 existed) | 6835 | 110769 | 3 | 15 | 22:24 |
| Branch f9a821de | 6866 (+31, the 2 new files) | 110993 | 3 | 15 | 21:12 |

The same 3 known failures on both, no new ones:
- `ExampleTest::test_the_application_returns_a_successful_response`
- `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
- `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private"

**2. Red line per slice, watched before the code** (the 2 new files on 0c9c0cce app code: 31 tests, 20 errors, 8 failures, 3 passing):
- S-323.1: `MetaAdsSyncIntervalTest::test_S_323_1_1_the_sync_starts_one_interval_after_the_last_start_not_a_minute_before`: `Error: Call to undefined method App\Services\MetaAds\Sync::setInterval()` (every S-323.1 test errors on the missing interval API: `setInterval()`, `interval()`, or `Undefined constant App\Services\MetaAds\Sync::INTERVAL` in `test_S_323_1_7_an_empty_or_zero_setting_reads_as_off`).
- S-323.2: `test_S_323_2_1_the_report_page_shows_the_interval_and_the_next_automatic_time`: `Error: Call to undefined method App\Services\MetaAds\Sync::setInterval()`.
- S-323.3: `CppLastSyncTest::test_S_323_3_1_a_sync_that_changed_no_rows_still_moves_the_ads_time`: `Failed asserting that two arrays are identical.` (`'ads' => '2026-11-29 05:05'`, no `sync`, where 06:05 was expected). All 8 other S-323.3 tests failed on the same missing time or note.
- The 3 that pass on base are guards of today's behaviour, as the cases ask: `test_S_323_2_1_without_an_interval_the_page_shows_the_times_as_today`, `test_S_323_2_2_the_last_sync_box_says_scheduled_or_who_pressed_sync_now` (today's wording kept) and `test_S_323_3_2_a_page_whose_account_is_not_synced_keeps_its_rows_time`.

**3. `qa/stories.md` has the slice with "Last run" filled:** `## Slice 323 – Ads sync every hour from the last sync, CPP shows the last sync`, cases S-323.1.1 to S-323.3.7, each with its test and "2026-11-29 pass (full suite, f9a821de)".

**4. Branch pushed; Merge danger below.**

## Story changes

- Added the slice 323 stories (S-323.1, S-323.2, S-323.3) as written in the spec, in the slice 315 format. The Given / When / Then text is shortened, and a few rows name the extra guard each test adds (for example the 120-minute window in S-323.1.4, the partial-run rule in S-323.3.3, and that a form without the field keeps the interval in S-323.1.8). No case was dropped or changed in meaning.
- No existing test was changed.

## Rulings

- Ruling: the interval counts in whole minutes: the next sync is due on the tick whose minute is the last start's minute plus the interval (a start at 05:05:12 makes 06:05 due) — the scheduler starts the command a few seconds into its minute, so comparing to the second would push every hourly run a minute later (05:05, 06:06, 07:07, …) — cost if wrong: two starts can be up to 59 s less than the interval apart, never two in one interval tick.
- Ruling (S-323.1.5): every ads_manager_api row counts as "the last sync" whatever its status (failed, partial/rate-limited, still queued), so a failure also waits the interval from its start — Meta is not asked every minute after a rate limit, which is the threat model's limit — cost if wrong: after a failed run the spend waits up to one interval unless someone presses Sync now.
- Ruling (S-323.1.4): in interval mode no sync starts while a run is queued/processing without finished_at and younger than 120 min (the entry's withoutOverlapping, now `Sync::OVERLAP_MINUTES`); an older unfinished row is taken as dead — that covers a Sync now running on the queue, which the scheduler's own mutex does not see; the 120-minute bound keeps a killed run from stopping the syncs for good — cost if wrong: a real run longer than 2 hours could overlap with the next one. Not added to the exact-time mode, so S-323.1.7 is "exactly as today".
- Ruling: a stored interval that is not a whole number from 15 to 1440 (only possible by writing the setting directly) reads as off, so the schedule times are used — falling back to the few fixed times keeps Meta calls low; clamping 5 to 15 would sync four times an hour — cost if wrong: such a value silently means "the times" (the page shows the times line, so it is visible).
- Ruling (S-323.1.8): the form accepts empty or 0 as off; 1–14, over 1440, text, decimals and negatives are refused; a refused interval refuses the whole form (write mode and schedule are not saved either); a POST without the field keeps the interval — the spec says empty or 0 means off and that the old value is kept on a refusal; saving the rest of the form while dropping one field would be a partial save the CEO does not see — cost if wrong: the CEO retypes the other two fields after fixing the interval (they are still shown with the saved values).
- Ruling (S-323.2.1): "next ~HH:MM" is the due time (last start's minute + interval), or the next minute when that is already past (including no sync yet), and it is shown only while write mode is on ("(when write mode is on)" otherwise) — with write mode off nothing runs, so a time would be wrong — cost if wrong: during a running sync the page shows the due time although the run will start only after it ends.
- Ruling (S-323.3.1/3.2): "a page whose ad accounts are synced" = its page_name in `ad_campaign_creatives` with an `account_id` that is checked now (`Sync::accounts()`) — that table is the only page → account link (account_id left ads_manager_reports in 2026_04_29), and both the upload and the sync fill it — cost if wrong: a page with no creative row, or whose creatives have no account_id, keeps MAX(updated_at); a page whose account is unchecked today loses the sync time for past dates too.
- Ruling: the sync time is the run's `finished_at` (minute), as in the case ("a sync finished at 06:05") — cost if wrong: for a long run the time is a few minutes later than when its first account was read.
- Ruling (gap, not in a case): a `partial` run counts as having read a page unless every one of the page's checked accounts has an `act_<id>:` line in it (rate limited, no data for some days); then it counts as a failed sync for that page. "needs Reconnect" and "No page name" lines name no account, so they do not stop it — partial is the usual state when one connection needs Reconnect, so treating every partial as failed would hide the sync time; treating every partial as good would show a fresh time for a page whose account was rate-limited — cost if wrong: an account read for only some days (act_ line with "no data for Nov 12") counts as failed for all dates of that run. A per-day reading would need the act_ text parsed back to dates; not built. **Please confirm or say otherwise.**
- Ruling (gap): the sync time applies only to a (date, page) that has spend rows; an orders-only day keeps "Ads spend: none for this range" — the cases speak of rows whose updated_at did not move; claiming spend "as of" a sync for a day with no spend rows would change the meaning of "none" — cost if wrong: a synced page with zero spend on a day shows "none" instead of the sync time.
- Ruling: "(last sync failed HH:MM)" uses 24-hour HH:MM (the failed run's finished_at), literally as the case writes it, and is shown only when the failure is newer than the sync time used; the tooltip carries the same notes as the line (S-323.3.5) — cost if wrong: one string to change in `cppFreshSyncNote`.
- Ruling: " (last sync)" is added only when the line's ads time equals the sync time; an upload after the sync shows the upload time with no note — the note says where the time came from — cost if wrong: none for the time itself.
- Ruling: the CPP page reads at most the newest 1000 finished runs since the view's first day (`SYNC_RUNS_READ`), so a month of hourly syncs; older dates in a very long range keep MAX(updated_at) — it bounds the query on a page that is opened often — cost if wrong: a 6-week range at 60-minute syncs shows MAX(updated_at) for its oldest dates.
- No migration: the setting is an `app_settings` row written on first save; upload_logs and ad_campaign_creatives are only read.
- Pint is not enforced in this repo (no pint.json; earlier results note the files already fail `pint --test` at base), so it was not run as a gate.

## Merge danger

- **No migration.** Nothing to run on deploy.
- **New setting, default off.** `meta_ads.interval_minutes` does not exist until saved. Empty, 0 or no row = the exact-time schedule (`meta_ads.schedule`) works as before. Deploying changes nothing about when the sync runs.
- **After the release, on both sites (Likha and Incepxion):** set the interval to 60. Either use /ads_manager/report as CEO (field "Every N min from the last sync", Save; the form also saves write mode and schedule as shown, so leave them as they are), or run `php artisan tinker --execute="App\Services\MetaAds\Sync::setInterval(60);"` (the `Sync` setter). Once it is set, the first tick after the next due minute starts a sync. If the last sync started more than 60 min ago, that is the next minute.
- **What staff see change:**
  - /ads_manager/report (CEO): a new field next to Schedule. Once set, everyone with the Ads link sees "Every 60 min from the last sync (Sync now or scheduled) · next ~HH:MM Manila." instead of the times line. "Sync now" moves the next automatic time.
  - /ads_manager/cpp: for pages on a checked ad account, the line reads "Ads spend as of Nov 29, 6:05 AM (last sync)" after a sync even when the sync changed nothing. When the last sync failed it adds "(last sync failed 07:05)". The tooltips match the line. The "behind orders" warning shows less often after a sync. Upload-only pages are as before. Before the interval is set, the CPP part already applies to the existing scheduled and manual syncs.
- **Revert:** first set the interval empty (or 0) on both sites, which puts the exact times back at once. Then revert f9a821de (the fix; the tests in b34457e5 must go with it, or they fail). The setting row can stay; nothing else reads it.
- **Files the Incepxion cherry-pick touches** (ff6a0af4, b1f2b59e, b34457e5, f9a821de and the docs commit): `app/Services/MetaAds/Sync.php`, `app/Console/Commands/MetaAdsSync.php`, `app/Http/Controllers/MetaAdsController.php`, `app/Http/Controllers/CPPController.php`, `resources/views/ads_manager/_meta_ads.blade.php`, `resources/views/ads_manager/cpp.blade.php`, `routes/console.php`, `tests/Feature/MetaAds/MetaAdsSyncIntervalTest.php`, `tests/Feature/CPP/CppLastSyncTest.php`, `docs/specs/323-*.md`, `qa/stories.md`. Nothing site-specific. The cherry-pick depends on the spec 250 freshness block (cpp-freshness markers), spec 284 (AccountHealth after the scheduled sync), spec 288's partial-run `act_` lines and `MetaAdsController::runSummary` all being on the Incepxion line; check those files for drift before picking.
- **Read-only check after the release** (after the interval is set to 60, on each site):
  - `SELECT id, created_at, finished_at, status, user_id FROM upload_logs WHERE type = 'ads_manager_api' ORDER BY created_at DESC LIMIT 10;` The automatic rows (user_id NULL) should start about 60 min after the row before them, scheduled or manual (minute precision), with no two running at once.
  - Open /ads_manager/cpp for today: the line should read "Ads spend as of <the last sync's finished_at> (last sync)" for the synced pages.

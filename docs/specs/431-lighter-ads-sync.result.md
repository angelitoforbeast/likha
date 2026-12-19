# 431 — Lighter ads sync: result

Branch `fix/431-lighter-ads-sync`, on top of 44179c40 (spec 430 tip). No migration, no setting.

## Changes
- `app/Services/MetaAds/Sync.php:40-46` — `FULL_DAYS = 7`, `RECENT_DAYS = 3`, with the reason.
- `app/Services/MetaAds/Sync.php:266` — `range()` default uses `FULL_DAYS - 1` (same 7 days as before; still used by Compare and the page's range).
- `app/Services/MetaAds/Sync.php:278` — `syncRange(from, to)`: given dates go through `range()` unchanged (431-6); without dates, `RECENT_DAYS` ending today when `fullSyncDoneToday()`, else `FULL_DAYS` ending today (Manila).
- `app/Services/MetaAds/Sync.php:292` — `fullSyncDoneToday()`: an `ads_manager_api` log of this company (UploadLog's company scope), status `done`, finished, created today (Manila), whose name ends with today's full range `<today-6> to <today>`. Matches both the new name and the pre-431 name, so the first run after release is a full one only when no full run is done yet that day. Partial and failed do not count (431-3); a 3-day run does not count; another company's run does not count (431-4).
- `app/Services/MetaAds/Sync.php:303,314` — `rangeLabel()` gives "7 days: 2026-12-13 to 2026-12-19"; `startLog()` names the run `Meta API <label>` (431-5). The range stays at the end of the name because CPPController::lastSyncByKey reads `(<from>) to (<to>)$` from it; the run card's `range` (MetaAdsController::runSummary strips "Meta API ") and the runs tables (`_meta_ads.blade.php`, `report.blade.php`, both show `original_name`) now show the day count with no view change.
- `app/Console/Commands/MetaAdsSync.php:45-48` — uses `syncRange()`; the console line shows the label.
- `app/Http/Controllers/MetaAdsController.php:250-255,431-439` — Sync now uses `syncRange()` (via `range($request, sync: true)`); the "Sync queued" message shows the label. Compare keeps `range()`.

Screen wording: no Ads sync text said "last 7 days" (the only "7 days" on `_meta_ads.blade.php` is the token expiry note). The day count now appears wherever the run's range was shown.

## 431-7 and the other readers
- Created-ads list (spec 352): it is asked with the run's own from/to (`Sync::runAccounts` → `createdAds($accId, $from, $to)`), so a 3-day run lists ads created in those 3 days only. Ads created 3-6 days ago were listed by that day's (or an earlier day's) full sync, and BackfillAdCreatedDay remains for gaps. Nothing changed; test added.
- Account health (spec 284, after a scheduled sync): reads `me/adaccounts` (balance, amount_spent, spend cap, status) with no day range, so it does not depend on the sync's days. Unchanged; test checks no `time_range` is sent.
- Data health (`DataHealth`): MISSING_DAYS / NEW_DAYS = 3 and its 60-day window read stored `ads_manager_reports` rows, not the run's range; every run still rewrites the last 3 days. No change.
- Compare (`meta-ads:compare`, the Compare button): keeps `range()` (7 days); read-only, not a sync. No change.
- CPP "last sync" per date (`CPPController::lastSyncByKey`): counts a run for the dates inside its from..to, so days 4-7 back show the day's full sync time and the last 3 days the latest run, which is what was read. The name regex still matches. CPP tests pass.
- Item summary cache (`SummaryDays::adsChanged($days)`): touches only the run's days, which is what changed. No change.

## Tests
New `tests/Feature/MetaAds/MetaAdsSyncDaysTest.php` (12 tests). Before the change (on 44179c40): 11 failed (4 errors: no FULL_DAYS / syncRange; 7 failures: 3-day runs read 7 days, no day count in the name/card/message), 1 passed (`test_431_2_the_next_manila_day_starts_with_a_full_sync_again`, already true with 7 days every run). After: OK (12 tests, 49 assertions).
- 431-1: first Sync now and first scheduled run of the day read Dec 13..19.
- 431-2: after a done full run, the scheduled run and a later Sync now read Dec 17..19; the next Manila day starts with 7 again.
- 431-3: a partial and a failed full run do not count (next run reads 7, then 3); a done 3-day run does not count; yesterday's done full run does not count.
- 431-4: Likha's done full run gives Likha 3 days and Incepxion 7.
- 431-5: log name "Meta API 3 days: …", the status route's run.range, the card and the runs table, the queued message.
- 431-6: `--from/--to` and Sync now with dates read exactly their days after a full run is done.
- 431-7: the created-ads filter is Dec 17 00:00 to Dec 20 00:00 Manila on a 3-day run; the account read sends no time_range.

Updated `tests/Feature/MetaAds/MetaAdsSyncPerDayTest.php` (SS1 status route): the run's range is now "3 days: 2026-10-20 to 2026-10-22", since the name carries the day count (431-5).

tests/Feature/MetaAds: OK (391 tests) after the update. tests/Feature/Company/368b/C: OK (23). tests/Feature/CPP: OK (146).

## Full suite
C:\tools\likha-prun.sh on d7d54ec6: 446 units, 11717 tests, 7 units nonzero, 9 failures, all on the known list for 44179c40: ChatbotDataSpeed S_207_9, CopyValues S_343_3 and S_343_4, ExampleTest, ItemTableFitScript widths, Read395Pin S_395_1 (data-marketing, daily-ceo), and the flaky AstraReplayCommand S_31_3. MarketingSummaryPerf S_395_1/S_395_3 show in the numbered list only as skipped/risky (MySQL-only), the same alone. tests/Feature/MetaAds in the suite: OK (391 tests, 2011 assertions). No new failures.

## Story changes
None. 431-5: the day count is shown on every sync run, including runs with their own dates ("5 days: …"); their range itself is unchanged (431-6).

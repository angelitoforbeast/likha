# 430 — result

Branch `fix/430-meta-request-cuts` from 25180970. No setting, no migration, no schedule change.

## Changes
A. Hourly run never on top of a sync
- `app/Services/MetaAds/Sync.php:161-174` — new `Sync::hourlyBlocked()`: reuses `syncNowBlocked()` (the Sync now rule from spec 374), so "running" is the existing `ads_manager_api` upload_logs row (queued/processing, unfinished, younger than `OVERLAP_MINUTES` via `running()`), and "just finished" is the newest `finished_at` under `COOLDOWN_MINUTES` (15). Returns `sync running`, `sync just finished` or null. UploadLog is company-scoped (`BelongsToCompany`), so only the current company's sync counts.
- `app/Services/MetaAds/HourlySpend.php:45,48,59-65` — `run()` takes `bool $scheduled = false`; when scheduled and blocked, the run's upload_logs row becomes `skipped` with `Meta sync: sync running, run skipped` (or `sync just finished`), a `Log::info('MetaAds hourly: run skipped', ['reason' => …])` line, and no Meta call. The command already prints `Meta hourly #id …: skipped` and the message.
- `app/Console/Commands/MetaAdsHourly.php:53-54` — passes `--scheduled` through. A run by hand (`--date`, `--from/--to`) is not held.

D. Nightly page-name check asks Meta only for a never-checked page ID
- `app/Services/Chatbot/FacebookName.php:33-35,40-54` — new `nightly($page, $skip, $since)`: calls `lookup()` with a flag set for the call only (a separate path, so `lookup()`'s signature and its override in FacebookNameTest S-208.7 stay as they are).
- `app/Services/Chatbot/FacebookName.php:118-120` — in the Meta step: with the flag on and `facebook.name_checked` already holding the current page ID (any source, unknown too), no Meta Ads connection is asked; the existing `unknown` stamp below runs, so the check is dated today as before. Gateway probes, the same-run and duplicate-row shortcuts, and the changed-ID cleanup are unchanged. `overview()` unchanged.
- `app/Console/Commands/ChatbotConnectionsCheck.php:99-100` — the nightly run calls `nightly()`. Save/Test (`ChatbotController.php:1188`) still calls `lookup()`.

## Tests
New, fail on 25180970 (app files of the base checked out over the branch) where behaviour changes, pass after:

| Test | 25180970 | after |
|---|---|---|
| MetaAdsHourlyNearSyncTest `test_430_A1_a_sync_running_skips_the_hourly_with_a_log_row_and_no_meta_call` | fail | pass |
| `test_430_A1_a_queued_sync_counts_as_running` | fail | pass |
| `test_430_A2_a_sync_that_ended_less_than_15_minutes_ago_skips_the_hourly` | fail | pass |
| `test_430_A3_no_sync_running_and_none_in_the_last_15_minutes_runs_as_today` | pass (unchanged behaviour) | pass |
| `test_430_A3_no_sync_at_all_runs_and_a_backfill_by_hand_is_not_held` | pass (unchanged) | pass |
| `test_430_A4_a_sync_of_the_other_company_does_not_hold_this_companys_hourly` | pass (unchanged) | pass |
| `test_430_A5_a_crashed_sync_older_than_the_overlap_window_does_not_block` | pass (unchanged) | pass |
| FacebookNameNightlyTest `test_430_D1_a_page_id_already_checked_gets_no_meta_call_and_is_stamped_as_today` | fail | pass |
| `test_430_D2_a_page_id_never_checked_or_changed_gets_one_meta_try_through_every_connection` (second night: 12 calls before, 6 after) | fail | pass |
| `test_430_D3_save_and_test_still_try_meta_for_an_id_already_checked` | pass (unchanged) | pass |
| `test_430_D4_a_saved_name_with_a_gateway_that_reads_it_keeps_refreshing_from_the_gateway` | pass (unchanged) | pass |

Existing tests: tests/Feature/MetaAds OK (379), FacebookNameTest OK (12, S-208.1/.2/.7 unchanged), ChatbotConnectionsTest OK (29), tests/Feature/Company/368b OK after the one update below.

Updated test: `tests/Feature/Company/368b/A/ChatbotConnectionsCheckCompanyTest.php:41-42` mocked `FacebookName::lookup`; the nightly command now calls `nightly()`, so the mock is on `nightly`. Same assertions (each page looked up as its own company). No test asserted the old nightly Meta call for an already-checked ID.

## Full suite
`C:\tools\likha-prun.sh`, 12 jobs: 446 units, 11,705 tests, 9 units non-zero. No new failure.
- Known base failures: ChatbotDataSpeed S_207_9, CopyValues S_343_3 / S_343_4, ExampleTest, ItemTableFitScript widths, Read395Pin S_395_1 (data-marketing, daily-ceo), AstraReplayCommand S_31_3 (flaky under load).
- Other failures, all timing limits, each failing alone on 25180970 as well (the five app files of the base checked out over the branch):
  BigBroadcast S_167_1 (4,289 of 5,000 on base, 4,234 on branch), SequencePoolThroughput BP_2_H (7.86 vs 8.0 on base, 7.74 on branch), AstraAddressRules S_26_18 (26.2 s vs 25 s on base, 28.2 s on branch). None touches the changed code.
- MarketingSummaryPerf S_395_1 / S_395_3 are listed in the run's numbered output but are skipped (MySQL only), not failures.

## Story changes
None. Note for A: the skip applies to the scheduled run only; a backfill by hand still runs during a sync.

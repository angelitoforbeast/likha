# 432 result — The Meta API sync saves Meta's numbers even when they go down

Branch `fix/432-api-sync-lower-values` from 78ee320b.

## The guard
`app/Jobs/ProcessAdsManagerReportsUpload.php`, `upsertChunk()` (PROTECTION block): when a stored (day, ad_id) row exists
and any of `MONOTONIC_FIELDS` (amount_spent_php, impressions, reach, messaging_conversations_started, purchases,
link_clicks, results) comes in lower, the whole row is skipped, counted in `protectedByField` and listed in `refused`;
the caller then writes one `upload_logs` row of type `ads_manager_refused` (`DataHealth::recordRefusals`).

The same importer serves both writers. The class already had an explicit source flag, `$fromSync`, set only by
`importRows()` (the Meta sync's entry). The fix reads that flag; the writer is not duplicated.

## Changes (file:line)
- `app/Jobs/ProcessAdsManagerReportsUpload.php:283-285`: importRows docblock says lower numbers are not refused there (Meta is the source), so `protected` and `refused` are always empty.
- `app/Jobs/ProcessAdsManagerReportsUpload.php:674-675`: MONOTONIC_FIELDS docblock says the refusal is for the upload only.
- `app/Jobs/ProcessAdsManagerReportsUpload.php:689-697`: new `refusesLowerValues()` = `!$this->fromSync`, with the reason.
- `app/Jobs/ProcessAdsManagerReportsUpload.php:855-856`: the refusal now runs only `if ($lower && $this->refusesLowerValues())`. On the sync the row continues to the normal write: all columns get Meta's values (including a lower number, a 0 against a stored number, and the late results / purchases / messaging), counted as `updated` (or unchanged-but-counted per spec 280).
- `tests/Feature/MetaAds/AdsDataRefusalTest.php`: tests below; class docblock updated.

## Writers of the guarded path (story 432-4)
| Writer | Entry | Side | Behaviour after 432 |
|---|---|---|---|
| Ads report file upload (xlsx/csv), `app/Http/Controllers/AdsManagerReportController.php:141` dispatches `ProcessAdsManagerReportsUpload` → `handle()` → `upsertChunk` | `fromSync = false` | Upload | Refused as before |
| Meta API sync, `Sync::runAccounts` (`app/Services/MetaAds/Sync.php:345,391`) → `importRows()` → `upsertChunk` | `fromSync = true` | API | Saved, never refused |

The Meta sync covers every way it starts: `meta-ads:sync` (manual `--from/--to`), `meta-ads:sync --scheduled`
(routes/console.php:365 and :494), and Sync now (`POST /ads_manager/meta/sync`); all call `Sync::run` → `runAccounts`.
No other code in `app/` constructs or dispatches the importer or calls `importRows` (asserted by test 432-4).

## Hourly job (story 432-3)
`App\Services\MetaAds\HourlySpend` (upload_logs type `meta_ads_hourly`) does **not** use the guarded path: it only
reads `ads_manager_reports` (`HourlySpend.php:187`) and writes `cpp_snapshots` (`:165`, `:171-172`). Its behaviour is
unchanged; nothing to change there.

## Log counts (story 432-5)
The sync's `upload_logs` row: a row that used to be refused (counted in neither inserted nor updated) is now counted in
`updated`; `protected_details` is null; no `ads_manager_refused` row is written for it, so the report page shows no
"rows refused (lower values)" line for the sync. `processed_rows` was already counting it.

## Tests
`tests/Feature/MetaAds/AdsDataRefusalTest.php`
- `test_S_432_1_a_sync_now_row_with_lower_impressions_is_saved_and_nothing_is_refused`. This replaces the old
  `test_S_178_3_a_sync_row_with_lower_impressions_keeps_the_whole_row_and_the_run_shows_one_row_refused`, which asserted
  refusal on an API write. That is the behaviour this spec changes, so the test now asserts the opposite: row saved with
  Meta's spend, impressions and campaign name; log updated = 1; no refusal rows; no refused line on the report page.
- `test_S_432_1_the_command_saves_lower_reach_and_spend_with_the_late_results_and_the_log_counts_it_updated`
  (432-1 + 432-5): `meta-ads:sync --from --to` with Meta's spend 100 → 90 and reach 900 → 700, messaging 10 → 15,
  purchases 1 → 3, results 12 → 15: every column saved; log `done`, processed 1, inserted 0, updated 1, skipped 0,
  protected_details null; no refusals.
- `test_S_432_2_an_upload_with_a_lower_reach_is_refused_as_before`: upload with reach 950 → 900: row kept, log
  protected `{reach: 1}`, refusal row source `upload`, page shows "1 row refused (lower values)" and "reach 950 → 900".
- `test_S_432_3_the_hourly_job_does_not_write_through_the_guarded_path`: HourlySpend source has no importer, no
  importRows, no insert/update on ads_manager_reports; it writes cpp_snapshots.
- `test_S_432_4_the_guarded_writer_has_only_the_upload_and_the_meta_sync_as_callers`: scans `app/` for callers.
- The existing upload refusal tests (S_178_3 upload ×4, AdsUpdatedOnlyOnChangeTest spec280_S4, characterization) are unchanged and pass.

### Fail before / pass after
With the base `ProcessAdsManagerReportsUpload.php` (78ee320b) and the new tests: `Tests: 10, Assertions: 34, Failures: 2`.
The two 432-1 tests fail ("Failed asserting that two arrays are identical": the row kept the old values). 432-2/3/4
pass before and after, because that behaviour is meant to stay the same.
After: `OK (10 tests, 41 assertions)`.

Related folders after the change: tests/Feature/MetaAds `OK (395 tests, 2028 assertions)`, tests/Feature/CPP
`OK (146 tests, 1372 assertions)`, Company/368c/S4 `OK (27 tests, 782 assertions)`, Company/368b/C `OK (23 tests, 880 assertions)`.

## Full suite
`C:\tools\likha-prun.sh`, 6 jobs (another suite was running beside it): units 446, nonzero 9, tests total 11,721.
Listed entries, all known on 78ee320b or not failures:
- Known failures: ChatbotDataSpeed S_207_9, CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ExampleTest,
  ItemTableFitScript (widths), Read395Pin S_395_1 (data-marketing, daily-ceo).
- Known flaky/timing: BigBroadcast S_167_1, SequencePoolThroughput BP_2_H, AstraReplayCommand S_31_3.
- MarketingSummaryPerf S_395_1 / S_395_3: skipped + risky (MySQL-only perf, 0 assertions), not failures. The same
  "Skipped: 2, Risky: 2" result alone on the branch and alone with the base importer.

No new failures vs 78ee320b.

## Story changes
- 432-3 answered: the hourly job is not on the guarded path (it writes cpp_snapshots only), so it keeps its behaviour.
- The old API-refusal test S_178_3 (sync) was turned into 432-1 (see above). No other story changed.

## For the one-time re-read (out of scope, facts only)
- `meta-ads:sync --from=YYYY-MM-DD --to=YYYY-MM-DD` exists (`app/Console/Commands/MetaAdsSync.php:21`, with `--company`
  from RunsForCompany). It needs write mode on and accounts set; it writes through the same path, so after this change
  it re-saves Meta's current numbers for those days.
- Max range: `Sync::range()` (`Sync.php:262-271`) moves `from` to `to − 30 days` when the gap is over 30, so one run reads
  at most 31 days (both ends counted). A from-date after `to` becomes `to`.
- No pause option: the command and Sync have no sleep/pause between requests. The only waits are inside `Graph`: the
  retries on a rate limit, and the app-wide pause when Meta's usage reaches `PAUSE_AT` % or error 4 (calls then fail with
  "calls paused until …" and the rest of that account's days are skipped and listed as without data). A long re-read is
  best run as several runs of a few days each.

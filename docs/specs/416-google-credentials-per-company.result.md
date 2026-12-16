# 416 Google Sheets credentials per company: result

Branch `feat/416-google-credentials-per-company`, base `5d4ff033`. Commits: spec `ac347249`, tests `52fd305a`, code `307c920f`, this result (head).
No migration. Nothing pushed, deployed or merged.

## The resolver

`App\Support\GoogleSheetsAuth` (app/Support/GoogleSheetsAuth.php) is the only place that knows where the credential is.

- `configure(Google\Client $client, ?string $company = null)`: sets the credential on the client and returns it.
- `source(?string $company = null)`: `['company', 'source', 'path']`, the first one found:
  1. the company's own file `storage/app/google/credentials-<company>.json` (source `company file`);
  2. the server's `storage/app/credentials.json` (source `server default`, what every company used before).
  "Connect Google" (the later spec) goes in as step 0 here; no call site changes.
- The company: the one named by the caller, else `Company::current()`, which is a queued job's dispatching company (payload `company`), a command's `--company`, or the signed-in user's company on a screen. Under a known company it never falls back to the server's default company; only the *file* falls back to the server's file.
- `companyFile()` only accepts a slug (`[a-z0-9_-]+`); anything else gets the server file, never a path outside the folder.
- `clientEmailOf()` / `clientEmail()` read only `client_email` out of the file; `domain()` gives the part after `@`.
- `logIfDenied($e, $settingId, $kind, ?$company)`: on a 403 only, writes one warning line `GOOGLE_SHEET_DENIED` with
  `company`, `setting_id`, `kind`, `source`, `account` (the client_email domain only) and `hint` = "share the sheet with this company's Google account or connect Google". No key, no full email, no file content.

## Call sites changed (every `setAuthConfig(storage_path('app/credentials.json'))` is now `GoogleSheetsAuth::configure($client)`)

| File | Where | Company used |
|---|---|---|
| app/Jobs/ImportMacroFromGoogleSheet.php | `sheets()`; 403 log in the per-setting catch (kind `macro`) | the job's (night import `--company`, button user, n8n = server's) |
| app/Jobs/ImportLikhaFromGoogleSheet.php | `handle()`; 403 log in the per-sheet catch (kind `likha_order`) | the job's |
| app/Jobs/ImportCancelDetectorFromGoogleSheet.php | `sheets()` | the job's |
| app/Jobs/ImportConversationTrackerFromGoogleSheet.php | `sheets()` | the job's |
| app/Jobs/DeleteGsheetRowsJob.php | `service()` | the job's |
| app/Jobs/ExportJntStatusToGsheet.php | `handle()` | the job's |
| app/Services/BotcakePsidSheet.php | `service()` | current |
| app/Services/Chatbot/ChatbotSheet.php | `service()`, `limitedService()` (and the class comment) | current |
| app/Services/Chatbot/TestOutbox.php | `serviceAccount()`: the client_email now comes from `GoogleSheetsAuth::clientEmail()` | current |
| app/Http/Controllers/BotcakePsidGsheetController.php | `storeSetting`, `update` | signed-in user's |
| app/Http/Controllers/CancelDetectorSettingController.php | `fetchSheetTabs`, `extractAndFetchTitle` | signed-in user's |
| app/Http/Controllers/Checker2GsheetController.php | `getGsheetName` | signed-in user's |
| app/Http/Controllers/ConversationTrackerSettingController.php | `fetchSheetTabs`, `extractAndFetchTitle` | signed-in user's |
| app/Http/Controllers/GsheetGroupController.php | `makeSheetsService` | signed-in user's |
| app/Http/Controllers/JntChatblastGsheetController.php | `store` | signed-in user's |
| app/Http/Controllers/LikhaOrderSettingController.php | `extractAndFetchTitle` | signed-in user's |
| app/Http/Controllers/MacroGsheetController.php | `update`, `storeSetting` | signed-in user's |

`git grep -n "credentials.json" -- app` now lists only app/Support/GoogleSheetsAuth.php (a test asserts this).

`.gitignore`: `/storage/app/google/` added beside `/storage/app/credentials.json` (storage/app/.gitignore already ignored everything but `public/` and `private/`).

## `php artisan google:credentials` (read-only)

app/Console/Commands/GoogleCredentials.php. One row per active company (`Company::active()`):

```
+-----------+----------------+------------------------------------+
| Company   | Source         | Account domain                     |
+-----------+----------------+------------------------------------+
| incepxion | server default | <project>.iam.gserviceaccount.com  |
| likha     | company file   | <project>.iam.gserviceaccount.com  |
+-----------+----------------+------------------------------------+
```

- Source is `company file` or `server default`. If the file has no readable client_email, ` (cannot be parsed)` is added; if the server file is missing, ` (missing)`. In both cases the domain is `-`.
- Exit 1, with a line `<company>: storage/app/google/credentials-<company>.json cannot be parsed`, when a company's own file exists but isn't JSON or has no valid client_email. Otherwise exit 0; a missing server file is shown but doesn't fail the command (the spec only asks for the parse failure).
- It never prints the key, the full email or any other field.

## Tests

New: tests/Feature/Company/416/GoogleCredentialsTest.php (7 tests). The server is incepxion's with likha active, as on production. Fake credential files sit in a temp storage folder. Nothing calls Google: the "which file was picked" checks use a missing or non-JSON file, which the client rejects before any request.

| Done-when item | Test |
|---|---|
| Likha uses its file when it exists; Incepxion and a company without a file use the server file | `a_company_file_is_used_when_present_else_the_server_file` |
| A Likha sheet setting uses the Likha file, an Incepxion one the server file (real `ImportMacroFromGoogleSheet::handle`) | `a_likha_sheet_setting_uses_the_likha_file_and_incepxion_the_server_file` |
| `night:import macro 1 --company=likha` builds its client with the Likha file (real database queue + `queue:work`, company carried in the payload); the server's own run uses the server file | `the_night_import_with_company_likha_builds_its_client_with_the_likha_file` |
| Screens use the signed-in company (GET cancel-detector fetch-sheets as a Likha user and as an Incepxion user) | `screens_use_the_signed_in_users_company` |
| 403 log line: company, setting id, hint, no secrets | `a_403_on_a_sheet_read_logs_company_setting_and_hint_without_secrets` |
| `google:credentials` prints sources and domains only; fails on an unparseable company file | `google_credentials_prints_sources_and_domains_only` |
| No call site reads credentials.json | `no_call_site_reads_the_credentials_file_but_the_resolver` |

Red check: with the call sites put back to 5d4ff033 (resolver and command kept), 5 of the 7 fail. At head, 7/7 pass.

### Full suite, base vs head (`likha-prun.sh … 12`)

Base ran in a clean checkout of 5d4ff033 and head in this worktree, same machine, one after the other.

| | Base 5d4ff033 | Head |
|---|---|---|
| Units | 420 | 421 (+ Company/416) |
| Tests | 11178 | 11185 (+7) |
| Units exiting non-zero | 6 | 5 |
| ExampleTest | fail | fail (known) |
| ItemTableFitScriptTest | fail | fail (known) |
| AstraReplayCommandTest S_31_3 | fail | fail (known) |
| MarketingSummaryPerfTest S_395_1 / S_395_3 | fail | fail (known) |
| Read395PinTest (data-marketing, daily-ceo) | fail | fail (known) |
| SequencePoolThroughputTest BP_2_H | fail | pass (known, timing) |
| BigBroadcastTest S_167_1 | fail | pass (timing under parallel load) |
| AstraAddressRulesTest S_26_18 | fail | pass (timing under parallel load) |
| MetaAdsAdLinkTest S1 | pass | fail in the parallel run; rerun alone: 24/24 OK at head and at base (load flake) |
| Company/416 GoogleCredentialsTest | (none) | 7/7 pass |

No new failures. The Company scan tests (company literals, site checks, read scan) pass at head.

`npm run build`: passes.

## What the server needs (not done; deploy is a separate go)

Likha's data runs on the Incepxion server (APP_COMPANY=incepxion, likha active), whose app is at `/var/www/incepxion.pro` according to deploy/supervisor/incepxion-queue-jnt.conf. Check that path on the server before copying.

1. Put Likha's service-account JSON (the account Likha's 27 sheets are shared with) at
   `/var/www/incepxion.pro/storage/app/google/credentials-likha.json`.
2. Owner and permissions: same owner as the existing `storage/app/credentials.json` (the workers and the scheduler run as `www-data` per the supervisor files), so `www-data:www-data`; directory `storage/app/google` mode `0750`, file mode `0640`. Never world-readable. Check the existing file with `stat -c '%U:%G %a' storage/app/credentials.json` and match it if it differs.
3. After the release: `php artisan google:credentials` should show `likha | company file | <Likha's project domain>` and `incepxion | server default | …`, exit 0.
4. Restart the queue workers after the push as usual, so the `orders` worker loads the new code. No config cache change and no migration.
5. Then rerun or wait for `night:import macro 1 --company=likha`. A remaining 403 now logs `GOOGLE_SHEET_DENIED` with the setting id.

## Decisions / notes

- `ChatbotSheet::SHARE_EMAIL` is still a hard-coded service-account address. Its only use is the "share this sheet with …" error text in ChatbotSheetController, ChatbotTableStepsController and TableSheet. With Likha on its own account that text is wrong for Likha. Left alone (no extras); `TestOutbox::serviceAccount()` already gives the company's own address when `services.chatbot.sheet_account` is empty.
- The 403 log is wired in the two nightly imports (macro, Likha order). The other imports (cancel detector, conversation tracker) catch errors per run, not per setting, so they have no setting id to log. Left unchanged.

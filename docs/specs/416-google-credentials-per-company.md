# 416 Google Sheets credentials per company

Base: `5d4ff033` (live). Work branch: `feat/416-google-credentials-per-company`.
Save this text as `docs/specs/416-google-credentials-per-company.md` in your first commit; fill `docs/specs/416-google-credentials-per-company.result.md` at the end.

## Why

Every Google Sheets feature reads one file per server, `storage_path('app/credentials.json')` (17 files under `app/`: the macro import job `ImportMacroFromGoogleSheet`, cancel detector, conversation tracker, Checker 2, J&T export, Botcake PSID sheets, gsheet groups, Likha order settings, delete rows job, and others; find them all with `git grep -n "credentials.json" -- app`). Since Likha's data moved onto this server, the nightly `night:import macro 1|2 --company=likha` runs fail with Google 403 "The caller does not have permission" for all 27 of Likha's active sheets (done every night until 2026-12-14, failed every run since 2026-12-15): Likha's sheets are shared with Likha's own Google service account, and this server only has Incepxion's.

## Decisions already made (do not reopen)

| Decision | Why |
|---|---|
| Each company uses its own Google credential for its sheets. Order: the company's own file `storage/app/google/credentials-<company key>.json` if present, else the server's `storage/app/credentials.json` (today's behaviour). | Owner, 2026-12-17: fix Likha now with its own Google account; every setting is per company. |
| The company is the one that owns the row or job being processed (the sheet setting's company, the `--company` of the command, the signed-in user's company for screens). Never the server default when the company is known. | Same. |
| A later spec adds "Connect Google" (a company signs in with its Gmail on the Integrations page) as the first choice before the file. Build the resolver so that source can be added in one place. | Owner, same day. |

## What to build

1. One resolver (e.g. `App\Support\GoogleSheetsAuth::configure(Google_Client $client, ?string $company)` or a `GoogleSheetsClient::for($company)` factory) and use it at every call site; no call site reads `credentials.json` directly afterwards.
2. `php artisan google:credentials` (read-only): per active company, which source it uses (company file / server default) and the service account's `client_email` domain part only (never the key or the full file). Exit non-zero if a company file exists but cannot be parsed.
3. A clear log line when a sheet read fails with 403: company, setting id, and the hint "share the sheet with this company's Google account or connect Google" (no secrets).
4. `storage/app/google/` is git-ignored like `storage/app/credentials.json`.

## Constraints

- Site repo only. No behaviour change for Incepxion or any company without its own file.
- Never print, log or commit a key; tests use fake credential files in a temp dir.
- No migrations needed; if you think one is, stop and report.
- Commit messages: conventional style, no attribution lines, no personal names; the spec number is allowed. Never bare `git stash`. Never open `.env`.
- Risk tier: medium (secrets handling, nightly imports).

## Done when

1. Tests: a Likha sheet setting uses the Likha file when it exists; Incepxion uses the server file; a company without a file uses the server file; the night import with `--company=likha` builds its client with the Likha file; screens use the signed-in company; `google:credentials` prints sources and domains only.
2. `git grep -n "credentials.json" -- app` shows only the resolver.
3. The full suite adds no new failures against 5d4ff033 (runner `bash C:/tools/likha-prun.sh <worktree> <outdir> 12`; known failures: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest, MarketingSummaryPerfTest S_395_1/S_395_3, Read395PinTest, OwnerPrivate, timing tests under parallel load). `npm run build` passes.

## Budget

Small to medium job. Two attempts per failing step, then stop and report.

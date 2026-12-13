# 374: Meta app limit (record, back off, Sync now guard) and the Ads report CSV upload

Base: `aa30903f` (live). Branch: `fix/374-meta-limit-csv`.

## Why

Seen on production (read only):

- Incepxion got `Graph error 4: Application request limit reached` at 13:34. Code 4 is Meta's app-wide limit over a
  rolling hour.
- The same day "Sync now" was pressed five times. One Meta sync runs about 11 minutes and makes many Graph calls.
- `Graph::send` answers code 4 by trying again up to 3 more times (waits 2, 8, 32 s), which keeps the app at the limit.
- `app/Services/MetaAds/Graph.php` logs nothing: no Graph error code and none of Meta's usage headers
  (`x-app-usage`, `x-business-use-case-usage`, `x-ad-account-usage`). Afterwards nobody can say how often or why the
  limit was reached.
- The Ads report CSV upload is broken: on 2026-11-20 `ProcessAdsManagerReportsUpload` failed twice with
  `Call to undefined method OpenSpout\Reader\CSV\Reader::setFieldDelimiter()`. The installed OpenSpout (v4, see
  `composer.lock`) takes CSV settings through an `Options` object.

## Items

1. **Meta usage and errors are recorded.**
   - `Graph` reads the three usage headers on every answer and keeps, per header and per minute, the highest
     percentage seen. Kept in the cache, not in the database.
   - Each Graph error writes one short log line: code, subcode, the endpoint path (no query string, no token) and the
     connection id when known. A token or an appsecret_proof is never logged.
   - The Ad Accounts page (`/ads_manager/meta/ad-accounts`) shows one short English line near the "Last read from
     Meta failed" box: the latest usage percentage, and the last Graph error code with its time.
2. **Back off instead of asking again.**
   - App-level limit errors (4, 17, 32, 613) are not tried again inside `Graph::send`: they are thrown at once, so the
     caller's own handling (retire the token, keep the last good numbers) takes over.
   - When `x-app-usage` reports 90% or more, `Graph` refuses new calls of that app for about 5 minutes (a short cache
     flag). A refused call throws the same exception class and code as a rate limit, so every caller handles it the
     same way.
   - Transient errors (1, 2, 5xx, no answer) keep their retries as today.
3. **"Sync now" guard.**
   - While a Meta API sync runs (an `upload_logs` row of type `ads_manager_api` with status `processing`), or for 15
     minutes after one ended, the "Sync now" button is disabled, with a short English reason and the time it can run
     again next to it.
   - The `POST /ads_manager/meta/sync` endpoint refuses in the same way, since a disabled button can be bypassed.
   - Scheduled syncs ignore the 15-minute rule. They do skip while a sync is running (the interval path already does;
     the schedule-times path gets the same check if it lacks it).
4. **Ads report CSV upload works again.**
   - The CSV reader is built with the OpenSpout v4 `Options` object.
   - Every other call of the old OpenSpout API in the app is fixed the same way.
   - A test uploads a small CSV through the job.
5. **Two 373b review follow-ups in `app/Services/MetaAds/AdPages.php`.**
   - (a) When every token of a batch is already retired, the failed ads take `lastError['code']`, which may belong to
     another, later error. `deadTokens` keeps the code that retired each token, and the ads take the code of the
     batch's last skipped token.
   - (b) A null sub-response (Meta's answer for a sub-request that timed out) is counted as code 0, class "other". It
     becomes transient, class "no answer".

## Constraints

- No other change on any screen or in any SQL.
- The one-company behaviour of the company code is untouched.
- Page text in English.
- Every new test fails on `aa30903f` and passes after the fix.

## Tests

Fake Graph HTTP only, as `tests/Feature/MetaAds` does. Run `tests/Feature/MetaAds`, then the full suite with Herd PHP.
Three failures are known on the base (ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest /owner/private);
none is added.

## Rules

- No production access: no SSH, push, merge or deploy.
- Commit messages without attribution lines or person names.
- `.env` and secrets files are not opened.

# 373b: Meta page lookup without the `ids` parameter

Base: `28bd0465` (live). Branch: `fix/373b-meta-ids`.

## Why

`AdPages::lookUp` (app/Services/MetaAds/AdPages.php, about line 468) asks Meta for the page of up to 50 ads at a time
with `GET /?ids=<a,b,c>&fields=creative{...}`. Meta Graph v26.0 and later refuse that request for every token:
`Graph error 100: The ids query parameter is deprecated in v26.0+.` The `catch (Throwable)` only logs it and tries
the next connection, so every ad of the run lands in `$failed`.

Seen on production (read only):

- Incepxion, `ads:fill-page-ids` dry run: 1 of 58 rows filled; the other 15 ads reported as "Meta lookup failed or
  not asked".
- Likha: 21 of 1,004 rows filled; 192 ads not asked.

Connections, ad accounts and tokens are fine. A single-ad `GET /{ad_id}?fields=creative{object_story_spec,actor_id,effective_object_story_id}`
still works, and `Insights::pageId` reads the page id from its answer.

`lookUp` serves three callers, all broken the same way: the Meta ads sync (`Sync`), file uploads (`AdPages::resolve`)
and `ads:fill-page-ids`.

## Fix

1. **No more `ids`.** Ask through the Graph batch endpoint: one POST to the Graph root with
   `batch=[{"method":"GET","relative_url":"<ad id>?fields=<API_FIELDS>"}, ...]`, at most 50 sub-requests per call,
   through the same per-account / all-connections token loop as today.
   - Each sub-response is read on its own. Code 200 with a body: the body goes through `Insights::pageId`.
   - An error in one sub-response marks that ad only. `$answered`, `$known`, `$failed` and `deadTokens` keep their
     meaning. Token errors and rate limits (as `GraphException` classifies them today) retire the token for the rest
     of the run, whether the whole call or one sub-response carries them.
   - `Graph` already has `post()` (same header token, appsecret_proof, retries, timeout and `clean()` as `get()`); it
     is reused. No token is ever logged.
2. **The error is visible.**
   - `lookUp` keeps the last Graph error it saw (code and class, never the token) and the error code per failed ad.
   - A request-level error 100 (invalid parameter) means the request itself is wrong: the other connections are not
     tried for that chunk.
   - `ads:fill-page-ids` prints a line per Meta error code (`Meta error <code>: N ads, M rows`), apart from the ads
     not asked (no connection, over the per-run cap).
3. **Unchanged:** an ad that already has a page id (stored in `ad_catalog` / `ad_campaign_creatives`, or in the file)
   is never asked. The sync's run-log lines are unchanged.

## Tests (fake Graph HTTP only, as `tests/Feature/MetaAds/AdPageLookupTest.php` does)

- The fake refuses `?ids=` with error 100 (as Meta v26 does): the old code fails every ad; the new code never sends
  `ids` and fills the pages.
- A batch of 2 ads, one sub-response OK and one an error: one ad filled, one failed.
- More than 50 ads are split into batches of at most 50.
- A token error (and a rate limit) inside a sub-response retires that token as today's whole-call error does.
- The fill command prints the Meta error count.

Every new test fails on `28bd0465` and passes after the fix. Existing expectations that assumed the `ids` shape are
updated and named in the result.

## Rules

- No production access: no SSH, deploy, push or merge.
- Commit messages without attribution lines or person names.
- `.env` and secrets files are not opened.
- Run `tests/Feature/MetaAds`, then the full suite with Herd PHP. Known base failures: ExampleTest,
  ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`. No new ones.
- If the batch endpoint cannot work with this Graph wrapper, stop and report before falling back to one GET per ad.

## Report

`docs/specs/373b.result.md`: commits, files and lines changed, fail-before / pass-after table, MetaAds and full-suite
counts, open questions.

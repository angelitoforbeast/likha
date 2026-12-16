# Plan 394: signed site write gateway, Checker 1 reads and writes

Spec: docs/specs/394-write-gateway-checker1.md. Bot side: Forbeast spec 097. Risk: high (a new signed write surface).

## Threat model
Untrusted: everything in a request to /api/gateway/site/{reads,writes}/* until the signature passes, and every value in
it after (the bot relays browser input). Trusted: the signed server-to-server call itself (which site user acts), the
env key, app_settings. Risks: one company's rows on the other's screen or written by the other; a role the site menu
hides Checker 1 from reading or writing it; a write that skips the web controller's validation, logs or side effects;
replayed or duplicated writes; slow reads on macro_output.

## Tasks
1. (high, backend) Write gateway. `SiteWriteGuard` (own key: K = HMAC-SHA256("forbeast-site-write-v1",
   env FORBEAST_SITE_WRITES_KEY); signed text = v1, POST, path, timestamp, nonce, actor (site user id), Idempotency-Key,
   sha256(body)); 60 s skew; nonce once (180 s); Idempotency-Key 16-64 [A-Za-z0-9_-], per site user, 24 h in the cache
   (same key + same body = the stored answer, same key + other body = 422, still running = 409); switch app_settings
   `site_writes.enabled` = 1 (else 404 for every call, nothing read); 30 writes a minute per site user; body JSON, at most
   256 KiB. The actor must be an active person of an active company; with two or more companies, the company of the
   request host (when it is one) must be theirs. `SiteWriteController` runs the action from config/site_page_writes.php
   (`PageWrite`) as that user (Auth user + Company::runAs), after NavAccess::allows(role, navPath()) and the action's
   rules(); refusals are fixed codes. Nothing of the body is logged.
2. (high, backend) Generic page read, only as far as the Checker 1 keys need: GET /api/gateway/site/reads/page/{key}
   behind SiteReadGuard (its signing; the path carries the key), `site_user` required, config/site_page_reads.php,
   `PageRead`, envelope {key, built_at, data, meta{rows, capped}}, NavAccess + team scope before read(), 4 s limit.
3. (medium, backend) Checker 1 services moved out of MacroOutputController, the web controller calling them unchanged in
   behaviour (pin tests first): `Checker1Grid` (the index query, filters, counts, page list), `Checker1Edits`
   (updateField, bulkUpdate, validate, ordersChanged).
4. (high, backend) Read keys `checker1` (grid: date, PAGE, checker, status_filter, page; 50 rows a page, long texts cut
   at 4,000 characters, counts and pages as the site page), `checker1-idle-summary` (start/end, at most 31 days, orders
   bounded by ts_date from 31 days before start, by the ts_date index), `checker1-ai-logs` (batches and per-row fixes;
   no prune from a read; AiCheckerAccess as the page).
5. (high, backend) Write actions `checker1-update-field`, `checker1-bulk-update`, `checker1-validate`: the web
   controller's validation plus a field allow list (the grid's columns; ITEM_NAME and COD only for the roles the page
   shows them to; STATUS one of the page's choices), the row (or every row of a bulk) in the user's company and team,
   per-row updated_at checked under a per-row lock and refused with "This row was changed by someone else — reload."
   Bulk: nothing written when any row moved; the gateway bulk also stamps updated_at so the next check sees it.
6. (low) Result, qa slice, screenshots.

## Decisions
- Write key from env (spec), not the gateway's site secret: one value per server, the bot's FORBEAST_SITE_WRITES_KEY.
- The idempotency store is the cache (no new table), as the nonces.
- Bulk update and validate refuse the whole call when any id is not the user's company's or team's row (the web page
  leaves other companies' ids out silently).
- The web controller keeps its own (looser) rules; the gateway only adds checks.

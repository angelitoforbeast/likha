# 394 result: the signed site write gateway, and Checker 1 for the bot

Branch `feat/394-s2-write-gateway-checker1`, base `aad91c4c`. Bot side: Forbeast spec 097, branch `feat/097-s2-site-writes-checker1`.
Nothing pushed, merged or deployed.

## Commits

| Commit | What |
|--------|------|
| `161d54b2` | The spec, verbatim. |
| `394194c5` | The plan (threat model, tasks, decisions). |
| `d1286fea` | Pin tests of the web Checker 1 page, field edit, bulk save and Validate, written and green before any move. |
| `ccd62bf3` | The Checker 1 query, field edit, bulk save and Validate moved from `MacroOutputController` into `Checker1Grid` and `Checker1Edits`; the web page calls them (pins unchanged and green). |
| `9571ae85` | The Idle Summary data and the AI Checker Logs queries moved into `Checker1IdleSummary` and `AiCheckerLogs`; the web pages call them. |
| `612d9259` | The write gateway, the page read endpoint (the shared contract's minimal read side) and the Checker 1 reads and writes, with tests. |
| `4e3f782e` | `FORBEAST_SITE_WRITES_KEY` in `.env.example`. |
| `f9dddb29` | Review fixes, plus the source-pin and scan lists that follow the move. |
| (this commit) | Result, qa slice, screenshots. |

## What was built

**Write gateway.** `POST /api/gateway/site/writes/{action}`, behind `SiteWriteGuard`. The checks run in this order:
1. The switch must be on (app_settings `site_writes.enabled` = `1`, default off) and the key must be set (env `FORBEAST_SITE_WRITES_KEY`, at least 32 characters). Otherwise the answer is 404 `not_enabled`.
2. Refused calls are limited per address. Anything but POST gets 405.
3. Size and header checks, and the content type must be JSON.
4. The signature: HMAC-SHA256 over `v1\nPOST\npath\ntimestamp\nnonce\nactor\nidempotency key\nsha256(body)`, using a key derived from the write key. The clock window is 60 s and a nonce is kept 180 s.
5. The actor must be an active site user of an active company, and on a shared host the host's company must be theirs.
6. A per-user limit of 60 a minute.
7. The body must be a JSON object.

**Idempotency** (`SiteWriteController`):
- The key is scoped per company and per person, and the answer is kept 24 h in the cache. No table was added.
- The same key with the same action and body replays the stored answer with `Idempotent-Replayed: true`. With another body the answer is 422 `idempotency_mismatch`. While the first call is still running it is 409 `in_progress`.
- 5xx answers and busy-row refusals are not kept, so the same change can be sent again.

**Running an action.** Before the action:
- `NavAccess` must allow the action's page for the person's role, and the person's team (spec 389) must not be empty.
- Then the action's rules run.

The action itself runs with the person signed in to the auth guard and in their company. The guard is restored afterwards.

**Page reads (minimal shared-contract read side).** `GET /api/gateway/site/reads/page/{key}`, behind the existing `SiteReadGuard`:
- Answers `{key, built_at, data, meta{rows, capped}}`. An unknown key gets 404 `not_found`.
- `site_user` is required and must be allowed the page by `NavAccess`. Its team must not be empty.
- Unknown parameters get 422 `filters`. Queries have a 4 s limit (`too_slow`), and answers over 1 MiB get `too_large`.
- `config/site_page_reads.php` holds the keys `checker1`, `checker1-idle-summary` and `checker1-ai-logs`.

**Checker 1 writes** (`config/site_page_writes.php`):
- `checker1-update-field`: `{id, field, value, updated_at}`.
- `checker1-bulk-update`: `{records: [{id, updated_at, fields}]}`, at most 100 rows.
- `checker1-validate`: `{ids}`, at most 500. It answers the web Validate's own results plus the rows' new `updated_at`, because Validate's write moves them.

How the writes run:
- They call the same `Checker1Edits` code the web page calls, so the row changes, log lines, flags, staff events and recount are the web page's.
- Each row must belong to the person's company (`OrderPages::scope`) and team, else the whole call is 404 `not_found`.
- Each row write carries the `updated_at` the screen read. If it moved, nothing is written and the answer is 409 `conflict` with the message "This row was changed by someone else — reload." and the ids.
- The check and the write run under one cache lock per row, taken in id order, with one 4 s wait for all of them. A row still locked after that gets 409 `in_progress`, which is not kept for the key.
- The gateway's bulk save runs in one transaction.

## Switches and the way back

- Site: app_settings `site_writes.enabled` (default off: every write is 404) and env `FORBEAST_SITE_WRITES_KEY` (empty or shorter than 32 characters: off). The bot needs the same key value.
- Page reads use the existing read switch (`site_read.actors`) and the existing read secret.
- Way back:
  - Turn `site_writes.enabled` off (writes stop at once).
  - Or revert `f9dddb29` through `612d9259` to remove the gateway.
  - The two refactor commits are behaviour-neutral (pinned) and can stay or be reverted with them.
  - There are no migrations.

## Decisions (not in the spec)

**The gateway is stricter than the web page.** The web `updateField` and `bulkUpdate` accept any column name. The gateway accepts only:
- the grid's columns the role sees (ITEM_NAME and COD only for CEO, Owner, Marketing - OIC and Data Encoder - OIC, as the page shows them);
- STATUS only as PROCEED, CANNOT PROCEED, ODZ or blank;
- values of at most 5,000 characters, with PAGE not editable.

In bulk saves and Validate, an id of another company or team refuses the whole call, where the web page leaves it out. The web's own holes are not changed here.

**Other decisions:**
- **The idempotency store is the cache** (24 h), not a table.
- **`updated_at` has one-second precision.** Two gateway writes are serialised by the row locks. A web save and a gateway save of the same row in the same second are not detected (the web page takes no lock).
- **The grid** is always paged at 50 rows. Texts longer than 4,000 characters are cut (`cut` lists the fields). There is no night-step filter. The Page list is computed after the Page and checker filters, as on the web page.
- **Idle Summary read** is bounded: at most 31 days, 31 days of order look-back, at most 40,000 rows (else `capped`). The web page has no bound, so counts can differ on very large ranges.
- **AI Checker Logs read** never prunes, but it leaves out what the page's 90-day prune would delete. It is not narrowed by team, matching the web page. It has no night-run block (that stays on the site).
- **Menu paths.** The Idle Summary and AI Checker Logs reads check their own URLs in the menu (`NavAccess`). A role without those menu rows is refused, so a missing row fails closed. CEO and Owner always pass.
- **One read actor.** `SiteReadGuard` limits each actor to 30 calls a minute. In the bot's `site` mode every person reads through one actor, so busy screens can hit that limit (`slow_down`). This is not changed here.

## Checks

- New and pinned tests (`tests/Feature/Checker1`, 31 tests):
  - S-394.1: `WriteGuardTest`, 13.
  - S-394.2: `WriteActionsTest`, 9.
  - S-394.3: `PageReadsTest`, 5.
  - Web pins: `Checker1WebPinTest`, 4.
- Related suites green: `StaffActivity/CheckerEventsTest`, `OwnerPrivate/OrdersLiveTest`, `Company/368b/B/MacroOutputScreensTest`, `NightRun/Checker1NightFilterTest`, `Company/381/L2AiCheckerLogsCompanyTest`, `Company/368b/B/EncoderScreensTest`, `NightRun/NightRunPageTest`, `CompanyScanTest`, `SummaryDaysTest`, `tests/Feature/SiteRead` (215).
- Full suite (`likha-prun.sh`): see "Full suite" below.

### Full suite

Parallel run on `612d9259`:
- Known failures: ExampleTest, ItemTableFitScriptTest, AstraReplayCommandTest, GatewaySendStallsTest, SequencePoolThroughputTest BP_2_H, MetaAds, PageSettings/FlowNamesTest S_052_7.
- Three failures were caused by this work and are fixed in `f9dddb29`; each is green again run alone:
  - `CompanyScanTest`: the moved methods are on the allow list with their reasons, and `Checker1Rows::tokens` is now scoped.
  - `SummaryDaysTest`: it pins the file that calls `SummaryDays::ordersChanged`, which is now `Checker1Edits.php`.
  - `SiteReadSamplesTest`: a sample for the new `not_found` code.
- `Company/368f/ChatPerCompanyTest` and `Jnt/JntLabelsAheadTest` failed in that run only; both pass alone (12 and 20 tests).
- `Company/381` hit the 300 s run limit in that run; alone: OK (94 tests).

Parallel rerun on the final code (`f9dddb29` plus this commit), 10,789 tests:
- Failures, all on the known list: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest BP_2_H, Company/368c AdPagesUploadTest (S3, S4), AdsDataHealthAfterUploadTest (2), AstraReplayCommandTest S_31_3.
- Two timing tests not on the list also failed:
  - `BigBroadcastTest S_167_1` (3,398 of 5,000 handed in time).
  - `AstraAddressRulesTest S_26_18` (31 s against its 25 s budget).
  - Both also failed while the bot's full suite ran on the same machine. Both pass alone on a quiet machine, and neither touches Checker 1 code.

## Screenshots

The site pages, for the same made-up data the bot screens show (bot spec 097's result has the bot side). They were rendered by the app in a scratch test (not committed) on SQLite, then shot with headless Chrome at 1280 px.

| File | What |
|------|------|
| `docs/specs/394-site-checker1.png` | Checker 1, 2026-12-10, six made-up orders on Shop L and Shop M. Counts: TOTAL 6, PROCEED 3, CANNOT PROCEED 1, ODZ 1, BLANK 1, INCOMPLETE 1. Two cells are green (edited by hand), PROVINCE is red on the CANNOT PROCEED row. |
| `docs/specs/394-site-checker1-idle-summary.png` | Idle Summary, Dec 8–10: Checker A 47% / 43% / 55% (total 48%, 75 edits), Checker B 0% / 1% / 0% (39 edits). |
| `docs/specs/394-site-checker1-ai-logs.png` | AI Checker Logs: two runs (3/3 with 2 fixed and 1 failed in 1m 30s; 1/3 partial) and two single-row AI Fix entries. |

## Spec review

- S-394.1 to S-394.3: each case has a test (qa/stories.md, slice 394).
- Write side: SiteWriteGuard (own key, body-hash signature, nonce, Idempotency-Key 24 h, switch default off, limit per site user), `config/site_page_writes.php`, `PageWrite`. Writes run as the real site user through `Checker1Edits`, the code the web page runs.
- Checker 1 reads: the grid (paged, 1 MiB cap), its filters and counts, Idle Summary and AI Checker Logs. Writes: update-field, bulk-update and validate, with optimistic concurrency and the message from the spec.
- The AI run stays on the site. The bot links to it.
- The gateway is stricter than "the web controller's exact validation" (see Decisions). The row effects and audit are the same, as the pin-equality tests show.

## Correctness review

An independent reviewer read both diffs. It found two majors and no security blocker; both majors are fixed in `f9dddb29`:
1. After Validate, every edit of a validated row was refused as stale, because Validate's write moves `updated_at`. Validate now returns the new values and the bot keeps them. Tested.
2. A 409 `in_progress` (row busy) was kept for 24 h under its Idempotency-Key, so retrying the same change replayed the refusal. Busy answers are no longer kept. Tested.

Minors fixed:
- One 4 s wait for all the row locks, instead of up to 5 s per row.
- The gateway bulk save runs in one transaction.
- The write key needs at least 32 characters on both sides.
- The bot's page limit now matches the site's 2,000.
- A misleading `$stamp` parameter was removed: the builder already sets `updated_at`.

Accepted, with reasons:
- Same-second races with the web page (see Decisions).
- The per-address limit on refused calls is counted before the signature, so one noisy address behind a shared proxy can delay the bot's writes for a minute. This is the same as the read guard.
- The bot's CSRF check on its write route has no test, because Laravel skips CSRF in tests. The route is in the `web` group, and the screen sends the XSRF header.

The reviewer also checked these and found them sound:
- The signer and the guard sign identical text, compared in constant time.
- Replay protection.
- Idempotency scope (per company and person, with the fingerprint checked).
- Company and team scoping.
- The field allow list.
- The auth guard is restored after each action.
- No key in logs or answers, and the size limits.

# Result: spec 357 Signed read API for Replies, Results and nav

Numbered 354 while drafted; renamed to 357 because 354 was already taken on main.

**Status:** done. Nothing was pushed, merged, deployed or turned on. The API is **off** on both lines.
**Date:** 2026-12-05, rebased 2026-12-06
**Branch / PR:** Likha: `feat/354-site-read-api`, base `be241b74` (live with specs 355 and 356; built on `3b62b709`,
then rebased). Incepxion check: `test/incx-354` in a scratch worktree, rebuilt on `d77090d9` with the same commits
cherry-picked. No PR.
**Preview or run link:** n/a (an API; no screen)

## Summary

- Three routes, `GET /api/gateway/site/reads/replies`, `/results` and `/nav`, behind their own middleware
  (`SiteReadGuard`). Every other method gets the API's own 405. The page transfer, page values, flow and event APIs and
  their signing are untouched: no existing controller or signing file changed.
- Checks in the spec's order: method, 60 a minute per IP, on switch (`site_read.actors`) and site identity, empty body,
  headers and time (±60 s), signature (K from the gateway's root secret, canonical query, exactly one linked gateway),
  one-time nonce (180 s, atomic `add`), actor pair, 30 a minute per gateway and actor, parameters, read. Before the
  signature passes, only the rate-limit counters are written.
- **Replies:** one Manila day, the staff screen's day (`sent_at` is stored in Manila time). 100 rows a page, newest id
  first, a signed cursor bound to site, gateway, actor, date and status, valid 15 minutes. Exactly the 10 fields.
  - `text` comes from the stored content only. The row's psid forms are replaced, then links, then the psid again.
    Control characters are removed and the text is cut to 1,000 characters without splitting a character or a label.
  - `error_reason` is one of the fixed values. `error_http` and `error_code` follow the spec's rules.
  - Two statements under one 3 s limit (section "Query plan and timeout").
- **Results:** read only from the stored copy, with the staff screen's own key for the default view. A copy is never
  built during a request.
  - A missing copy gets 202 `building` or `try_later`. An old copy is still answered with 200.
  - Queueing uses option (a): `ChatbotResults::wantIfRoom()` under the same lock, plus 1 want per set per minute and
    5 new sets per hour site-wide.
  - The answer is rebuilt from a written list of allowed fields.
- **Nav:** this site's active `nav_links` rows read live: label, path, section, order. At most 200 (otherwise 503).
  Unsafe paths are left out in any encoding, and only how many is logged.
- **Not proven safe:** removing the known psid forms lowers the risk, but message text can still hold part of an ID,
  another customer's ID, an ID or link written another way, and names, phone numbers and addresses. The text is shown
  to the approved account on purpose. Showing it to anyone else needs a new owner decision.

## Case table

Every case has tests that run once for the likha site and once for incepxion (data provider), on both lines. The
command for each line: `php -d memory_limit=-1 vendor/bin/phpunit --colors=never --filter "test_357_<n>_"
tests/Feature/SiteRead tests/Unit/SiteRead` (PHP 8.4.16). The columns are the build heads; after the rebase every
filter was run again on the new heads (section "Rebase onto 355 and 356").

| Case | Tests | Likha (`2daad025`) | Incepxion (`da350a1d`) |
|---|---|---|---|
| 357.1 | `SiteReadAccessTest` | OK (10 tests, 406 assertions) | OK (10 tests, 406 assertions) |
| 357.2 | `SiteReadSigningTest` (vectors included) | OK (16 tests, 715 assertions) | OK (16 tests, 715 assertions) |
| 357.3 | `SiteReadReplayTest` (4 processes at once) | OK (7 tests, 64 assertions) | OK (7 tests, 64 assertions) |
| 357.4 | `SiteReadActorTest` | OK (2 tests, 172 assertions) | OK (2 tests, 172 assertions) |
| 357.5 | `SiteReadRepliesTest` | OK (12 tests, 590 assertions) | OK (12 tests, 590 assertions) |
| 357.6 | `SiteReadFieldsTest`, `SiteReadResultsRealCopyTest` | OK (9 tests, 371 assertions) | OK (9 tests, 371 assertions) |
| 357.7 | `SiteReadRepliesTimeTest` (+ local MySQL below) | OK (5 tests, 93 assertions) | OK (5 tests, 93 assertions) |
| 357.8 | `SiteReadResultsTest` | OK (8 tests, 292 assertions) | OK (8 tests, 292 assertions) |
| 357.9 | `SiteReadResultsTest`, `ChatbotResultsWantIfRoomTest` (processes at once) | OK (15 tests, 392 assertions) | OK (15 tests, 392 assertions) |
| 357.10 | `SiteReadNavTest` | OK (10 tests, 178 assertions) | OK (10 tests, 178 assertions) |
| 357.11 | `SiteReadIsolationTest`, `SiteReadLimitsTest::test_357_11_*` | OK (5 tests, 195 assertions) | OK (5 tests, 195 assertions) |
| 357.12 | `SiteReadLimitsTest` (4 processes at once) | OK (9 tests, 1429 assertions) | OK (9 tests, 1429 assertions) |
| 357.13 | `ReplyTextTest` | OK (13 tests, 185 assertions) | OK (13 tests, 185 assertions) |
| 357.14 | `ReplyTextTest`, `SiteReadRepliesTimeTest` | OK (5 tests, 63 assertions) | OK (5 tests, 63 assertions) |
| 357.15 | `ReplyErrorTest` | OK (5 tests, 138 assertions) | OK (5 tests, 138 assertions) |

The 15 filters cover all 131 tests (10+16+7+2+12+9+5+8+15+10+5+9+13+5+5). Highlights per case:

- **357.1:** a missing, blank or malformed row (10 malformed forms) and 6 unknown hosts each return nothing. A fresh
  `app_settings` table leaves the API off, and only `SiteReadActors.php` names the row.
- **357.2:**
  - Each signed part changed on its own is refused: method, path, each value and name, an added or removed filter,
    time, nonce, actor, body hash, version.
  - Wrong, empty and other-gateway secrets are refused, and so are two gateways with the same secret and the root
    secret used directly.
  - Missing, repeated and malformed headers are refused, as are bad queries (14 forms) and a non-exact raw path. A body
    gets 413.
  - Changing only the order of the filters still passes.
- **357.3:** ±60 s pass and ±61 s fail. The same request twice gets one success. Two rounds of 4 processes sending the
  same request at the same moment each gave `[200, 401, 401, 401]`. A failing cache gets 503 with no `chatbot_replies`
  query.
- **357.4:** a listed account on the wrong gateway, an unlisted account and a removed account are each refused, on every
  route. There is no data query, `wanted()` stays empty, and the only key written is the nonce.
- **357.5:** days of 0, 100, 101 and 250 rows page with no repeat or gap. Rows at 23:59:59 and 00:00:00 land on their
  own Manila day. Rows added while paging don't appear. Invalid input (20 forms) gets 422 with no read. Changed,
  expired and mismatched cursors (date, status, actor, gateway, site) get 422.
- **357.6:** markers in every excluded column and nested key never appear, for Replies and Results. The key sets are
  exact. A copy built by the real `buildCopy()` passes the allowed list. A stored field of the wrong type gets 503, never
  a partial copy.
- **357.7:** MySQL codes 3024, 1317 and MariaDB 1969 give 503 `too_slow` and the next query works. Other database
  errors give 503 `unavailable` with no exception text. Over 1 MiB gets 503 `too_large`: exactly at the limit passes,
  one byte over fails.
- **357.8:**
  - The default view uses the staff key.
  - 1, 7 and 92 days pass. 93 days, a single date, reversed dates, a future end, invalid dates and other filters are
    refused before `ChatbotResults` is touched (a mock that fails if it is called).
  - Recent, old and missing copies each give the right answer.
  - A spy fails the test if `report`, `output`, `buildCopy`, `warm`, `compare` or `want` is called, and the query log
    shows no report table read.
- **357.9:**
  - 5 new sets an hour; the 6th and 7th answer `try_later`. A set already listed answers `building`. Slots are free
    again after an hour.
  - An old copy is queued at most once a minute.
  - A full list (50 staff entries) is untouched.
  - A held lock gets 503 within 2.9 to 3.6 s, and a failing cache gets 503.
  - With processes at once: 8 tried a slot, exactly 5 got one. 4 processes added a set to a list of 49: one `added`,
    three `full`, all 49 staff entries kept.
- **357.10:** active rows in order, read live. Inactive rows are left out. 200 links pass and 201 get 503. 32 unsafe
  forms (scheme, `//host`, user info, backslash, controls, `?`, `#`, dot segments, plain and percent-encoded up to four times) are
  left out with a count-only log. Without a `section` column, `section` is null. Only `select` statements run.
- **357.11:** the existing APIs answer exactly as the sample recorded on `3b62b709`. Each side refuses the other's
  signature. POST, PUT, PATCH, DELETE, HEAD and plain OPTIONS get 405 with no cache write and no query.
- **357.12:**
  - The 61st request from one IP and the 31st from one account get 429.
  - 4 processes × 20 requests from one IP gave exactly 60 × 401 and 20 × 429. 4 × 10 signed reads gave exactly
    30 × 200 and 10 × 429.
  - Refusals are logged at most 10 per IP and 60 per minute for the site.
  - Captured logs hold no secret, K, signature, nonce, cursor, query string, text, error text, psid or page name.
- **357.13:**
  - Every kind and item type, items in order, and 20 and 21 items.
  - Missing, empty, nested, non-list and wrong-type content, and a lone surrogate.
  - Text of 5,000 and 5,001 characters.
  - 20 psid forms at the start, middle and end of the text, where it is cut, and split across items or control
    characters.
  - Empty, zero and short psids, a failed replacement, and 7 link forms plus split links.
  - A made-up name, phone and address stay. The known limits are recorded.
- **357.14:** 1,000 and 1,001 characters with `ñ`, emoji, combining marks, U+2028/U+2029, quotes, slashes and line
  breaks. Nothing is cut mid-character or mid-label. A worst-case 100-row page is 775,297 bytes, under 1 MiB.
- **357.15:** each writer template is built with the writers' own constants and functions (`BotcakeOutbox::outcome`,
  `GatewayProvider::outcome` / `notSetUp`, `SendStatus::error`, `BotcakeSendQueue::noAnswer`, `CustomerReach::REASON`),
  29 cases in all. Near-matches, HTTP 0/99/100/599/600/1000, `(#12345)`, `(#123456)`, several codes and `(HTTP n)`
  inside quotes are tested. ID, token, link, email, phone, SQL, JSON and provider markers are absent from the body and
  the logs.

**Tests fail when the code is removed.** I made each change below to the code, ran the tests, then restored it:

| Change | Result |
|---|---|
| Guard removed from the routes | 100 of 131 tests fail |
| `nav` route removed | 10 of 10 nav tests fail |
| `value` added to the by_message list | 3 fail |
| `psid` added to the row | 2 fail |

## Story changes

Slice 357 added to `qa/stories.md`: S-357.1 to S-357.4 (the spec's four P1 stories). No existing story changed. After
the rebase it follows the live slices 354 (new token) and 355. Renumbered from 354 (amendment 354-1), so its ids no
longer overlap with the other spec 354's.

## Done-when checklist

- [x] **Each case has a named automated test on each line, with command and output.** See the case table. Removing a
  route, the middleware or an allowed-field list fails tests (table above).
- [x] **The vectors give the same values here and in Forbeast 075.** The values below were computed before the build
  in PHP and Node separately, with `openssl` agreeing on K. They are asserted by
  `test_357_2_vector_the_signer_gives_the_agreed_values` and by the full request
  `test_357_2_vector_the_request_passes_the_signature_and_stops_at_its_future_date`. Comparing them with 075's test is
  the reviewer's step.
- [x] **Full suite before and after on each line, no new failure.** See "Tests".
- [x] **`git diff` from the base shows no change to existing API controllers, signing, staff controllers, migrations,
  seeders, roles, access mode or nav rows.** `git diff --stat 3b62b709..HEAD -- app routes bootstrap database config
  resources public` lists:
  - 14 new files under `app/Services/SiteRead`, `app/Http/Middleware/SiteReadGuard.php` and
    `app/Http/Controllers/SiteReadController.php`;
  - `routes/api.php` (+9: the three routes);
  - `bootstrap/app.php` (+7: the scoped render of a too-large body);
  - `app/Services/Chatbot/ChatbotResults.php` (+38/−1: `requestId()` public, `wantIfRoom()` added).
  The shared Results change has its own tests (`ChatbotResultsWantIfRoomTest`), and the staff Results tests
  (`ChatbotResultsTest`, `ChatbotResultsBackgroundTest`, `ChatbotResultsByPageTest`) pass unchanged on both lines
  (167 tests with the SiteRead ones).
- [x] **Local MySQL query plan and timeout evidence with made-up data.** See below. Nothing connected to production.
- [x] **The same product code on both lines.** `git diff <base> <branch> -- app routes bootstrap tests | git
  patch-id --stable` gives `a061c7aed6fe81361c4e92449da2ef882eb47e38` on both. Every file this code reads or changes is
  identical at `3b62b709` and `7e5d0058`: `ChatbotResults`, `BotcakeOutbox`, `GatewayProvider`, `SendStatus`,
  `CustomerReach`, `ChatbotProvider`, `Gateways`, `ForbeastSite`, `BotcakeSendQueue`, `BotcakeChat`, `ChatbotReply`,
  `NavLink`, `routes/api.php`, `bootstrap/app.php`, `config/app.php`, `config/cache.php`, `config/services.php`, and the
  staff Results and Replies controllers. There are no differences to list.
- [x] **Reviews.** One independent review of the diff against the spec (security, then spec and correctness, reported
  separately). Its findings and what was done are under "Rulings" and "Deferred minors". No major finding is open; the
  one major (the missing baseline sample) is fixed. The owner's separate security, spec and correctness reviews are the
  reviewer's step.
- [x] **The API is listed as off, with the exact change to turn it on, how to turn it off and the way back.** See "How to
  run". I made no setting change and deployed nothing.

## How to run

**Tests:**
`php -d memory_limit=-1 vendor/bin/phpunit tests/Feature/SiteRead tests/Unit/SiteRead` (138 tests with the samples
test; about 1 minute, of which about 15 s is the multi-process race tests).

**Sample answers for the partner's response checker:** `tests/Fixtures/site-reads/likha-samples/` (see its README).

**State:** off on both lines. No row, migration, seeder or code default turns it on.

**To turn it on** (owner approval first, one site at a time):
```sql
INSERT INTO app_settings (`key`, `value`, created_at, updated_at)
VALUES ('site_read.actors', '<gateway>:<forbeast user id>', NOW(), NOW());
```
- `<gateway>` is the gateway whose site secret the Forbeast client signs with: `incepxionbot` for incepxionbot.com
  (`INCEPXIONBOT_SITE_SECRET`), or `forbeast` (`FORBEAST_SITE_SECRET`).
- The user id is positive, with no leading zero, at most 19 digits.
- Several accounts are separated by commas.

**To turn it off:** `DELETE FROM app_settings WHERE `key` = 'site_read.actors';` or set the value to `''`. Every read then
gets 404 at once, because the row is read on every request with no cache.

**The way back** for each line: turn it off (above), then redeploy the line's previous commit (Likha `be241b74`,
Incepxion `d77090d9`, the live commits this branch is based on). There is no migration and no data to undo. Leftover
cache keys (`site-read:*`) expire within an hour.

**Before launch** (the reviewer's checks; the worker didn't go to production):
- [x] **Each site's live `APP_URL` host is in the identity list. Checked** from the live values passed on by the
  reviewer (2026-12-06; the worker read no server): Likha `APP_URL=https://likhaaitech.com` → host `likhaaitech.com` →
  site `likha`; Incepxion `APP_URL=https://incepxion.pro` → host `incepxion.pro` → site `incepxion`. Both are exact
  keys of `SiteIdentity::HOSTS`, and the tests run with exactly these two URLs (`SiteReadTestCase::HOSTS`).
- [x] **Each site's live cache store has an atomic `add`. Checked:** both sites have `CACHE_STORE=redis` (same source).
  The API uses only `Cache::add` (nonce, want-per-minute, new-set slots), the rate limiter (`add` + `increment`) and
  `Cache::lock` (through `ChatbotResults`); Laravel's Redis store does each atomically (`SET NX` with expiry, `INCRBY`,
  lock by `SET NX`). Not run against Redis here: the race tests used the database store on one sqlite file. Still to
  confirm only if it applies: every web server of a site uses the same Redis, and if the two sites ever share one Redis,
  their cache prefixes differ.
- The two sites don't share a gateway root secret: the signed text doesn't name the site, so a shared secret would let a
  request signed for one site be replayed on the other within 60 s.
- Live MySQL is 5.7.8+ or MariaDB 10.1.1+ for the per-statement limit.
- The busiest day's row count of `chatbot_replies` (the timings below assume 1M a day).

**Before turn-on:**
- One live stored Results copy is checked read-only by the reviewer: its row count per list (`by_page.rows`,
  `by_message`, `by_step`, `by_ad` at most 300; `versions` at most 50) and its field types against the allowed list
  (plan section 7.4), so a real copy isn't refused as 503.

## Rulings

Answers to the plan's questions, given before the build:
1. Site identity is the exact `APP_URL` host map (`likhaaitech.com`, `incepxion.pro`, with or without `www.`); any other
   host gives 503. Before launch, each site's live `APP_URL` host is confirmed (name only).
2. `chat_id` is an internal row number (`botcake_chats.id`), not a customer identifier, so it is not masked in the text:
   masking short numbers would damage prices and quantities. The row's psid forms are masked as the spec says.
3. The local query check uses 1,000,000 rows in one day and 3,000,000 around it, on a throwaway local MySQL 8.0,
   removed after.
4. Wire details shared with the client: row `status` may also be `partial`; `kind` is `send`, `manual`, `sheet` or
   `other`; Replies `data` is `rows` and `next`; Results `data` is the 8 keys, or `status` on 202; Nav `data` is `links`
   with `label`, `path`, `section`, `order`. The plan file is the wire source of truth.
5. Actor: positive, no leading zero, at most 19 digits, in the header and in the row.
6. A CORS preflight `OPTIONS` answered 204 by the framework (no data) and a plain `OPTIONS` answered 405 is acceptable;
   405s aren't logged.
7. Error mapping as proposed: `Botcake did not answer (HTTP 0)` → `unknown`; the gateway's `"unreachable: …"` answers
   and `Forbeast sent n of m…` → `gateway_refused`.
8. Results keep `median_reply_seconds`, `changed_on` and `versions[].id`, and drop `active` and every other id.
9. `Cache-Control: no-store, private` is acceptable.
10. Option (a) (`wantIfRoom()` under the same lock, `requestId()` public) and the scoped `bootstrap/app.php` change are
    accepted, each with its own tests.
11. Results list caps: `MAX_ROWS = 300` for each of `by_page.rows`, `by_message`, `by_step` and `by_ad`, and
    `MAX_VERSIONS = 50` for `versions`. Why: together with the 1 MiB answer limit they bound the work and size of one
    answer, and a copy far larger than the staff screen ever shows points at a broken or unexpected copy rather than real
    data. When hit: the whole answer is 503 `unavailable` (never a cut or partial list), and one warning names the list
    and the cap (second review fix 3). The live row count is checked before turn-on (below).
12. `chat_id` in the text: see ruling 2 (not masked).

Choices and changes made during the build (all recorded in the plan):
- **Results queueing:** option (a), `ChatbotResults::wantIfRoom()` under the same lock, never pushing out an entry and
  never writing without the lock. Its wait uses the real clock, because `Lock::block()` measures with `now()` and a
  frozen test clock would make it wait forever.
- **One middleware** runs checks 1 to 9 in the spec's order. The actors row is read on every request with no cache.
- **`bootstrap/app.php` is smaller than planned.** The `TrimStrings` / `ConvertEmptyStringsToNull` skips were dropped:
  Laravel's `Request::capture()` (`createFromBase`) already decodes a JSON-typed body before any middleware, so they
  could not keep the body unread. Only the scoped render of `PostTooLargeException` (413 `body`, or 405 for a wrong
  method) remains.
- **The Replies query is two statements** (the day's id range, then the page inside it), after the single statement
  measured 2.2 s for a day two days back (below).
- **An old Results copy still gets 200** when queueing it is busy or the cache fails: the copy is there, and nothing is
  claimed as queued.
- **Refusals are logged** while the address's count for the minute is at most 10, and at most 60 a minute for the whole
  site. The second cap was added after the first review, so callers on many addresses can't fill the log.
- **Review fixes:**
  - A link split across two items is replaced whole. A line break is crossed when the next word looks like more of an
    address.
  - Digit separators include tab, no-break spaces, U+2028/U+2029 and zero-width characters.
  - A stored `route` that isn't a config key is never shown.
  - A stored value that isn't valid UTF-8 (e.g. a page name) gets 503 instead of a framework 500.
  - The race harness writes child errors to a file, so a failing child can't block the test.
- **Second review fixes** (no blocker or major; four minors, one commit on each line):
  1. The per-IP limit (check 2) keys on the connection address, `REMOTE_ADDR`, not `$request->ip()`: the app trusts every
     proxy (`trustProxies(at: '*')`, unchanged), so `X-Forwarded-For` was the caller's choice. If a proxy sits in front
     on the same path, every caller shares its address, which only makes this limit stricter.
     Test: `test_357_12_x_forwarded_for_does_not_give_a_new_ip_count` (60 requests with 60 different `X-Forwarded-For`
     values and one `REMOTE_ADDR`, then a 61st → 429; another `REMOTE_ADDR` → 200). With `$request->ip()` put back,
     it fails on both sites ("Failed asserting that 200 is identical to 429").
  2. A failed Results attempt (`wantIfRoom()` busy or throwing) gives back its 60 s per-set slot with
     `Cache::forget('site-read:results:want:<id>')`, as the spec says ("Never count a failed attempt as queued").
     Test: `test_357_9_a_failed_attempt_gives_back_its_minute_so_the_next_request_tries_again` (busy → 503, throw → 503,
     each with the slot free, then `building` within the same minute, then `try_later`). With the `forget` removed it
     fails ("Failed asserting that true is false").
  3. A stored Results copy rejected as 503 logs one warning, `site read results copy rejected`, with `reason`
     (`wrong_type`, `not_an_object`, `not_a_list`, `over_cap`) and `field` (a path from this code, e.g.
     `by_page.rows[].page`, or the cap hit, e.g. `by_message (MAX_ROWS 300)`, `versions (MAX_VERSIONS 50)`). No stored
     value is logged. Test: `test_357_6_a_rejected_results_copy_logs_the_reason_and_field_never_a_value` (7 kinds, and
     exactly 300 rows and 50 versions pass with no warning).
  4. A psid of `0` is no longer treated as empty: like any ID shorter than 6 characters, the row's text is
     `[Message not shown]` (spec section 4). `test_357_13_empty_zero_and_short_psids` updated (`'0'` and `' 0 '`).

## Deferred minors

- **A link next to the following message can take its first word.** A link ending an item takes the next item's first
  word when that word has `. / ? = & % # : @`, e.g. `Thanks.` (recorded in `ReplyTextTest`). This hides a little too much
  rather than too little.
- **A staff entry can still be lost through the staff path.** Staff `want()` keeps its existing unlocked write after a
  3 s lock timeout. If it races with a locked writer (warm, or the API's `wantIfRoom()`), one entry can be lost; the
  staff page asks again every 20 s while it is open. The API never writes unlocked. Changing staff `want()` was out of
  scope.
- **Repeated headers depend on the web server.** A repeated `X-Site-Read-*` header is refused when it reaches PHP as two
  values or as one joined value. A web server that keeps only the last value hides the repeat from PHP. Needs nginx
  config, not app code.
- **An HTTP/2 body without `Content-Length` isn't seen.** The body is judged by `Content-Length` and `Transfer-Encoding`
  only. nginx in front of PHP-FPM sets `Content-Length` for a body it passes on; worth confirming before launch.
- **Some Results names fall back to ids.** `by_page.page` falls back to the page id, and `by_step.sequence` to
  `#<sequence id>` for a deleted sequence. These are the copy's own fallback labels, not id fields.
- **The CORS preflight answer is the framework's 204** (accepted ruling 6).

## Merge danger

Low. New files, plus small additions to `routes/api.php`, `bootstrap/app.php` and `ChatbotResults.php`; rebased onto
`be241b74` with only the `qa/stories.md` append to resolve. This spec was renumbered from 354 to 357 because live
already had a spec 354 (the new-token button). Two behaviours
of the shared `ChatbotResults` are worth knowing about when merging:
- `requestId()` is now public, with the same value as before; a test pins the formula.
- `wantIfRoom()` takes the same lock as `want()` and `warm()`; it holds it only for a read and a write.

## Conflicts with CLAUDE.md

None found.

## Rebase onto 355 and 356 (2026-12-06)

Live moved to Likha `be241b74` and Incepxion `d77090d9` (each: the new-token spec 354, spec 355 table steps, spec 356
daily output). Both commits were already in the local repo; nothing was fetched from a server.
- Likha: `git rebase be241b74`. One conflict, in `qa/stories.md` (both sides added a slice at the end); both slices kept.
- Incepxion: `test/incx-354` reset to `d77090d9`, then `git cherry-pick be241b74..feat/354-site-read-api` (16 commits,
  no conflict).
- `git diff <base> <branch> -- app routes bootstrap tests | git patch-id --stable` gives
  `ae262c84503ea86c3ec060bd8ad0dd107e4f0c7f` on both lines (new value: the samples test is included).
- Every file this code reads is identical at `be241b74` and `d77090d9` (`git diff --stat` over the list in the
  done-when item, plus `database/migrations`, prints nothing).

**Overlap with 355 and 356**, file by file (`git diff 3b62b709 be241b74`):

| What this branch changes or reads | Changed by 355/356? |
|---|---|
| `routes/api.php`, `bootstrap/app.php` | No. 355 adds web routes only (`routes/web.php`, `/chatbot/table-steps…`, `/chatbot/new-token`). |
| `ChatbotResults.php` and the staff Results tests | No. |
| `chatbot_replies` writers (`BotcakeOutbox`, `GatewayProvider`, `SendStatus`, `BotcakeSendQueue`, `CustomerReach`, the Inbox) | Not changed. Indirect: 355's table steps can insert and update rows of "our own tables" that the CEO allows; `chatbot_replies` and `nav_links` aren't on its never-list (`TableSettings::NEVER_TABLES`), so a CEO could allow a flow to write them. The API already treats every stored value as untrusted (text scrubbed, errors mapped to fixed reasons, routes and paths checked), so nothing changes here. |
| Nav tables (`nav_links`, `nav_link_role_visibility`), migrations, seeders | No migration, seeder or nav row in 355/356. |
| `app_settings` (the on switch `site_read.actors`) | No write. 355 puts `app_settings` on its never-list, so a table step can't turn the API on. |
| `ForbeastSite.php` (`secret()` gives the root secret) | Yes, additions only: `newToken()` and the token refusal texts. `secret()` and `linked()` are unchanged. `GatewaySiteController::adopt` accepts a new mode `token`; the existing-APIs sample (case 357.11, recorded on `3b62b709`) still matches. |
| `ChatbotProvider`, `Gateways`, `BotcakeChat`, `ChatbotReply`, `NavLink`, config | No. |
| `qa/stories.md` | Yes: the append conflict above. |

**Spec number:** live already has a different spec 354 (`docs/specs/354-get-new-gateway-token.md`, the new-token
button) with its own "Slice 354" and story ids `S-354.1.1`… in `qa/stories.md`. Amendment 354-1 renumbered this spec
to 357: its files, case ids, test names, comments and story ids now use 357 (history and the local branch names
unchanged).

**Tests after the rebase:**
- Every case filter on both new heads (Likha `60ec7def`, Incepxion `c04d34f2`): the same counts as the case table, all
  OK, plus `SiteReadSamplesTest`: OK (1 test, 106 assertions) on both.
- SiteRead plus the three staff Results test files: OK (168 tests, 6135 assertions) on both lines.
- Full Likha suite at `60ec7def`, two processes as below: Chatblast 3,034 tests, 0 failures, 2 skipped; everything
  else 5,574 tests, 3 failures (the three known ones below), 19 skipped. The one more skip than before is a 356 test
  that needs `RENDER_356_DIR`. No `BigBroadcastTest` or `AstraAddressRulesTest` failure this time.

**Sample answers** (asked for the partner's response checker): `tests/Fixtures/site-reads/likha-samples/`, 20 files
plus `index.json` and a README. Each is the exact body the running code answered in `SiteReadSamplesTest`: Replies with
every kind, status (`partial` included) and `error_reason`, a cut text, a page with `next`, its last page and an empty
day; Results 200, 202 `building` and 202 `try_later`; Nav with and without sections; each of the 10 error codes. The
test fails if the code's answer and a committed file differ (checked by changing one count in `results-200.json`:
the test failed and named the file).

## Tests

Full suite in two processes (`tests/Feature/Chatblast`, then everything else through a copy of `phpunit.xml` that
excludes Chatblast), `-d memory_limit=-1`, PHP 8.4.16. Other test runs were on the machine at the same time.

| Run | Chatblast | Everything else |
|---|---|---|
| Likha base `3b62b709` | 2,951 tests, 0 failures, 2 skipped | 5,434 tests, 4 failures, 18 skipped |
| Likha branch `2daad025` | 2,951 tests, 2 failures (`BigBroadcastTest`, load), 2 skipped | 5,565 tests (+131 new), 3 failures, 18 skipped |
| Incepxion base `7e5d0058` | 2,947 tests, 1 failure (`BigBroadcastTest`, load), 2 skipped | 5,371 tests, 3 failures, 18 skipped |
| Incepxion branch `da350a1d` | 2,947 tests, 0 failures, 2 skipped | 5,502 tests (+131 new), 3 failures, 18 skipped |

**No new failure.**
- **The three known base failures** are on every run:
  - `ExampleTest`: "Expected response status code [200] but received 302".
  - `ItemTableFitScriptTest`: "Failed asserting that actual size 0 matches expected size 45".
  - `SharedPagesBasePinTest` for `/owner/private`: "nagbago ang render ng /owner/private".
- **The other failures are timing tests that failed under load.** Other suites were running on the machine at the same
  time (memory was down to about 1 GB free). Each also failed on a base run, and each passed when run alone:
  - `NightRun\AstraAddressRulesTest::test_S_26_18_…` failed on Likha base only: "Failed asserting that 25.3958844 is
    less than 25.0".
  - `Chatblast\BigBroadcastTest::test_S_167_1_5000_messages_…`: "3441 is identical to 5000" on Incepxion base, "3586 is
    identical to 5000" on the Likha branch.
  - `test_S_167_1_a_waybill_…`: "0 is identical to 2" on the Likha branch.
  - `BigBroadcastTest` run alone on the Likha branch afterwards: 10 tests, no failure.
- **The touched tests on both lines** (SiteRead plus the three staff Results test files): OK (167 tests, 6029
  assertions) on Likha and on Incepxion.

## Query plan and timeout (local MySQL 8.0.42, made-up data)

**Setup:**
- A throwaway server started with `mysqld --initialize-insecure` in a scratch folder, localhost only, port 3354, 1 GB
  buffer pool, no binlog. Nothing was downloaded.
- `chatbot_replies` created by the repo's own migrations.
- Seeded with 4,000,000 made-up rows: 1,000,000 spread over 2026-11-01 to 11-29, then 1,000,000 on each of 11-30,
  12-01 and 12-02, inserted in time order so ids rise with `sent_at` as in the live table.
- 92% sent, 5% failed (a Botcake #551 error), 3% skipped, 1% sheet rows.
- The server was stopped and its data folder removed after the runs.

**The first shape (one statement, as planned) was too slow for older days.** MySQL walked PRIMARY down from the newest
row of the table, about 1 s per million newer rows:

| Day | Time |
|---|---|
| A day with 1M newer rows behind it | 0.97 to 1.10 s |
| The day two days back (2M newer rows) | 2.24 s |
| A month back at 1M a day | would pass 3 s and answer `too_slow` |

**The built shape** reads the day's `MIN(id), MAX(id)` (a covering index read), then the page inside that range
(PRIMARY). Both statements carry what is left of the 3 s. Two warm runs and one run after a restart (buffer pool not
loaded; the OS file cache was not cleared), ms:

| Case | warm 1 | warm 2 | after restart |
|---|---|---|---|
| first page, no status | 405 | 385 | 392 |
| first page, failed | 360 | 365 | 408 |
| first page, skipped | 408 | 430 | 397 |
| mid-day page, skipped | 416 | 420 | 415 |
| last rows of the day, skipped | 435 | 463 | 437 |
| newest day, no status | 392 | 436 | 505 |
| newest day, failed | 419 | 442 | 380 |
| two days back (11-30), skipped | 401 | 421 | 476 |
| day with no rows | 1.6 | 1.1 | 0.9 |
| worst case: a status no row of the 1M-row day has (whole range read) | 1,484 | | |

**Plans** (`EXPLAIN ANALYZE`):
- Range statement: `Covering index skip scan on chatbot_replies using chatbot_replies_sequence_id_sent_at_index over
  '2026-12-01 00:00:00' <= sent_at < '2026-12-02 00:00:00' (actual time=0.03..215 rows=1e+6)`, then an aggregate.
  Another plan may use the `sent_at` index; both are covering.
- Page statement (mid-day, skipped): `Index range scan on chatbot_replies using PRIMARY over (2097121 <= id < 2597120)
  (reverse) (actual time=0.019..2.74 rows=3481)`, then `Limit: 101 row(s)`.
- Worst case: `Index range scan … using PRIMARY over (2097121 <= id <= 3097120) (reverse) (actual time=0.013..794
  rows=1e+6)`.

**Timeout:**
- `SELECT @@SESSION.max_execution_time` reads `0` before and after.
- A slow statement with the hint (`/*+ MAX_EXECUTION_TIME(3000) */`) stopped after 3,005 ms with error code 3024.
- The same statement without the hint right after ran 4,874 ms to the end: the next query keeps its usual limit.

**The whole signed request on this MySQL** (same scratch scripts, a local-only secret):

| Request | Result |
|---|---|
| `date=2026-12-03` | HTTP 200, 1 row, `"time":"2026-12-03T23:59:59+08:00"`, `"text":"last second of 12-03 psid [hidden ID]"` |
| `date=2026-12-04` | HTTP 200, 1 row, `"time":"2026-12-04T00:00:00+08:00"` |
| `date=2026-12-01&status=failed` | HTTP 200, 100 rows, 26,760 bytes, 383 ms; `"error_reason":"botcake_refused","error_http":400,"error_code":551` |

## Signing test vectors (computed before the build)

Two independent ways (PHP `hash_hmac` with its own canonical query; Node `crypto` with a separate byte-level one;
`openssl dgst -hmac` agrees on K). Secret `test-root-secret`, `GET`, `/api/gateway/site/reads/replies`, timestamp
`1764547200`, nonce `00112233445566778899aabbccddeeff`, actor `42`, empty body
(`e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`).

- K = `3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946`
- `status=sent&date=2026-12-01` → canonical `date=2026-12-01&status=sent`, signature
  `9a353a00d833e135bcf4bb2fab05f5ff3383556aa5a91ea5bebb35c3c8758626`
- empty query → `52b6be56f4563a46c696bdbcf3f238e3495d06f3dc720dd2bca09e6380c3e0a5`
- `date=2026-12-01&status=%C3%B1` (and `%c3%b1`) → canonical `date=2026-12-01&status=%C3%B1`, signature
  `cb0fcb7ea556ea0f7a025340ef962e935005807a74c5f087e5e6c65abf65919a`
- `date=2026-12-01&status=%2B` and `date=2026-12-01&status=+` → canonical `date=2026-12-01&status=%2B`, signature
  `1a61fdd97f7de2937fe468dd1360d2ba58fcd7ba9ad39d9cd12badb2d2714cfe`

## Every field the API returns

From the plan, sections 6.5, 7.4, 8 and 10.

**Envelopes:**
- Success: `v` (1), `site` (`likha` or `incepxion`), `generated_at` (ISO, +08:00), `data`.
- Error: `v`, `error`.

**Replies** `data`:
- `rows`, each with exactly these 10 fields:

  | Field | Type |
  |---|---|
  | `time` | string |
  | `page` | string |
  | `kind` | string: `send`, `manual`, `sheet` or `other` |
  | `status` | string: `sent`, `failed`, `skipped` or `partial` |
  | `via_label` | string or null |
  | `text` | string |
  | `text_cut` | bool |
  | `error_reason` | string or null |
  | `error_http` | int or null |
  | `error_code` | int or null |

- `next`: string or null.

**Results** `data` on 200:
- `funnel`: 10 counts (int), and `replied_pct`, `orders_pct`, `delivered_pct`, `rts_pct` (number or null).
- `by_via`: the funnel fields for each of `botcake`, `forbeast`, `incepxionbot`.
- `by_page.rows[]`: `page`, 7 counts and 5 rates. `by_page.total`: the same without `page`.
- `by_message[]`: `flow`, `label`, `changed_on`, `sent`, `replied`, `orders`, `delivered`, `replied_pct`,
  `median_reply_seconds`.
- `by_step[]`: `sequence`, `step`, `sent`, `replied`, `unsubscribed`, `orders`, `delivered`, `replied_pct`.
- `by_ad[]`: `name`, `chats`, `orders`, `delivered`.
- `versions[]`: `id`, `at`.
- `built_at`.

**Results** `data` on 202: `status` (`building` or `try_later`).

**Nav** `data`: `links[]` with `label`, `path`, `section` (string or null), `order`.

## What wasn't tested

- Anything live: no production, staging, live cache store, live MySQL version or real traffic.
- A real web server in front of PHP: proxy headers, repeated headers, HTTP/2 bodies, CORS preflight.
- The 3 s limit on MariaDB. The `SET STATEMENT` form is checked only as text; the local server is MySQL 8.0.42.
- Concurrency: tested with up to 8 local PHP processes on one sqlite file. The database cache store's `add` and
  `increment` were used as on the live database. The sqlite file used `BEGIN IMMEDIATE` to stand in for MySQL's
  row-lock wait.
- The Forbeast client (spec 075): the vectors above are the shared check.

## Open questions

None open. The nine questions asked before the build are answered under "Rulings".

## Process suggestions

- **Name the JSON keys in the spec.** A spec pair with a shared contract would be easier to build if the spec named every
  JSON key, including the `data` wrappers (`rows`, `next`, `links`). This time they were settled in the plan.
- **Ask for the day's row count with the spec.** The one-statement shape looked fine on paper, and it took the 1M-a-day
  test to show it was too slow for older days. Asking for the busiest day's row count when the spec is written would
  surface this earlier.

## Proposed tasks

- **Make staff `want()` stop writing without the lock** after its timeout (skip, as `wantIfRoom()` does). Small; closes
  the remaining way to lose a wanted entry.
- **A trusted-proxy list instead of `*` for the whole app.** This API's own limit now uses `REMOTE_ADDR` (second review
  fix 1); the app-wide setting touches every route's client IP and needs the live proxy layout first.

## Suggested next steps

1. Reviewer: compare the vectors with spec 075's tests, then run the security, spec and correctness reviews.
2. The before-launch checks above.
3. Release each line with the API off. Turn it on one site at a time with the owner's approval.

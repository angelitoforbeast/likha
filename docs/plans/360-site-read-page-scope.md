# Plan 360: signed site read takes a Page list, and a page-scoped mode

Plan only. No product code or test is written yet. Spec: `docs/specs/360-site-read-page-scope.md`. Code read at
`c0ea78b0` (Likha live). Incepxion live `origin/release/incx-b28` (`6a1141a0`) compared file by file (section 9).

Labels: **confirmed** = read in the code or computed. **likely** = follows from the code, one link not read.
**to measure** = decided by a test or a local run after go. **open** = needs an answer (section 11).

The repo has no `CLAUDE.md` (checked the worktree, the main checkout and the parent folders). I follow the brief's
rules and the conventions of specs 357 and 358.

## 1. Facts this plan stands on

| Fact | Label | Where |
|---|---|---|
| `chatbot_replies.page_id` is the Facebook Page id (the `meta_page_id`), not an internal id. It is written from the run's page id (`BotcakeOutbox::recordRow(int $pageId…)`, `ChatbotInboxController::send`, `BotcakeSendQueue`), which is the Botcake `page_id` setting. That same value is the key of `BotcakeChat::pageMap()`, and `GatewayPageValuesController::page()` looks up Forbeast's `{metaPageId}` in that map. No mapping through a pages table is needed | confirmed | migrations `2026_10_23_100000`, `BotcakeOutbox:223`, `BotcakeChat::pageMap`, `GatewayPageValuesController:167` |
| Column types: `chatbot_replies.page_id`, `chatbot_reply_tags.page_id`, `chatbot_events.page_id`, `chatbot_sequence_subscriptions.page_id` are `unsignedBigInteger`; `botcake_chats.page_id` is `string(64)` | confirmed | migrations |
| Every writer of the integer columns passes the id through a PHP `int`, so no stored value is above `PHP_INT_MAX` (19 digits) | confirmed | `recordRow(int $pageId)`, `(int) $pageId` in the inbox, `ChatbotEvents::store` |
| Indexes used: `chatbot_replies (page_id, sent_at)`, `sent_at`, PRIMARY; `chatbot_reply_tags (page_id, sent_at)`; `botcake_chats (page_id, received_at)`; `chatbot_events (type, created_at)` and `(page_id, psid, created_at)` | confirmed | migrations |
| The Results builder filters by **one** Page only (`filters()['page_id']`, digits). It has no list filter. Every section is built from day pieces (`ResultsPieces`) whose scope carries that one `page_id`, plus direct reads of orders and unsubscribes that also filter on it | confirmed | `ChatbotResults::filters/build/orders/bySequenceStep`, `ResultsPieces::main/base/readSends/readMessages/chatSets` |
| The builder is only the warm: `chatbot:results-warm` every minute, `withoutOverlapping(30)`, `onOneServer()`, its own lock, a 240 s budget per run, at most 3 wanted sets per run, oldest first; wanted entries older than 30 min are dropped; built pieces are kept | confirmed | `routes/console.php:125`, `ChatbotResultsWarm`, `ChatbotResults::warm` |
| The literal comma already canonicalises to `%2C` with the 357 signer; no signing change is needed (section 7) | confirmed | `SiteReadSigning::canonical`, vector below |
| No web server config (nginx, PHP-FPM) is in the repo. `Procfile` is the old Heroku Apache line; `deploy/` has only redis and supervisor files | confirmed | repo |
| Incepxion live has no difference in any file this patch touches | confirmed | section 9 |

## 2. Files

New:

| File | Job |
|---|---|
| `app/Services/SiteRead/PageList.php` | Parse and check the `pages` value (one function, used by the controller and by `ChatbotResults::filters`); its hash for the cursor and the logs' count |
| `tests/Feature/SiteRead/SiteReadPagesTest.php` | Format, MAX, scoped mode, logging |
| `tests/Feature/SiteRead/SiteReadRepliesScopedTest.php` | Replies with `pages`, cursor binding |
| `tests/Feature/SiteRead/SiteReadResultsScopedTest.php` | Results with `pages`, real builds of two Pages, queue limits |
| `tests/Feature/Chatblast/ChatbotResultsPageListTest.php` | The shared builder with a list; staff keys unchanged |

Changed (product):

| File | Change |
|---|---|
| `app/Services/SiteRead/SiteReadActors.php` | Parts may also be `<gateway>:*`. `read()` returns the exact pairs and the wildcard gateways |
| `app/Http/Middleware/SiteReadGuard.php` | Step 8: exact pair → `scope = site`; else the gateway's `*` → `scope = pages`; else 403. The page count in the log lines |
| `app/Http/Controllers/SiteReadController.php` | `pages` on Replies and Results; required when `scope = pages`; refused on Nav (already: any parameter → 422) |
| `app/Services/SiteRead/ReplyRows.php` | `page_id IN (…)` in both statements |
| `app/Services/SiteRead/ReplyCursor.php` | The cursor also carries the page-list hash (`p`); length cap 400 → 512 |
| `app/Services/SiteRead/ResultsRead.php` | The scoped filter set, its own queue limits, a fail-closed check that the set kept its list |
| `app/Services/Chatbot/ChatbotResults.php` | `filters()` gains `page_ids` (only when present, so every existing key stays the same); the builder reads a list; `wantIfRoom()` gains an optional room limit; `label()` logs the count only |
| `app/Services/Chatbot/ResultsPieces.php` | Piece scopes may carry `page_ids` (only when present); reads use `whereIn` |

Not changed: signing (`SiteReadSigning`), routes, `bootstrap/app.php`, staff controllers, migrations, seeders, roles,
nav rows, `GatewaySiteController` and the other gateway APIs. Question Q4 asks whether the warm's order may change.

## 3. The `pages` value and MAX

### 3.1 Format (shared with Forbeast 077)

After the one decode of the canonical query (357), `pages` must be:
- 1 to MAX ids joined by `,`, with no spaces and no empty part (so no leading, trailing or double comma);
- each id `^[1-9][0-9]{0,19}$`: digits only, no leading zero (so `0` is refused), at most 20 digits;
- **strictly ascending by numeric value** (so a duplicate is also refused). Because there are no leading zeros, this is
  compared as (length, then bytes), which is exact for 20-digit ids that don't fit a PHP int. 077 says "sorted"; this
  pins the order: numeric, not text (`99` before `100`). See Q6.

Anything else → 422 `filters`, before any read. A refused list is never echoed or logged; only a count is (section 6).

Ids above `PHP_INT_MAX` pass the format but are dropped before the integer-column queries: no stored row can carry
them (section 1). They stay in the Results key and in the `botcake_chats` string query, where they match nothing. If
the list is left with no id, Replies answers an empty page without a query, and Results is built normally (zeros).
That's the same answer as for a Page with no data, so it reveals nothing (decision 4).

**Bindings:** the integer columns are queried with PHP ints, `botcake_chats` with strings. On MySQL, comparing a
`BIGINT` column with string values goes through `DOUBLE`, which can't tell apart 16- and 17-digit ids above 2^53, so a
string binding could return another Page's rows. A test asserts the binding types from the query log.

### 3.2 MAX = 300, and its basis

**Superseded by amendment 360-1: MAX = 200.** The table below is the planning basis for 300; the result file has the
200 and its basis.

The list rides in the request line. The largest request is a Replies page with every parameter at its longest:

| Part | Bytes |
|---|---|
| `GET ` + path (31) + `?` + ` HTTP/1.1` | 45 |
| `date=2026-12-01` | 15 |
| `&status=skipped` | 15 |
| `&cursor=` + cursor (new cap 512; real ones about 380) | 520 |
| `&pages=` | 7 |
| 300 ids of 20 digits joined by `%2C` (300 × 20 + 299 × 3) | 6,897 |
| **Total** | **7,499** |

With real Facebook Page ids (15 to 16 digits) the ids take about 5,700 bytes and the line about 6,300.

The smallest common limit on this path is **8 KB for the request line**:
- nginx default `large_client_header_buffers 4 8k`: a request line longer than one 8 KB buffer gets 414;
- Apache default `LimitRequestLine 8190` (the old Procfile);
- PHP-FPM gets the query as FastCGI params, which have no limit this close; Laravel and Symfony have none.
- A CDN or load balancer in front, if any, is larger (Cloudflare 16 KB URL, AWS ALB 16 KB request line).

So 300 ids fit with about 690 bytes of margin at 20 digits, and about 1,900 at real lengths. 330 would be the hard
ceiling at 20 digits, so 300 is the largest round number with a margin.

**Not confirmed:** the live limits. No server config is in the repo, and I don't SSH. Please have these checked
read-only on both servers: `sudo nginx -T 2>/dev/null | grep -nE 'large_client_header_buffers|client_header_buffer_size'`,
and whether anything (Cloudflare, an ALB) sits in front. If any limit is below 8 KB, MAX drops to fit.

Side note: nginx's default access log writes the request line, so the list will be in the access log. Page ids
aren't secrets and the app never logs the list; changing the access log format is out of scope.

## 4. Who may read: the page-scoped mode

`site_read.actors` parts:
- `gateway:id` (today): exact pair, `^(forbeast|incepxionbot):[1-9][0-9]{0,18}$`;
- `gateway:*` (new): any actor of that gateway, page-scoped. Exactly one `*`, nothing else after the colon.

Missing or blank row → off (404). Any other part (`forbeast:**`, `*:*`, `forbeast:*1`, `forbeast:`, an empty part) →
malformed → 503 for every read, as today. A row with only exact pairs gives exactly today's behaviour.

Guard step 8 (actor), after the signature and nonce, unchanged in order:
1. exact pair `<matched gateway>:<actor>` listed → `scope = site` (may send `pages` or not);
2. else `<matched gateway>:*` listed → `scope = pages`;
3. else 403 `actor`, with nothing read (as today).

In the controller:
- Replies and Results with `scope = pages` and no `pages` parameter → 422 `filters`, before any read.
- Nav takes no parameters, so `pages` there → 422 (already true; a test is added). See Q1 for nav without `pages`
  for a `*` actor: I propose to allow it, because nav holds no Page data.

The actor id under `*` is trusted only as far as the gateway's signature; it decides nothing here except the per-actor
rate limit and the per-actor Results slots. Forbeast decides which Pages a person may see; this site only makes sure a
scoped request gets nothing outside its list.

## 5. Replies

### 5.1 Query

The 357 two-statement shape, with the list added to both:
1. `SELECT MIN(id), MAX(id) FROM chatbot_replies WHERE page_id IN (…) AND sent_at >= ? AND sent_at < ?`: a covering
   range on `(page_id, sent_at)` over only the listed Pages' entries of the day. It can only give a range the same as or
   narrower than 357's.
2. `… WHERE id BETWEEN lo AND hi AND sent_at in the day AND page_id IN (…) [AND status = ?] [cursor window] ORDER BY id
   DESC LIMIT 101` on PRIMARY, reverse.

Both keep the per-statement 3 s hint and share the 3 s budget, as now.

**Bound:** statement 2 reads at most every row in `[lo, hi]`, a sub-range of the day, so a scoped request can't read
more than 357's measured worst case (the whole day range, 1.48 s total at 1M rows a day). The worst scoped case is a
sparse Page whose rows are spread over the whole day, asked with a status none of its rows has.

**Evidence (to measure)**, as in 357: a throwaway local MySQL 8.0 (`mysqld --initialize-insecure`, scratch folder,
localhost only), the repo's migrations, 4M made-up rows (1M a day for three days plus a spread month), 200 Pages with
uneven sizes (one big Page of 30%, a long tail), and 16-digit ids above 2^53 that differ only in the last digit.
`EXPLAIN ANALYZE` and timings, cold and warm, for:
- one big Page; one sparse Page spread over the day; the sparse Page with a status it doesn't have (worst case);
- 300 listed Pages; all Pages listed; a list of only unknown ids;
- paging deep into the day.
I also try 1.7M rows a day (the busiest figure in `ResultsPieces`' comment). If a scoped worst case goes over 3 s
while the same unscoped case doesn't, I stop and report; no index or migration is added.

**`too_slow`:** unchanged. A statement over the budget → 503 `too_slow`, no partial rows, next query normal. The filter
can only narrow the scanned range, so no request that passes today unscoped becomes `too_slow` scoped.

### 5.2 Cursor

- The scope gains `p`: lowercase hex SHA-256 of the canonical list (the validated `pages` string), or `""` without a
  list. `ReplyCursor::open` compares it like the other fields. A cursor with no `p` (issued before this change) is read
  as `""`, so it works without `pages` and is refused with any list.
- Result: a cursor from list A used with list B, from no list used with a list, or the other way round → 422.
- The payload grows by about 100 base64 characters. The length cap goes from 400 to 512 (payload regex `{1,440}`).
  The cursor stays bound to site, gateway, actor, date, status and expiry as before.

### 5.3 Rows

Unchanged fields and text rules. `page` stays the Page's name from `pageMap()`.

## 6. Logging (P2)

- The guard's accepted line (`site read`, also used for 422s) gains `pages`: the number of ids in the decoded value
  (count of comma parts, capped at MAX + 1), or null without the parameter.
- Refusal warnings after the signature (403 `actor`, 429 actor) gain the same count. Refusals before the signature (401,
  404, 405, 413, IP 429) have no trusted parameters and log no count.
- `ChatbotResults::label()` (the warm's log line) writes `pages N`, never the ids.
- Never logged: the list, any id from it, the hash.

## 7. Canonical query and the test vector

The 357 canonicaliser decodes once (RFC 3986) and re-encodes with `rawurlencode`, so `,` (not in the unreserved set)
always becomes `%2C`. **The literal-comma form is accepted and canonicalises the same way** (`%2C`, `%2c` and `,` all
give the same signed text); no code change. Forbeast still sends `%2C` as 077 says.

Root secret `test-root-secret`, `GET`, `/api/gateway/site/reads/replies`, raw query `pages=111%2C222&date=2026-12-01`,
timestamp `1764547200`, nonce `00112233445566778899aabbccddeeff`, actor `42`, empty body:

| Value | Hex / text |
|---|---|
| Canonical query | `date=2026-12-01&pages=111%2C222` |
| K | `3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946` |
| Body SHA-256 | `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| Signed text (LF between lines, none at the end) | `v1` / `GET` / `/api/gateway/site/reads/replies` / `date=2026-12-01&pages=111%2C222` / `1764547200` / `00112233445566778899aabbccddeeff` / `42` / `e3b0c442…b855` |
| SHA-256 of the signed text | `f4a10c0e973d8970adafa6e9e6da888a9dcb039d67ce680a10cab893c16f3a4e` |
| Signature | `b5c42ac4e1fb017fef82bfbd3ee3a5d3a4fa6da5f3a8b9e73f9c0f323d2adf08` |

Computed three ways, all equal:
1. the repo's own `SiteReadSigning` (PHP 8.4 `hash_hmac`);
2. a separate Node `crypto` script with its own byte-level decode, encode and sort;
3. `openssl dgst -sha256 -hmac` for K, and `-mac HMAC -macopt hexkey:K` over the signed text written to a file.

The Node script also reproduces 357's main vector (`9a353a00…8626`), so it's a sound second implementation.
`pages=111,222&date=2026-12-01` and `pages=111%2c222&date=2026-12-01` give the same canonical query and signature.

The vector's clock is 2025-12-01 UTC, so its `date` is in the future there, and `111,222` is a valid list. As in
357, the vector test checks the signer's values and that the full request passes the guard and stops at 422 `filters`
for the future date.

## 8. Results

### 8.1 Can the builder filter by Page?

By one Page, yes; by a list, no (section 1). But every place that filters by the one Page can take a list instead:
the piece reads (`readSends`, `readMessages`, `chatSets`, `readBotfield`), the orders query and the unsubscribe query.
Every combine step already works over many pieces and many Pages (per-Page sums and per-Page customer sets in
`pageCounts`/`chatCount`, summed counts in `byMessage`/`bySequenceStep`, set unions in `byAd`, newest-first merge in
`newestSeconds`). So a list costs a small, contained change, and it's bounded: one piece per day per filter set, each
reading only the listed Pages' rows through the same indexes the one-Page filter uses.

### 8.2 Approach (option A, recommended for this spec)

- `ChatbotResults::filters()` gains `page_ids`: the canonical list string, checked by the same `PageList` function. The
  key is added **only when a list is present**. So `requestId()` of every existing set (staff and 357's whole-site sets)
  hashes exactly the same JSON as today. A test pins `requestId(['from' => '2026-12-01', 'to' => '2026-12-07'])` and the
  default piece key to values computed at `c0ea78b0`.
- The filter set's key (`requestId`) therefore includes the list. That's the "page-list hash" of the spec.
- `ResultsPieces::main/base/flowVersion/botfield` carry `page_ids` (only when present) and read with
  `whereIn` (ints on `chatbot_replies`/`chatbot_reply_tags`, strings on `botcake_chats`). `orders()` and the
  unsubscribe read in `bySequenceStep` use the list too. A set has a list or one `page_id`, never both (the API never
  sends `page_id`).
- **Fail closed:** before `stored()`, `ResultsRead` checks that `ChatbotResults::filters($in)['page_ids']` equals the
  validated list. If they ever differ (for example a future change to `filters()` drops it), the answer is 503
  `unavailable`, never the whole-site copy. The same check runs in the builder: a set with `page_ids` whose pieces would
  be built without it throws, so a whole-site piece can't be saved under a scoped key.
- Sections: `funnel`, `by_via`, `by_page`, `by_message`, `by_step`, `by_ad` come only from the listed Pages' pieces,
  orders and unsubscribes. `versions` stays `[]` (no flow filter). Flow, botfield, sequence and ad names come only from
  groups found in those rows. The allowed-field list of 357 is unchanged.
- 202 `building`/`try_later` per filter set works as today; each list is its own set.

### 8.3 Cap

Per filter set, unchanged: one want per 60 s.

The 357 limit of 5 new sets per rolling hour stays as it is for whole-site sets. With many viewers, 5 an hour for
everyone would leave most of them on "try later", so scoped sets get their own limits (Q2 for the numbers):
- **New scoped sets per viewer:** 2 per rolling hour per gateway and actor (2 hour-long `Cache::add` slots, as 357).
- **New scoped work per site:** 200 piece-days per hour. A new set costs its number of days (7 for the default view,
  up to 92). Counted with `RateLimiter::increment(key, 3600, days)` (atomic; a fixed hour window).
- "New" = not on the wanted list **and no stored copy**. A set whose copy is old (over 15 min) is re-wanted without
  using a slot: its rebuild only redoes the pieces that are stale, which are today's, plus yesterday's and the day
  before's hourly (at most 3 piece-days of the listed Pages).
- **Room for staff:** a scoped set is added only while the wanted list has fewer than 40 of its 50 entries
  (`wantIfRoom(…, room: 40)`; the default stays 50, so 357's whole-site path is unchanged).
- Queueing never builds anything during the request, and the 3 s lock budget and the "busy → 503" rule are unchanged.

### 8.4 Worst-case builder load

The API never builds. The only builder is the warm: one process per site, one run at a time, at most 240 s of piece
work per run (plus the piece that crosses the budget), started every minute. **That ceiling doesn't change with any
cap:** at worst, one warm process runs back to back, which staff can already cause today with 50 wanted sets.

What the caps bound is the work admitted to that queue, and so how long staff sets wait and how much the cache grows:
- Admitted per hour, at most: 200 scoped piece-days of the listed Pages, plus refreshes (≤ 3 piece-days per set with a
  copy, at most one want per set per minute, only while there's room), plus 357's 5 whole-site sets (≤ 460 site-wide
  piece-days).
- A scoped piece-day costs at most a whole-site piece-day (same queries, restricted to the listed Pages' index ranges),
  and usually a small share of it. Live, a whole-site piece-day is about 24 hourly reads of ~0.5 s each for sends
  alone (amendment 278-3), plus tags and chats. **I can't measure the live cost**; the warm logs it (`built` seconds per
  set in its one line per run). Q3 asks to have a few of those lines read. Locally I'll measure a piece-day at 1M rows.
- Worst case: lists that cover every Page. Then 200 piece-days could take about 200 × (whole-site day cost) of warm
  time, which can be more than an hour. The queue then doesn't drain: the warm runs continuously (the existing
  ceiling), and entries drop after 30 min (pieces already built are kept). Staff's default view is still built first in
  every run (unchanged). Staff's other sets wait behind older scoped sets, unless the warm takes sets without a list
  first (Q4).
- Typical case: a viewer's few Pages are a few % of the rows, so a default 7-day view is 7 small piece-days, and 200
  piece-days an hour is about 28 new default views per hour.
- Cache: pieces of a list are kept like any other (9 days inside the default window, 1 day outside). Growth per hour is
  bounded by what the warm can build in an hour, not by the number of requests.

### 8.5 Options if A isn't wanted

- **B. Keep every section per Page in the whole-site pieces** (messages, steps, ads and reply seconds per Page; today
  only sends and chats are). Every list is then assembled from the one set of pieces the warm already builds for the
  default view: no extra reads of `chatbot_replies`, shared by every viewer. It scales best, but it changes the staff
  piece format (a piece version bump, so every piece is rebuilt once after deploy), makes pieces larger (reply seconds
  per Page), and touches every combine step that staff use. A later spec if viewers grow.
- **C. Compose a list from one-Page pieces** (the scope staff already use for the Page filter). Shared across viewers
  per Page, but the cost is Pages × days pieces per set (300 × 92 at worst), so it doesn't stay bounded.
- **D. Never queue scoped sets** (357's option b): only copies that already exist are read. A list would almost never
  have one, so scoped Results would be "try later". Not useful.

None of them falls back to whole-site numbers.

## 9. Incepxion

`git diff c0ea78b0 origin/release/incx-b28` over every file this patch reads or changes
(`app/Services/SiteRead/*`, `SiteReadGuard`, `SiteReadController`, `ChatbotResults`, `ResultsPieces`,
`ChatbotResultsController`, `ChatbotResultsWarm`, `BotcakeChat`, `Gateways`, `ForbeastSite`, `routes/api.php`,
`bootstrap/app.php`, `app/Models`, `config`, `database/migrations`, `tests/Feature/SiteRead`): **no difference**.

The lines differ elsewhere (53 files): encode-wait and order-missing are on Likha only (`ChatbotSequences`,
`FlowEngine`, `OrderEncode/*`), the live sound and layout nav (`layout.blade.php`), J&T queues and config. None is read
by Replies, Results or this patch. Nav and roles differ between the sites, and nothing here touches them.

So the patch should cherry-pick onto `6a1141a0` as is. After the Likha build passes, I'll check it in a scratch branch
from `6a1141a0` and run the SiteRead and staff Results tests there. Not pushed; the release is separate.

## 10. Tests (written first after go)

| Case | Tests |
|---|---|
| P1 Replies scoped | only rows of the listed Pages (three Pages seeded, two asked); paging 250 rows of the listed Pages among other Pages' rows keeps the filter on every page; cursor from list A with list B, from no list with a list, from a list with none → 422 and no `chatbot_replies` query; `status` with `pages`; empty value, `pages=`, trailing, leading and double comma, a space → 422; leading zero, `0`, non-digit, 21 digits, duplicate, unsorted (including `100,99`), 301 ids → 422; 300 ids of 20 digits pass; an id above `PHP_INT_MAX` and an unknown id are ignored and the answer equals that without them; bindings are ints (query log); a 16-digit and 17-digit id pair above 2^53 that differ in the last digit return only their own rows |
| P1 Results scoped | two Pages with known sends, chats, tags, orders, deliveries, sequence steps, unsubscribes and ads; a real warm build for one Page; every section's numbers equal the one-Page expectation, and planted marker numbers, names and ad names of the other Page appear nowhere in the body; the list's key differs from the whole-site key and the one-Page key; a set whose `page_ids` was lost → 503, never the whole-site copy; 202 `building` and `try_later` per list; scoped caps (per actor, piece-days per hour, room 40, an old copy re-wanted without a slot) |
| P1 Page-scoped mode | `forbeast:*` row: an actor that isn't listed reads with `pages`, gets 422 without; `forbeast:28` only: actor 29 → 403 with no read; `forbeast:*,forbeast:28`: 28 may read without `pages`; malformed parts (`forbeast:**`, `*:*`, `forbeast:*1`, `forbeast:`, `,forbeast:*`) → 503; no row → 404; `incepxionbot:*` doesn't open `forbeast` |
| Nav | `pages` → 422; nav for a `*` actor without parameters (per Q1) |
| P1 Unchanged | every existing SiteRead test, the samples test (`SiteReadSamplesTest`) and the staff Results tests unchanged; staff `requestId` and piece keys pinned to `c0ea78b0` values; the 357 vector tests plus the 360 vector |
| P2 Logging | a `Log` spy: refusal and accepted lines carry `pages` as a count; the planted ids, the list and its hash never appear |
| Vector | the 360 vector: canonical query, K, text hash and signature; the `,` and `%2c` forms give the same signature |

Full suite before and after, run per test folder with JUnit output, failure lists compared.

**Base numbers (`c0ea78b0`, before any change):** run per test folder (`tests/Unit`, each `tests/Feature/*` folder,
`ExampleTest`), PHP 8.4.16, `memory_limit=-1`, JUnit parsed: **8,672 tests, 3 failures, 0 errors, 23 skipped**. The
three failures are the known ones: `ExampleTest::test_the_application_returns_a_successful_response`,
`Item\ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`,
`OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_… with data set "/owner/private"`.

## 11. Questions (please answer with the go)

- **Q1 Nav for `*` actors.** Decision 2 makes `pages` required, and decision 5 refuses `pages` on nav, so read
  together a `*` actor could never use nav. I propose: nav needs no `pages` for any actor (it holds no Page data).
  Or refuse nav to `*` actors (403 `actor`)?
- **Q2 Results caps.** Scoped sets: 2 new per actor per hour, 200 piece-days per hour site-wide, room 40 of 50, old
  copies re-wanted without a slot. OK, or other numbers?
- **Q3 Live warm cost.** Can someone read, read-only, a few `chatbot:results-warm` log lines on each server (the
  seconds per build)? That turns section 8.4's worst case into minutes.
- **Q4 Warm order.** Let the warm take wanted sets without a list (staff, whole-site) before scoped ones? Two lines in
  `warm()`. Without it, staff's non-default sets can wait behind older scoped sets when the queue is full.
- **Q5 Staff URL.** Because `filters()` reads the request, a staff user could type `?page_ids=1,2` into
  `/chatbot/results` and get a multi-Page view. They can already see every Page there, so nothing new is exposed, and
  it queues like any staff filter. This is an exception to "nothing changes for staff". Accept it, or strip `page_ids`
  in `ChatbotResultsController` (a one-line change to a staff controller)?
- **Q6 Sort order for 077.** Strictly ascending by numeric value, no duplicates. 077 says "sorted"; please make it say
  numeric.
- **Q7 Rate limit per address.** All page-scoped viewers come from Forbeast's server, so they share 357's 60 requests a
  minute per address (each Replies page is one request). Keep it for this spec, or raise it?
- **Q8 Live request-line limits** (section 3.2): please have them checked read-only.

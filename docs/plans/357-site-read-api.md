# Plan 357: signed read API for Replies, Results and nav

Numbered 354 while drafted; renamed to 357 because 354 was already taken on main.

Plan only. No product code or test is written yet. Spec: `docs/specs/357-site-read-api.md`. Code read at `3b62b709`
(Likha live). Incepxion `7e5d0058` is checked file by file after the build (section 12).

Labels: **confirmed** = read in the code. **likely** = follows from the code, one link not read. **to measure** = decided
by a test or a local run after go.

## 1. Files

New (all product code for this spec lives here, apart from the shared changes below):

| File | Job |
|---|---|
| `app/Http/Middleware/SiteReadGuard.php` | Checks 1 to 10 of section 2, in order. Puts the gateway, actor, K and the decoded query on the request |
| `app/Http/Controllers/SiteReadController.php` | `replies`, `results`, `nav`: parameters (check 10) and the read (check 11), envelope, 1 MiB check, log line |
| `app/Services/SiteRead/SiteReadSigning.php` | Canonical query, K, signed text, signature, cursor key |
| `app/Services/SiteRead/SiteIdentity.php` | This site's key (`likha`, `incepxion` or null) |
| `app/Services/SiteRead/SiteReadActors.php` | Reads and parses the `site_read.actors` row |
| `app/Services/SiteRead/SiteReadResponse.php` | The success and error envelopes, `Cache-Control: no-store`, JSON flags |
| `app/Services/SiteRead/ReplyRows.php` | The read-only Replies query (named columns, 3 s limit, cursor) |
| `app/Services/SiteRead/ReplyText.php` | `text` and `text_cut` from the stored content (section 6.5 to 6.7) |
| `app/Services/SiteRead/ReplyError.php` | `error_reason`, `error_http`, `error_code` (section 6.8) |
| `app/Services/SiteRead/ReplyCursor.php` | The signed, opaque cursor |
| `app/Services/SiteRead/ResultsRead.php` | Stored copy only, the queueing limits, the allowed-field list |
| `app/Services/SiteRead/NavRead.php` | Active nav rows, path check, allowed fields |
| `tests/Feature/SiteRead/*.php` | One file per area (section 11) |

Shared code changed (each with its own test):

| File | Change | Why |
|---|---|---|
| `routes/api.php` | Three `Route::any('/gateway/site/reads/{replies,results,nav}')` lines with `SiteReadGuard` | `any`, so POST, PUT, PATCH, DELETE, HEAD and OPTIONS reach the guard and get the 405 envelope instead of the framework's own 405 |
| `app/Services/Chatbot/ChatbotResults.php` | `requestId()` private → public static (no other change to it). New public `wantIfRoom()` (section 7.3) | Option (a). `want()`, `stored()`, `warm()` and the staff controller are unchanged |
| `bootstrap/app.php` | `PostTooLargeException` on the three read paths renders the API's own answer (405 for a wrong method, else 413 `body`) | `ValidatePostSize` refuses a body over `post_max_size` before routing, in the framework's format. **Changed during the build:** the planned `TrimStrings` / `ConvertEmptyStringsToNull` skips were dropped, because Laravel's `Request::capture()` (`createFromBase`) already decodes a JSON-typed body before any middleware runs, so skipping them would not keep the body unread. The API code never reads the body and decides on its headers alone |

Not changed: `GatewaySiteController` and its signing, `GatewayEventController`, `GatewayPageValuesController`,
`ChatbotTabsController`, `ChatbotResultsController`, `ForbeastSite`, `Gateways`, any staff controller, migration, seeder,
role, access mode or nav row.

## 2. Routes and order of checks

`Route::any` on `/api/gateway/site/reads/replies`, `/results`, `/nav` in `routes/api.php` (the `api` group: no session, no
cookies, no CSRF; confirmed in `bootstrap/app.php`, which adds nothing to that group). One middleware, `SiteReadGuard`,
runs these steps in this order. Each step reads nothing past it, and nothing is written before step 6 passes except the
two rate-limit counters.

| # | Check | Refusal | Writes |
|---|---|---|---|
| 1 | Method is exactly `GET` (HEAD, OPTIONS and the rest refused) | 405 `method` | none |
| 2 | Per IP: 60 a minute. `RateLimiter::hit()` first, then compare the returned count, so two requests at the same moment can't both pass at 60 (the cache increment is atomic) | 429 `slow_down` | IP counter only |
| 3 | Feature on: the `site_read.actors` row read now (no cache, so no write before the signature). Missing or blank → off. Malformed → unavailable. Then the site identity (section 4): unknown → unavailable | 404 `not_enabled`; 503 `unavailable` | none |
| 4 | Empty body: no `Transfer-Encoding` header and `Content-Length` missing or `0`. Checked on the headers only; the body stream is never opened | 413 `body` | none |
| 5 | Headers: each of the 5 `X-Site-Read-*` present exactly once and well formed; `|now − timestamp| ≤ 60` | 401 `refused` | none |
| 6 | Signature: raw path is exactly one of the three paths; canonical query valid; exactly one linked gateway's K matches (constant time) | 401 `refused` | none |
| 7 | Nonce: one `Cache::add()` of `site-read:nonce:v1:<site>:<gateway>:<nonce>`, 180 s. `false` → seen. Exception → 503 | 401 `refused`; 503 `unavailable` | the nonce |
| 8 | Actor: the pair `<gateway>:<actor>` is in the row read at step 3 | 403 `actor` | none |
| 9 | Per gateway and actor: 30 a minute, `hit()` then compare | 429 `slow_down` | that counter |
| 10 | Parameters (controller): section 6.1, 7.1, 8.1 | 422 `filters` | none |
| 11 | The read | 503 `unavailable`, `too_slow`, `too_large` | Results queue only (section 7) |

- Every response, errors included, is `application/json` with `Cache-Control: no-store`. Symfony appends `, private` to a
  Cache-Control without public/private, so the header will read `no-store, private`; tests assert `no-store` is present.
  If the reviewer wants the bare value, the response sets it with the `private` directive removed after `prepare()`.
- Every 401 is the same body `{"v":1,"error":"refused"}` with the same headers.
- Any exception in steps 3 to 11 becomes 503 `unavailable` with nothing from the exception in the body (section 9 for logs).
- **CORS preflight:** the framework's global `HandleCors` (default paths `api/*`; this repo has no `config/cors.php`)
  answers an `OPTIONS` that carries `Origin` and `Access-Control-Request-Method` with 204 before routing. It reads
  nothing and returns no data. A plain `OPTIONS` reaches the guard and gets 405. See ruling question Q6.

## 3. Signing and the nonce store

- **Root secret:** `ForbeastSite::secret($gateway)` for each of `Gateways::ALL` (confirmed: it returns `''` unless the
  gateway has site key, site secret and URL). A gateway with `''` is skipped; with none left, every request gets 401.
- **K** = `hash_hmac('sha256', 'forbeast-site-read-v1', $root, true)` (32 raw bytes). The root secret is never used to
  verify anything else here, and nothing here touches `GatewaySiteController`'s `X-Gateway-*` signing.
- **Raw path and query:** from `$request->getRequestUri()` (Symfony's raw request URI, path plus raw query, no decoding),
  split on the first `?`. Laravel's parsed `query()` is never used: `+` would become a space and `a[]` an array.
  The parameters the controller sees come only from the canonical decoder.
- **Canonical query** (one function, used by the verifier and the tests): split on `&`; reject an empty part, a part
  without `=`, an empty name; decode each name and value once (`%` must be followed by two hex digits, either case; `+`
  stays `+`); reject invalid UTF-8, a name with `[` or `]`, a duplicate decoded name; encode with `rawurlencode` (RFC 3986
  unreserved set, uppercase hex); sort by encoded name with `strcmp`; join. Empty raw query → empty line.
- **Signed text:** `v1`, `GET`, raw path, canonical query, timestamp, nonce, actor, `sha256('')`, joined with `\n`, no
  final `\n`. Signature: `hash_hmac('sha256', text, K)`, compared with `hash_equals` against every linked gateway's value
  (all are computed, no early exit). Exactly one match identifies the gateway.
- **Header formats:** version `1`; timestamp `^\d{1,12}$`; nonce `^[0-9a-f]{32}$`; actor `^[1-9]\d{0,18}$` (see Q5);
  signature `^v1=[0-9a-f]{64}$`. A header sent twice (Symfony keeps every value) → 401.
- **Nonce store:** the default cache store (`config/cache.php`: `database`; its `add()` is one insert on the `cache`
  table's primary key, so two web servers on one database can't both add the same key; **likely**: the live store name is
  a before-launch check). Key `site-read:nonce:v1:<site>:<gateway>:<nonce>`, 180 s, written only after step 6.
- **Test vectors** (computed twice, independently: PHP `hash_hmac` with my own canonicaliser, and Node `crypto` with a
  separate byte-level canonicaliser; `openssl dgst -hmac` agrees on K). Root secret `test-root-secret`, `GET`,
  `/api/gateway/site/reads/replies`, timestamp `1764547200`, nonce `00112233445566778899aabbccddeeff`, actor `42`, empty body:

  | Raw query | Canonical query | SHA-256 of the signed text | Signature |
  |---|---|---|---|
  | `status=sent&date=2026-12-01` | `date=2026-12-01&status=sent` | `5ab18735debcf50ff4388f8ac231b1feedbf46d297d8f0bdebea799adf84e9ce` | `9a353a00d833e135bcf4bb2fab05f5ff3383556aa5a91ea5bebb35c3c8758626` |
  | (empty) | (empty) | `a24cde8edf2ae35b585b2ee98087d9d14ab3270102c824ea0a6c2dd4ffb997d8` | `52b6be56f4563a46c696bdbcf3f238e3495d06f3dc720dd2bca09e6380c3e0a5` |
  | `date=2026-12-01&status=%C3%B1` | `date=2026-12-01&status=%C3%B1` | `a0eeebff20531fe69e87fadae32931706990ec1474be0f24c9f82cef86aeb05e` | `cb0fcb7ea556ea0f7a025340ef962e935005807a74c5f087e5e6c65abf65919a` |
  | `date=2026-12-01&status=%c3%b1` | `date=2026-12-01&status=%C3%B1` | same as the row above | same as the row above |
  | `date=2026-12-01&status=%2B` | `date=2026-12-01&status=%2B` | `13ff712d092e653979a2a4bab6d3fa705c1503f3f4c2d686ae7df59f3b3fbe8a` | `1a61fdd97f7de2937fe468dd1360d2ba58fcd7ba9ad39d9cd12badb2d2714cfe` |
  | `date=2026-12-01&status=+` | `date=2026-12-01&status=%2B` | same as the `%2B` row | same as the `%2B` row |

  K = `3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946`.
  Signed text of the main vector (LF between lines):
  `v1` / `GET` / `/api/gateway/site/reads/replies` / `date=2026-12-01&status=sent` / `1764547200` /
  `00112233445566778899aabbccddeeff` / `42` / `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.
  Note: the clock of the vector is 2025-12-01 00:00 UTC, so its `date` is in the future there. The vector test checks the
  signer's values and that the full request passes steps 5 to 9 and stops at 422 `filters`.

## 4. Site identity

No constant exists (confirmed). `ForbeastSite::self()` guesses (any host without "incepxion" is likha), so it isn't
strict enough for "unknown → 503". New `SiteIdentity::current()`: the host of `config('app.url')`, lowercased, matched
exactly against `likhaaitech.com`, `www.likhaaitech.com` → `likha` and `incepxion.pro`, `www.incepxion.pro` → `incepxion`
(the hosts this repo already uses). Anything else, including localhost, → null → 503 `unavailable`. Never from the
request. Tests set `app.url`. Before launch: the live `APP_URL` host of each line is in this list (name only). See Q1.

## 5. The actors row

`AppSetting` row `site_read.actors` (`app_settings.key` is unique, `value` text; confirmed). Read on every request with
one `where key = ?` (no cache, so nothing is written before the signature). Parsing:

- Missing row, null, or only whitespace → off (404).
- Otherwise split on `,`; trim spaces around each part; each part must match `^(forbeast|incepxionbot):[1-9]\d{0,18}$`
  (gateway names from `Gateways::ALL`). An empty part (`a,,b`, trailing comma) or any other text → malformed → 503 for
  every read. Repeated pairs are allowed.
- Allowed only when the exact pair `<matched gateway>:<signed actor>` is listed (step 8).
- To turn on (not done by me): `INSERT INTO app_settings (`key`, `value`, created_at, updated_at) VALUES
  ('site_read.actors', '<gateway>:<forbeast user id>', NOW(), NOW());`. Off: `DELETE FROM app_settings WHERE `key` =
  'site_read.actors';` (or set it to ''). The gateway is the one whose site secret Forbeast's client uses (spec 075 runs
  on incepxionbot.com, so likely `incepxionbot`; a before-launch check).

## 6. Replies

### 6.1 Parameters

Only `date` (required; `^\d{4}-\d{2}-\d{2}$`, `checkdate`, not after today in Manila), `status` (optional; `sent`,
`failed`, `skipped`) and `cursor` (optional). Any other name, a missing date, an empty value → 422, before any read.

### 6.2 Time column (confirmed)

- Column `sent_at` (`timestamp`), written by `BotcakeOutbox::recordRow` and `ChatbotInboxController::send` as `now()`;
  `config/app.php` timezone is `Asia/Manila`, so the stored value is Manila wall time. `SendStatus` never changes it.
- Staff `repliesData`: `Carbon::parse($date, 'Asia/Manila')->startOfDay()->timezone(config('app.timezone'))`, then
  `sent_at >= day AND sent_at < day + 1`. The API uses the same expression, so the same rows.
- `time` = `sent_at` read as Manila time, formatted `Y-m-d\TH:i:sP` (`+08:00`).
- Tests: rows at `2026-12-01 23:59:59` and `2026-12-02 00:00:00` as stored; date 12-01 returns only the first, 12-02 only
  the second; on MySQL the same in the local run (section 6.9).

### 6.3 Query

Query builder, read-only, explicit columns: `id, page_id, psid, kind, status, via, route, content, error,
sent_at` (`via` and `route` only when `ChatbotReply::hasVia()` / `hasRoute()`). `id` is kept for paging only and never
returned. Two statements (built after measuring, see "Index" below):
1. `SELECT MIN(id), MAX(id) FROM chatbot_replies WHERE sent_at >= ? AND sent_at < ?` (a covering index read; exact,
   since every row of the day has an id between the two).
2. `… WHERE id BETWEEN lo AND hi AND sent_at >= ? AND sent_at < ? [AND status = ?] [AND id <= upper AND id < last]
   ORDER BY id DESC LIMIT 101` (a primary-key range read inside the day).
101 read, 100 returned, `next` from the 100th row's id. `ChatbotTabsController` is not touched.

- **3 s limit, this statement only:** MySQL → optimizer hint `SELECT /*+ MAX_EXECUTION_TIME(3000) */ …` (per
  statement; no session variable, so the next query keeps its usual limit). MariaDB (detected by `VERSION()`, as
  `ChatbotResultsWarm::guard()` does) → `SET STATEMENT max_statement_time=3 FOR SELECT …`, also one statement. Other
  drivers (sqlite in tests): no limit. Timeout error codes 3024 / 1317 (MySQL, as `Inbox` uses) and 1969 (MariaDB) →
  503 `too_slow`, no rows.
- **Index (to measure):** existing indexes `(page_id, sent_at)`, `sent_at`, `(chat_id, kind, status, sent_at)` and
  PRIMARY. Candidates, each with `EXPLAIN ANALYZE` on local MySQL 8.0 (a throwaway `mysqld --initialize-insecure` in my
  scratch folder, localhost only, as earlier specs did): (1) the plain query; (2) `FORCE INDEX` on `sent_at`; (3) ids first
  from the `sent_at` index alone (it holds `id`), then the 101 rows by id. Made-up data: a busy day of N rows plus older and
  newer days, every status, a few % failed. The worst case is a status filter on a past day. If no candidate stays under
  3 s with a cold buffer pool at the agreed N, I stop and report (no index, no migration). See Q3 for N.
  **Measured** (1M rows a day, 4M in all): the plain query walks PRIMARY down from the newest row of the table, about
  1 s per million newer rows (2.2 s for a day two days back, so too slow for older days). The two statements above take
  0.36 to 0.51 s on any day, and 1.5 s in the worst case (a status no row of the day has). Both share the 3 s budget:
  each carries the time left. Evidence in the result.

### 6.4 Cursor

`base64url(json{v,s,g,a,d,st,u,l,e})` + `.` + `hex(HMAC-SHA256(Kc, payload))`, with `Kc = HMAC-SHA256(K, "cursor-v1")`
(K of the gateway that signed). Fields: site, gateway, actor, date, status (`""` for none), upper id (first page's top
id), last id, expiry (`now + 900`). Checks: length ≤ 400, format, MAC (`hash_equals`), each field equal to this request,
`now < e ≤ now + 900`, `0 < l ≤ u`. Any failure → 422 `filters`, before the query. `next` is null on the last page.

### 6.5 Fields of a row (exactly these 10)

| Field | Type | Null | Source | Max JSON bytes |
|---|---|---|---|---|
| `time` | string | no | `sent_at`, `+08:00` | 25 |
| `page` | string | no | `BotcakeChat::pageMap()[page_id]` (`page_settings.page_name`, a staff label, `string(255)`), else `Page <id>` | 255 × 6 = 1,530 |
| `kind` | string | no | `send`, `manual`, `sheet` (the only kinds written; confirmed). Any other stored value → `other` (Q4) | 6 |
| `status` | string | no | `sent`, `failed`, `skipped`, and `partial` (written by `SendStatus`; confirmed). Q4 | 7 |
| `via_label` | string | yes | The staff screen's label: `Gateways::routeLabel(route)` when via is forbeast on a non-default route, else `Botcake` / `Forbeast` / `Incepxionbot`; null when via is null. Built from config keys only (`^[a-z0-9_-]{1,30}$`) | 30 |
| `text` | string | no | section 6.6 | 1,000 × 6 = 6,000 |
| `text_cut` | bool | no | section 6.6 | 5 |
| `error_reason` | string | yes | section 6.8 | 20 |
| `error_http` | int | yes | section 6.8 | 3 |
| `error_code` | int | yes | section 6.8 | 5 |

`page`, `kind`, `status` and `via_label` hold no customer data (page names are staff labels; the rest are fixed values or
config keys). Not returned in any form: id, psid, chat_id, flow, node, user, content, summary, error text, raw, http
column, tags, ad, client_ref, links, images, sheet values, sender names.

**Size:** names and punctuation ≈ 140 bytes; other values ≤ 1,611; total ≤ 1,751 per row before `text`, under the
2,500 the spec allows. 100 rows ≤ 100 × (6,000 + 2,500) = 850,000 bytes, plus the envelope (< 600 with the cursor). The
final JSON is still measured (`strlen`) and > 1,048,576 → 503 `too_large`, nothing partial.

### 6.6 Text (stored format, confirmed)

- `send` and `manual`: `content` is a JSON list of messages, each `{"type":"text","text":…}` or `{"type":"image","url":…}`,
  plus optional `buttons`, `quick_replies`, `ai_text`, `text_cut`, `left_out`, `cut` and via markers
  (`FlowEngine::306,310,601`, `ChatbotInboxController::196-197`, `BotcakeOutbox::leftOut`). Matches the spec.
- `sheet`: `{"sheet","tab","row"}` (`BotcakeOutbox::168`, `FlowEngine::683,730,749`). Matches the spec.
- The raw `content` string is decoded with `json_decode` in a try block (invalid JSON or a lone surrogate → content
  missing).

Steps:
1. `sheet` → `[Sheet row]`. Unknown kind, or content missing, empty or not a list → `[Message not shown]`. Done.
2. First 20 items (more → `text_cut`). Each: an array with string keys, `type` missing or `text`, `text` a string,
   valid UTF-8, ≤ 5,000 characters → its text. `type` `image` → `[Image]`. Anything else (too long → also `text_cut`)
   → `[Message not shown]`. No other key is read.
3. Join with `\n`.
4. Remove `\p{Cc}` except `\n` and `\t` (so `\r`, NUL, DEL, C1 go).
5. IDs (6.7).
6. Links: `(?i)(?:https?://|www\.|m\.me/)\S*` → `[link]`.
7. IDs again on the result.
8. Cut to 1,000 characters (code points): walk extended grapheme clusters (`\X`) and the labels as single tokens, keep
   whole ones while the total stays ≤ 1,000, so no character, combining sequence or label is split. Cut → `text_cut`.
9. Any `preg_*` returning null, or any exception in 1 to 8 → the whole `text` is `[Message not shown]`; the request goes on.

Encoding: `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`; no `INVALID_UTF8_*` or
`PARTIAL_OUTPUT` flags. Every text is valid UTF-8 by step 2, so an encode error can only mean a bug → 503.

### 6.7 Removing the row's own IDs

- ID: the row's `psid` only. **`chat_id` here is `botcake_chats.id`, an internal row number, not a customer
  identifier** (confirmed: `FlowRun::83`, `unsignedBigInteger`), so it is not selected and not masked: masking short
  numbers would damage prices and quantities in the text (ruling on Q2). The "joined chat ID" rule has nothing to apply to.
- A psid that is null or empty is skipped. A psid shorter than 6 characters, `0` included, → the row's text is
  `[Message not shown]` (the spec's rule; an earlier draft skipped `0`).
- One pattern per ID, built from its characters: each character may appear as itself, `%HH`, or `%25HH` (hex either
  case); for an all-digit ID, any run of `[ \-._\n]` may sit between two digits. No word boundaries. Replacement
  `[hidden ID]`, on the joined text (step 5) so a split across items or across removed control characters is caught.
- What this doesn't do (written in the result too): part of an ID, another customer's ID, an ID written with other
  separators, in words, in other encodings (HTML entities, base64), and links written another way can stay. Names, phone
  numbers and addresses are not touched. The text is not proven safe.

### 6.8 error_reason, error_http, error_code

Every writer of `chatbot_replies.error` (8 creators + the `SendStatus` rewrite; grep list in the result), its template
and the pattern. Patterns are tried in this order; the first that matches wins. `s` = the stored error.

| Reason | Writer (template) | Pattern on `s` | error_http | error_code |
|---|---|---|---|---|
| null | any row with null or `''` | — | null | null |
| `replies_off` | `BotcakeOutbox::SWITCHED_OFF` (send, sheet, pools) | `^Replies are switched off$` | null | null |
| `no_token` | `BotcakeOutbox::NO_TOKEN` (`BotcakeProvider`, pools) | `^The page has no Botcake token\.$` | null | null |
| `gateway_not_set_up` | `GatewayProvider::notSetUp()` | whole sentence: `^Forbeast is not set up \(GATEWAY_URL is empty, or no Forbeast token and no GATEWAY_KEY\)\.$` or `^Incepxionbot is not set up \(INCEPXIONBOT_URL is empty, or no Incepxionbot token and no INCEPXIONBOT_KEY\)\.$` | null | null |
| `app_not_connected` | `GatewayProvider::outcome` 409 | `^This page is not connected to the [a-z0-9_-]{1,30} Meta app on the gateway \(HTTP 409\)$` | 409 | null |
| `customer_unreachable` | `CustomerReach::skipReason()` | `^Customer can't be reached \(#(\d{1,5})\) since \d{4}-\d{2}-\d{2} \d{2}:\d{2}$` | null | the `(#n)` |
| `gateway_held` | `SendStatus` (`Forbeast could not send: "held: …"`), `GatewayProvider::outcome` (`Gateway said "held: …" (HTTP n)`) | `^Forbeast (?:could not send\|sent \d+ of \d+): "held: [a-z_]{1,40}"` or `^Gateway said "held: [a-z_]{1,40}"` | the trailing app `(HTTP n)` when present | null |
| `gateway_no_answer` | `GatewayProvider::outcome` http 0, `BotcakeSendQueue::noAnswer('gateway')` | `^Gateway did not answer \(HTTP 0\)(?: · .*)?$` (the ` · cURL…` tail is never returned) | 0 | null |
| `gateway_refused` | `GatewayProvider::outcome` (`Gateway said "<provider>" (HTTP n)`, `Gateway refused it (HTTP n)`), `SendStatus` (`Forbeast could not send…`, `Forbeast sent n of m…`) | `^Gateway said ".*" \(HTTP (\d+)\)$` (dot matches all), `^Gateway refused it \(HTTP (\d+)\)$`, `^Forbeast (?:could not send\|sent \d+ of \d+)(?:: ".*")?(?: \(#\d+\))?(?: subcode \d+)?$` | the trailing app `(HTTP n)`; `SendStatus` rows have none → null | first `(#n)`, 1 to 5 digits |
| `botcake_refused` | `BotcakeOutbox::outcome` (`Botcake said "<provider>" (HTTP n)`, `Botcake refused it (HTTP n)`), also via `ImageFlow::after` and the failover | `^Botcake said ".*" \(HTTP (\d+)\)$`, `^Botcake refused it \(HTTP (\d+)\)$` | the trailing app `(HTTP n)` | first `(#n)`, 1 to 5 digits |
| `google_refused` | `BotcakeOutbox::appendRow` (`Google refused the row: <exception>`) | `^Google refused the row: ` | null | null |
| `unknown` | everything else, including `Botcake did not answer (HTTP 0)`, `The bot was paused before the send went out`, `The send pool did not send it in time`, `Error: <exception>` (Q7) | — | null | null |

- `error_http` comes only from the `(HTTP n)` at the very end of `s` (after the closing quote; provider text is cut to
  150 characters and `error` to 255, so that suffix is never cut off), and only for the rows above. It is returned only
  when it is `0` or `100`–`599`; else null. An `(HTTP n)` inside the quotes is never read.
- `error_code` is only `(#n)` with 1 to 5 digits, the first `(#…)` in `s`, only for `customer_unreachable`,
  `botcake_refused`, `gateway_refused`. `(#123456)` → null (the first `(#…)` is not valid, so no later one is used).
- Gateway "unreachable" answers (`Forbeast could not send: "unreachable: window_closed"`) fall under `gateway_refused`
  as written; Q7 asks whether they should be `customer_unreachable`.
- Nothing else from `s` is returned or logged.

### 6.9 Time and size evidence

Local MySQL: `EXPLAIN ANALYZE` of each candidate, timings cold and warm, the 3 s hint stopping a forced-slow version
(`SLEEP()` inside the hinted statement, or a deliberately unindexed shape on the same data), and the next statement
running normally. All with made-up data on the throwaway server.

## 7. Results

### 7.1 Parameters and key

- Only `from` and `to`, both or neither, real `Y-m-d` dates, `from ≤ to`, `to ≤ today` (Manila), 1 to 92 days counting
  both ends. Anything else → 422 before `ChatbotResults` is called (its `filters()` clamps).
- Neither given → `stored([])`, exactly what the staff screen passes for `/chatbot/results` with no query (confirmed:
  `ChatbotResultsController::index` and `json` pass `$request->query()`). Both given →
  `stored(['from' => …, 'to' => …])`. A test asserts `requestId([])` equals the staff key and the key `warm()` builds.
- Only `stored()`, `wanted()` (a read) and `wantIfRoom()` are called. Never `report()`, `output()`, `buildCopy()`,
  `warm()` or `compare()`.

### 7.2 Answers

- Copy stored → 200 with the copy, old or not; `built_at` from the copy (re-formatted as `+08:00`). If old
  (`isStale()`), also try to queue (7.3), and the answer stays 200, even when that queueing is busy or the cache
  fails (the copy is there; nothing claims it was queued).
- No copy → queue (7.3): added or already listed → 202 `{"status":"building"}`; otherwise 202
  `{"status":"try_later"}`. Never zeros.

### 7.3 Queueing: option (a)

Chosen: (a), because it stays small (one new method, one visibility change) and lets the owner see more than the
default view.

`ChatbotResults::wantIfRoom(array $in, callable $claimNew, float $waitSeconds): string`, under the same
`WANTED_LOCK` with `block($waitSeconds)`:
- set already on the list → `listed` (no change, no slot used);
- list has 50 → `full` (no change);
- `$claimNew()` false → `capped` (no change);
- else add it the way `want()` does → `added`;
- lock not got in time → `busy`. **It never writes without the lock** (unlike `want()`'s timeout path) and never removes
  an entry.

The API around it, all in the default cache store:
1. Per filter set: `Cache::add('site-read:results:want:<requestId>', 1, 60)`. False → don't call; answer `building` if
   the set is on `wanted()` now, else `try_later`.
2. The 5 new sets an hour for the whole site, as the `$claimNew` callback: try
   `Cache::add('site-read:results:new:<i>', 1, 3600)` for i = 0..4; the first that succeeds is the slot. Each slot lives
   exactly an hour from when it was taken, so at most 5 new sets in any 60 minutes, with no read-modify-write. Called only
   inside the lock and only for a set that isn't listed and has room.
3. Time: one budget of 3 s per request for every lock wait (only this lock waits). `busy` or any cache exception →
   503 `unavailable`; nothing is reported as queued.

Known limit (in the result): staff `want()` still writes without the lock after a 3 s timeout (unchanged). If it races
with a locked writer, an entry can be lost; the staff page re-wants every 20 s while open. The new method never adds
to that risk by writing unlocked.

### 7.4 Fields (allowed list; everything else is dropped, including unknown keys)

| Path | Fields | Type, null |
|---|---|---|
| `funnel` | `chats`, `sent`, `customers_sent`, `replied`, `orders`, `delivered`, `rts`, `in_transit`, `other`, `unmatched` | int, no |
| | `replied_pct`, `orders_pct`, `delivered_pct`, `rts_pct` | number, yes |
| `by_via` | object; keys only `botcake`, `forbeast`, `incepxionbot` (when present); each value = `funnel`'s fields | object |
| `by_page.rows[]` (≤ 300) | `page` (staff page name, or the page id as text) | string, no |
| | `sent`, `customers_sent`, `replied`, `orders`, `main_flow`, `after_sequence`, `delivered` | int, no |
| | `replied_pct`, `orders_pct`, `main_flow_pct`, `after_sequence_pct`, `delivered_pct` | number, yes |
| `by_page.total` | the row's fields without `page` | |
| `by_message[]` (≤ 300) | `flow` (flow name), `label` (botfield label), `changed_on` (date) | string, yes |
| | `sent`, `replied`, `orders`, `delivered` | int, no |
| | `replied_pct` | number, yes |
| | `median_reply_seconds` | int, yes (Q8) |
| `by_step[]` (≤ 300) | `sequence` (sequence name) | string, no |
| | `step`, `sent`, `replied`, `unsubscribed`, `orders`, `delivered` | int, no |
| | `replied_pct` | number, yes |
| `by_ad[]` (≤ 300) | `name` (Ads Manager headline / ad set / campaign name) | string, yes |
| | `chats`, `orders`, `delivered` | int, no |
| `versions[]` (≤ 50) | `id` (the version's number), `at` (`Y-m-d H:i`) | int no; string yes |
| `built_at` | ISO 8601 `+08:00` | string, no |

Left out on purpose: `filters` (whole), `compare`, `by_message.value` (staff template text, up to 20,000 characters),
`by_message.botfield` / `node` / `flow_id` / `version` / `active`, `by_page.rows[].page_id`, `by_step.sequence_id`,
`by_ad.ad_id`, `versions[].by` (staff name), `versions[].note` (staff free text). No field of the stored copy holds a
psid, customer name or customer text (confirmed; the existing test `ChatbotResultsTest` asserts it too).
`versions` is always `[]` here, because the API has no flow filter. A value of the wrong type (e.g. a string where an
int belongs) → 503 `unavailable`, never a partial copy. Over 1 MiB → 503 `too_large`.

## 8. Nav

- No parameters (any → 422).
- One query: `nav_links` `where is_active = 1 order by sort_order, id limit 201`, columns `label`, `route_url`,
  `sort_order`, and `section` only when `Schema::hasColumn('nav_links', 'section')`. 201 rows → 503 `unavailable`.
  No role, id, key, icon or pattern is selected. Nothing is written.
- Fields: `links[]` of `{label: string, path: string, section: ?string, order: int}`.
- Path check, on the raw value and on every percent-decoded layer (decode up to 3 times; a 4th change → unsafe): valid
  UTF-8, ≤ 255 characters, starts with `/` but not `//`, and contains none of `\`, `?`, `#`, `:`, `@`, `\p{Cc}`, `//`,
  and no `.` or `..` segment. `:` and `@` cover scheme and user info anywhere. Unsafe → left out; one log line with only
  the count.

## 9. Logging

- Accepted read: one `info` line `site read` with site, gateway, actor, route name, HTTP status, milliseconds.
- Refused (steps 2 to 11): `warning` `site read refused` with only route name and reason code, and only while this IP's
  count at step 2 is ≤ 10 for the minute (that counter exists already, so no extra write); a 429 is logged once, at the
  61st. 405 has no counter yet and isn't logged (Q6). **Added during the build:** also at most 60 refusal lines a minute
  for the whole site (a rate-limit counter, `site-read:refusal-log`), because every proxy is trusted and a caller can
  choose the IP the app sees. A 422 is answered after the guard, so it is logged as an accepted read with status 422.
- Never logged: secrets, K, signatures, nonces, cursors, query strings, bodies, reply content, IDs, error text. Query
  and other exceptions are logged as class name and SQL error code only, never `report($e)` (its message carries
  bindings).

## 10. Errors

401 `refused`; 403 `actor`; 404 `not_enabled`; 405 `method`; 413 `body`; 422 `filters`; 429 `slow_down`;
503 `unavailable` / `too_slow` / `too_large`. Body `{"v":1,"error":"<code>"}` only.
Success `{"v":1,"site":…,"generated_at":…,"data":{…}}`: Replies `data` = `{rows, next}`, Results 200 `data` = the 8
keys of 7.4, Results 202 `data` = `{status}`, Nav `data` = `{links}` (Q4).

## 11. Tests (tests first after go; case → named test)

All in `tests/Feature/SiteRead/`. Helpers sign real requests with the same contract and a test-only secret set through
`config()`. Each case runs twice through a data provider: site `likha` and site `incepxion` (`app.url`). A recording
cache store (wrapping `array`) lists every key written, to prove "no write before the signature".

| Case | Tests |
|---|---|
| 357.1 | `SiteReadAccessTest::test_357_1_signed_allowed_request_names_this_site`, `…_missing_row_is_404`, `…_blank_row_is_404`, `…_malformed_row_is_503_for_every_route`, `…_unknown_site_is_503`; each refusal also asserts no data key and no nonce written |
| 357.2 | `SiteReadSigningTest`: one test per changed part (method, path, each value, each name, added and removed filter, time, nonce, actor, body, version), `…_filter_order_doesnt_matter`, wrong / empty / other-gateway / other-site secret, missing / repeated / malformed headers, duplicate and bracketed names, bad `%`, invalid UTF-8, `…_body_gets_413_and_is_not_read` (JSON content type; the skip callbacks), the vector tests (section 3) |
| 357.3 | `SiteReadReplayTest`: ±60 s pass, ±61 s fail; same request twice; two at once (two PHP processes with one sqlite-file database cache store: exactly one 200); new timestamp and nonce passes; cache `add` throwing → 503 and no query |
| 357.4 | `SiteReadActorTest`: listed actor on the other gateway, unlisted, removed between requests → 403; DB query log shows no read of `chatbot_replies` / `nav_links`, `wanted()` unchanged, no queue entry |
| 357.5 | `SiteReadRepliesTest`: 0 / 100 / 101 / 250 rows walk; Manila midnight rows; rows added between pages don't appear; each status; missing / invalid / future date; unknown names; cursor changed, expired, wrong date, status, actor, site, gateway → 422 with no `chatbot_replies` query |
| 357.6 | `SiteReadFieldsTest`: unique markers in every excluded column and nested key (summary, error tail, raw, buttons, quick_replies, ai_text, image url, sheet cells, user name, psid, chat id, flow, node, tags, client_ref; Results `value`, `note`, `by`, `ad_id`, `compare`, `filters`, `botfield`) never appear in the raw body; type and null tests for every allowed field; exact key sets |
| 357.7 | `SiteReadRepliesTimeTest`: the timeout path (MySQL 3024 / 1317 / MariaDB 1969 simulated on sqlite through a query listener that throws) → 503 `too_slow`, no rows, next query normal; a padded response over 1 MiB → 503 `too_large`, no rows. Real MySQL timing in the result (6.9) |
| 357.8 | `SiteReadResultsTest`: default key equals staff key; 1 / 7 / 92 days pass; 0 (reversed), 93, one date, reversed, invalid, future end → 422; recent, old and missing copy; `ChatbotResults` spy proves `report`, `output`, `buildCopy`, `warm`, `compare` never run, and the query log has no report query |
| 357.9 | `SiteReadResultsQueueTest` + `ChatbotResultsWantIfRoomTest`: one `want` a minute per set; 6th new set in an hour → `try_later`; listed set uses no slot; full list → nothing added, nothing removed (also with two processes); lock held elsewhere → 503 within the budget; cache failure → 503; staff `want()` unchanged |
| 357.10 | `SiteReadNavTest`: live rows from the test DB (made-up), inactive left out, 200 pass, 201 → 503, every unsafe form (scheme, `//host`, user info, `\`, controls, `?`, `#`, `.`/`..`, each encoded once and twice), no `section` column → null, count-only log |
| 357.11 | `SiteReadIsolationTest`: recorded sample of the existing signed APIs (`/api/gateway/site/pages/*`, page values, flow, events) before the change, compared after; read signature refused by them; their signature refused here; POST / PUT / PATCH / DELETE / HEAD / plain OPTIONS → 405; the existing staff Replies, Results and access tests run unchanged in the full suite |
| 357.12 | `SiteReadLimitsTest`: 61st IP request and 31st actor request → 429, also with two processes; captured log lines (a `Log` spy) contain none of the planted secret, K, signature, nonce, cursor, query string or text markers |
| 357.13 | `ReplyTextTest` (unit + one feature): every kind and item type, order, 20 / 21 items, unknown kinds and types, missing / empty / nested / non-list / wrong-type content, 5,000 / 5,001 characters, every ID form at start, middle, end, at the cut and split across items or controls, empty and short IDs, a failed replacement, every link form, a made-up name, phone and address kept; known-limit examples recorded as such |
| 357.14 | `ReplyTextLengthTest`: 1,000 / 1,001 with emoji, `ñ`, combining marks, controls, invalid UTF-8, quotes, slashes, line breaks, U+2028/2029; `text_cut`; never mid-character or mid-label; a 100-row worst case under 1 MiB; a larger one refused |
| 357.15 | `ReplyErrorTest`: one test per writer template (fed by the same constants and functions the writers use, so a wording change breaks the test), near-matches, text around fixed sentences, empty, unknown, missing numbers, HTTP 0 / 99 / 100 / 599 / 600, `(#12345)`, `(#123456)`, several codes, `(HTTP n)` inside quotes; markers for IDs, tokens, links, emails, phones, SQL, JSON and provider text absent from the body and logs |

"Tests fail if a route, middleware or allowed-field list is removed": the route and guard are exercised by every
feature test, and `SiteReadFieldsTest` compares exact key sets.

## 12. Incepxion line

After Likha passes: a scratch worktree, branch `test/incx-354` from `7e5d0058`,
cherry-pick, run the touched tests. Before that, `git diff 3b62b709 7e5d0058 --` every file this spec reads or changes
(`ChatbotResults`, `BotcakeOutbox`, `GatewayProvider`, `SendStatus`, `CustomerReach`, `ChatbotProvider`, `Gateways`,
`ForbeastSite`, `BotcakeChat`, `NavLink`, `routes/api.php`, `bootstrap/app.php`); every difference listed. Not pushed.

After live moved (specs 355 and 356): the branch is rebased onto Likha `be241b74`, and the Incepxion check branch is
rebuilt on `d77090d9` by cherry-pick. The same files are compared again; the result lists each overlap.

Sample answers produced by the running code are in `tests/Fixtures/site-reads/likha-samples/` (exact bodies, with an
`index.json` of requests and statuses); `SiteReadSamplesTest` fails if the code's answer differs from them.

## 13. Questions asked before the build (answered; the rulings are in the result)

All nine were accepted as proposed, except Q2: `chat_id` is not masked (section 6.7). Q3: 1M rows in one day and 3M
around it. Q5: at most 19 digits. The wire details in sections 6.5, 7.4, 8 and 10 are the shared contract.


- **Q1 Site identity:** exact `APP_URL` host map (section 4) instead of a new env setting. OK?
- **Q2 chat_id** is an internal row number (`botcake_chats.id`), not a Meta or joined chat ID. Matching it still blanks
  old rows whose id has fewer than 6 digits, and replaces any matching digit run in the text. Keep matching it as the
  spec says?
- **Q3 Volume for the query check:** how many `chatbot_replies` rows does the busiest day hold on each line? Without a
  number I'll test 1,000,000 rows in one day (the table's design comment says about 1M chats a day) and 3M around it.
- **Q4 Contract details 357 doesn't spell out and 075 must match:** row `status` includes `partial`; `kind` values
  `send`, `manual`, `sheet` (+ `other`); `data` keys (`rows`/`next`, the 8 Results keys, `status`, `links` with
  `label`/`path`/`section`/`order`); `versions[].id` kept. Please put these in both specs' fixtures.
- **Q5 Actor length:** I cap the actor at 19 digits (header and row). Forbeast ids are bigints, so this never refuses a
  real one. OK for both specs?
- **Q6 Methods:** CORS preflight `OPTIONS` gets the framework's 204 (no data); plain `OPTIONS` gets 405. 405s aren't
  logged (no counter yet). Changing CORS would touch every API route, which I'd avoid. OK?
- **Q7 Error mapping choices:** `Botcake did not answer (HTTP 0)` → `unknown` (the list has no Botcake no-answer); the
  gateway's `"unreachable: …"` answers → `gateway_refused` (or `customer_unreachable`?); `Forbeast sent n of m…`
  (partial) → `gateway_refused`. OK?
- **Q8 Results fields:** `median_reply_seconds` (an aggregate, no text), `changed_on` and `versions[].id` kept; `active`
  and every id dropped. OK?
- **Q9 Cache-Control** reads `no-store, private` (framework default). Acceptable, or strip `private`?

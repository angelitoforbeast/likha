# 327 - Send each new chat order to the gateway as a Purchase: result

## Plan

**This is the plan as it was before the build and amendment 1. Amendments 1 to 4 replaced parts of it (the retries, states, alert, `target`, trials, indexes, plain 404s and the `created_at` check). Everything after "What shipped" describes the final code.**

Base 2d2a3531. The gateway contract was read from 2e53657b (spec 071).

### S-327.1: every path that can create a `macro_output` row

Searched `app`, `routes`, `database`, `scripts`, `jnt-api-module` and `resources` for model calls (`create`, `insert*`,
`upsert`, `updateOr*`, `firstOr*`, `make`, `new`, `replicate`), `DB::table`, raw `INSERT` / `REPLACE` / `LOAD DATA`, and inserts
into a table whose name is a variable. There are exactly four `MacroOutput::create` calls, plus one generic CSV command.

| Path | Creates a row | Chat order? | Purchase event |
|---|---|---|---|
| `LiveOrder::insertRaw`: Upload to macro (Insert; Update with no open row and "insert"; Update whose row is gone). Called only by `Upload::insert`, inside its `DB::transaction` | yes | yes | **sends** |
| `LiveOrder::create`: the live Encode order step. Called only by `Runner::live` (mode `live`, no linked row) | yes | yes | **sends** |
| `LiveOrder::create` when a retried job finds its row | no, it returns that row | - | no |
| `Upload::run`: already uploaded, Update of an open row, "second order not accepted", "skip" | no | - | no |
| `Runner::live` with a linked row (`LiveOrder::update`), `Runner::uploaded` (`encodeRow`), `notAccepted`, shadow mode | no | - | no |
| `FlowEncode` on an Upload row or an open row, `RunSpotAstra`, `RunEncodeAstra`, the night run | no, they update | - | no |
| `ImportLikhaFromGoogleSheet`, insert branch | yes | no: sheet import | no |
| `ImportMacroFromGoogleSheet`, insert branch | yes | no: sheet import | no |
| `csv:import` with a file named `macro_output.csv`, run by hand | possible (`DB::table($table)->insert`) | no: manual load | no |
| `OrderEncodeBacktest`, `RunJntCheckerUpdate` (`new MacroOutput`) | no, never saved | - | no |
| `MacroOutputController` staff edits, the Webhook step and `TelesmsOrders` (321, 314), the J&T checker update | no | - | no |
| A website or API order, a restore, a seeder, a database trigger | none found (the triggers only fill `ts_date`) | - | no |

`PurchaseEvents::queue()` is called in `LiveOrder::create` and `LiveOrder::insertRaw`, right after spec 314's call. A model
event would also catch the imports, so it is not used.

A chat order whose live encode falls back to the sheet becomes a row only through the import, so it has no event.

### Design

- **Table:** a new one, `macro_output_purchase_events`. Extending 314's is not smaller: that table has one `state` per order,
  and its sweep, resend and panel act on every row with a given state, so a shared row would mix two unrelated sends.
- **States:** `waiting` (no value yet, a retry, no place, or refused before Meta), `paused` (the page is paused), `queued` (a job is on the queue),
  `sending`, `sent`, `failed`, `failed:setup`, `skipped:off`, `skipped:no_gateway`, `skipped:no_value`.
- **Waits are rows, not delayed jobs.** `next_at` is when the sweep must act on the row: the next try, a lost job, a stale
  call or, for a paused order, its 6-day limit. `purchase-events:sweep` runs every minute and queues at most 200 rows. So a
  page that stays paused for days cannot keep putting its orders back on the queue, and a restart loses no wait.
- **Safe writes:** every write needs the previous state. A call's result also needs its attempt number, so a late worker
  cannot overwrite a newer call.
- **Fixed data:** the value (a string), the event time (from the new model's `created_at` in memory, never read back through a
  database session), the page id and, before the first call, a hash of order_ref and page id and a hash of the address. If one of those three
  differs later, the order is `failed` with `target_changed` and there is no call. The page's key may change. Amendment 1: an
  order refused before Meta can follow a corrected address.
- **Shared address and key:** `GatewayProvider::target()`, taken out of `GatewayProvider::request()` with no behaviour change.
  A purchase also needs the page's own key, never the gateway-wide one.
- **Limits:** 5 s connect, 60 s total, 90 s job, 120 s place locks, 10 minutes before a call is stale, 1900 s `retry_after`.
  When the cache fails, no place can be taken, so there is no call.
- **Alert (amendment 1):** a daily mark in the cache that only the problems banner reads, never a settings row.
- **Page switch:** the page setting `meta.purchase_events` = `on`, checked on save like `telesms.order_calls`. No fixed column
  is added to the pages list.

### Queue

| Queue | Workers known from the repo | Decision |
|---|---|---|
| `chatbot-high`, `chatbot`, `chatblast-high`, `chatblast` | Horizon | not allowed: replies and sequences |
| `encode-live`, `encode`, `astra-live`, `astra` | 2 and 2 | not allowed: encoding and Astra |
| `jnt-print` | 3 on Likha, none on Incepxion (its `config/jnt.php` sends print jobs to `default`) | no: the jobs would never run on Incepxion |
| `jnt-book`, `jnt-label` | 3 and 2 | no: two slow calls would hold up J&T booking or take both label workers |
| `jnt_v2_parse`, `jnt_v2_load`, `jnt_v2_consolidate` | 5, 1, 1 (spec 088) | no: special memory limits and long loads |
| `orders`, `psid` | not in the repo | no: imports of up to 1 hour (`orders`) and 20 minutes (`psid`) |
| **`default`** (database) | **1 per site** (spec 088's server list, 2026-10-20; spec 283) | **used**, as by 314 and the Forbeast order sends |

`default` meets the spec's list and time limits, so the build continues. But its one worker also runs TeleSMS sends, Forbeast
order copies, chat pushes and uploads, and slow 60 s calls would delay them. A separate worker must be decided on before
switch-on (see Merge danger). `PURCHASE_EVENTS_QUEUE` lets that happen without a code change.

## What shipped

Each new chat order (the two `LiveOrder` paths in the table above) gets one row in `macro_output_purchase_events` and one
`SendPurchaseEvent` job after its transaction commits. The job sends it to the page's gateway. **If it isn't clear whether the
call reached Meta, the order is final (`failed:unconfirmed`), and while its saved state is intact, this code never calls it again**
(amendment 3). Only two answers allow another call: a coded refusal that 071 gives before it calls Meta, and the gateway
Laravel's exact missing-route answer, at the same full address. **After an unclear result that may affect a whole address, other
orders to it wait, and then one order at a time tries it** (amendment 4).

`purchase-events:sweep` (every minute) handles every wait. `/order-encode/purchase-events` (CEO only, read-only) shows the
results. Everything is **off by default**: both the site go-live time and the page setting must be on. Nothing was deployed,
switched on or sent.

### The request, with made-up data

```
POST https://gw.example.test/api/v1/pages/1001/purchase-events
Authorization: Bearer <the page's own gateway key>
Accept: application/json
Content-Type: application/json

{"psid":"7001","value":"1299.50","currency":"PHP","event_time":1792722000,"order_ref":"likha-order-55"}
```

`https://gw.example.test/api` is the configured address with its `/api`; the code adds `/v1/pages/...`, as for messages. The
value is a JSON string, which the gateway's `numeric` rule accepts. It was checked against 071's controller at 2e53657b.

### What follows each answer

| Answer or event | State and code | Another call? | Counts toward the pause? |
|---|---|---|---|
| 200 with `status: sent` | `sent` | never | clears the pause and the count |
| 401 `unauthorized`, 403 `page_kept`, 404 `page_not_found` or `unknown_host`, 409 `app_not_connected` (the code **with its own status**) | `waiting`, the code | **yes**, after at least 30 minutes, up to 6 days. A corrected address can be used if no earlier answer fully locked it | yes |
| 404 with **exactly** the gateway Laravel's missing-route answer (see below) | `waiting`, `no_route` | **yes**, after at least 30 minutes, up to 6 days, **only at the same full address** | yes |
| Any other 404 without its own known code, also over 64 KB | `failed:unconfirmed`, `http_404` | never | **yes**, but it never clears a pause or ends a hold |
| 401 or 403 without its own known code | `failed:setup`, `http_401` or `http_403` | never | yes |
| 422 | `failed`, `page_not_connected`, `page_not_sendable` or `http_422` | never | no |
| 502 in 071's exact shape with Meta code 3, 10 or 200-299 | `failed:setup`, `meta_permission` | never | yes |
| 502 in 071's exact shape with Meta code 102 or 190 | `failed:setup`, `meta_token` | never | yes |
| **Any other 502, rate-limit codes included** | `failed:unconfirmed`, `http_502` | never | no |
| No answer, a refused connection, a timeout, or any client error | `failed:unconfirmed`, `no_answer` | never | no |
| 429, any other 5xx, 400, 408, 409 with an unknown code, or any other status | `failed:unconfirmed`, `http_<status>` | never | no |
| 409 `in_progress` | `failed:unconfirmed`, `in_progress` | never | no |
| A redirect (never followed) | `failed:unconfirmed`, `redirect` | never | no |
| A 2xx that isn't a confirmed `sent` | `failed:unconfirmed`, `not_confirmed` | never | no |
| Any other answer over 64 KB, except a 2xx (reading stops at 64 KB) | `failed:unconfirmed`, `too_large` | never | no |
| A killed job, a job timeout, a lost result, or `sending` for 10 minutes | `failed:unconfirmed`, `no_result` | never | no |

071's exact shape means exactly its six keys: `status` is `failed`, `events_received` is null or 0, `meta_code` is an integer,
`meta_subcode` is an integer or null, and the other two are text or null. One more or one fewer key means unconfirmed.

Without a call: `skipped:off`, `skipped:no_gateway`, `skipped:no_value`, or `failed` with `too_old`, `target_changed`,
`no_site`, `bad_psid`, `order_gone` or `order_changed`. The old retry schedule, the `Retry-After` handling, and the 24-hour limit
from amendment 2 **are not in the code**. Amendment 3 replaced them, and the 24-hour limit was never built.

### The address hold (A)

It's separate from the page pause, its count and its alert. It uses only the shared cache: no new column or setting. The full
configured address is hashed for the key.

| Result of a call | With no hold when the call started | When it was the one try after a hold |
|---|---|---|
| No answer or any connection error, 429, any 5xx except the 502 below, redirect, a 2xx that isn't a valid `sent`, any answer over 64 KB, an uncoded 401, 403, 404 (except the exact one) or 409, 400, 408, or any other status | **starts a 60 s hold**, if there isn't one | **a longer hold:** 2, then 5 minutes at most |
| `sent`, a coded refusal, `page_not_connected`, `page_not_sendable`, or a 502 in 071's exact shape with a numeric Meta code (any code, also rate limits) | nothing | **ends the hold** |
| The exact missing-route 404, any other 422, or 409 `in_progress` | nothing | the same length again: the answer is clear, but it doesn't prove the gateway is healthy |
| Killed, stale, or no longer the order's current call | nothing | nothing (the killed try's 120 s runs out, and another order may try) |

- **`in_progress` never holds the address.** 071's lock key is the page and the hash of `order_ref` (`PurchaseEvents::report()` at 2e53657b),
  so it only affects one order.
- **The one try:** a short lock lets one order replace the ended hold with its own id and a 120 s limit, longer than the 90 s job
  limit. Only that id, while it's still current, can end or lengthen the hold. So an answer from before the hold, or from an
  older try, changes nothing. If a hold is missing from the cache, an unclear result starts a new one.
- **The checks:** before a place, after a place, and when the one try is taken. All are before `sending` is saved. A blocked order uses
  no attempt and waits, at most up to its 6-day limit. Its own unclear result is still final.
- **A blocked backlog** wakes one order every 2 s (30 a minute) for each address, so it can't fill the sweep for other addresses.
- **If reading or locking the cache fails, there's no call for 5 minutes.** A busy lock (over 2 s) makes no try for at least a minute.
  If the lock is busy when a result is saved, a new hold still starts, but the panel may not count it, and a try's 120 s
  limit stays. A worker frozen for over 10 s inside the lock could let a second order try.
- **An emptied cache** loses the holds, places and turns. Each running worker can then start one more unclear call before a
  hold starts again. Without an emptied cache, at most the 2 calls already running can be unclear when a hold starts. If reading works
  but saving a hold fails, calls can go on without it.

### The exact 404 (C)

The code holds an uncoded 404 only if its whole body, byte for byte, is this, for the path it called:

```
{
    "message": "The route api/v1/pages/1001/purchase-events could not be found."
}
```

**Proof for the gateway's version:** at 2e53657b, `composer.lock` has `laravel/framework` v12.69.3 (58ea544a), and `forbeast-wt072`'s
installed package records the same version and reference. In it, `AbstractRouteCollection::handleMatchedRoute()` throws that
message with `$request->path()`. `Handler::convertExceptionToArray()` returns only `message` with debug off.
`Handler::prepareJsonResponse()` writes it with `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`. The gateway's `bootstrap/app.php` uses JSON
for `api/*`, and a search of its `app`, `routes` and `bootstrap` folders found no fallback route or custom rendering. A path that
exists for another method gives a 405.

The test that runs a real missing route uses **this site's Laravel (12.19.3), not the gateway's**. Several of their files differ, so it
only confirms the format. **Not proved:** that the installed vendor files weren't changed by hand, and the live gateways'
version, debug setting and path. If one sees another path (for example, behind a proxy prefix), the body doesn't match and the
order is final. That misses events, but allows no extra call.

### `created_at` and time zones (B)

Just before the event is inserted, a plain `SELECT` reads the order row's `created_at`, and the same session saves it in the
event's `created_at`. An `INSERT ... SELECT` wasn't used, because it can lock the order's row. Before each call, one query joins both
rows by primary key and compares the two columns in the database. `event_time` still comes from the order in memory. Nothing in
this feature used the event's `created_at` as its insert time. `updated_at` has that time until the row changes.

| The database session's time zone changes | What happens (tested on MySQL 8.0.42, both ways between +08:00 and +00:00) |
|---|---|
| between the order's insert and the event's insert | `sent` once, with the original event time |
| before the call | `sent` once, with the original event time |
| during the call | the answer is saved as usual. A coded refusal is held |
| after a held call, before the next one | `sent` on the next call, with the original event time |

A changed, reused or null row is still `order_changed`, and a missing one is `order_gone` (all tested in the other time zone). **Null in
either row is refused.** Two orders with the same id and the same second would still look the same.

**`ready()` refuses a mismatch.** Both columns must have the same type and precision, and on MySQL and MariaDB they must be
`timestamp`. `datetime` and `timestamp(6)` were refused on MySQL, and the migration didn't change `macro_output`. "Ready" is cached for
10 minutes, so a column changed while this is on may be missed for that long. In the migrations, `created_at` comes from
`timestamps()`, and no later migration was found that changes it. There's no schema dump. **The live column wasn't
checked.** Before switch-on, run this on each site. Both rows must say `timestamp`, with precision 0:

```sql
SELECT TABLE_NAME, COLUMN_TYPE, DATETIME_PRECISION FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'created_at' AND TABLE_NAME IN ('macro_output', 'macro_output_purchase_events');
```

If they don't match, leave `macro_output` as it is. The feature stays off, and the fix needs its own decision. Also check
`SELECT @@global.time_zone, @@session.time_zone`, using the app's own connection.

**Repeated hours:** when clocks go back, two times an hour apart can read the same. In a made-up zone on MySQL, both read
`01:30:00` and compared as equal there, but not in UTC. So in that zone, a reused id whose order is exactly one hour later
would look the same. **In that hour, the check is weaker.** In another test, the second 01:30 was copied in that zone. It was equal
there, but an hour off in UTC. So if the session then changes to UTC, the order is missed as `order_changed`. Manila has no
daylight saving time today, and neither do fixed offsets such as +08:00. Don't use a zone that has it while this is on.

### 071's answers: which come before Meta

In 071 (2e53657b), the only code that calls Meta is in `App\External\PurchaseEvents::report()`. It runs last in
`PurchaseEventController::store`.

| Answer | Where 071 gives it | Before this request's call to Meta? | Here |
|---|---|---|---|
| 401 `unauthorized` | `AuthenticateSystem` middleware | **yes** | held |
| 404 `page_not_found`, 403 `page_kept` | `SendController::sendablePage` | **yes** | held |
| 404 `unknown_host`, 409 `app_not_connected` | `SendController::hostApp` | **yes** | held |
| 422 `page_not_sendable`, `page_not_connected` (`sendablePage`), validation (`$request->validate`) | before `report()` | yes | final, as decided |
| 404, the exact missing-route answer | no such route (071 not live) | **yes, if the gateway app sent it** | held at the same full address |
| Any other 404 with no code | for example a server that doesn't serve web requests (`ServeWebByRole`), or a proxy | not shown | final, and it counts toward the page pause |
| 401 or 403 with no code | **071 never sends these** | not shown | final |
| 429 | `throttle:external-api`, before the controller. **071 sets no response for it** (`AppServiceProvider`), so it's Laravel's standard 429 with no code of its own | yes for 071's, but **it can't be told apart from a proxy's** | final |
| 409 `in_progress` | `report()`, when another call holds this order's lock | this call makes no call to Meta, but **the other one may** | final |

**Remaining risk to decide before switch-on:** something other than the gateway would have to replace its answer with **exactly** that
body, for exactly that path, after the gateway called Meta. A normal proxy error page no longer allows another call. Another Laravel app
at the same address, behind a load balancer or during a release, could still give this exact answer. If a proxy had already sent
the call to the real gateway too, the order could be counted twice.

### Why a 502 rate limit isn't retried

Two of the three checks pass. 071's `record()` writes every result field again for each call, so a 502 never has an older
answer's fields. The Meta code comes from this request, from either its dataset lookup or its event call.

**The third check, that Meta counted nothing, fails.** `PurchaseEvents::refused()` turns any Meta answer with an `error` into an
exception, even one with HTTP 2xx. That drops Meta's HTTP status and Meta's own `events_received`, and `record()` then always
reports `events_received` as null. So the answer alone can't show that Meta counted nothing, even with codes 4, 17, 32 or 613. Under
the rule "unless it's clear that Meta counted nothing, don't retry", every 502 is final. Setup codes are also final, as before.
The gateway proposal below could change this.

### Why no connection error is retried

`GatewayProvider::connectPhase()` isn't strict enough to prove that no bytes were sent:

- It can take the cURL error number from the text of any exception (`noAnswer()`).
- Error 28 depends on the wording of cURL's message.
- It doesn't check how many bytes were sent. cURL can send a POST on a reused connection, get nothing back, and try again on a
  new connection. If the new connection fails, error 7 reaches the code even though the first copy may have arrived.

Purchase calls now always open a new connection, but that isn't proof from existing code. So every connection error is final,
**errors 6 and 7 included**. **While the gateway can't be reached, each order called is missed.** The address hold now keeps those to one
order per try, instead of the whole backlog.

**Conditions for errors 6 and 7 later (not built):** amendment 4 says this result lists the reviewer's strict conditions, but
its text doesn't include them. They weren't in any file available to this build either. **These are this build's own conditions, not
the reviewer's:**

1. Guzzle's own `ConnectException` context has `errno` 6 or 7. A number from an exception's text doesn't count.
2. `request_size` and `size_upload` are both present and 0, and there was no redirect.
3. The call used the new-connection and no-resend options, with no proxy. That must be proved, not assumed.
4. It's the first error of a single cURL transfer (no resend by cURL or Guzzle), tested with the exact versions each site uses.
5. It keeps the 30-minute wait and the same full address, stays `sending` if saving the result fails, and can't follow an unclear call.
6. It has its own tests and approval. **The reviewer's conditions must be added and compared before this is considered.**

### No hidden resends (rule 6)

| Layer | What could resend | What stops it here |
|---|---|---|
| **Guzzle** (`CurlFactory::finishError`) | **If cURL reports no error and no response, or error 65, Guzzle sends the POST again by itself, up to 3 times in all.** A test runs Guzzle's own code without a network and shows it | `_curl_retries => 2` makes Guzzle give up at once (tested with both cases). It's an **internal Guzzle option**, so the test must be run after every Guzzle update |
| **cURL (libcurl)** | A POST on a reused connection that closes before any answer can be sent again on a new connection | `CURLOPT_FRESH_CONNECT` and `CURLOPT_FORBID_REUSE`: a new connection each time, never kept. The options are tested; **what libcurl does with them isn't in this repository and can't be tested without a network** |
| HTTP | 100-continue, HTTP/2 refused streams, redirects | `expect` is false, HTTP/1.1, and no redirects (options tested. **The version check is now strict:** the test sets HTTP/2 as the app's default, and the call must still use 1.1. The old check read an option Guzzle removes, so it could never fail) |
| Laravel HTTP client | `retry()` | not used (a test checks the source and fails if it's added). The app has no global HTTP middleware or options |
| Queue | `tries = 3`; a job taken again after `retry_after` or a killed worker | no `release()`, `backoff` or `retryUntil` (tested). A job calls only a `queued` order, and `sending` is saved before any call (tested at every kill point) |
| App | duplicate jobs, the sweep, switches, moves, pauses, an emptied cache | tested below |

**A direct HTTP client** (one that avoids Laravel's) can't be caught reliably by the fake. Instead, a test checks the source of this
feature's own 8 files for Guzzle, cURL, sockets, streams and shell calls, and for exactly one `Http::`. **It doesn't prove anything
about** the shared classes they call, packages, dynamic class or function names, or code outside those files.

**Can't be proved from this repository:** a proxy or load balancer that sends a POST to two servers; what libcurl does inside a
single call; and the gateway's own calls to Meta (see "Can an order still be sent twice?").

### States

| State | Meaning | Can it be called? |
|---|---|---|
| `waiting` | no clear value yet, a held refusal or `no_route`, no free place, a failed cache, or an address hold | later |
| `paused` | the page is paused, waits for its trial, or its trial was blocked by an address hold; `next_at` is the 6-day limit | later |
| `queued` | a job is on the queue | **yes, the only state that can start a call** |
| `sending` | saved before the call; after 10 minutes it becomes `failed:unconfirmed`, also while the site is off | never again |
| `failed:unconfirmed` (new) | may or may not have been counted | never. Only a late proven `sent` from the same attempt can change it |
| `sent`, `failed`, `failed:setup`, `skipped:*` | final | never |

- **No separate field is needed to remember an unclear call.** The first one is final, so no order that can still be called
  has had one, apart from the assumptions listed below. Nothing changes a final state, except `failed:unconfirmed` to `sent`.
- **`attempts` counts every call started and never goes down** (it's now a `smallint`: one trial every 30 minutes for 6 days is about
  288 calls, more than a `tinyint` holds). It ties a late answer to its own call. This replaces amendment 1's reset to 0.
- **Address lock (`target`):** 16 characters, 8 for order_ref and page id, and 8 for the address. The full value is saved with
  `sending`. A coded refusal shortens it to 8 **only if it wasn't already 16 before this call**. So coded then uncoded,
  or uncoded then coded, stays locked to the same address. If the address has changed, the order is `target_changed` without a call.
- The call isn't started inside an open database transaction, because a rollback would remove `sending`.
- **A value is saved only while it's null, and it's checked again when the order changes to `sending`.** A job that loses either
  check doesn't call.

### Every state, hold and pause, and what clears it

| Item | What starts it | What clears or ends it |
|---|---|---|
| `waiting`, no clear value | the COD isn't clear | the COD check at 1, 5, 15 or 60 minutes; `skipped:no_value` after that |
| `waiting`, held refusal or `no_route` | one of the two answers that hold an order | its next call, at least 30 minutes later; after 6 days, `too_old` |
| `waiting`, no place, a busy lock, the cache failed, or the address is on hold | found before a call; no attempt is used | its next try (60 s, 5 minutes, or the address's next free time); after 6 days, `too_old` |
| `paused` | the page is paused, or its trial was blocked by the address | the pause is cleared, or it's chosen for a trial; after 6 days, `too_old` |
| `queued` | a job is made | its job; if that's lost, another after 30 minutes. If not sent within 6 days, `too_old` |
| `sending` | saved before the call | its own result; after 10 minutes, `failed:unconfirmed` |
| `failed:unconfirmed` | an unclear call | **nothing**, except a late proven `sent` from the same attempt. That clears no pause or hold |
| Other final states | their result, or a check before the call | nothing |
| **Address hold** | an unclear result that may affect the whole address, with no hold when its call started | a proven answer from its one current try. After 60 s, 2 or 5 minutes, it allows one try, but it isn't over. If it's unused and unchanged, its cache entry lasts 7 days |
| **Its one try** | an order takes it after the hold | its result, or 120 s |
| **Page pause** | 3 setup problems with no success that clears the count, or a failed trial with a setup problem; a trial reserves the next 30 minutes | a `sent` that changed `sending`, if the pause is the one its own trial reserved. After 30 minutes it allows one trial, but it isn't over. Its cache entry lasts 7 days |
| **Setup count** | each setup problem, including other 404s | a `sent` that changed `sending`, if there's no pause or only its own trial's. A late `sent` never does. It lasts 7 days |
| **Banner mark** | the first pause of the Manila day | it isn't shown while the page has no pause; its entry lasts 2 days |
| **A page blocked by its address** (next choice time) | a trial blocked by the hold | its time passes. It's kept for at most 7 days, and it isn't the page pause |
| **Trial turn** (the last place) | a trial found no place and nobody has the turn | it gets a place; the sweep sees it's no longer a trial; or after 10 minutes |
| **Place, page trial lock** | a call | the call ends, or 120 s |
| **Sweep lock** | a sweep | the sweep ends, or 300 s |

### The table

The table, columns and indexes as MySQL 8.0.42 keeps them (from `SHOW CREATE TABLE`):

```sql
CREATE TABLE `macro_output_purchase_events` (
  `macro_output_id` bigint unsigned NOT NULL,
  `page_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `page_name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `value` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `event_time` int unsigned NOT NULL,
  `state` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `next_at` int unsigned DEFAULT NULL,
  `attempts` smallint unsigned NOT NULL DEFAULT '0',
  `target` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `http_status` smallint unsigned DEFAULT NULL,
  `error_code` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_code` int unsigned DEFAULT NULL,
  `meta_subcode` int unsigned DEFAULT NULL,
  `failed_at` int unsigned DEFAULT NULL,
  `again_at` int unsigned DEFAULT NULL,
  `trial_at` int unsigned DEFAULT NULL,
  `sent_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`macro_output_id`),
  KEY `macro_output_purchase_due_idx` (`state`,`next_at`),
  KEY `macro_output_purchase_page_idx` (`state`,`page_id`,`macro_output_id`),
  KEY `macro_output_purchase_name_idx` (`state`,`page_name`,`macro_output_id`),
  KEY `macro_output_purchase_again_idx` (`again_at`),
  KEY `macro_output_purchase_trial_idx` (`trial_at`,`page_id`),
  KEY `macro_output_purchase_count_idx` (`state`,`event_time`,`failed_at`),
  KEY `macro_output_purchase_failed_idx` (`failed_at`,`page_id`,`error_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

| New or changed column | Why |
|---|---|
| `page_name` (new) | the order's own `PAGE`, so turning off one name doesn't stop another name with the same page id. Exact match on MySQL (`utf8mb4_bin`) |
| `attempts` (now `smallint`) | see above |
| `failed_at` (amendment 1) | the last failure or unconfirmed result |
| `again_at` (new) | when the sweep added an extra job for an order that hasn't run since |
| `trial_at` (new) | marks the page's one chosen trial order |

**First-call time: not added.** After an unclear call, no other call is allowed, so it isn't needed.

It doesn't touch `macro_output` (no DDL, foreign key or lock). `down()` drops only this table. **That loses every order's
state, including which orders were called. Don't run it and then migrate again while open jobs or recent orders exist.**

**Running the migration again.** MySQL commits each DDL statement separately, so a whole migration can't be rolled back. In MySQL
8 with InnoDB, each one either finishes completely or changes nothing. There are eight: one CREATE TABLE and seven ALTER
TABLEs. An unfinished migration isn't recorded, so it can run again. It then compares every column's name, type (with the length
and `unsigned`; old display widths like `int(10)` are ignored) and whether it allows null, the primary key, and any index
with one of our names. If something is different, it stops with a message that lists what differs. Otherwise, it
adds only the missing indexes. It doesn't check defaults or collations, and allows extra columns and indexes. It never drops or
rebuilds anything. `ready()` uses the same check, so nothing is queued until the table is complete, and orders work as before. The
migration and `ready()` share `PurchaseEventsTable`. A later change to the table needs its own migration, and the class must keep
describing what this one makes.

| Table before the rerun | Result on SQLite and on MySQL 8.0.42 |
|---|---|
| 0 to 6 of the 7 indexes made | only the missing ones are added (no other DDL); the existing row doesn't change |
| Complete | no DDL; the table is the same |
| A different table (SQLite: 4 kinds; MySQL: 6 - wrong type, length, unsigned, null, a missing column, no primary key) | it stops with a message that names the problem; the table doesn't change; `ready()` is false |

### Queries and plans

`t` is `macro_output_purchase_events`. **Both databases had 500,000 made-up rows**: 30 days, 100 pages and 100 page names. On MySQL
there were also 40 extra jobs and 5 trials.

- **SQLite:** 115 queries from the panel, the banner, a sweep with one page off and one page ready for a trial, and a sweep with the
  site off, each run 5 times. The mean of their averages was 0.0002 s, the maximum was 0.0113 s, and **none took over 10, 30 or 60 s**.
- **MySQL 8.0.42** (a throwaway server on this computer, not production): 13 queries, each run 5 times. Average 0.0040 s, maximum
  0.0414 s, and **none took over 10, 30 or 60 s**. This was the run before amendment 4, and the table below is also from it. **After amendment 4:** on
  MySQL 8.0.42, 65 runs averaged 0.0041 s, with a maximum of 0.0420 s, and none took over 10, 30 or 60 s. Every plan used the index shown.
  On SQLite: the same 115 queries with 500,000 rows had a mean average of 0.0001 s and a maximum of 0.0094 s, and none took over 10, 30 or 60 s.

| # | Final SQL | MySQL `EXPLAIN` | MySQL avg / max |
|---|---|---|---|
| Q1 | Panel: `select state, COUNT(*) AS week, SUM(CASE WHEN event_time >= ? THEN 1 ELSE 0 END) AS today, MIN(event_time) AS oldest, MAX(failed_at) AS last_failed from t where state in (?, ... 11) and event_time >= ? group by state` | `count_idx`, range, covering, 209,935 rows | 0.0376 / 0.0414 s |
| Q2 | Panel (`limit 50`, last 7 days) and banner (`limit 1000`, today): `select page_id, error_code, COUNT(*) AS n, MAX(failed_at) AS last_at from t where failed_at >= ? group by page_id, error_code order by last_at desc limit ?` | `failed_idx`, range, covering, temporary table, filesort; 42,544 and 1,438 rows | panel 0.0099 / 0.0119 s, banner 0.0011 / 0.0018 s |
| Q3 | Sweep, for `sending`, `paused`, `waiting` and `queued`: `select * from t where state = ? and next_at <= ? order by next_at asc limit ?` (at most 200) | `due_idx`, range; 1 and 17,750 rows | 0.0003 / 0.0003 s; many rows 0.0008 / 0.0010 s |
| Q4 | Sweep, paused pages: `select page_id, MIN(macro_output_id) AS first_id from t where state = ? group by state, page_id order by first_id asc limit 1000` | `page_idx`, index for group-by, temporary table, filesort | 0.0006 / 0.0006 s |
| Q5 | Sweep, the oldest orders of a page: `select * from t where state = ? and page_id = ? order by macro_output_id asc limit ?` (1 for each trial; otherwise at most 100 orders for all pages) | `page_idx`, ref | 0.0006 / 0.0007 s |
| Q6 | Sweep, the trials: `select * from t where trial_at is not null order by trial_at asc, page_id asc limit 1000` | `trial_idx`, range | 0.0003 / 0.0003 s |
| Q7 | Sweep, twice (`waiting`, `paused`): `select page_name from t where state = ? group by state, page_name limit 1000` | `name_idx`, index for group-by | 0.0004 / 0.0005 s |
| Q8 | Sweep, only for a name that's off: `select macro_output_id from t where state = ? and page_name = ? order by macro_output_id asc limit ?` (at most 200 in all), then `PAGE` from `macro_output` by primary key | `name_idx`, ref, covering | 0.0002 / 0.0002 s |
| Q9 | Sweep, the extra-job limit: `select count(*) as aggregate from t where again_at > ?` | `again_idx`, range, covering | 0.0001 / 0.0001 s |
| Q10 | Sweep, site off: `select macro_output_id from t where state in (?, ?, ?) limit 200` | `due_idx`, range, covering | 0.0003 / 0.0003 s |
| Q11 | A job: `select * from t where macro_output_id = ? limit 1` | primary key | 0.0002 / 0.0002 s |

**Changed by amendment 4.** Both use primary keys (`type=const`, 1 row per table on MySQL):

- Before a call: `select macro_output.id, macro_output.PAGE, macro_output.botcake_psid, macro_output.COD, macro_output.created_at = t.created_at AS same_time from macro_output inner join t on t.macro_output_id = macro_output.id where macro_output.id = ? limit 1`
- Before the insert: `select created_at from macro_output where id = ? limit 1`. On MySQL and MariaDB, outside a transaction, the insert also runs
  `select @@session.innodb_lock_wait_timeout`, and sets that session's wait before and after if it's longer than 1 s.

**Page names (item 2):** names are preloaded 200 at a time, and each batch is used right away. For 1,000 waiting names that are on, the sweep made **7 cache calls and 14 queries with an empty cache, or 7 and 9 with a warm one**. Before, it made over
3,000 cache reads with an empty cache. These are calls to the cache: some drivers turn one into many reads or queries. A sweep stops
starting work after 50 s, and the names can use half of that. Its lock lasts 300 s. The time is checked between queries, so **one
slow query or cache call can still go past it**. The panel's page
settings use `(provider, key, active)` with `limit 2000`. All writes use the primary key and the state, and most also check
`attempts` and `next_at`. The sweep reads pause times with one `Cache::many`. **How many reads that becomes depends on the cache
driver.**

**Still needed before the release:** `EXPLAIN ANALYZE` on production-size data on each site. This test's hardware, MySQL
settings and data are different from production. Production's MySQL version wasn't checked (314's result says 8.0).

### Limits, queue and jobs

| Item | Value |
|---|---|
| Queue and workers | `default` on the `database` connection, **one worker per site** (from 088 and 283; the live workers weren't checked) |
| Other jobs on it (their own timeouts) | 314's TeleSMS send (30 s), Forbeast order copy (60 s), chat push (60 s), image-flow check (60 s), J&T cancel (120 s), Chatblast build (280 s) and page checks (1800 s), J&T checker (600 s) and sync (up to 3600 s), Botcake syncs (up to 3600 s), ad and payment uploads (up to 3600 s), Meta ads sync (1800 s), J&T stickers (up to 3600 s), Boardroom (1800 s), and others. On Incepxion, also J&T print runs (1800 s) |
| Calls per job, and the longest wait | at most 1 call; **60 s for the call** (5 s of it to connect). The job is stopped at 90 s, which is shorter than `retry_after` (1900 s by default). No sleep |
| Calls per order | **1**, plus one for each held refusal (at least 30 minutes apart, for up to 6 days) |
| Calls at once on the site | 2 at most, while the cache keeps its locks (120 s each) |
| The order in the sweep | one sweep at a time; at most 200 jobs per run: up to 100 from paused pages and waiting trials, **at least 50 places for waiting orders**, and up to 50 extra jobs |
| Trials | at most 10 waiting or running on the site; at most 1 call per page per 30 minutes; the page that has waited longest first. **A trial that found no free place goes before new ones** |
| No place / cache down | put back after 60 s / 5 minutes, with no call |
| **A waiting trial** | while a trial waits for a place, **the last of the 2 places is kept for it**, and the other orders and trials use only the first. The same trial keeps the turn until it gets a place, for at most 10 minutes |
| **One failing address** | at most 2 calls running when the hold starts, then one try after 60 s, 2 minutes, and every 5 minutes: **about 12 calls an hour**, or about 1,730 in 6 days. A try that's killed allows another after 120 s |
| **One sweep** | stops starting work after 50 s |
| **The event insert (item 3)** | up to 3 tries (see "Which orders can be missed?") |

**Calls and jobs per minute:**

| Situation | Calls | Jobs the sweep adds |
|---|---|---|
| Normal | at most 2 at once | at most 200 a minute |
| **No worker for a long time** | 0 | **One job for each order that stops waiting (or whose page pause was cleared), plus at most 10 trials. Extra jobs for orders already queued: at most 50 in any 6 hours. That's 200 a day and 1,200 in 6 days, however many orders there are.** It's counted in this table, not from the queue's length. Orders older than 6 days fail without a job. Each new order also adds its own first job, not added by the sweep. If the job records are lost while the worker runs, each run job frees its extra-job place, so up to 50 can be added each minute |
| Slow calls (60 s) | at most 2 a minute | at most 10 trials waiting |
| **The cache is emptied** | Pauses, counts, alert marks and locks are lost. Each page can make 3 refused calls before it pauses again (and 1 more if one is already running), so 100 paused pages can make about 300 to 400 calls. Calls already running have lost their places, so **up to 4 can run at once (no more than the number of workers)** until they finish. After that, the limit is 2 again | at most 200 a minute; a page whose pause was lost sends normally until it pauses again |
| **The cache can't keep locks** | **The 2-call limit no longer works: the number of workers is then the real limit. Use at most 2 workers.** If reading or locking fails with an error, there's no call. Two sweeps at once can add up to 50 more extra jobs. The order's state in the database still stops a second call after an unclear one | as above |

**Trials with 60 s calls (simulated with made-up time, one sweep a minute and nothing else using the two places):**

| Pages | Workers | Last page's first trial | Time between a page's trials |
|---|---|---|---|
| 100 | 2, or 3 (the third finds no place) | after 49 minutes | 50 minutes |
| 300 | 2, or 3 | after 149 minutes | **150 minutes (the longest)** |

In general, that's the larger of 30 minutes or (pages x call time / calls at once). With one worker, it's about twice as long:
about 100 and 300 minutes. Healthy pages' orders use the same places and can add to these waits.

**Address holds and page trials together** (simulated the same way: 60 s calls, 2 places, every order waiting on a paused page. The
healthy address's pages still have setup problems, so every trial needs a call):

| Paused pages (failed + healthy address) | Healthy address: last page's first trial | Healthy: time between a page's trials | Failed address: calls | Failed: longest time between calls | Failed address's orders all finished after it recovered |
|---|---|---|---|---|---|
| 50 + 50 | after 29 minutes | 34 to 44 minutes | 27 in 180 minutes | **27 minutes** | after 57 minutes |
| 150 + 150 | after 89 minutes | 89 to **105 minutes** | 42 in 480 minutes | **77 minutes** | after 201 minutes |

- **The failed address's long gaps between tries aren't longer holds.** Here, only page trials can try it, and they share 2 calls a minute and
  10 open trials with the other address. The hold itself never lasts more than 5 minutes. Ordinary waiting orders aren't limited by page trials.
- **Why it can't wait forever:** a job never waits for one kind of trial while it keeps the other. A page trial blocked by its address gives up its turn and
  goes back to `paused`. It's chosen again by the time its address can be tried, so it doesn't stay ahead of the other address's pages. The address's
  turn is taken before the page's 30 minutes are reserved. One call can be both trials. A turn that isn't used ends after 120 s.
- **Healthy address:** no hold wait. After one unclear result, the first try is at the first sweep after 60 s, so about 2 minutes plus the
  call and the queue. If it works, the hold ends. Orders already blocked still wake 2 s apart: about 2 s more for each order.
- **Failed address, with ordinary waiting orders:** the next try is at most 5 minutes plus up to one sweep minute, about 6 minutes. If no place is
  free, add about 2 minutes each time. Add 2 minutes after a killed try. **These sums don't include the queue's own delay** (see the workers below).
  In the 20-minute outage test, 6 of 50 orders were used, and the other 44 were sent once.

**Waiting trials against constant healthy orders** (item 1, simulated, 12 trials): all ran by minute 1 with 2 workers, by minute 3 with 3, and by minute 4 with 3 and a killed worker's lock. Healthy orders moved every minute in each case. The test
keeps one or two healthy calls running. **By calculation, not a test:** a trial with the turn waits up to 120 s for a killed worker's lock,
then 60 s for its next try, then up to a sweep minute. That's about 4 minutes, plus the queue's delay. With 10 open trials
one after another, that's about 40 minutes.

**Correction:** amendment 1's result of "100 calls per 30 minutes with 100 paused pages" was only for calls that take no time. With
60 s calls it's at most 60 per 30 minutes with 2 workers, or 30 with one. The new tests measure this. They also found a
problem in the first version of amendment 2: with 3 workers, new trials kept going ahead of trials that had found no place,
so 8 pages never got a turn. Waiting trials now go first, and no new ones are chosen until they run.

### What the panel and banner show

- Whether the site switch is on and since when, how many pages are on, the orders by state (today and the last 7 days), and how old
  the oldest open order is.
- **New:** "Not confirmed: N today, N in the last 7 days, last at <time>. May or may not have been counted. Not sent again." There's
  no button. It's shown when there are any. The counts are by when the order was made, and the last time is when the last one
  became unconfirmed.
- **New (amendment 4):** "Gateway addresses on hold: N. Next try: 10:21." ("now" if one is due). It shows no address or key, and isn't
  cached. It counts at most 50 addresses, and could be too low after an emptied cache or a busy lock. The next try is the earliest of them.
- Up to 50 page-and-cause lines, with the time of the last failure. They include unconfirmed and held orders.
- **Banner:** the first 3 paused pages (by when today's alert started) and one `and N more pages` line. If there are 1,000 or more
  page-and-cause groups, it says "at least". It makes the same number of reads with 4 and 500 paused pages: at most 6 for
  the alerts. The two cache reads can ask for up to 1,000 keys each. Unconfirmed orders don't pause a page or make an alert.

An alert still writes no settings row or event-feed event (amendment 1). `ProblemsPanel::events()`, `/api/chatbot/provider-events`,
`ForbeastWatch`, `chatbot:forbeast-watch`, `GatewayFailover::lastSendSwitch`, `BotHealth`, the chatbot pages list, and the general
settings grids and history don't see it. The banner's own `purchases` source only shows it. Outside readers are known only from
this repository's docs. "Done" on a line saves a `chatbot.problem_ack.*` setting, which the feed doesn't read. A preview with
made-up data is in `docs/specs/327-preview.html`.

### Can an order still be sent twice?

**While an order's saved state is intact, no path found or tested in this site's code starts another call after an unclear one.** Every purchase
test that uses the shared fake checks this by the order's id, full address and data, and the exact rule that allowed another call. The
tests cover 4 points after `sending` is saved and one before it, with 7 disturbances each. **They copy the saved states. They don't
really kill processes, and they run workers one inside another, not at the same time.** These depend on things this code can't control:

1. **The gateway's own calls to Meta (not changed here).** It uses Laravel's HTTP client for its event call, with none of the
   protections above. Guzzle or cURL can resend the event after a connection failure, while the site makes one call. It also
   tries again after rate-limit codes (at 2 s and 10 s) and after an "invalid dataset" error, based on error text alone.
2. **A coded refusal from a second server.** If a proxy or load balancer sends one POST to two servers, or sends it again after the first
   took it, the first can reach Meta while the second refuses with a known code. This site would hold the order and call again.
3. **The exact missing-route 404 from another server or proxy** after the gateway called Meta (see the remaining risk above). Other 404s
   no longer allow another call.
4. **A lost database write:** a database restored to an earlier time, a switch to a copy that was behind, or a crash without
   `innodb_flush_log_at_trx_commit = 1`. Any of these can return an order from `sending` to `queued`.
5. **Dropping or emptying the state table,** or changing an order's state by hand. If emptied `macro_output` reuses an id,
   the order's `created_at` must match its event to the second. Two orders made in the same second with the same id would still pass.
6. **One sale that makes two order rows** (for example, an order encoded twice) is two events with two ids. This code can't tell. If the
   customer really ordered twice, that's two sales.
7. cURL itself: a new connection for every call should stop its own resend, but that can't be proved without a network.
8. **A second running or restored copy of the app** (a staging copy with live settings, an old server left on, or a restored
   backup). It has its own state table, cache and workers, so nothing here stops it from sending the same orders. The gateway returns an
   order it already has as `sent` without calling Meta, but not one with another result.
9. **Another system that sends the same Purchase to Meta** (another tool, a manual upload, or an old integration). Neither this code nor the
   gateway's `order_ref` can see it.
10. **A hand change to this feature's cache** can also allow calls early, but not for an order whose state is final.

**The gateway's duplicate check isn't relied on.** `PurchaseEvents::report()` takes a lock on the page and order_ref, reads the
row, and returns it without calling Meta **only if its status is `sent`**. Otherwise it calls `send()` again, even if the earlier
failure had no answer from Meta. It saves the row in `record()`, **after** Meta answers. If that save fails, it logs a warning
and still answers. If the process stops first, there's no `sent` row. The lock lasts 120 s, and it's only a cache lock.

### Which orders can be missed?

- **One order for each unclear call:** timeouts, lost answers, any 5xx (including 502s during a gateway release), 429s, connections
  that fail, 409 `in_progress`, rate limits from Meta, and killed jobs or workers during a call. At one recent gateway
  release, the web log showed 36 502s on webhooks and 3 on message sends in two minutes. **This isn't a forecast:** purchase calls
  weren't live, and their rate and timing may be different.
- **The address hold limits this, but doesn't end it.** Each try is an order that can be missed: about 12 an hour while one address fails, plus
  up to 2 calls already running when the hold starts. A lost hold, a busy lock or an emptied cache can add more. **Any 502 in 071's
  exact shape with a Meta code starts no hold, as decided. So if Meta itself fails or limits calls, each order called can still be missed.**
- Any 404 that isn't the exact missing-route answer, also when the gateway isn't live behind its own error page.
- Orders with 401 or 403 without a known code, a 422 or a Meta setup code; orders still held or queued after 6 days; and orders
  whose page id or site name changed, or whose address changed after it was locked.
- Orders with no clear COD after 60 minutes, or with no valid PSID, page id or page key. Also, orders on a page that's off.
- **Finding 13: if the process stops between the order's commit and the event's insert, the order has no event.** This is usually a
  short gap: checks, cached reads and the insert. A settings, cache or database error there is reported, and has the
  same effect, except as below.
  - **Item 3: only the insert is tried again,** up to 3 times in all, after the order commits, and only for a deadlock (1213) or lock
    timeout (1205). It's never retried inside a transaction. The sleeps are 50 and 100 ms. **A real 1205 takes at least 1 s, MySQL's
    shortest wait, and 50 s by default.** Three default waits could take about 150 s, so each try on MySQL uses a 1 s wait for that
    session only. The old value is put back afterwards; if that fails, the connection is closed. No new try starts after 2.5 s.
  - **Measured on MySQL 8.0.42 with a real row lock:** 3 tries took **3.20 s**, with no event and no job. When the lock ended after the first
    timeout, 2 tries took **1.01 s**, with one event and one job. Both times, the order was kept and the session's 37 s wait was back.
  - **Why that's safe for the caller:** the order is already saved. Upload's and the Runner's customer lock lasts 660 s. The Update upload waits
    5 s for it by default, so 3.2 s fits if nothing else holds it longer, but it uses most of that wait. Other waits are 20 s
    (`RowLock`) and up to 240 s. Before, this one insert could wait 50 s. If a live site sets a shorter `upload_lock_wait`, check it
    first. **Only the insert has this limit:** its checks, the read of `created_at`, setting the lock wait and adding the job can
    still take longer. **No real deadlock was made on MySQL.** The SQLite tests simulate it.
  - The job is added only if the insert added a row. The primary key stops a second one (tested).
- **An open transaction on any other connection (found while testing on MySQL):** Laravel's `DB::afterCommit` uses the newest open
  transaction on any connection. If one is open on another connection, the event waits for it, and is lost if that one rolls back. The order
  itself is kept, and nothing is sent twice. The order paths weren't checked for a second connection.
  - For all of these: there's no backfill. To find them later (read-only), compare chat orders since the go-live time on pages that were on
  with the state table. Check page names and switch times first, because an order can be missing for valid reasons.
  - **Option, not built:** insert the state row in the order's own transaction. **It isn't safe.** In MySQL, a deadlock
    cancels the whole transaction, so the order could fail too, and a savepoint doesn't prevent that. Waiting for a lock would also
    slow the order. `LiveOrder::create()` also has no transaction. A catch-up job would mean starting late orders, which is a
    backfill and isn't allowed.
- **Finding 8, changed by amendment 4:** a new session time zone no longer makes open orders `order_changed` (see "`created_at` and
  time zones"). A clock change with a repeated hour, a column type that doesn't match, or a changed order row can still cause missed orders.

### Gateway proposal (separate, not built)

1. **The smallest change that prevents repeats:** save the row as `calling` before the first call to Meta. After that, return any
   existing row without calling Meta again, unless it was clearly refused before an event call. A row left as `calling`
   should stay unconfirmed. This needs its own migration, tests and approval.
2. **To allow safe retries of rate limits:** for each failure, pass on Meta's HTTP status, Meta's own `events_received`, and whether
   the error came from the dataset lookup or the event call. Give the throttle's 429 its own code.
3. A read-only `GET` of one order's status by `order_ref`, so an unconfirmed order can be checked without a call to Meta. It's only
   useful with the change in 1.
4. Use the same no-resend options for the gateway's event call.

## Evidence per done-when item

1. **Every case has a passing test: 523 tests, 18,078 assertions, 0 failures** (Orders 35, Send 121, Sweep 18, Page 9, Amendment 1: 37, Amendment 2: 62, Amendment 3: 112, Amendment 4: 102,
   the gateway provider comparison 27).
   - **Amendment 4, red first:** at 978d6346, before any app code changed, 75 of its first 92 cases failed: 53 failures and 22 errors. **At
     least 21 of those errors only show that a new method, constant or panel value didn't exist.** They don't prove the old behaviour was
     wrong. Nine of them are the clear-answer cases, which check what must not start a hold. The other error, the time zone test, shows
     the old behaviour: no call was made. Some failures can also have more than one cause, because a missing method inside a fake answer counts as
     "no answer". 17 cases passed: price checks, guards and valid behaviour. One more failed at first because of **a mistake in the test**, so
     it's not counted as red: the HTTP version check read an option Guzzle removes. It passes on the old code now that it's fixed. The seven
     tests of a process stopped before `sending` are in Amendment 3's file, and also passed on the old code.
   - **Not red first:** five tests for uncovered rules were added after the change. Four more were added after the first mutation run. Of
     those, three passed at once (they catch its 3 survivors), and **one failed on the first version and found a real problem**: a lock
     timeout that takes 1 s was never retried. It was fixed (item 3). A last test was added for a second insert, for a new survivor.
   - **Older tests:** on the new code, 42 failed. Each was checked, and **all came from a decision in amendment 4**: plain 404s aren't held,
     unclear calls now hold an address, and a source check looked for the old spelling of the one call. Those tests now use the exact
     404, clear the hold where it isn't the subject, or expect the new result. One new source check was wrong at first and was fixed.
   - **The shared check (T)** now knows an order by its id, and checks its PSID, value, event time and page against the saved rows. It checks
     that the order is `sending`. A second call fails unless a holding answer allowed it. That answer must be at most 64 KB. The call must
     be at least 30 minutes later with the same data and, after the missing-route 404, at the same full URL. The list of
     holding answers is written separately from the app's. 6 disguised second calls fail after each of 3 answers: a 404 that's too
     large, no answer, and the exact 404. The disguises are the same call, the other site's name, another order's reference, a wrong
     reference, another allowed address and one that isn't allowed. Orders in both sites' names share the same id.
   - **The seven disturbances before `sending`:** a trigger makes saving `sending` fail, so the order stays `queued` with no call. Then each
     disturbance runs. Five give exactly one `sent` call. Turning the switches off and on gives `skipped:off`, and a page id change gives
     `target_changed`, both with no call. The trigger stands in for a process that stops; no process is really stopped.
   - **MySQL 8.0.42 (throwaway, local only): all 122 assertions passed.** They cover migration reruns and wrong tables, time zones before, during and
     after a call and between the two inserts, a repeated hour, the column types, real lock timeouts, the changed queries and the 13
     plans with 500,000 rows. Two earlier runs stopped on **mistakes in the scratch test**: MySQL can't open a temporary table twice in one
     query, and the lock used a second Laravel connection, which delayed `afterCommit` (see above). Neither was an app error.
     The server used 344 MB. It was checked to be the throwaway one, then shut down, and its folder was deleted.
   - **Not run on MySQL:** two workers at the same time on one order, a real deadlock, or a failed attempt to put the lock wait back.
   - **Mutation checks for amendment 4:** the first run caught 67 of 70. The 3 survivors were gaps in the tests and were caught after new ones.
     The second run had 72 checks, because 2 were added for item 3. It caught 71. The last survivor was caught by one rerun after its new test. **All
     72 are now caught, and every file was restored.** That full run was at ee8f901e. Its only later code or test change is that test, at
     382e336b. Setting and restoring the MySQL lock wait has no mutation check, because the SQLite tests never use it. Nor do most of
     the sweep's separate time checks. **The earlier 74 checks weren't rerun after amendment 4,** so the first table below is for b10d09d1. Some of its
     rules have since changed.

**Evidence from amendments 1 to 3, at b10d09d1 (412 tests, 15,328 assertions). Where amendment 4 changed a rule, the points above apply instead:**

   - **Finding T (checks on every call).** Each test lists the exact URLs it may call. Any other call through Laravel's HTTP client
     fails the test, even if the app catches its error. **Two more checks run on every faked purchase call:** the order must
     be saved as `sending`, and after any answer that doesn't hold an order, a second call fails the test. The list of
     holding answers is written separately from the app's. With the app unchanged, they found **no wrong call** and no call before
     `sending`. The URLs they caught were second pages and addresses that tests had set up on purpose, and are now listed. The 22
     second calls came from the old retries. Those tests now have new expectations, or were replaced.
   - **`GatewayProvider::request()`:** it gives the same result as a copy of the 2d2a3531 class on 27 paths, including missing
     config and keys, timeouts (0, negative, text and null), exceptions, unknown gateways and routes, and bad messages. Each
     compares the result or exception, `last`, `lastRoute`, the timeout and the error, on new and already used objects.
     **All 27 passed on the code before this amendment too, so nothing needed fixing.**
   - **Red first:** before any code changed, 40 of Amendment 2's 61 tests failed, and 95 of Amendment 3's 104. In Amendment 2's log, 24
     lines show an error for columns the old table didn't have. Those failures show that the columns were missing, not
     the old behaviour. The other tests passed because they check behaviour that shouldn't change, or a valid input. The four COD
     tests for finding 4 passed, because they show today's behaviour. **The original Send, Sweep and Page tests
     were never red first.** Amendment 1's tests were (43 of 51 failed). 14 of those 51 covered the old retries and were removed or
     changed; Amendment 3's tests now cover those rules.
   - **Kill points:** a job was killed at 4 points after `sending`: before the call, during it, after Meta accepts but before the
     answer, and after the answer when saving it fails. Each was followed by 7 disturbances: the sweep, a duplicate job, both
     switches off then on, an address change, a page id change and back, a page pause and its trial, and an emptied cache.
     Each then ran the sweep and another job at 10 times over 5 days. **No combination made a second call.** If `sending`
     can't be saved, there's no call, and the order is sent once later. "During the call" and "after Meta accepts" look the same to
     this code, so they use the same saved row. The tests don't really kill a process.
   - **64 KB:** a test gives the app's cURL write function 1 KB pieces, as cURL does. It refuses the first byte after 65,536. Another
     test reads a real answer through the same function, and the next call starts empty. **Tests can't prove that cURL stops
     the download at that point; that's cURL's documented behaviour.** Guzzle's `stream` option wasn't used because it uses a
     different handler, without the 60 s total limit. Laravel's fake can't use a `sink` object, so the cURL write function is used.
   - Some checks have limits. A second worker runs inside the first worker's fake call, or its write is made just before
     the check. Sweeps are run one after another, or with the lock already held. **On MySQL, two writes to the same row were tested
     one after another on one connection, not at the same time on two.** No real failed-job records were made: the job
     payload holds only the order id, and `run()` catches the errors tested.
   - **Mutation checks:** each rule was broken once, the tests were run, and the file was restored. The first full run caught 73 of 74. **"New trials pass the waiting ones" survived**, because the simulated third worker always found no place exactly on the minute, so its trial was always due at the next sweep. A new test covers a trial that isn't due yet at the next sweep, and a rerun of that check was caught. **All 74 are now caught, and every file was restored**. "O1" to "O12" are the original 12, changed where the code changed. Amendment 1's rules that amendment 3 removed aren't listed. Amendments 2 and 3 have at least one check for each rule that can be broken in this code. Finding 4 and finding 13 have none because nothing was built.

**Amendment 4's checks:**

| # | Rule broken | Result |
|---|---|---|
| 1 | A: no hold after an unclear result | caught (Tests: 17, Assertions: 266, Failures: 17) |
| 2 | A: the first check is removed | survived the first run; **caught** after a new test (Tests: 1, Assertions: 3, Failures: 1) |
| 3 | A: the check after the place is removed | caught (Tests: 2, Assertions: 9, Failures: 2) |
| 4 | A: every order tries after the hold | caught (Tests: 1, Assertions: 6, Failures: 1) |
| 5 | A: a killed try blocks the address for a week | caught (Tests: 1, Assertions: 8, Failures: 1) |
| 6 | A: the hold never gets longer | caught (Tests: 1, Assertions: 170, Failures: 1) |
| 7 | A: the hold gets longer than 5 minutes | caught (Tests: 1, Assertions: 170, Failures: 1) |
| 8 | A: the first hold is 30 s | caught (Tests: 16, Assertions: 128, Failures: 16) |
| 9 | A: a proven answer does not end it | caught (Tests: 17, Assertions: 345, Failures: 17) |
| 10 | A: an older try changes a newer hold | caught (Tests: 1, Assertions: 6, Failures: 1) |
| 11 | A: an answer from before the hold ends or lengthens it | caught (Tests: 3, Assertions: 15, Failures: 1) |
| 12 | A: an unproven answer ends the hold | caught (Tests: 1, Assertions: 2, Errors: 1) |
| 13 | A: in_progress holds the address | caught (Tests: 10, Assertions: 42, Failures: 2) |
| 14 | A: a Meta code holds the address | caught (Tests: 10, Assertions: 46, Failures: 2) |
| 15 | A: no answer does not hold | caught (Tests: 16, Assertions: 180, Failures: 2) |
| 16 | A: a too large answer does not hold | caught (Tests: 16, Assertions: 186, Failures: 1) |
| 17 | A: a 5xx, 429 or redirect does not hold | caught (Tests: 16, Assertions: 126, Failures: 11) |
| 18 | A: an uncoded 401 or 403 does not hold | caught (Tests: 16, Assertions: 180, Failures: 2) |
| 19 | A: a stale call starts a hold | caught (Tests: 1, Assertions: 3, Failures: 1) |
| 20 | A: the hold is for every address | caught (Tests: 5, Assertions: 436, Failures: 2) |
| 21 | A: a blocked backlog wakes all at once | caught (Tests: 1, Assertions: 406, Failures: 1) |
| 22 | A: a blocked order may wait past 6 days | caught (Tests: 1, Assertions: 5, Failures: 1) |
| 23 | A: a blocked page trial stays a trial | caught (Tests: 4, Assertions: 2130, Failures: 4) |
| 24 | A: a blocked page is chosen again every minute | caught (Tests: 2, Assertions: 7, Failures: 1) |
| 25 | A: a blocked page trial uses its 30 minutes | survived the first run; **caught** after a new test (Tests: 2, Assertions: 9, Failures: 1) |
| 26 | A: the one try is taken without the lock | caught (Tests: 1, Assertions: 4, Failures: 1) |
| 27 | A: a busy lock loses a new hold | caught (Tests: 1, Assertions: 6, Failures: 1) |
| 28 | A: a call when the hold cannot be read | caught (Tests: 1, Assertions: 3, Failures: 1) |
| 29 | A: the panel shows no holds | caught (Tests: 4, Assertions: 33, Failures: 1) |
| 30 | A: the panel does not know the address | caught (Tests: 4, Assertions: 32, Failures: 1) |
| 31 | B: created_at is the insert time | caught (Tests: 3, Assertions: 20, Failures: 2) |
| 32 | B: compared with event_time in PHP | caught (Tests: 3, Assertions: 20, Errors: 1, Failures: 1) |
| 33 | B: a changed row is not noticed | caught (Tests: 6, Assertions: 44, Failures: 3) |
| 34 | B: a null time is accepted | caught (Tests: 3, Assertions: 21, Failures: 1) |
| 35 | B: ready with another type | caught (Tests: 3, Assertions: 23, Failures: 1) |
| 36 | B: two datetime columns are accepted on MySQL | caught (Tests: 3, Assertions: 21, Failures: 1) |
| 37 | B: another precision is accepted | caught (Tests: 3, Assertions: 20, Failures: 1) |
| 38 | C: any 404 is held | caught (Tests: 20, Assertions: 67, Errors: 1, Failures: 16) |
| 39 | C: only the message is compared | caught (Tests: 20, Assertions: 84, Failures: 6) |
| 40 | C: the missing-route 404 frees the address | caught (Tests: 28, Assertions: 130, Failures: 9) |
| 41 | C: the missing-route 404 is proof | caught (Tests: 1, Assertions: 2, Errors: 1) |
| 42 | C: other 404s do not count | caught (Tests: 20, Assertions: 83, Failures: 1) |
| 43 | C: other 404s have no alert | caught (Tests: 20, Assertions: 85, Failures: 1) |
| 44 | 1: no place is kept for a trial | caught (Tests: 5, Assertions: 297, Failures: 3) |
| 45 | 1: healthy orders stop during a turn | caught (Tests: 5, Assertions: 300, Failures: 2) |
| 46 | 1: a later trial takes the turn | caught (Tests: 5, Assertions: 300, Failures: 2) |
| 47 | 1: the turn is never given back | caught (Tests: 5, Assertions: 162, Failures: 1) |
| 48 | 1: a lost turn is kept | caught (Tests: 5, Assertions: 83, Failures: 1) |
| 49 | 1: a healthy order takes a turn | survived the first run; **caught** after a new test (Tests: 5, Assertions: 86, Failures: 1) |
| 50 | 2: the names are read one by one | caught (Tests: 2, Assertions: 14, Failures: 1) |
| 51 | 2: the sweep has no time limit | caught (Tests: 2, Assertions: 19, Failures: 1) |
| 52 | 2: the limit is longer than the lock | caught (Tests: 2, Assertions: 21, Failures: 1) |
| 53 | 3: the insert is not tried again | caught (Tests: 12, Assertions: 53, Failures: 7) |
| 54 | 3: a fourth try | caught (Tests: 12, Assertions: 80, Failures: 1) |
| 55 | 3: every error is tried again | caught (Tests: 12, Assertions: 68, Failures: 3) |
| 56 | 3: a lock timeout is not tried again | caught (Tests: 12, Assertions: 75, Failures: 3) |
| 57 | 3: a slow lock timeout is tried again | caught (Tests: 12, Assertions: 87, Failures: 1) |
| 58 | 3: the limit is 200 ms (a real lock timeout is never tried again) | caught (Tests: 12, Assertions: 85, Failures: 1) |
| 59 | 3: a job is queued when the insert did nothing | survived; **caught** after a new test (Tests: 25, Assertions: 149, Failures: 1) |
| 60 | 3: a deadlock inside a transaction is tried again | caught (Tests: 12, Assertions: 86, Failures: 1) |
| 61 | 4: a late sent clears the pause | caught (Tests: 2, Assertions: 19, Failures: 1) |
| 62 | 4: a late sent ends the hold | caught (Tests: 2, Assertions: 19, Failures: 1) |
| 63 | 4: a sent from before the pause clears it | caught (Tests: 2, Assertions: 12, Failures: 1) |
| 64 | 4: a trial does not clear its own pause | caught (Tests: 2, Assertions: 19, Failures: 1) |
| 65 | 4: a late sent is refused | caught (Tests: 9, Assertions: 62, Failures: 2) |
| 66 | 4: a busy lock clears the count | caught (Tests: 1, Assertions: 11, Failures: 1) |
| 67 | 4: a busy lock loses the pause | caught (Tests: 1, Assertions: 10, Failures: 1) |
| 68 | T: HTTP/1.1 is not set | caught (Tests: 20, Assertions: 139, Failures: 1) |
| 69 | T: the Guzzle resend is allowed | caught (Tests: 20, Assertions: 140, Failures: 1) |
| 70 | T: a connection may be reused | caught (Tests: 20, Assertions: 141, Failures: 1) |
| 71 | T: another HTTP client | caught (Tests: 20, Assertions: 133, Failures: 1) |
| 72 | T: an unclear order is called again | caught (Tests: 70, Assertions: 519, Failures: 108) |

**The earlier checks, at b10d09d1:**

| # | Rule broken (O = the original 12, A1 to A3 = the amendment) | Result |
|---|---|---|
| 1 | O1: attempt number not checked | caught (Tests: 30, Assertions: 224, Failures: 1) |
| 2 | O2: no single trial order (page lock) | caught (Tests: 1, Assertions: 8, Failures: 1) |
| 3 | O3: gateway-wide key allowed | caught (Tests: 1, Assertions: 6, Failures: 2) |
| 4 | O4: moved target still called | caught (Tests: 13, Assertions: 52, Failures: 13) |
| 5 | O5: three calls at once | caught (Tests: 2, Assertions: 12, Failures: 2) |
| 6 | O6: other scripts' digits accepted | caught (Tests: 46, Assertions: 92, Failures: 3) |
| 7 | O7: any 200 is sent | caught (Tests: 97, Assertions: 645, Failures: 7) |
| 8 | O8: switch not checked before the call | caught (Tests: 1, Assertions: 5, Failures: 1) |
| 9 | O9: off names not stopped by the sweep | caught (Tests: 3, Assertions: 1415, Failures: 3) |
| 10 | O10: a call when the cache fails | caught (Tests: 1, Assertions: 3, Failures: 1) |
| 11 | O11: raw gateway error code stored | caught (Tests: 45, Assertions: 313, Failures: 11) |
| 12 | O12: event time read from the database | caught (Tests: 9, Assertions: 38, Failures: 1) |
| 13 | A1.1: coded refusals do not pause the page | caught (Tests: 31, Assertions: 4545, Failures: 6) |
| 14 | A1.1: a held order is tried again at once | caught (Tests: 23, Assertions: 4476, Failures: 6) |
| 15 | A1.1: a held order may change its reference | caught (Tests: 31, Assertions: 4549, Failures: 1) |
| 16 | A1.1: a 422 pauses the page | caught (Tests: 76, Assertions: 4829, Failures: 5) |
| 17 | A1.1: a trial does not take the next 30 minutes | caught (Tests: 25, Assertions: 3730, Failures: 5) |
| 18 | A1.1: no limit on the waiting trials | caught (Tests: 27, Assertions: 3970, Failures: 8) |
| 19 | A1.2: a Meta setup code is held | caught (Tests: 54, Assertions: 329, Failures: 6) |
| 20 | A1.3: the missing indexes are not added | caught (Tests: 7, Assertions: 44, Failures: 1) |
| 21 | A1.3: a different table does not stop it | caught (Tests: 7, Assertions: 106, Failures: 4) |
| 22 | A1.3: ready with missing indexes | caught (Tests: 7, Assertions: 46, Failures: 1) |
| 23 | A1.3: types not checked | caught (Tests: 7, Assertions: 112, Failures: 2) |
| 24 | A1.3: primary key not checked | caught (Tests: 7, Assertions: 118, Failures: 1) |
| 25 | A1.4: the alert is a row of the events feed | caught (Tests: 3, Assertions: 16, Failures: 3) |
| 26 | A1.4: the banner line is urgent | caught (Tests: 3, Assertions: 37, Failures: 1) |
| 27 | A1.4: an alert at every pause | caught (Tests: 5, Assertions: 60, Failures: 2) |
| 28 | A1.4: a banner failure reaches the banner | caught (Tests: 3, Assertions: 38, Failures: 1) |
| 29 | A1.5: the time of the newest order | caught (Tests: 7, Assertions: 48, Failures: 2) |
| 30 | A2.1: the value save does not check for null | caught (Tests: 48, Assertions: 5346, Failures: 1) |
| 31 | A2.1: the value is not checked when the call starts | caught (Tests: 48, Assertions: 5347, Failures: 1) |
| 32 | A2.2: an uncoded 404 frees the address | caught (Tests: 8, Assertions: 40, Failures: 4) |
| 33 | A2.2: a coded refusal frees a locked address | caught (Tests: 8, Assertions: 42, Failures: 2) |
| 34 | A2.2: an uncoded 401 is held | caught (Tests: 61, Assertions: 369, Failures: 9) |
| 35 | A2.5: a line for every paused page | caught (Tests: 1, Assertions: 502, Failures: 1) |
| 36 | A2.5: a cache read for each page | caught (Tests: 1, Assertions: 505, Failures: 1) |
| 37 | A2.6: no 64 KB limit while reading | caught (Tests: 1, Assertions: 3, Failures: 1) |
| 38 | A2.7: a changed page name is stopped by the saved name | caught (Tests: 2, Assertions: 1410, Failures: 1) |
| 39 | A2.7: the names are stopped by page id | caught (Tests: 2, Assertions: 1408, Failures: 2) |
| 40 | A2.8: created_at is not checked | caught (Tests: 11, Assertions: 71, Failures: 3) |
| 41 | A2.9: no limit on extra jobs | caught (Tests: 3, Assertions: 974, Failures: 2) |
| 42 | A2.9: extra jobs every 30 minutes | caught (Tests: 3, Assertions: 976, Failures: 2) |
| 43 | A2.9: two sweeps at once | caught (Tests: 3, Assertions: 979, Failures: 1) |
| 44 | A2.9: a finished job does not free its extra job | caught (Tests: 3, Assertions: 979, Failures: 1) |
| 45 | A2.10: a trial with no place loses its mark | caught (Tests: 3, Assertions: 22, Failures: 2) |
| 46 | A2.10: any order can be the trial | caught (Tests: 4, Assertions: 35, Failures: 1) |
| 47 | A2.11: the lowest page ids first | caught (Tests: 4, Assertions: 5128, Failures: 4) |
| 48 | A2.11: new trials pass the waiting ones | survived (Tests: 4, Assertions: 5152); **caught** after a new test (Tests: 5, Assertions: 5157, Failures: 1) |
| 49 | A2.12: relative go-live text accepted | caught (Tests: 39, Assertions: 148, Failures: 7) |
| 50 | A2.12: the date need not be real | caught (Tests: 39, Assertions: 154, Failures: 4) |
| 51 | A2.T: message sends lose their route | caught (Tests: 27, Assertions: 163, Failures: 17) |
| 52 | A2.T: the timeout has no minimum | caught (Tests: 27, Assertions: 299, Failures: 3) |
| 53 | A3: no answer is held | caught (Tests: 53, Assertions: 309, Failures: 8) |
| 54 | A3: a 429 is held | caught (Tests: 53, Assertions: 318, Failures: 2) |
| 55 | A3: 409 in_progress is held | caught (Tests: 53, Assertions: 322, Failures: 1) |
| 56 | A3: a Meta rate limit is held | caught (Tests: 53, Assertions: 310, Failures: 4) |
| 57 | A3: a code with another status is a refusal | caught (Tests: 53, Assertions: 326, Failures: 4) |
| 58 | A3: the 502 shape is not checked | caught (Tests: 53, Assertions: 310, Failures: 4) |
| 59 | A3: events_received above 0 is accepted | caught (Tests: 53, Assertions: 322, Failures: 1) |
| 60 | A3: a stale call goes back to the queue | caught (Tests: 31, Assertions: 131, Failures: 47) |
| 61 | A3: the stale calls are skipped while the site is off | caught (Tests: 1, Assertions: 4, Failures: 1) |
| 62 | A3: turning it off changes a running call | caught (Tests: 31, Assertions: 130, Failures: 5) |
| 63 | A3: the call is made even if sending is not saved | caught (Tests: 82, Assertions: 5500, Failures: 2) |
| 64 | A3: a call inside an open transaction | caught (Tests: 1, Assertions: 3, Failures: 1) |
| 65 | A3: a queued-only check is removed | caught (Tests: 91, Assertions: 695, Failures: 172) |
| 66 | A3: a late refusal changes an unconfirmed order | caught (Tests: 7, Assertions: 38, Failures: 3) |
| 67 | A3: a late sent is refused | caught (Tests: 7, Assertions: 44, Failures: 1) |
| 68 | A3: a late sent of another attempt is accepted | caught (Tests: 7, Assertions: 45, Failures: 1) |
| 69 | A3: attempts goes down after a refusal | caught (Tests: 61, Assertions: 340, Failures: 12) |
| 70 | A3: unconfirmed orders count toward the pause | caught (Tests: 55, Assertions: 266, Failures: 39) |
| 71 | A3: Guzzle may send it again | caught (Tests: 2, Assertions: 8, Failures: 1) |
| 72 | A3: a connection may be reused | caught (Tests: 2, Assertions: 11, Failures: 1) |
| 73 | A3: a Laravel retry | caught (Tests: 55, Assertions: 196, Failures: 94) |
| 74 | A3: redirects are followed | caught (Tests: 3, Assertions: 15, Failures: 2) |

2. **Related tests: no failures, so there was nothing to compare with 2d2a3531.** `tests/Feature/OrderEncode`: 1,979 tests and 23,154 assertions. That's the earlier
   1,868 plus 111 new ones, and includes these 523. `tests/Feature/PageSettings`: 209 and 3,971. The 29 files: 429 and 4,547. The only
   issues were PHPUnit's own deprecations: 46, 11 and 8. OrderEncode's 46 were there before.** All ran one at a time at 382e336b, the last commit that changes code or tests. The 29 files come from the
   same two searches as before. **All 29 are in `tests/Feature/Chatblast`, and none are in `Botcake`.** The earlier report called them
   "Chatblast and Botcake files", which was wrong. The full suite wasn't run, as instructed.
3. **The order paths** are under Plan. The request, answers, SQL, plans and limits are above.
4. **The stories are in `qa/stories.md`**, with each changed case updated and new ones for amendments 1 to 4. The panel preview also shows the new hold line. The preview loads nothing
   from outside (checked for URLs, scripts, links and imports). It hasn't been opened in a browser.
5. **The diff stat is below.** Every changed PHP file passed `php -l`.
6. **Merge danger** is below.

```
app/Console/Commands/PurchaseEventsSweep.php                                        |   25 ++
app/Http/Controllers/OrderEncodePurchaseEventsController.php                        |   21 ++
app/Jobs/SendPurchaseEvent.php                                                      |   37 ++
app/Services/Chatbot/GatewayProvider.php                                            |   31 +-
app/Services/Chatbot/ProblemsPanel.php                                              |    5 +-
app/Services/OrderEncode/LiveOrder.php                                              |    4 +
app/Services/OrderEncode/PurchaseEvents.php                                         | 1270 +++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
app/Services/OrderEncode/PurchaseEventsTable.php                                    |  132 +++++++
app/Services/PageSettings.php                                                       |    6 +
config/purchase_events.php                                                          |   10 +
database/migrations/2026_11_30_100000_create_macro_output_purchase_events_table.php |   63 ++++
docs/specs/327-preview.html                                                         |  176 ++++++++++
docs/specs/327-purchase-events-gateway.amendment-1.md                               |   16 +
docs/specs/327-purchase-events-gateway.amendment-2.md                               |   29 ++
docs/specs/327-purchase-events-gateway.amendment-3.md                               |   27 ++
docs/specs/327-purchase-events-gateway.amendment-4.md                               |   20 ++
docs/specs/327-purchase-events-gateway.md                                           |   88 +++++
docs/specs/327-purchase-events-gateway.result.md                                    | 1090 +++++++++++++++++++++++++++++++++++++++++++++++++++++++++
phpunit.xml                                                                         |    3 +
qa/stories.md                                                                       |   95 +++++
resources/views/order-encode/purchase-events.blade.php                              |   85 +++++
resources/views/order-encode/telesms.blade.php                                      |    1 +
routes/console.php                                                                  |    7 +
routes/web.php                                                                      |    2 +
tests/Feature/OrderEncode/GatewayProviderBefore327.php                              |  200 +++++++++++
tests/Feature/OrderEncode/GatewayProviderTargetTest.php                             |  134 +++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment1Test.php                          |  524 ++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment2Test.php                          |  460 ++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment3Test.php                          |  528 ++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment4Test.php                          | 1034 ++++++++++++++++++++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsOrdersTest.php                              |  381 ++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsPageTest.php                                |  258 ++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSendTest.php                                |  450 ++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSweepTest.php                               |  384 ++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsTestCase.php                                |  300 ++++++++++++++++
35 files changed, 7889 insertions(+), 7 deletions(-)
```

## Story changes

`qa/stories.md` has the slice "Slice 327 - Purchase events through the gateway". Amendments 2 and 3 changed S-327.3.2, 3.3, 4.3, 5.1
to 5.6, 6.1 to 6.3, A1.1 and A1.3, and removed the retry schedule and `Retry-After`. They added S-327.A2 (findings 1, 2, 4 to 12
and T) and S-327.A3 (unclear calls, kill points, late answers, the panel and hidden resends). Amendment 4 updated the cases it changed and added S-327.A4 (A, B, C, 1 to 4 and T). Finding 13's
insert retry is S-327.A4.3; the rest of it is only described in this result.

## The findings

### Amendment 4

No finding was wrong. Each was checked in the code or tests first.

| Item | Result | Test (in `PurchaseEventsAmendment4Test` unless noted) |
|---|---|---|
| A outage uses up the backlog | **fixed** | `a4_a_*`; in the outage test, 6 of 50 orders were used and 44 were sent once |
| B session time zone | **fixed.** The live column type still has to be checked | `a4_b_*`, and MySQL |
| C any 404 can be held | **fixed:** only the exact answer. The live gateways aren't checked | `a4_c_*` |
| 1 waiting trials | **fixed.** Places aren't handed out in strict order: the last place is kept for one trial, and healthy orders use the first | `a4_1_*` |
| 2 page names | **fixed** | `a4_2_*` |
| 3 the event insert | **fixed, with a shorter lock wait**, after its own test found the first version never retried a real lock timeout | `a4_3_*`, and MySQL |
| 4 late `sent` | **fixed** | `a4_4_*` |
| T tests | **fixed**; a direct HTTP client is only covered by a source check | `a4_t_*`, the shared class, and `Amendment3Test` |
| cURL errors 6 and 7 | **left final, as decided.** The reviewer's own conditions weren't in the message | `a3_1_*` |
| The four double-count cases | **added** to "Can an order still be sent twice?" | none |
| Claims that were too strong | **corrected** below. The message didn't say which ones the review meant, so the result was reread. Others may remain | none |

**Corrected claims:** "never calls it again" and "never starts another call" now say the saved state must be intact, and which paths
were tested. "Every test checks this, and the tests cover every kill point" now gives the actual points and limits. A plain 404 isn't
assumed to be safe. The strict HTTP version check, the red counts, the 29 files and the `created_at` limits were also corrected.

**The reviewer's source prices,** through the real Upload to macro step and `insertRaw()`, as they work today:

| Source | COD and event value |
|---|---|
| `PRICE: ₱1.299` | `1.29`, 1.29 |
| `PRICE: ₱499-599` | `499`, 499.00 |
| `PRICE: ₱499 x2` | `499`, 499.00 |
| `PRICE: ₱1,29` | `129`, 129.00 |
| price field `499,599`, no matching PRICE line | `499599`, 499599.00 |

### Amendments 1 to 3 (as reported then)

| Finding | Checked in the code | Result | Test |
|---|---|---|---|
| 1 two values | real | **fixed**: the value is saved only while null, and checked again with `sending` | `a2_1` (2) |
| 2 uncoded refusals | real | **fixed** | `a2_2` (3 methods, 8 cases) |
| 3 late repeats | real | **replaced by amendment 3**: no repeats | `a3_*` |
| 4 source prices | real | **left, as decided**: a test shows today's behaviour (see below) | `a2_4` (4) |
| 5 banner reads | real (one settings read for each line, and two cache reads for each page) | **fixed** | `a2_5` |
| 6 64 KB | real | **fixed** | `a2_6` |
| 7 two names, one page id | real | **fixed**. The order's own `PAGE` is read before it's stopped | `a2_7` (2) |
| 8 reused ids | real | **fixed**; the rule against truncating stays | `a2_8` (3), `4_3` |
| 9 extra jobs | real | **fixed**: at most 50 in 6 hours without processing | `a2_9` (3) |
| 10 the one trial | real | **fixed** | `a2_10` (3), `5_3` |
| 11 trial order | real | **fixed** (and a problem in the first fix was found by its own test) | `a2_11` (5) |
| 12 go-live text | real | **fixed** | `a2_12` (39) |
| 13 no event after a crash | real | **left, as decided**: explained above | none |
| T the fake's URLs | real in the tests; `request()` wasn't wrong | **fixed in every purchase test** | all, `GatewayProviderTargetTest` (27) |

**Finding 4, as it works today, through the real Upload to macro step and `insertRaw()`.** The amendment 2 message didn't include the reviewer's examples, so **these four were chosen here. The
reviewer's are in the amendment 4 table above.** The event value is always the order's COD:

| Source | COD and event value |
|---|---|
| price cell `1,29`, no PRICE line | `129`, 129.00 |
| `PRICE: ₱499-599` | `499`, 499.00 |
| `PRICE: ₱1.299,00` | `1.29`, 1.29 |
| `PRICE: ₱499.999` | `499.99`, 499.99 |

## Rulings

Rulings from before are kept unless this list changes them. Amendment 4's are first.

- **The address hold:** "any other clear answer" means the answers in the hold table. Uncoded 401, 403, 400, 408 and unknown answers
  aren't 071's, so they hold the address. A proven answer is `sent`, a known refusal or 422 code with its own status, or the exact 502
  with a Meta code. The exact 404, other 422s and `in_progress` neither start nor end a hold. If one is the answer to the one try, the next hold is as long.
- **A blocked backlog wakes one order every 2 s for each address.** A page trial blocked by its address goes back to `paused`.
- **Place turns:** the last place is kept for one waiting trial. Other trials get no priority until they have the turn. This works
  with 2 workers or more. With one worker, two calls never run at once.
- **Every 404 that's too large counts as an uncoded 404** (`http_404`), so it counts toward the page pause.
- **The insert retry** shortens MySQL's lock wait for that one session, only during the insert. It's the only session setting changed.
- **In the numbered rulings below,** "an uncoded 404" in 3 now means only the exact missing-route answer, and in 8 the trials now also use place turns.

1. **The table is separate from 314's.** The sweep, not delayed jobs, handles waits. If the scheduler stops, so do held orders and
   checks for a value, and no order becomes unconfirmed until it runs again. **A stale `sending` order still isn't called.**
2. **Only the page's own key counts,** never the gateway-wide one.
3. **Changed: once an order has an unclear call, it's final.** Before that, the only answers that allow another call are the coded
   refusals with their own status, and an uncoded 404. A code with another status doesn't count as a refusal.
4. **Changed: there are no general retries.** There's no retry for a 429, connection errors, or Meta rate limits (the reasons are
   above). The last one is stricter than the table in amendment 3, because its third check fails.
5. **Changed: a 4xx that 071 doesn't prove came before Meta is unconfirmed** (400, 408, an unknown 409, and others). A 422 stays
   `failed`, as decided. Both are final.
6. **Changed: only a coded refusal can unlock the address, and only if it wasn't fully locked.** A new page id or site name always
   stops an order.
7. **Changed: `attempts` never goes down** (amendment 1 reset it to 0).
8. **Changed: only an order chosen by the sweep can be a trial.** A new order on a page waiting for its trial waits for the next sweep
   (about a minute). This replaces amendment 1's rule that let any order be the trial. Trials with no free place go first, and no new
   ones are chosen until they run.
9. **Changed: `skipped:off` is set by page name,** using the saved copy of `PAGE` and then the order's current `PAGE`. If an order now
   has a name that's on, it isn't stopped, and its saved name is corrected. If its order row is gone, it becomes `order_gone`. Each run
   reads at most 200 such orders and 1,000 names for each state. A switch turned off and on between sweeps is missed
   if no job runs in between.
10. **Changed: the go-live setting must be exact.** It must be ASCII text, with no spaces, `T` and `Z` in capitals, seconds, an
    offset up to ±14:00 with a colon, and a real date. Fractions of a second aren't accepted.
11. **The sweep runs one at a time** with a 300 s cache lock. If the lock is lost, two can run at once; see "The cache can't keep
    locks".
12. **The site name is never guessed.** The alert is a cache mark for the banner only. The page switch is
    `meta.purchase_events`. As soon as one page has it, the pages list gets a column for it. The value is the COD when it's saved:
    when the order is made, or at 1, 5, 15 or 60 minutes. The setup codes are 3, 10 and 200-299, and 102 and 190.

## Merge danger

**Nothing sends when it's released. Switching it on needs separate approval for each item in the last list.**

- **Incepxion:** every existing app, route, view and test-setup file changed here is identical at 2d2a3531 and 6ae5949b. `git merge-tree` onto 6ae5949b (base 2d2a3531, with the final code, tests, docs and stories) had **no conflict**. `qa/stories.md`, the only changed file that already differs between the sites, merges automatically. This was a three-way merge preview, not a cherry-pick, and the tests weren't run there. Its branch
  wasn't changed. **What may be different on Incepxion:** the values of `PURCHASE_EVENTS_SINCE`, `PURCHASE_EVENTS_QUEUE`,
  `FORBEAST_ORDERS_SITE` (or `APP_URL`), the gateway addresses and keys, `DB_QUEUE_RETRY_AFTER` and the cache; its page settings; its
  supervisor program and number of workers; its database data; and the files that already differ there and that this change doesn't
  touch (for example `config/jnt.php`). `qa/stories.md` may have its slices in another order. **Nothing else may be different:** all
  app, config, migration, view, route and test files from these commits must be the same on both sites.
- **Order of release:** code or migration first. Nothing is queued until the table is complete. Only "complete" is cached (10
  minutes). If the table is dropped while the code is on, each error is caught, and orders still work.
- **The site's Laravel and Guzzle versions** matter to the no-resend options, and **the gateway's** to the exact 404. After a Laravel update on
  the gateway, check its missing-route answer again. If it changes, that 404 is final and counts toward the page pause.
- **Restart the workers:** chatbot (Horizon), encode, web and `default`. Old processes make orders without events. An old `default`
  worker may have the old `GatewayProvider` loaded, without `target()`: its job reports an error and makes no call, and the sweep can
  add another job after 30 minutes. Check the scheduler too.
- **Queue load (the main risk):** see "Workers" below.
- **Reverting while jobs wait:** turn the site switch off, update the config cache, and restart the workers. Wait until there are no
  `waiting`, `paused`, `queued` or `sending` rows and the queue has no purchase jobs. Then revert the code. Otherwise, waiting jobs
  fail because their class is gone (they hold only an order id). **Keep the table.** Dropping it loses the record of which orders
  were called.
- **Never restore, empty or edit the state table, or empty `macro_output` (delete-all or `ClearLikhaOrders`), while this is on.** The
  `created_at` check makes an id that was used again less dangerous, not safe. Reused ids can also miss events.
- **Changing a page's id, address, name or key:** let its open orders finish first, or some will be missed.
- **After the release, while it's still off, check without changing anything:** the migration ran; the panel says "Sending is
  off"; `SELECT state, COUNT(*) FROM macro_output_purchase_events GROUP BY state` returns no rows; and there are no
  `Purchase event:` errors.

### Workers (a decision before switch-on; no settings were changed)

These sums assume 600 orders an hour, evenly spaced, with one call each and dedicated workers. They leave out overhead, bursts and
restarts. "Safe" means at most 70% busy. The call times are examples, not measurements. **There are no general retries any
more, so each order needs one call.** Held orders add at most one trial per page per 30 minutes.

- Work per hour = 600 x call time. Workers needed = work / (3,600 x 0.7), rounded up.
- Most calls an hour = min(workers, 2) x 3,600 / call time.

| Call time | Workers needed | With the 2-call limit | Smallest safe number |
|---|---|---|---|
| 1 s | 600 / 2,520 = 0.24, so 1 | 1 worker: 3,600 an hour (16.7% busy) | **1** (2 if one may be down) |
| 5 s | 3,000 / 2,520 = 1.19, so 2 | 1 worker: 720 an hour (83.3% busy). 2: 1,440 (41.7% busy) | **2** |
| 60 s | 36,000 / 2,520 = 14.29, so 15 (10 just to keep up) | 2 or more workers: **120 an hour** | **none under the 2-call limit** |

- **Use at most 2 workers.** More don't add calls while the locks work, and if the locks are lost, more workers mean more calls at
  once. **The earlier estimate of 4,200 calls an hour no longer applies:** a timeout is now one call, not up to seven.
- At 60 s, the backlog grows by 480 orders an hour, and orders made after about 36 hours pass the 6-day limit if the oldest go first.
  A safe limit needs 15 calls at once and 15 workers. That's a code change, and the gateway and Meta must be able to handle it.
- One page's trials with 60 s calls: see the table above (up to 150 minutes apart with 300 pages and 2 workers). Sums for orders
  don't include trials.

**If purchases stay on `default` (one worker per site, according to the repo's records):**

| Call time | Purchases use | TeleSMS sends |
|---|---|---|
| 1 s | 10 minutes an hour (16.7%) | keep up, if the other jobs fit in the other 50 minutes |
| 5 s | 50 minutes an hour (83.3%) | 10 minutes an hour are left for every other job. One job of up to an hour stops both |
| 60 s | 10 hours of work an hour | **can't keep up.** A job added after *t* hours waits about 9*t* hours. TeleSMS stops trying 6 hours after the order row is made, so one added after about 40 minutes is already too late when it runs: **`gave_up` without a call, so the customer gets no confirmation call unless someone resends it** |

The database queue takes the job with the lowest id that's ready. Forbeast order copies, chat pushes and uploads also wait. Replies,
sequences, encoding and Astra use other queues. `PURCHASE_EVENTS_QUEUE` can move purchases without changing code, after
the old jobs are finished.

**Before switching it on, each of these needs separate approval. None is part of this build:**

1. 071 is live on **every address** these pages use. Until then, the exact missing-route answer holds orders and pauses their page, and
   **any not sent within 6 days are missed.** Any other 404 makes each order called final, so use a test page first.
2. **Whether to accept the exact 404's remaining risk,** or make every uncoded 404 final. Check each live gateway's Laravel version, debug
   setting and path. Also check whether any proxy or load balancer resends POSTs, or could reach another Laravel app.
3. **Whether to accept the missed events:** every unclear call is missed, including connection failures, 429s, Meta's rate limits
   and calls during a gateway release. Or, do the gateway proposal first.
4. **The gateway's own calls to Meta** can still be resended by Guzzle or cURL, or tried again. Accept the risk, or change the gateway.
5. Meta's rule for duplicate events, which the docs label `likely`. Nothing here depends on it.
6. **Source prices (finding 4):** take read-only samples of source prices from both sites, and compare them with the final COD.
   Check commas used as decimals, ranges, European numbers and 3 decimals. Decide whether the value is correct enough to send.
7. The right Meta app is behind each address, and each page is connected to it there.
8. That app has `page_events` with Advanced access (and App Review if Meta requires it), and the permission is in its Facebook Login
   setup. Then **each page is reconnected**.
9. **Workers:** at most 2 dedicated workers, or a written decision to accept the delays on `default`. If calls can take 60 s, also
   decide on the 2-call limit.
10. On each site: **`macro_output.created_at` is `timestamp` with precision 0 (the query is above)**; no second or old copy of the app can
    send; no other system sends the same Purchase; `upload_lock_wait` isn't below 5 s; the site name; `DB_QUEUE_RETRY_AFTER` over 90 s; one shared cache that keeps locks; the workers and scheduler
    running; `innodb_flush_log_at_trx_commit = 1` and no copy that can be behind when used as the main database; and a
    database time zone without daylight saving time. Changing it between fixed offsets is tested and safe, but it's still best not to.
11. `EXPLAIN ANALYZE` on MySQL with production-size data on each site.
12. **The first event on one chosen page,** with someone checking the result on the gateway and in Meta Events Manager. This is a real
    event, so it needs its own yes.
13. A go-live time in the exact format, no earlier than the moment of switch-on, then pages one at a time.
14. Never truncate, restore or hand-edit the two tables while it's on.

# 327 - Send each new chat order to the gateway as a Purchase: result

## Plan

**This is the plan as it was before the build and amendment 1. Amendments 1 to 3 replaced parts of it (the retries, states, alert, `target`, trials and indexes). Everything after "What shipped" describes the final code.**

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
call reached Meta, the order is final (`failed:unconfirmed`), and this code never calls it again** (amendment 3). Only two answers allow
another call: a coded refusal that 071 gives before it calls Meta, and an uncoded 404 at the same address.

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
| 404 without a known code for that status, including HTML | `waiting`, `http_404` | **yes**, after at least 30 minutes, up to 6 days, **only at the same full address** | yes |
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
| An answer over 64 KB (reading stops at 64 KB) | `failed:unconfirmed`, `too_large` | never | no |
| A killed job, a job timeout, a lost result, or `sending` for 10 minutes | `failed:unconfirmed`, `no_result` | never | no |

071's exact shape means exactly its six keys: `status` is `failed`, `events_received` is null or 0, `meta_code` is an integer,
`meta_subcode` is an integer or null, and the other two are text or null. One more or one fewer key means unconfirmed.

Without a call: `skipped:off`, `skipped:no_gateway`, `skipped:no_value`, or `failed` with `too_old`, `target_changed`,
`no_site`, `bad_psid`, `order_gone` or `order_changed`. The old retry schedule, the `Retry-After` handling, and the 24-hour limit
from amendment 2 **are not in the code**. Amendment 3 replaced them, and the 24-hour limit was never built.

### 071's answers: which come before Meta

In 071 (2e53657b), the only code that calls Meta is in `App\External\PurchaseEvents::report()`. It runs last in
`PurchaseEventController::store`.

| Answer | Where 071 gives it | Before this request's call to Meta? | Here |
|---|---|---|---|
| 401 `unauthorized` | `AuthenticateSystem` middleware | **yes** | held |
| 404 `page_not_found`, 403 `page_kept` | `SendController::sendablePage` | **yes** | held |
| 404 `unknown_host`, 409 `app_not_connected` | `SendController::hostApp` | **yes** | held |
| 422 `page_not_sendable`, `page_not_connected` (`sendablePage`), validation (`$request->validate`) | before `report()` | yes | final, as decided |
| 404 with no code | no such route (071 not live), or a server that doesn't serve web requests (`ServeWebByRole`) | **yes, if the gateway app sent it** | held at the same address |
| 401 or 403 with no code | **071 never sends these** | not shown | final |
| 429 | `throttle:external-api`, before the controller. **071 sets no response for it** (`AppServiceProvider`), so it's Laravel's standard 429 with no code of its own | yes for 071's, but **it can't be told apart from a proxy's** | final |
| 409 `in_progress` | `report()`, when another call holds this order's lock | this call makes no call to Meta, but **the other one may** | final |

**Assumption to decide before switch-on:** no proxy replaces an answer with a plain 404 after the gateway has called Meta. If one did,
the order could be held and later sent again.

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
and **while the gateway can't be reached, each order called is missed**. Possible later change (not built): retry only when
Guzzle's own `ConnectException` context has error 6 or 7, `request_size` is 0 and `size_upload` is 0, with the new-connection
options on. That needs its own tests and approval.

### No hidden resends (rule 6)

| Layer | What could resend | What stops it here |
|---|---|---|
| **Guzzle** (`CurlFactory::finishError`) | **If cURL reports no error and no response, or error 65, Guzzle sends the POST again by itself, up to 3 times in all.** A test runs Guzzle's own code without a network and shows it | `_curl_retries => 2` makes Guzzle give up at once (tested with both cases). It's an **internal Guzzle option**, so the test must be run after every Guzzle update |
| **cURL (libcurl)** | A POST on a reused connection that closes before any answer can be sent again on a new connection | `CURLOPT_FRESH_CONNECT` and `CURLOPT_FORBID_REUSE`: a new connection each time, never kept. The options are tested; **what libcurl does with them isn't in this repository and can't be tested without a network** |
| HTTP | 100-continue, HTTP/2 refused streams, redirects | `expect` is false, HTTP/1.1, and no redirects (options tested; the version check would also pass if `version` weren't set) |
| Laravel HTTP client | `retry()` | not used (a test checks the source and fails if it's added). The app has no global HTTP middleware or options |
| Queue | `tries = 3`; a job taken again after `retry_after` or a killed worker | no `release()`, `backoff` or `retryUntil` (tested). A job calls only a `queued` order, and `sending` is saved before any call (tested at every kill point) |
| App | duplicate jobs, the sweep, switches, moves, pauses, an emptied cache | tested below |

**Can't be proved from this repository:** a proxy or load balancer that sends a POST to two servers; what libcurl does inside a
single call; and the gateway's own calls to Meta (see "Can an order still be sent twice?").

### States

| State | Meaning | Can it be called? |
|---|---|---|
| `waiting` | no clear value yet, a held refusal, or no free place | later |
| `paused` | the page is paused, or waits for its trial; `next_at` is the 6-day limit | later |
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
  0.0414 s, and **none took over 10, 30 or 60 s**.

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

A job also reads its order from `macro_output` by primary key (5 columns, now with `created_at`). The panel's page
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

**This site's code never starts another call after an unclear one.** Every test checks this, and the tests below cover every kill
point with every disturbance. These depend on things this code can't control:

1. **The gateway's own calls to Meta (not changed here).** It uses Laravel's HTTP client for its event call, with none of the
   protections above. Guzzle or cURL can resend the event after a connection failure, while the site makes one call. It also
   tries again after rate-limit codes (at 2 s and 10 s) and after an "invalid dataset" error, based on error text alone.
2. **A proxy or load balancer** that sends one POST to two servers. In the same way, a coded refusal from the second server could
   hide that the first one reached Meta.
3. **A plain 404 made by a proxy** after the gateway called Meta (the assumption above).
4. **A lost database write:** a database restored to an earlier time, a switch to a copy that was behind, or a crash without
   `innodb_flush_log_at_trx_commit = 1`. Any of these can return an order from `sending` to `queued`.
5. **Dropping or emptying the state table,** or changing an order's state by hand. If emptied `macro_output` reuses an id,
   the order's `created_at` must match its event to the second. Two orders made in the same second with the same id would still pass.
6. **Two order rows for one real order** (for example, the customer ordered twice) are two events, as specified.
7. cURL itself: a new connection for every call should stop its own resend, but that can't be proved without a network.

**The gateway's duplicate check isn't relied on.** `PurchaseEvents::report()` takes a lock on the page and order_ref, reads the
row, and returns it without calling Meta **only if its status is `sent`**. Otherwise it calls `send()` again, even if the earlier
failure had no answer from Meta. It saves the row in `record()`, **after** Meta answers. If that save fails, it logs a warning
and still answers. If the process stops first, there's no `sent` row. The lock lasts 120 s, and it's only a cache lock.

### Which orders can be missed?

- **One order for each unclear call:** timeouts, lost answers, any 5xx (including 502s during a gateway release), 429s, connections
  that fail, 409 `in_progress`, rate limits from Meta, and killed jobs or workers during a call. At one recent gateway
  release, the web log showed 36 502s on webhooks and 3 on message sends in two minutes. **This isn't a forecast:** purchase calls
  weren't live, and their rate and timing may be different.
- Orders with 401 or 403 without a known code, a 422 or a Meta setup code; orders still held or queued after 6 days; and orders
  whose page id or site name changed, or whose address changed after it was locked.
- Orders with no clear COD after 60 minutes, or with no valid PSID, page id or page key. Also, orders on a page that's off.
- **Finding 13: if the process stops between the order's commit and the event's insert, the order has no event.** This is usually a
  short gap: checks, cached reads and one insert. A settings, cache or database error there is reported, and has the
  same effect. There's no backfill. To find them later (read-only), compare chat orders since the go-live time on pages that were on
  with the state table. Check page names and switch times first, because an order can be missing for valid reasons.
  - **Option, not built:** insert the state row in the order's own transaction. **It isn't safe.** In MySQL, a deadlock
    cancels the whole transaction, so the order could fail too, and a savepoint doesn't prevent that. Waiting for a lock would also
    slow the order. `LiveOrder::create()` also has no transaction. A catch-up job would mean starting late orders, which is a
    backfill and isn't allowed.
- **Finding 8: a valid order isn't sent if its `created_at` is read back differently.** Both times come from the same PHP time
  when the order is made, and both are saved to the second, so microseconds don't matter (tested on SQLite and MySQL).
  If the same time zone is used to save and read, they match (tested at +08:00 and +00:00). **If the database session's time zone
  changes while an order is open, a `TIMESTAMP` reads differently, and the order is `order_changed` without a call.** On MySQL, an
  order saved at +08:00 and read at +00:00 differed by 8 hours. The result is a missed order, never a double one. Don't
  change the database's time zone while this is on. Servers in a zone with daylight saving time weren't checked.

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

1. **Every case has a passing test: 412 tests, 15,328 assertions, 0 failures** (Orders 35, Send 120, Sweep 18, Page 9, Amendment 1:
   37, Amendment 2: 62, Amendment 3: 104, the gateway provider comparison 27).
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

2. **Related tests: no failures, so there was nothing to compare with 2d2a3531.** All ran one at a time at b10d09d1, the last commit that changes code or tests: all of `tests/Feature/OrderEncode` (1,868 tests, including these 412), `tests/Feature/PageSettings` (209), and 29 Chatblast and Botcake files (429): the 22 gateway and queued-job files and the 8 Chatblast files that mention the banner (one is in both groups). PHPUnit's own deprecations are unchanged (46 for OrderEncode).** The full suite wasn't run.
3. **The order paths** are under Plan. The request, answers, SQL, plans and limits are above.
4. **The stories are in `qa/stories.md`**, with each changed case updated and new ones for both amendments. The preview loads nothing
   from outside (checked for URLs, scripts, links and imports). It hasn't been opened in a browser.
5. **The diff stat is below.** Every changed PHP file passed `php -l`.
6. **Merge danger** is below.

```
app/Console/Commands/PurchaseEventsSweep.php                                        |  25 ++
app/Http/Controllers/OrderEncodePurchaseEventsController.php                        |  21 ++
app/Jobs/SendPurchaseEvent.php                                                      |  37 +++
app/Services/Chatbot/GatewayProvider.php                                            |  31 ++-
app/Services/Chatbot/ProblemsPanel.php                                              |   5 +-
app/Services/OrderEncode/LiveOrder.php                                              |   4 +
app/Services/OrderEncode/PurchaseEvents.php                                         | 926 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
app/Services/OrderEncode/PurchaseEventsTable.php                                    | 109 ++++++++
app/Services/PageSettings.php                                                       |   6 +
config/purchase_events.php                                                          |  10 +
database/migrations/2026_11_30_100000_create_macro_output_purchase_events_table.php |  63 +++++
docs/specs/327-preview.html                                                         | 172 +++++++++++++
docs/specs/327-purchase-events-gateway.amendment-1.md                               |  16 ++
docs/specs/327-purchase-events-gateway.amendment-2.md                               |  29 +++
docs/specs/327-purchase-events-gateway.amendment-3.md                               |  27 ++
docs/specs/327-purchase-events-gateway.md                                           |  88 +++++++
docs/specs/327-purchase-events-gateway.result.md                                    | 727 +++++++++++++++++++++++++++++++++++++++++++++++++++++
phpunit.xml                                                                         |   3 +
qa/stories.md                                                                       |  83 +++++++
resources/views/order-encode/purchase-events.blade.php                              |  79 ++++++
resources/views/order-encode/telesms.blade.php                                      |   1 +
routes/console.php                                                                  |   7 +
routes/web.php                                                                      |   2 +
tests/Feature/OrderEncode/GatewayProviderBefore327.php                              | 200 +++++++++++++++
tests/Feature/OrderEncode/GatewayProviderTargetTest.php                             | 134 ++++++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment1Test.php                          | 518 ++++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment2Test.php                          | 462 ++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsAmendment3Test.php                          | 495 ++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsOrdersTest.php                              | 381 ++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsPageTest.php                                | 255 +++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSendTest.php                                | 449 +++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSweepTest.php                               | 384 ++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsTestCase.php                                | 243 ++++++++++++++++++
33 files changed, 5985 insertions(+), 7 deletions(-)
```

## Story changes

`qa/stories.md` has the slice "Slice 327 - Purchase events through the gateway". Amendments 2 and 3 changed S-327.3.2, 3.3, 4.3, 5.1
to 5.6, 6.1 to 6.3, A1.1 and A1.3, and removed the retry schedule and `Retry-After`. They added S-327.A2 (findings 1, 2, 4 to 12
and T) and S-327.A3 (unclear calls, kill points, late answers, the panel and hidden resends). Finding 13 is only described in this
result.

## The findings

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

**Finding 4, as it works today, through the real Upload to macro step and `insertRaw()`.** The message didn't include the reviewer's four
examples, and none were found in the files available to this build. **These four were chosen here and may not be
the reviewer's.** The event value is always the order's COD:

| Source | COD and event value |
|---|---|
| price cell `1,29`, no PRICE line | `129`, 129.00 |
| `PRICE: ₱499-599` | `499`, 499.00 |
| `PRICE: ₱1.299,00` | `1.29`, 1.29 |
| `PRICE: ₱499.999` | `499.99`, 499.99 |

## Rulings

Rulings from before are kept unless this list changes them.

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

1. 071 is live on **every address** these pages use. Until then, orders get a plain 404, are held at that address and pause their
   page. **Any not sent within 6 days are missed.**
2. **Whether to accept the plain 404 assumption,** or make uncoded 404s final. If final, orders called before 071 is live are missed.
   Also, check whether any proxy or load balancer between the site and the gateway resends POSTs or makes its own 404s.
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
10. On each site: the site name; `DB_QUEUE_RETRY_AFTER` over 90 s; one shared cache that keeps locks; the workers and scheduler
    running; `innodb_flush_log_at_trx_commit = 1` and no copy that can be behind when used as the main database; and a
    database time zone that won't change while this is on.
11. `EXPLAIN ANALYZE` on MySQL with production-size data on each site.
12. **The first event on one chosen page,** with someone checking the result on the gateway and in Meta Events Manager. This is a real
    event, so it needs its own yes.
13. A go-live time in the exact format, no earlier than the moment of switch-on, then pages one at a time.
14. Never truncate, restore or hand-edit the two tables while it's on.

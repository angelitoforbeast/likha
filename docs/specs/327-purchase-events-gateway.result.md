# 327 - Send each new chat order to the gateway as a Purchase: result

## Plan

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
`SendPurchaseEvent` job after its transaction commits. The job sends it to the page's gateway. `purchase-events:sweep` (every
minute) handles every wait. `/order-encode/purchase-events` (CEO only, read-only) shows the results. Everything is **off by
default**: both the site go-live time and the page setting must be on. Nothing was deployed, switched on or sent.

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

| Answer | State and code | Next |
|---|---|---|
| 200 with `status: sent` | `sent` | done; clears the page's pause and count |
| No answer (timeout, refused, any client error) | `waiting`, `no_answer` | retry |
| Any other 2xx, unreadable JSON, or a body over 64 KB | `waiting`, `not_confirmed` | retry |
| 409 `in_progress` | `waiting`, `in_progress` | retry |
| 429, or any 5xx not listed below | `waiting`, `http_<status>` | retry |
| 502 `failed` with Meta code 3, 10 or 200-299 | `failed:setup`, `meta_permission` | none; counts toward the page pause |
| 502 `failed` with Meta code 102 or 190 | `failed:setup`, `meta_token` | none; counts toward the page pause |
| **401, 403, 404 or 409 `app_not_connected`, with no earlier ambiguous answer** | `waiting`, the gateway's code if it is in the fixed list, otherwise `http_<status>` | **held:** no try used; not tried for 30 minutes; counts toward the page pause |
| The same answers **after** an ambiguous one | `failed:setup`, same code | none; counts toward the page pause |
| 422, 409 with any other code, or any other 4xx (408 included) | `failed`, code as above | none, and no pause |
| A redirect | `failed`, `redirect` | none, and it isn't followed |

A retry comes 1, 5 and 30 minutes, then 2, 6 and 12 hours after the last try (7 calls at most). A Retry-After of 1 s to 1 hour
can only make a wait longer. If the next try would be past 6 days, or the 7th try fails, the order is `failed` with its last
code. The gateway passes on any Meta code from 0 to 2147483647 (`GraphException::code`), so the setup codes are listed
explicitly. Its rate-limit codes (4, 17, 32, 613, 80006) are retried.

Without a call: `skipped:off`, `skipped:no_gateway`, `skipped:no_value`, or `failed` with `too_old`, `target_changed`,
`no_site`, `bad_psid` or `order_gone`. A call interrupted on the last try ends as `failed` with `no_result`. An order waiting
because its page is paused, the two places are taken, or the cache is down keeps its tries.

### Amendment 1: which answers come before Meta

In 071 (2e53657b), the only call to Meta is inside `App\External\PurchaseEvents::report()`. It runs last in
`PurchaseEventController::store`. Its result is 200 (sent), 502 (failed), or `null`, which the controller answers with 409
`in_progress`. Meta's own HTTP status is never passed on. An unexpected error would be a 500.

| Answer | Where 071 gives it | Before Meta? | Here |
|---|---|---|---|
| 401 `unauthorized` | `AuthenticateSystem` middleware, before the controller | **yes** | held |
| 404 `page_not_found` | `SendController::sendablePage`, the controller's first check | **yes** | held |
| 403 `page_kept` | `sendablePage` | **yes** | held |
| 422 `page_not_sendable`, `page_not_connected` | `sendablePage` | yes | final, no pause (as decided) |
| 404 `unknown_host` | `SendController::hostApp`, the second check | **yes** | held |
| 409 `app_not_connected` | `hostApp` | **yes** | held |
| 422 validation | `$request->validate`, before `report()` | yes | final, no pause (as decided) |
| 409 `in_progress` | `report()`, when another call has this order's lock | **This call doesn't call Meta, but the other one may** | ambiguous: retry |
| 429 | The `external-api` throttle, before the controller | yes, but it's ambiguous in the decision | retry |
| 404 with no code | No such route (071 not released), or a server that doesn't serve web requests (`ServeWebByRole`) | **yes**, if the gateway's app sent it | held |
| **401 or 403 with no code** | **071 never sends these.** Only something in front of the gateway can (a proxy or firewall) | **071's code can't prove it** | held by status, as the decision says |
| Any other 4xx | Not sent by 071's purchase code | not shown | final |

A proxy normally refuses a request before passing it on. If it passed the request on first and then answered 401, 403 or 404, that
order would be held even though it could have reached Meta. At the same gateway, a later try uses the same order_ref, so the
gateway's duplicate check applies, with the gap under Merge danger. **At a corrected address, another gateway or app may have no
record of the first call.** If that risk isn't acceptable, answers with no gateway code can be made final. The cost: every order
that gets a plain 404 while 071 isn't live is lost again.

### Amendment 1: states and tries

No state was added. **`attempts` now counts only calls that may have reached Meta:** every call except one recorded as a
refusal. An interrupted call counts too.

| When 401, 403, 404 or 409 `app_not_connected` arrives | Result |
|---|---|
| This is the order's only counted call (`attempts` = 1) | `waiting`, `attempts` back to 0, next check in 30 minutes. `target` keeps only its first half (order_ref and page id), so a corrected address can be used, but not a new order_ref or page id. The value and event time don't change |
| An earlier call may have reached Meta (`attempts` > 1) | `failed:setup`, never resent |

- A held order makes no call while its page is paused. When it's due, it becomes `paused` if its page still is. After 6 days
  without being sent, it's `failed` with `too_old`.
- **Page pause:** 401, 403, 404, 409 `app_not_connected` and Meta's setup codes in a 502 share one count. Three in a row pause the
  page for 30 minutes. Orders that got a Meta setup code in a 502 stay `failed:setup`, with no retry.
- **One trial per page per 30 minutes, whatever the answer:** before its call, the trial takes the page's next 30 minutes (under
  the page's lock). Before, a trial that timed out let another start in the next sweep. With 100 paused pages, the old code made
  **100 calls in one minute** (seen in the red run). Only a success ends the pause early.
- **Each sweep starts trials for at most 10 pages,** and only if the page has no order queued or being sent. A busy worker can't
  build up a trial job for each minute. New orders and due orders don't count toward the 10, but still make at most one call
  per page per 30 minutes.
- **Tested, 100 paused pages with 4 orders each, 100 minutes of one-minute sweeps:** 300 calls in three 30-minute windows, one per
  page per window, at most 10 a minute, at least 30 minutes apart on each page. The result is the same when each trial gets a
  404, no answer, a 500 or a Meta setup code. If the cache is emptied, a page can make at most 3 more calls before it pauses
  again. This is tested with jobs run one at a time. With two jobs at once, one more call can already be running.

### Migration SQL (from Laravel's MySQL grammar; not run on MySQL)

```sql
create table `macro_output_purchase_events` (`macro_output_id` bigint unsigned not null, `page_id` varchar(32) not null, `value` varchar(12) null, `event_time` int unsigned not null, `state` varchar(20) not null, `next_at` int unsigned null, `attempts` tinyint unsigned not null default '0', `target` varchar(16) null, `http_status` smallint unsigned null, `error_code` varchar(40) null, `meta_code` int unsigned null, `meta_subcode` int unsigned null, `failed_at` int unsigned null, `sent_at` timestamp null, `created_at` timestamp null, `updated_at` timestamp null, primary key (`macro_output_id`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `macro_output_purchase_events` add index `macro_output_purchase_due_idx`(`state`, `next_at`);
alter table `macro_output_purchase_events` add index `macro_output_purchase_page_idx`(`state`, `page_id`, `macro_output_id`);
alter table `macro_output_purchase_events` add index `macro_output_purchase_count_idx`(`state`, `event_time`);
alter table `macro_output_purchase_events` add index `macro_output_purchase_failed_idx`(`failed_at`, `page_id`, `error_code`);
```

It doesn't touch `macro_output` (no DDL, foreign key or lock). `down()` drops only this table. **That loses every order's
state, including which orders were sent, so nothing on the site would then show it.**

**Running it again (amendment 1).** MySQL commits each DDL statement by itself, so a whole migration can't be rolled back. In
MySQL 8 with InnoDB, each statement either finishes completely or changes nothing (atomic DDL). These are five statements: one
CREATE TABLE and one ALTER TABLE for each index. If one fails or the process stops, Laravel doesn't record the migration, so it
runs again next time:

1. No table: it creates the table. If there is one, it doesn't create it.
2. It compares the table with `PurchaseEventsTable`: every column's name, type (for MySQL, with the length and `unsigned`; older
   versions' `int(10)` widths are ignored) and whether it allows null; the primary key; and any index with one of our names. If
   anything is different, **it stops with a message that lists the differences and changes nothing**. It doesn't check defaults or
   the table's collation, and extra columns or indexes are allowed.
3. It adds only the missing indexes. It never drops, rebuilds or changes existing data.

| Table before the rerun | Result (tested on SQLite) |
|---|---|
| 0, 1, 2 or 3 of the 4 indexes made | only the missing 4, 3, 2 or 1 are added (the only DDL that runs); the row in it doesn't change |
| Complete | no DDL or write at all; the table, indexes and row are the same |
| A missing column, a different type, no primary key, or one of our index names on other columns | stops with a message naming the table and the problem; its SQL doesn't change |

`ready()` uses the same check, so **until the table is complete nothing is queued and orders work as before** (tested after each
number of indexes). Only "complete" is cached, for 10 minutes. While the site switch is on but the table isn't complete, each new
order on a page that's on runs these schema checks. One CREATE TABLE statement with all four indexes would close the gap on
MySQL, but it would need separate MySQL SQL alongside the SQLite version, and these checks would still be needed. So it isn't
simpler, and it wasn't used. **Neither way was run on MySQL.** A unit test checks the MySQL type rules with made-up
column data. They were also compared with the CREATE TABLE above.

### Queries and plans

`t` is `macro_output_purchase_events`. The plans and times are from SQLite with 500,000 made-up rows over 30 days, 100 pages and
30-day-old data mixed in. Measured again for amendment 1: the panel, the banner's source, a sweep with one page off and one page ready for its trial, and
a sweep with the site off. Each of their 114 selects on `t` ran 5 more times: the mean of their averages was 0.0002 s, the
maximum 0.0090 s, and **none took over 10, 30 or 60 s**.

| # | Final SQL | SQLite plan | Avg / max |
|---|---|---|---|
| Q1 | Panel: `select state, COUNT(*) AS week, SUM(CASE WHEN event_time >= ? THEN 1 ELSE 0 END) AS today, MIN(event_time) AS oldest from t where state in (?, ... 10) and event_time >= ? group by state` | SEARCH, covering `count_idx (state=? AND event_time>?)` | 0.0080 / 0.0090 s (second-to-last run) |
| Q2 | Panel (`limit 50`, the last 7 days) and banner (`limit 500`, today): `select page_id, error_code, COUNT(*) AS n, MAX(failed_at) AS last_at from t where failed_at >= ? group by page_id, error_code order by last_at desc limit ?` | SEARCH, covering `failed_idx (failed_at>?)`, then temporary B-trees for the group and the order | panel 0.0050 / 0.0051 s, banner 0.0006 / 0.0010 s (second-to-last run) |
| Q3 | Sweep, for `sending`, `paused`, `queued` and `waiting`: `select * from t where state = ? and next_at <= ? order by next_at asc limit ?` (at most 200) | SEARCH, `due_idx (state=? AND next_at<?)` | see the total above |
| Q4 | Sweep, 3 times: `select page_id, MIN(macro_output_id) AS first_id from t where state = ? group by state, page_id` | SEARCH, covering `page_idx (state=?)` | see the total above |
| Q5 | Sweep, once per page whose pause has ended or that has been released (100 pages in the second-to-last run): `select * from t where state = ? and page_id = ? order by macro_output_id asc limit ?` | SEARCH, `page_idx (state=? AND page_id=?)` | see the total above |
| Q6 | Sweep, once per page ready for a trial: `select exists(select * from t where state in (?, ?) and page_id = ?) as "exists"` | SEARCH, `page_idx (state=? AND page_id=?)` | see the total above |
| Q7 | Sweep, a page that's off: `select macro_output_id from t where state = ? and page_id = ? order by macro_output_id asc limit ?` | SEARCH, covering `page_idx (state=? AND page_id=?)` | see the total above |
| Q8 | Sweep, site off: `select macro_output_id from t where state in (?, ?, ?) limit 200` | SEARCH, covering `count_idx (state=?)` | see the total above |

These use the primary key or `(provider, key, active)`: the state row (`where macro_output_id = ?`), the order
(`macro_output where id = ?`, 4 columns), the first order of each waiting page (`id, PAGE` with `id in (...)`), and the panel's
page settings (`limit 2000`). All writes use the primary key, and also the state, try number and, except for `sending`, `next_at`.
When the site is off, the sweep also runs Q3 for `sending`. `ready()` runs Laravel's table, column and index checks at most every 10
minutes once the table is complete.

**What MySQL may do differently:** for Q1 it can choose a range over each `state` in `count_idx`, or scan the whole index
if it expects most rows to match. Q2 reads the `failed_at` range, where rows without a failure are null, and uses a temporary
table and a filesort. Any of them may use a different index. For Q4 it may use a loose index scan ("Using index
for group-by") or read every row in that state. During a long pause there can be about 86,000 paused rows (600 an hour for 6
days). **Run `EXPLAIN ANALYZE` on Q1-Q8 with production-size data before the release.**

### Queue, calls and limits

| Item | Value |
|---|---|
| Queue and workers | `default` on the `database` connection, with **one worker per site** (088's server list, 283). Likha's and Incepxion's live workers weren't checked |
| Other jobs on it (their own timeouts) | 314's TeleSMS send (30 s) and the Forbeast order copy (60 s); chat push (60 s); image-flow check (60 s); J&T cancel (120 s); the Chatblast build (280 s), page checks (1800 s); J&T checker (600 s) and sync (up to 3600 s); page settings and Botcake syncs (up to 3600 s); ad and payment uploads (up to 3600 s); Meta ads sync (1800 s); J&T stickers (up to 3600 s); Boardroom turns (1800 s); and others. On Incepxion, also J&T print runs (1800 s) |
| Calls per job | 1 at most, with no sleep |
| Longest wait in a worker | **60 s for the call** (5 s of it to connect). The job is stopped at 90 s |
| Calls per order | 7 at most |
| Calls at once on the site | 2 at most (a 120 s lock each). One worker can only make 1 |
| Put back (no place) | 60 s, with no try used and no wait in the worker. If the cache is down, 5 minutes |
| Interrupted call / lost job | 10 minutes / 30 minutes |
| `retry_after` | 1900 s by default, longer than the job's 90 s, which is longer than the 60 s call |
| Sweep | Every minute, at most 200 orders queued. At most 100 come from pages whose pause has ended |
| Page pause | After 3 setup failures in a row (held refusals included): 30 minutes, then at most one call per page per 30 minutes until one succeeds. The sweep starts at most 10 of these a minute |

### What the panel shows

- Whether the site switch is on and since when, and how many pages are on.
- Orders by state, for today and the last 7 days (Manila).
- How old the oldest waiting order is, including orders that are queued, paused or being sent.
- Up to 50 page-and-cause lines: page name, a fixed cause, the number of orders, and **the time of the last failure** (amendment 1).
  They include orders held after a refusal. Once an order is sent, skipped as off or without a value, or waiting after an ambiguous
  answer, it's no longer counted.

**Why a new column, `failed_at` (4 bytes):** `updated_at` also changes when a held order is moved without a call, so it
can't give the time of the failure. `failed_at` is set when the problem happens, stays the same when an order is moved without
a call, and is cleared when the order no longer has one. It also covers orders that fail without a call, such as `too_old`.

It has no buttons, forms, PSIDs or order contents. If a page id isn't saved for any page, it shows "Unknown page", never the id.
The TeleSMS page links to it. The other three order-encode pages don't. The numbers are kept for 60 s, but whether the site switch
is on is read each time. A static preview with made-up data is in `docs/specs/327-preview.html`.

### Amendment 1: the alert and everything that reads the events feed

**A purchase alert no longer adds or changes a settings row.** When a page pauses, the first time that Manila day and its cause are
saved in the cache. Only the banner reads that mark, through `PurchaseEvents::alerts()`. The banner has a new source in
`ProblemsPanel`, with one yellow line per paused page: "Purchase events paused (replies are not affected): <cause>. Orders: <n>".
It's shown while the page is paused or waiting for a successful trial and today's mark exists. Each order with a setup failure
today that still has that problem is counted. "Done" hides the line until the next day's first mark. A cause that changes later
that day doesn't bring it back. Until that day's first failed trial, there's no line after midnight.

Yellow lines aren't counted as urgent. If this source fails, it reports the fault and shows no line, so the other lines, the
urgent count, the order of the other lines and the banner's time don't change (tested). It only adds its own line, which can add
its page to the banner. Someone can also acknowledge the line, as with any other. That saves a `chatbot.problem_ack.*` setting,
which the feed doesn't read.

| Reader | What it reads | What it does with a purchase alert |
|---|---|---|
| `GET /api/chatbot/provider-events` (`ChatbotProviderEventsController`), read by an outside alarm (specs 117 and 214 call it "Events feed for Mira") | `chatbot.auto_switch` and `chatbot.auto_switch_alert` rows | **nothing: there's no row** (tested). Before, it would have sent the alert out |
| `ProblemsPanel::events()` (the banner's "Failover at HH:MM:" lines) | the same two keys | **nothing.** Its code wasn't changed |
| `ProblemsPanel`, the new `purchases` source, shown by `layouts/chatblast.blade.php` and returned by `ChatbotProblemAckController` | the cache mark and the new table | shows the yellow line. It only displays it |
| `ForbeastWatch` (its burst holds), `chatbot:forbeast-watch`, `GatewayFailover::lastSendSwitch` | `chatbot.auto_switch` only | nothing. **These are the readers that can act on failover state** |
| `BotHealth::switches` (its screen and `/api/chatbot/health`), and the automatic switch on the chatbot pages list | `chatbot.auto_switch` only | nothing |
| The change history in `/chatbot/pages`, the page settings grid with its changes and history, and `PageSettings` reads | settings rows in general | nothing, because there's no row. They would have shown the old alert |

In this repository, only `GatewayFailover::alert()` writes `auto_switch_alert`. `PurchaseEvents` doesn't use that class any more.
Programs outside this repository can only be listed from its docs.

## Evidence per done-when item

1. **Every case has a passing test: 245 tests, 6,188 assertions, 0 failures** (Orders 35, Send 132, Sweep 18, Page 9, Amendment
   1: 51).
   - **Orders:** before the migration and service existed, its 35 tests failed only because the migration file was missing, which
     shows only that the code wasn't there. With the service built and the two `LiveOrder` calls removed, 7 of the 1.1 and 1.2
     tests failed because nothing was queued.
   - **Send, Sweep and Page were never red first.** They were written before the service but first run after it. The mutation
     checks below cover this.
   - **Amendment 1 was red first:** its 51 tests ran on the old code before any change. **43 failed** (11 errors and 32 failures).
     Six of the 11 errors were for the missing class `PurchaseEventsTable`. The other 8 passed because they check behaviour that
     shouldn't change: 5 final answers, the 502 setup codes, the separate causes, and a complete table. After the change, 14
     tests in the original files failed for the reasons the decisions give (9 Send, 2 Sweep, 3 Page), so their expectations
     changed. One Sweep test was added after the mutation run below.
   - **Mutation checks: each rule was broken once, then restored.** Tests caught 11 of the first 12 before the attempt-number test
     was added, then all 12. With the amendment code, they caught 11 of the 12 again: **"no single trial order" survived**,
     because taking the next 30 minutes before the call means the old test no longer reaches the lock. A test for the moment
     before those 30 minutes are taken was added, and then that check was caught. The 25 amendment checks were all caught.
     Final results:

| # | Rule broken | Result |
|---|---|---|
| 1 | attempt number not checked | caught (Tests: 2, Assertions: 6, Failures: 1) |
| 2 | no single trial order | survived (Tests: 1, Assertions: 8); **caught** after the new test (Tests: 2, Assertions: 15, Failures: 1) |
| 3 | gateway-wide key allowed | caught (Tests: 1, Assertions: 6, Failures: 1) |
| 4 | moved target still called | caught (Tests: 7, Assertions: 23, Failures: 6) |
| 5 | three calls at once | caught (Tests: 1, Assertions: 5, Failures: 1) |
| 6 | other scripts' digits accepted | caught (Tests: 46, Assertions: 92, Failures: 3) |
| 7 | any 200 is sent | caught (Tests: 44, Assertions: 322, Failures: 6) |
| 8 | switch not checked before the call | caught (Tests: 1, Assertions: 5, Failures: 1) |
| 9 | off pages not stopped by the sweep | caught (Tests: 1, Assertions: 8, Failures: 1) |
| 10 | a call when the cache fails | caught (Tests: 1, Assertions: 3, Failures: 1) |
| 11 | raw gateway error code stored | caught (Tests: 45, Assertions: 354, Failures: 4) |
| 12 | event time read from the database | caught (Tests: 9, Assertions: 38, Failures: 1) |
| 13 | Decision 1: a refusal before Meta is final | caught (Tests: 37, Assertions: 4532, Errors: 1, Failures: 12) |
| 14 | Decision 1: a refusal after an ambiguous answer is held | caught (Tests: 37, Assertions: 4571, Failures: 10) |
| 15 | Decision 1: an interrupted call is not ambiguous | caught (Tests: 37, Assertions: 4587, Failures: 1) |
| 16 | Decision 1: a refusal uses a try | caught (Tests: 37, Assertions: 4537, Failures: 12) |
| 17 | Decision 1: refusals do not pause the page | caught (Tests: 37, Assertions: 4582, Failures: 6) |
| 18 | Decision 1: a held order keeps the wrong address | caught (Tests: 37, Assertions: 4584, Errors: 1) |
| 19 | Decision 1: a held order may change its reference | caught (Tests: 37, Assertions: 4586, Failures: 1) |
| 20 | Decision 1: a held order is tried again at once | caught (Tests: 37, Assertions: 4547, Failures: 8) |
| 21 | Decision 1: a 422 is a setup refusal | caught (Tests: 37, Assertions: 4584, Failures: 3) |
| 22 | Decision 1: a trial does not take the next 30 minutes | caught (Tests: 37, Assertions: 3513, Failures: 4) |
| 23 | Decision 1: no limit on trial pages per run | caught (Tests: 37, Assertions: 2431, Failures: 4) |
| 24 | Decision 1: a trial job is added each minute | caught (Tests: 37, Assertions: 4585, Failures: 1) |
| 25 | Decision 2: a Meta setup code is held like a refusal | caught (Tests: 51, Assertions: 4726, Failures: 2) |
| 26 | Decision 2: a Meta setup code does not count | caught (Tests: 57, Assertions: 4785, Failures: 6) |
| 27 | Decision 3: the missing indexes are not added | caught (Tests: 7, Assertions: 40, Failures: 1) |
| 28 | Decision 3: a different table does not stop it | caught (Tests: 7, Assertions: 63, Failures: 4) |
| 29 | Decision 3: ready with missing indexes | caught (Tests: 7, Assertions: 42, Failures: 1) |
| 30 | Decision 3: types not checked | caught (Tests: 7, Assertions: 73, Failures: 2) |
| 31 | Decision 3: primary key not checked | caught (Tests: 7, Assertions: 75, Failures: 1) |
| 32 | Decision 4: the alert is a row of the events feed | caught (Tests: 3, Assertions: 16, Failures: 3) |
| 33 | Decision 4: the banner line is urgent | caught (Tests: 3, Assertions: 37, Failures: 1) |
| 34 | Decision 4: an alert at every pause, not once a day | caught (Tests: 5, Assertions: 60, Failures: 2) |
| 35 | Decision 4: a banner failure reaches the banner | caught (Tests: 3, Assertions: 38, Failures: 1) |
| 36 | Decision 5: the time of the newest order | caught (Tests: 8, Assertions: 56, Failures: 2) |
| 37 | Decision 5: a sent order stays a problem | caught (Tests: 3, Assertions: 19, Failures: 2) |

   - Some checks have limits. "Two workers at once" runs the second worker inside the first one's fake call. "Two sweeps at once"
     are run one after another. The tests don't use two real database connections. Failed-job records weren't created:
     the job payload holds only the order id, and `run()` catches its own errors.
2. **Related tests: no failures, so there was nothing to compare with 2d2a3531.** All ran one at a time at 1bd6127c, the last commit that changes code or tests: all of `tests/Feature/OrderEncode` (1,701 tests; this covers LiveOrder, Upload, FlowEncode, the Runner, both imports and TelesmsOrders), `tests/Feature/PageSettings` (209), and 29 Chatblast and Botcake files (429). Those are the same 22 gateway and queued-job files as before, plus the 8 Chatblast files that mention the problems banner (one is in both groups). PHPUnit reports its own deprecations for these folders (46 for OrderEncode, as before). The full suite wasn't run.
3. **The order paths** are under Plan. The request, answers, SQL, plans and limits are above.
4. **S-327 is in `qa/stories.md`**, and the preview has no outside references (checked for URLs, scripts, links and imports).
5. **The diff stat is below.** Every changed PHP file passed `php -l`. Push details are in the report.
6. **Merge danger** is below.

```
app/Console/Commands/PurchaseEventsSweep.php                                        |  25 +++
app/Http/Controllers/OrderEncodePurchaseEventsController.php                        |  21 ++
app/Jobs/SendPurchaseEvent.php                                                      |  34 +++
app/Services/Chatbot/GatewayProvider.php                                            |  31 ++-
app/Services/Chatbot/ProblemsPanel.php                                              |   5 +-
app/Services/OrderEncode/LiveOrder.php                                              |   4 +
app/Services/OrderEncode/PurchaseEvents.php                                         | 778 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
app/Services/OrderEncode/PurchaseEventsTable.php                                    | 100 +++++++++
app/Services/PageSettings.php                                                       |   6 +
config/purchase_events.php                                                          |  10 +
database/migrations/2026_11_30_100000_create_macro_output_purchase_events_table.php |  58 +++++
docs/specs/327-preview.html                                                         | 163 +++++++++++++++
docs/specs/327-purchase-events-gateway.amendment-1.md                               |  16 ++
docs/specs/327-purchase-events-gateway.md                                           |  88 ++++++++
docs/specs/327-purchase-events-gateway.result.md                                    | 543 +++++++++++++++++++++++++++++++++++++++++++++++
phpunit.xml                                                                         |   3 +
qa/stories.md                                                                       |  58 +++++
resources/views/order-encode/purchase-events.blade.php                              |  73 +++++++
resources/views/order-encode/telesms.blade.php                                      |   1 +
routes/console.php                                                                  |   7 +
routes/web.php                                                                      |   2 +
tests/Feature/OrderEncode/PurchaseEventsAmendment1Test.php                          | 561 +++++++++++++++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsOrdersTest.php                              | 381 +++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsPageTest.php                                | 255 ++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSendTest.php                                | 518 +++++++++++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSweepTest.php                               | 369 ++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsTestCase.php                                | 200 ++++++++++++++++++
27 files changed, 4303 insertions(+), 7 deletions(-)
```

## Story changes

`qa/stories.md` has a new slice, "Slice 327 - Purchase events through the gateway" (S-327.1 to S-327.6), with every case from the
spec. Added: a page turned off and on again between tries (2.2); a late answer while a newer call is running (3.2); a site name
that changes (3.3); and the sweep sharing its 200 orders (5.6).

Amendment 1 adds S-327.A1.1 to S-327.A1.5, one for each decision that changes behaviour. It updates S-327.5.1, 5.3, 5.4, 5.6, 6.1
and 6.3.

## Rulings

1. **A new table, not 314's.** The reasons are in the Plan. 314's send, sweep, resend and panel don't change.
2. **The sweep replaces delayed jobs.** With delayed jobs, a page paused for days would keep putting its orders back on the
   shared queue. With the sweep, waits can be up to a minute longer, and **if the scheduler stops, retries and checks stop too**.
3. **Only the page's own key counts.** A page that only has the gateway-wide key (which message sends accept) is
   `skipped:no_gateway`. The spec asks for "its own gateway key"; with the gateway-wide key, every page would look set up.
4. **An order never moves after a call that may have reached Meta.** Before the first call, the job saves two hashes in `target`,
   one for order_ref and page id and one for the address. **Changed by amendment 1:** an order refused before Meta keeps only the
   first, so it can use a corrected address, which is often the fix for a 404 or `app_not_connected`. Its order_ref and page id
   still can't change. Otherwise, if any of the three changes, the order fails with `target_changed` and makes no call. A missed event is better than one counted
   twice. A new page id always stops the order, even before the first call, because a PSID belongs to one page. A new key
   for the same address is fine.
5. **The site name is never guessed.** `ForbeastOrders::site()` (314) removes odd characters and falls back to `likha`. Here
   the setting must be exactly `likha` or `incepxion`, ignoring case. If it's empty, the `APP_URL` host must contain exactly one
   of them. Otherwise nothing is sent. For valid settings, the result is the same as 314's.
6. **Changed by amendment 1: refusals before Meta and Meta's setup codes both count toward the pause and alert.** Refused orders are
   held, unless an earlier answer was ambiguous. A 422 doesn't count. Orders that haven't paused their page yet are also held
   for 30 minutes, so one order can't use up all 3 counts in a few minutes. **401 and 403 without a gateway code are held by status,
   but 071's code can't prove they come before Meta.**
7. **A 2xx that isn't "sent" is retried like a lost answer.** The gateway doesn't send a "sent" order twice. A redirect fails at
   once, because the address is wrong.
8. **The setup codes** are 3, 10 and 200-299 (permission), and 102 and 190 (token). Temporary failures don't reset the count of
   setup failures in a row; only a success does.
9. **Changed by amendment 1: the alert is a cache mark that only the banner reads.** There's no settings row or feed event, and
   nothing can act on it. If the cache is emptied, today's line disappears until the page pauses again, and then that day can
   have a second alert. If the mark can't be saved, the pause still starts, and a later failed trial tries to save it again.
10. **The page switch** is `meta.purchase_events`, saved through the existing page-settings save (`on` or `off` only, with its
    history). No fixed column was added. **As soon as one page has the setting, the pages list adds a column for it**, as it
    does for any setting. A permanent column would need one line in `PageSettingsGrid::KNOWN` and updates to the two test
    lists of columns. It would also add another column for everyone. The save endpoint was tested, but not adding a
    new setting on the page.
11. **The value is set when the order is created, if its COD is already clear.** Otherwise it's set at the first check that finds
    it. The checks are 1, 5, 15 and 60 minutes after the order was created. **The COD is checked as it is in the order row:**
    `insertRaw` may already have removed commas from its price ("1,29" becomes "129"), and this check can't see that.
12. **Both switches are checked just before the two-call limit and the call itself.** The sweep also checks each page with waiting
    orders every minute, using the page name of that page id's oldest order. So if a page is off for at least one sweep, its
    waiting orders stop. A switch turned off and on between sweeps isn't noticed unless a job runs in between.
13. **Amendment 1: at most one trial per page per 30 minutes, whatever the answer**, not just after a setup failure. If a trial
    gets no answer, the page waits another 30 minutes. This is slower, but it's what stops a storm.
14. **Amendment 1: the migration and `ready()` share one class, `PurchaseEventsTable`**, so the two checks can't differ. This
    migration therefore needs that class. A later change to the table needs its own migration, and the class must keep
    describing what this migration makes.

## Merge danger

**Nothing sends when it's released. Switching it on needs separate approval for each item in the last list.**

- **Incepxion:** every existing app, config and test-setup file changed here, including `ProblemsPanel`, is identical at 2d2a3531 and 6ae5949b. `git merge-tree`
  onto 6ae5949b (base 2d2a3531, final code, stories and docs) showed **no conflict**. `qa/stories.md`, the only changed file that
  already differs between the sites, merges automatically. This was a three-way merge preview, not a cherry-pick. The new docs don't exist there. Incepxion's branch wasn't
  changed, and the tests weren't run on it.
- **Order of release:** code or migration first, on either site. Without the table, nothing is queued and orders work as before.
  With the table and old code, nothing uses it. Only "the table is complete" is cached (10 minutes), so if it's dropped while
  the code is live and on, queueing fails for up to 10 minutes. Each failure is caught and reported, and orders still work.
- **Restart the workers:** orders are created in the chatbot (Horizon), encode and possibly web processes; the `default` worker
  sends events. Old processes create orders without events. An old `default` worker may have the old `GatewayProvider` loaded,
  without `target()`. The job catches that error, and the sweep queues the order again 30 minutes later. Restart all of them
  before switch-on, and check that the scheduler is running.
- **Queue load (the main risk): a decision before switch-on, not part of this build.** See "The separate worker" below. At 60 s a
  call, `default` can't keep up and TeleSMS orders are lost. Chat replies, sequences, encoding and Astra use other queues.
- **Reverting while jobs wait:** turn the site switch off first (clear `PURCHASE_EVENTS_SINCE`, then run `config:cache` and restart
  the workers). Each sweep marks up to 200 waiting, paused or queued orders `skipped:off`; jobs already queued then do nothing.
  Wait for the open rows and the queue to clear before reverting. **If the code is reverted first, any waiting
  `SendPurchaseEvent` jobs fail because the class is gone.** Their failed-job records hold only an order id. Keep the table.
  Dropping it loses the record of what was sent.
- **Changing a page's id or address:** orders already being tried, and orders whose page id changed, fail with `target_changed`
  and aren't resent. With a new address, orders not yet tried use it. Changing a page's name in settings but not in its order
  rows can leave the old name without its switch, so its waiting orders become `skipped:off`. To avoid missed events, first let the
  page's waiting orders finish.
- **Duplicates depend on the gateway and Meta.** The gateway locks each page and order_ref, and answers a saved `sent` without
  calling Meta (`PurchaseEvents::report`). **But it saves `sent` only after Meta accepts the event. If that save fails, or
  the gateway stops first, a retry goes to Meta again.** Then only Meta's matching on `event_id` (our order_ref)
  can prevent a second count. The gateway's comment says Meta does this; it wasn't checked here.
- **Emptying `macro_output`:** `DELETE /macro/gsheet/delete-all` and the `ClearLikhaOrders` job run `MacroOutput::truncate()`,
  which makes MySQL start its ids again. New orders with old ids then already have a state row, so **their events are
  missed**. If this table is emptied too, the order_ref values repeat: for one already sent, the gateway answers `sent` from its old
  record without calling Meta. Never empty either table once this is on without a new plan for order_ref.
- **After the release, check without changing anything (it's still off):** the migration ran on each site; the panel shows
  "Sending is off"; `SELECT state, COUNT(*) FROM macro_output_purchase_events GROUP BY state` returns no rows; and the sweep
  runs without `Purchase event:` errors.

### The separate worker (a decision before switch-on, not part of this build)

No worker setting was changed. These sums assume that 600 orders an hour arrive evenly, each needs one call, and nothing else
runs on the workers. They leave out retries, database and cache time, bursts and restarts. "Safe" here means **no more than 70%
busy**, which leaves room for them. None of these times was measured.

- Work per hour = 600 × call time. One worker has 3,600 s an hour.
- Workers needed at 70% = work ÷ (3,600 × 0.7), rounded up.
- **The feature makes at most 2 calls at once, so more than 2 workers add no calls.** Most calls an hour = min(workers, 2) × 3,600
  ÷ call time. A third worker would only put orders back.

| Call time | Work per hour | Workers needed at 70% | Most calls per hour with the 2-call limit | Smallest safe number |
|---|---|---|---|---|
| 1 s | 600 s | 600 ÷ 2,520 = 0.24, so 1 | 1 worker: 3,600 (16.7% busy) | **1** |
| 5 s | 3,000 s | 3,000 ÷ 2,520 = 1.19, so 2 | 1 worker: 720 (83.3% busy); 2 workers: 1,440 (41.7% busy) | **2** |
| 60 s | 36,000 s | 36,000 ÷ 2,520 = 14.29, so 15. Just keeping up needs 10, at 100% busy | 2 or more workers: **120** | **none with the 2-call limit** |

- **At 60 s, no number of workers is enough.** Two workers make 120 of 600 calls an hour, so 480 more wait each hour. If the oldest
  go first, an order made after *t* hours waits about 480*t* ÷ 120 = 4*t* hours. Orders made after about 36 hours of this would pass
  the 6-day limit (144 ÷ 4). Keeping up needs a limit of at least 10 calls at once (15 to be safe) **and** that many workers.
  That's a code change, and the gateway and Meta must be able to handle it.
- **If 60 s means timeouts, it's worse.** Each order is then due up to 7 calls. If that lasts long enough, that's up to 600 × 7 = 4,200
  calls an hour, or 70 worker-hours every hour. That's 70 calls at once just to keep up, or 100 to be safe.
- A worker restarting, or stuck for up to 90 s on one job, also takes a share of the time. At 1 s, 1 worker is enough for the load,
  but with no spare. Use 2 if one can be down.
- **To change this without code:** set `PURCHASE_EVENTS_QUEUE` to its own queue and add its workers on each site. `retry_after`
  (1,900 s) is already longer than the 90 s job. Pause purchases before changing it, so no old job is left on `default`.

**If purchases stay on `default` (1 worker per site)**, along with its other jobs, some up to an hour long:

| Call time | Purchase time per hour | What happens to TeleSMS sends |
|---|---|---|
| 1 s | 10 min (16.7%) | It can keep up. A TeleSMS job waits behind older purchase jobs, usually for seconds. The other jobs need the remaining 50 minutes |
| 5 s | 50 min (83.3%) | Only 10 minutes an hour remain for TeleSMS sends, Forbeast order copies and everything else. If they need more, the backlog grows. A one-hour job stops both, then they catch up slowly |
| 60 s | 10 hours | **It can't keep up.** Each hour brings 10 hours of purchase work, so a job added after *t* hours waits about 9*t* hours. **TeleSMS stops 6 hours after the order's row was made (`retryUntil`), so a job added after about 40 minutes (6 ÷ 9 hours) is already too late when it runs. It fails as `gave_up` without a call, so those customers get no confirmation call** unless someone resends it |

The database queue takes the job with the lowest id that's ready. An encode-flow order's TeleSMS send is a new job, added after
the encode result. It joins behind every ready purchase job with a lower id. These are first calls only; purchase retries make it
worse. Forbeast order copies, chat pushes and uploads wait too. Chat replies, sequences, encoding and Astra don't.

**Before switching it on, each of these needs separate approval. None is part of this build:**

1. The gateway's 071 is live on **every address** these pages use. Until then, a call gets a 404. Orders are held and their page
   is paused, but **any not sent within 6 days are lost** (ruling 6).
2. The **right Meta app** is behind each address, and each page is connected to it there.
3. That app has `page_events` with Advanced access, through App Review if Meta requires it, and the permission is in its Facebook Login setup.
4. Each page is **reconnected** after that. Older page tokens don't have the permission.
5. **Workers:** a separate queue and workers (see the sums above), or a written decision to accept the delays on `default`. If calls
   can take 60 s, decide on the 2-call limit too.
6. Whether to accept the risk of holding 401, 403 and 404 answers that have no gateway code (ruling 6).
7. On each site: the site name is right (`FORBEAST_ORDERS_SITE`, or `APP_URL` if that's empty), `DB_QUEUE_RETRY_AFTER` is over
   90 s, the cache is shared by all workers and supports locks, and the workers and scheduler are running.
8. `EXPLAIN ANALYZE` on MySQL with production-size data (see Queries and plans).
9. **The first event on one chosen page**, with someone checking the result on the gateway and in Meta Events Manager. This is a real
   event, so it needs its own yes.
10. A go-live time that isn't before the moment of switch-on, so older orders are never sent, then pages one at a time.

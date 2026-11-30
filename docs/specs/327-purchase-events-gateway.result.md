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
- **States:** `waiting` (no value yet, a retry, or no place), `paused` (the page is paused), `queued` (a job is on the queue),
  `sending`, `sent`, `failed`, `failed:setup`, `skipped:off`, `skipped:no_gateway`, `skipped:no_value`.
- **Waits are rows, not delayed jobs.** `next_at` is when the sweep must act on the row: the next try, a lost job, a stale
  call or, for a paused order, its 6-day limit. `purchase-events:sweep` runs every minute and queues at most 200 rows. So a
  page that stays paused for days cannot keep putting its orders back on the queue, and a restart loses no wait.
- **Safe writes:** every write needs the previous state. A call's result also needs its attempt number, so a late worker
  cannot overwrite a newer call.
- **Fixed data:** the value (a string), the event time (from the new model's `created_at` in memory, never read back through a
  database session), the page id and, before the first call, a hash of order_ref, page id and address. If one of those three
  differs later, the order is `failed` with `target_changed` and there is no call. The page's key may change.
- **Shared address and key:** `GatewayProvider::target()`, taken out of `GatewayProvider::request()` with no behaviour change.
  A purchase also needs the page's own key, never the gateway-wide one.
- **Limits:** 5 s connect, 60 s total, 90 s job, 120 s place locks, 10 minutes before a call is stale, 1900 s `retry_after`.
  When the cache fails, no place can be taken, so there is no call.
- **Alert:** `GatewayFailover::alert()` (the owner's alert feed and the problems banner), once per page per Manila day.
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
| 401, 403, 404, 422, or 409 `app_not_connected` | `failed`, the gateway's code if it is in the fixed list, otherwise `http_<status>` | none |
| Any other 4xx (408 included) | `failed`, `http_<status>` | none |
| A redirect | `failed`, `redirect` | none, and it isn't followed |

A retry comes 1, 5 and 30 minutes, then 2, 6 and 12 hours after the last try (7 calls at most). A Retry-After of 1 s to 1 hour
can only make a wait longer. If the next try would be past 6 days, or the 7th try fails, the order is `failed` with its last
code. The gateway passes on any Meta code from 0 to 2147483647 (`GraphException::code`), so the setup codes are listed
explicitly. Its rate-limit codes (4, 17, 32, 613, 80006) are retried.

Without a call: `skipped:off`, `skipped:no_gateway`, `skipped:no_value`, or `failed` with `too_old`, `target_changed`,
`no_site`, `bad_psid` or `order_gone`. A call interrupted on the last try ends as `failed` with `no_result`. An order waiting
because its page is paused, the two places are taken, or the cache is down keeps its tries.

### Migration SQL (from Laravel's MySQL grammar; not run on MySQL)

```sql
create table `macro_output_purchase_events` (`macro_output_id` bigint unsigned not null, `page_id` varchar(32) not null, `value` varchar(12) null, `event_time` int unsigned not null, `state` varchar(20) not null, `next_at` int unsigned null, `attempts` tinyint unsigned not null default '0', `target` varchar(16) null, `http_status` smallint unsigned null, `error_code` varchar(40) null, `meta_code` int unsigned null, `meta_subcode` int unsigned null, `sent_at` timestamp null, `created_at` timestamp null, `updated_at` timestamp null, primary key (`macro_output_id`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `macro_output_purchase_events` add index `macro_output_purchase_due_idx`(`state`, `next_at`);
alter table `macro_output_purchase_events` add index `macro_output_purchase_page_idx`(`state`, `page_id`, `macro_output_id`);
alter table `macro_output_purchase_events` add index `macro_output_purchase_panel_idx`(`state`, `event_time`, `page_id`, `error_code`);
```

It doesn't touch `macro_output` (no DDL, foreign key or lock). `down()` drops only this table. **That loses every order's
state, including which orders were sent, so nothing on the site would then show it.** If the migration stops after creating the
table, a second run does nothing and the missing indexes must be added by hand (314's migration works the same way).

### Queries and plans

`t` is `macro_output_purchase_events`. The plans and times are from SQLite with 500,000 made-up rows over 30 days, 100 pages and
30-day-old data mixed in. Each query ran 5 times; the panel also ran once and the sweep once. 109 queries were measured:
average 0.0002 s, maximum 0.0116 s, **none over 10, 30 or 60 s**.

| # | Final SQL | SQLite plan | Avg / max |
|---|---|---|---|
| Q1 | Panel: `select state, COUNT(*) AS week, SUM(CASE WHEN event_time >= ? THEN 1 ELSE 0 END) AS today, MIN(event_time) AS oldest from t where state in (?, ... 10) and event_time >= ? group by state` | SEARCH, covering `panel_idx (state=? AND event_time>?)` | 0.0111 / 0.0116 s |
| Q2 | Panel: `select page_id, error_code, COUNT(*) AS n, MAX(event_time) AS last_at from t where state in (?, ?, ?) and event_time >= ? group by page_id, error_code order by last_at desc limit 50` | SEARCH, covering `panel_idx (state=? AND event_time>?)`, then temporary B-trees for the group and the order | 0.0079 / 0.0089 s |
| Q3 | Sweep, for `sending`, `paused`, `queued` and `waiting`: `select * from t where state = ? and next_at <= ? order by next_at asc limit ?` (at most 200) | SEARCH, `due_idx (state=? AND next_at<?)` | see the total above |
| Q4 | Sweep, 3 times: `select page_id, MIN(macro_output_id) AS first_id from t where state = ? group by state, page_id` | SEARCH, covering `page_idx (state=?)` | see the total above |
| Q5 | Sweep, once per page whose pause has ended or that has been released (100 in this test): `select * from t where state = ? and page_id = ? order by macro_output_id asc limit ?` | SEARCH, `page_idx (state=? AND page_id=?)` | see the total above |

These use the primary key or `(provider, key, active)`: the state row (`where macro_output_id = ?`), the order
(`macro_output where id = ?`, 4 columns), the first order of each waiting page (`id, PAGE` with `id in (...)`), and the panel's
page settings (`limit 2000`). All writes use the primary key, and also the state, try number and, except for `sending`, `next_at`.
When a page is off, its orders are found with Q5's SQL, selecting only `macro_output_id`. When the site is off, the sweep runs
`select macro_output_id from t where state in (?, ?, ?) limit 200` and Q3 for `sending` each minute. **These last two
selects weren't in the measured run.**

**What MySQL may do differently:** for Q1 and Q2 it can choose a range over each `state` in `panel_idx`, or scan the whole index
if it expects most rows to match. Q2 uses a temporary table and a filesort. For Q4 it may use a loose index scan ("Using index
for group-by") or read every row in that state. During a long pause there can be about 86,000 paused rows (600 an hour for 6
days). **Run `EXPLAIN ANALYZE` on Q1-Q5 and the site-off select with production-size data before the release.**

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
| Page pause | After 3 setup failures in a row: 30 minutes, then one order at a time |

### What the panel shows

- Whether the site switch is on and since when, and how many pages are on.
- Orders by state, for today and the last 7 days (Manila).
- How old the oldest waiting order is, including orders that are queued, paused or being sent.
- Up to 50 page-and-cause lines: page name, a fixed cause, the number of orders, and the **time of the newest order**, not of the
  failure. This way, the query reads only its index.

It has no buttons, forms, PSIDs or order contents. If a page id isn't saved for any page, it shows "Unknown page", never the id.
The TeleSMS page links to it. The other three order-encode pages don't. The numbers are kept for 60 s, but whether the site switch
is on is read each time. A static preview with made-up data is in `docs/specs/327-preview.html`.

## Evidence per done-when item

1. **Every case has a passing test: 193 tests, 1,382 assertions, 0 failures** (Orders 35, Send 132, Sweep 17, Page 9).
   - Red first: before the migration and service existed, Orders (35 tests) all failed because the migration file was missing.
     **That shows only that the code wasn't there.** With the service built and the two `LiveOrder` calls removed, 7 of the 1.1
     and 1.2 tests failed because nothing was queued. Tests that check that nothing is sent can't fail that way.
   - **The Send, Sweep and Page tests were written before the service, but first run after it, so they weren't red first.**
     Instead, 12 safety rules were each broken once. The tests caught 11. The attempt-number check wasn't caught, so a
     test was added for a late answer while a newer call is still running. All 12 are now caught.
   - Some checks have limits. "Two workers at once" runs the second worker inside the first one's fake call. "Two sweeps at once"
     are run one after another. The tests don't use two real database connections. Failed-job records weren't created:
     the job payload holds only the order id, and `run()` catches its own errors.
2. **Related tests: no failures, so there was nothing to compare with the base.** On the final code (5409a938), all of `tests/Feature/OrderEncode`
   passed (1,649 tests; this covers LiveOrder, Upload, FlowEncode, the Runner, both imports and TelesmsOrders).
   At 9f2977af, `tests/Feature/PageSettings` passed (209), and so did the 22 Chatblast and Botcake test files that use the gateway code, or
   are the queued-job compatibility test (346). The code under `app/` hasn't changed since 9f2977af. The only later changes are
   two test edits (one new test and one longer one), the stories, the result and the preview. PHPUnit reports 46 of its own
   deprecations for the OrderEncode folder; two of the new files showed none when run alone. The full suite wasn't run.
3. **The order paths** are under Plan. The request, answers, SQL, plans and limits are above.
4. **S-327 is in `qa/stories.md`**, and the preview has no outside references (checked for URLs, scripts, links and imports).
5. **The diff stat is below.** Every changed PHP file passed `php -l`. Push details are in the report.
6. **Merge danger** is below.

```
app/Console/Commands/PurchaseEventsSweep.php                                        |  25 +++
app/Http/Controllers/OrderEncodePurchaseEventsController.php                        |  21 +++
app/Jobs/SendPurchaseEvent.php                                                      |  34 ++++
app/Services/Chatbot/GatewayProvider.php                                            |  31 ++-
app/Services/OrderEncode/LiveOrder.php                                              |   4 +
app/Services/OrderEncode/PurchaseEvents.php                                         | 698 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
app/Services/PageSettings.php                                                       |   6 +
config/purchase_events.php                                                          |  10 +
database/migrations/2026_11_30_100000_create_macro_output_purchase_events_table.php |  47 +++++
docs/specs/327-preview.html                                                         | 163 ++++++++++++++++
docs/specs/327-purchase-events-gateway.md                                           |  88 +++++++++
docs/specs/327-purchase-events-gateway.result.md                                    | 337 +++++++++++++++++++++++++++++++++
phpunit.xml                                                                         |   3 +
qa/stories.md                                                                       |  49 +++++
resources/views/order-encode/purchase-events.blade.php                              |  73 ++++++++
resources/views/order-encode/telesms.blade.php                                      |   1 +
routes/console.php                                                                  |   7 +
routes/web.php                                                                      |   2 +
tests/Feature/OrderEncode/PurchaseEventsOrdersTest.php                              | 381 +++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsPageTest.php                                | 240 ++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSendTest.php                                | 514 ++++++++++++++++++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsSweepTest.php                               | 350 ++++++++++++++++++++++++++++++++++
tests/Feature/OrderEncode/PurchaseEventsTestCase.php                                | 200 ++++++++++++++++++++
23 files changed, 3278 insertions(+), 6 deletions(-)
```

## Story changes

`qa/stories.md` has a new slice, "Slice 327 - Purchase events through the gateway" (S-327.1 to S-327.6), with every case from the
spec. Added: a page turned off and on again between tries (2.2); a late answer while a newer call is running (3.2); a site name
that changes (3.3); and the sweep sharing its 200 orders (5.6).

## Rulings

1. **A new table, not 314's.** The reasons are in the Plan. 314's send, sweep, resend and panel don't change.
2. **The sweep replaces delayed jobs.** With delayed jobs, a page paused for days would keep putting its orders back on the
   shared queue. With the sweep, waits can be up to a minute longer, and **if the scheduler stops, retries and checks stop too**.
3. **Only the page's own key counts.** A page that only has the gateway-wide key (which message sends accept) is
   `skipped:no_gateway`. The spec asks for "its own gateway key"; with the gateway-wide key, every page would look set up.
4. **An order never moves.** Before the first call, the job saves a hash of the order_ref, page id and address in `target`. If any
   of them changes later, the order fails with `target_changed` and makes no call. A missed event is better than one counted
   twice. A new page id always stops the order, even before the first call, because a PSID belongs to one page. A new key
   for the same address is fine.
5. **The site name is never guessed.** `ForbeastOrders::site()` (314) removes odd characters and falls back to `likha`. Here
   the setting must be exactly `likha` or `incepxion`, ignoring case. If it's empty, the `APP_URL` host must contain exactly one
   of them. Otherwise nothing is sent. For valid settings, the result is the same as 314's.
6. **Only Meta's setup codes count toward a page pause and its alert,** as the spec defines them. **401, 403, 404, 422 and 409
   `app_not_connected` fail the order but start no pause or alert, even if every order on the page fails that way.** Their
   orders are never resent. The panel shows them. This should be decided before switch-on.
7. **A 2xx that isn't "sent" is retried like a lost answer.** The gateway doesn't send a "sent" order twice. A redirect fails at
   once, because the address is wrong.
8. **The setup codes** are 3, 10 and 200-299 (permission), and 102 and 190 (token). Temporary failures don't reset the count of
   setup failures in a row; only a success does.
9. **The alert** uses `GatewayFailover::alert()`, when a pause starts and at most once per page per Manila day. It adds a
   `chatbot.auto_switch_alert` settings row, which the events feed and the problems banner already read. It doesn't send
   anything itself, but anything that reads that feed may act on it. **The banner puts "Failover at HH:MM:" before it**, so the
   text starts with "Purchase events paused (replies are not affected)". If writing that row fails, there's no second try
   that day. Its readers weren't changed.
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

## Merge danger

**Nothing sends when it's released. Switching it on needs separate approval for each item in the last list.**

- **Incepxion:** every existing app, config and test-setup file changed here is identical at 2d2a3531 and 6ae5949b. `git merge-tree`
  onto 6ae5949b (base 2d2a3531, final code, stories and docs) showed **no conflict**. `qa/stories.md`, the only changed file that
  already differs between the sites, merges automatically. This was a three-way merge preview, not a cherry-pick. The new docs don't exist there. Incepxion's branch wasn't
  changed, and the tests weren't run on it.
- **Order of release:** code or migration first, on either site. Without the table, nothing is queued and orders work as before.
  With the table and old code, nothing uses it. Only "the table exists" is cached (10 minutes), so if it's dropped while
  the code is live and on, queueing fails for up to 10 minutes. Each failure is caught and reported, and orders still work.
- **Restart the workers:** orders are created in the chatbot (Horizon), encode and possibly web processes; the `default` worker
  sends events. Old processes create orders without events. An old `default` worker may have the old `GatewayProvider` loaded,
  without `target()`. The job catches that error, and the sweep queues the order again 30 minutes later. Restart all of them
  before switch-on, and check that the scheduler is running.
- **Queue load (the main risk):** `default` has one worker. At 600 orders an hour with 60 s calls, the first calls alone need
  **10 worker-hours every hour. One worker can make 60 calls an hour, so the first tries alone add about 540 orders to the
  backlog each hour.** A call that keeps timing out is due 4 times in the first 36 minutes and 7 times in about 20.6 hours, if
  workers keep up. Purchase jobs run in turn with everything else, so **TeleSMS sends (which stop after 6 hours), Forbeast order
  copies, chat pushes and uploads can be hours late. This doesn't hold up chat replies, sequences, encoding or Astra,
  which use other queues.** If a call takes 1-2 s (an assumption, not measured), 600 orders take 10-20 minutes of worker time an
  hour. The two-call limit doesn't protect a single worker. **Before switching it on for busy pages, give it its own queue
  and workers** (`PURCHASE_EVENTS_QUEUE`, then a supervisor program on each site). Even two workers making 60 s calls could
  make only 120 an hour. Orders beyond that wait, and some may pass the 6-day limit. Creating that queue wasn't part of this
  build.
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

**Before switching it on, each of these needs separate approval. None is part of this build:**

1. The gateway's 071 is live on **every address** these pages use. Until then, a call gets a 404 and **the order fails for
   good** (ruling 6).
2. The **right Meta app** is behind each address, and each page is connected to it there.
3. That app has `page_events` with Advanced access, through App Review if Meta requires it, and the permission is in its Facebook Login setup.
4. Each page is **reconnected** after that. Older page tokens don't have the permission.
5. A separate queue and workers, or a written decision to accept the delays on `default`.
6. Whether 401, 403, 404, 422 and `app_not_connected` should also pause a page and alert (ruling 6).
7. On each site: the site name is right (`FORBEAST_ORDERS_SITE`, or `APP_URL` if that's empty), `DB_QUEUE_RETRY_AFTER` is over
   90 s, the cache is shared by all workers and supports locks, and the workers and scheduler are running.
8. `EXPLAIN ANALYZE` on MySQL with production-size data (see Queries and plans).
9. **The first event on one chosen page**, with someone checking the result on the gateway and in Meta Events Manager. This is a real
   event, so it needs its own yes.
10. A go-live time that isn't before the moment of switch-on, so older orders are never sent, then pages one at a time.

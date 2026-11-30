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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger

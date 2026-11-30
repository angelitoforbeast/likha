# 327 - Send each new chat order to the gateway as a Purchase

**Project:** Likha (Laravel), order encode and chatbot. The same code will also run on Incepxion.
**Shape:** build · **Weight:** bounded · **Risk tier:** high (customer orders, an outside service, shared queues)

## Why
When a customer orders in chat, Meta should get a Purchase for that order, so ads can be measured and improved. Likha has no Meta Page token, so it can't call Meta. The gateway now has an endpoint that does (its spec 071). Likha must tell the gateway about each order once. Nothing about making or encoding an order may become slower or fail because of this.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| When | When the order row (`macro_output`) is **created** by a chat order, not at PROCEED, confirmation, shipping or delivery. Later updates, re-encodes and status changes never send another. |
| Which orders | Only new rows from live chat orders: `LiveOrder::create()` and `LiveOrder::insertRaw()`, plus any other chat path that S-327.1 finds. Sheet imports, backtests, shadow runs, staff entries and website orders never send. The row needs a numeric PSID and a numeric page ID. Without either, it gets no state and no call. |
| Who sends | The gateway only. **Never call Meta directly.** Never read, store or log a Meta token, and don't hardcode a Meta app id. |
| Address and key | The page's current gateway address and its own gateway key, read when the job runs, from the same code that message sends use. Keep that in one shared place. The address chooses the Meta app, so never try a second address after a failure. |
| Pages | The page must have a set-up gateway (address and key) and purchase events on. It doesn't matter whether Botcake or the gateway is replying at that moment. A page without a gateway gets the state `skipped:no_gateway` and no call. |
| Off by default | Two switches, both off by default: (1) a site go-live time in config, as in spec 314 (`since`): empty, unreadable or in the future means off, and older rows never send; (2) a page setting, on only for pages where it's explicitly `on`. Check both when the order is created **and** again right before sending. Turning either off stops the waiting orders from being sent (`skipped:off`). Turning it on never sends old orders. No backfill. |
| One per order | `order_ref` is `<site>-order-<macro_output id>`, from the app's existing trusted site key (see spec 314's external_id), so both sites can use the same page without a clash. If the site key is missing or invalid, nothing is sent. Every retry uses the same `order_ref`, value, currency and event time. |
| Value | PHP, from the row's COD, as a decimal string with 2 decimals, never float arithmetic. It must be above 0 and at most 999,999,999.99. Accept only a clear number: an optional ₱ or PHP, correct thousands commas, and up to 2 decimals. Never guess from unclear text. If the COD isn't ready when the row is created (the encode may fill it), check again after about 1, 5, 15 and 60 minutes; after that, the state is `skipped:no_value`. Save the chosen value with the state **before the first call** and never change it. Don't connect this to encode's own steps. |
| Event time | The moment the row was created (its `created_at`, as Unix seconds), not the job's time and not the customer's typed date. Check time zones: the database and app may use different ones. Never send when the event is more than 6 days old, which leaves a margin below the gateway's 7 days. |
| Never in the way | Everything happens after the order's transaction commits, in a queued job. An order that rolls back sends nothing. Any failure in this feature (settings, table, cache, queue) is caught and reported, and the order continues as before. |
| State | One small new table that follows spec 314's `macro_output_telesms`: one row per order, with macro_output_id as its primary key. An insert-or-ignore on that key prevents double queueing, and every later write is conditional on the previous state. Don't write to `macro_output`. Store the page id, value, event time, state, attempts, the last HTTP status and fixed error code, Meta's numeric code and subcode, and timestamps. **Never store PSIDs, names, phones, addresses, tokens, response bodies or Meta's message text.** The job reads the PSID from the order row when it sends. First check whether 314's table and code can be extended more simply without mixing two unrelated states. Use that if it's clearly smaller, and explain the choice either way. |
| Calls | `POST <address>/api/v1/pages/{page_id}/purchase-events`, with the gateway key as a Bearer token. Use the URL join that message sends use, so `/api` isn't doubled or missing. Connect timeout 5 s, total 60 s, no redirects, no automatic HTTP retries. The job's timeout is longer than the call's, and the queue's retry_after is longer than the job's. If the existing queue can't meet that, stop and report it. |
| Workers | Use an existing queue that can't delay chat replies, sequences, address checks, order encoding or Astra. Show its workers and other jobs. At most 2 purchase calls run at once per site, with a lock that expires. A job that doesn't get a place is put back without using an attempt and never holds a worker while it waits. |
| Answers | Read only the HTTP status, `error.code`, `status`, `meta_code` and `meta_subcode`, and check each one's type and length. **Only 200 with `status: sent` means sent.** |
| Retry | No answer, 502, 409 `in_progress`, 429 and other 5xx: try again with the same data after about 1, 5 and 30 minutes, then 2, 6 and 12 hours, within the 6-day limit; after that, `failed`. Honour a valid Retry-After of up to 1 hour. A lost answer after Meta accepted the event is safe only because the gateway removes duplicates by `order_ref`. Check that in its code. |
| Don't retry | 401, 403, 404, 409 `app_not_connected`, 422 and unknown 4xx: `failed`, with the code. A 502 whose Meta code is a permission or token problem (for example 10, 190, 200-299) is a setup problem. Check which codes the gateway passes on and make the list explicit. These orders are `failed:setup`, with no retries. |
| Page pause | After 3 setup failures in a row on a page, pause that page's calls for 30 minutes. Orders created during the pause wait and don't use an attempt, up to the 6-day limit. After the pause, one order is tried first. A success clears the pause and the count. Orders that already failed are never resent automatically. |
| Alert | At most one alert per page per day (Manila) for setup failures, through the app's existing staff alert route, if there is one for chatbot problems. It has the page name, the fixed cause and the count, and no customer data. If there's no suitable route, show it on the panel only. **Don't create a new place that sends messages.** An alert failure never fails the job. |
| Recovery | A scheduled sweep, in the style of spec 314's, queues again at most 200 orders per run that were waiting or queued but whose job was lost, and frees a stale "sending" state after its safe time. It can't send while the feature is off. |
| Panel | A read-only English panel beside the TeleSMS orders page (same access rule and style). It shows whether the site switch is on, how many pages are on, today's and the last 7 days' counts by state, the age of the oldest waiting order, and up to 50 pages with problems (page name, cause, count and last time). It has no resend or on/off button. The per-page switch follows how the app already edits page settings. If that needs a new column in the pages list, list the choice and its cost, and don't add it here. Never show PSIDs, order contents or secrets. Every query uses an index and is limited by date, and the numbers are cached for 60 s. |

## Threat model
**Untrusted:** customer-typed COD, flow values, PSIDs, page ids, gateway answers, and page names shown on screen. **Trusted:** the app's own saved gateway address and key, and its config. The job's payload holds only the order row's id. Nothing from an order chooses the host, path, key, app, currency or event name. The page id in the path is checked to be digits. Logs, exceptions, failed-job records, Horizon tags and the panel hold no PSID, customer data, token or response body. Check this by putting sentinel secrets in every input and answer, including exceptions thrown by the HTTP client. The panel keeps the access rule of the page beside it. Output is escaped.

## Stories
**S-327.1 Which orders count (do this first)**
- 1.1 Find every place that creates a `macro_output` row (create, insert, upsert, raw SQL, restore, commands, imports, APIs, controllers and tests). List each as a chat order or not, and why. One test per chat path makes an order and checks that it's queued once. One test per other path checks that it isn't.
- 1.2 edge: the encode updates an open row; an order is re-encoded; a retry finds its existing row; "second order not accepted"; the customer orders again later (a new row, so a new event); shadow mode.
- 1.3 negative: no PSID, a PSID or page id that isn't all digits, or one longer than the gateway allows.

**S-327.2 Switches**
- 2.1 with both switches at their defaults: no insert, no job, no call and no new query on each order beyond one cheap cached settings read. Measure this.
- 2.2 site on and page off, page on and site off, both on, an invalid time, a future time, a row made before go-live, and either one turned off after queueing.
- 2.3 the table isn't there yet: orders work as before and nothing is sent.

**S-327.3 One event per order**
- 3.1 exact URL, headers, body, reference, value, currency and event time, compared with the contract in 071's code.
- 3.2 two dispatches, two workers at once, a job that runs again after 200, and a job killed between the call and its state write. The last one calls again with **the same** data.
- 3.3 the COD, page address, key, gateway, or page id changes between the first try and a retry. Value, event time and order_ref stay the same. Decide and justify what happens when the page id changes or the page moves to another address: the event must not be counted twice by different pages or apps.
- 3.4 the same row id on both sites gives different references. A missing site key sends nothing.
- 3.5 the order's transaction rolls back; nested transactions; an exception after the row is made.

**S-327.4 Value and time**
- 4.1 a table of COD formats, including `499`, `499.00`, `1,299.50`, `₱1,299`, `PHP 499`, 0, negatives, blanks, words, ranges, two prices, `1,29`, 3 decimals, too many digits and full-width digits. Each is either the exact decimal or not ready.
- 4.2 the COD is ready at once, on each later check, and never. A COD changed after the value is saved doesn't change it.
- 4.3 event time: Manila midnight, a UTC database session, an event near 6 days old, and a clock a little ahead.

**S-327.5 Answers, retries and pauses**
- 5.1 each answer in 071, no answer, connection refused, a timeout, invalid JSON, 200 without `status: sent`, a redirect, very long or wrongly typed codes, and each Meta code group gives the right state and next try.
- 5.2 the exact retry times, the last try, the 6-day limit, and a valid, invalid and very long Retry-After.
- 5.3 the page pause: its start, the waiting orders, the one trial order (also with two workers at once), success, another failure, and other pages unaffected. If the cache fails, the order is still safe and calls can't run without a limit.
- 5.4 one alert per page per day across workers. No alert for a temporary failure. An alert failure changes nothing.
- 5.5 the 2-call limit with several workers, an expired lock, and a job with no place: it doesn't wait in the worker or use an attempt.
- 5.6 the sweep: lost jobs, stale sending states, the limit of 200, off switches, and two sweeps at once.

**S-327.6 Panel and privacy**
- 6.1 counts, dates (Manila), empty state, long names and escaping. Other users get the same access answer as the page beside it.
- 6.2 sentinel secrets and customer data never appear in the table, logs, queue payload, failed jobs, exceptions, alerts or the page.
- 6.3 the panel's queries use their indexes and stay limited with 500,000 made-up rows. Measure on the test database and say what MySQL could do differently. Give the average, the maximum, and how many took over 10, 30 and 60 s, never a median.

## Constraints
- Reuse the patterns of spec 314 (TelesmsOrders, its job, sweep and panel) without changing how they behave. Keep the new code small, and don't extract a shared base class just for this.
- The one migration is additive: a new table with the indexes the queries need, and nothing else. It must be safe to run on MySQL while orders are being made. down() drops only this table; the result says what that loses. Code and migration must work in either order.
- No new package. Any new config has a safe default of off. No secret in config or page settings beyond the gateway keys already there.
- The same commits must work on both sites. Check every changed or copied file against 6ae5949b, and list any conflict expected on Incepxion. Don't change Incepxion's branch.
- Don't change message sending, failover, gateway choice, order contents, encode, Astra, TeleSMS or existing queue settings. Moving an existing helper to a shared place with no behaviour change is fine if its tests show the same results.

## Done when
1. Every case has a passing test. The result says which were red first.
2. The tests for this feature, LiveOrder, Upload, FlowEncode, the encode Runner, both imports, TelesmsOrders, Gateways and GatewayProvider pass. Compare each failure with 2d2a3531.
3. The result has the table of order paths, the exact request and one example (made-up data), the table of every answer and what follows, the migration's SQL and the query plans, and the queue, timeout and limit numbers.
4. S-327 is in qa/stories.md. A static preview of the panel with made-up data is saved as docs/specs/327-preview.html, with nothing loaded from outside.
5. `git diff 2d2a3531 --stat` is in the result and shows no unrelated file. The PHP files pass the syntax check, and the branch is pushed.
6. Merge danger covers mixed old and new code, the migration order on both sites, worker restarts, queue load at 600 orders an hour with slow 60 s calls, a revert while jobs wait, changing a page's id or address, and everything that must be true before it's switched on (the right app behind each address, its page_events permission, page reconnects, a first test, and App Review). **Each of those needs separate approval, and none is part of this build.**

## Out of scope
Deploying, switching it on for any page, changing a gateway or Meta app, permissions, reconnecting pages, App Review, test or real events, backfilling old orders, refunds or cancelled orders, resending failed ones, and events other than Purchase.

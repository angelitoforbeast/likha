# 314 — New orders are sent to TeleSMS for the confirmation call

**Project:** Likha — order, chatbot and encoding app (the same code runs two sites, `likha` and `incepxion`)
**Stack:** Laravel (PHP), MySQL, database queues under supervisor, Horizon for chatbot queues
**Shape:** build · **Weight:** architectural · **Risk tier:** medium (outbound only, but touches every order-create path and the large `macro_output` table)

> Committed with the work as `docs/specs/314-orders-to-telesms.md`. Names no people and no decision ids: "the owner" decided, "the reviewer" checks and merges.

## Why

The owner's SMS and telemarketing platform, TeleSMS, will phone each new customer with a short recorded confirmation ("your order was received"). TeleSMS gets a new endpoint for this (built separately in that project against the contract below). This spec makes Likha send every new order to it. Today Likha sends nothing to TeleSMS. Orders are rows in `macro_output`, created in four places with no shared hook: `LiveOrder::insertRaw` (chatbot "Upload to macro", `LiveOrder.php:251`, via `Upload::insert`), `LiveOrder::create` (chatbot encode / live AI encode, `LiveOrder.php:45`), `ImportLikhaFromGoogleSheet` (`:443`) and `ImportMacroFromGoogleSheet` (`:268`, also run by `night:import` and `POST /api/automation/macro-import`). The nearest precedent is the Forbeast order sender (`ForbeastOrders`, `SendOrderToForbeast`, spec 211), which covers live orders only.

## Stories and cases

Add these to `qa/stories.md` on the feature branch under `## Slice 314 – New orders are sent to TeleSMS`.

### S-314.1 A new order reaches TeleSMS (P1)
Independent test: with the switch on for a page, create an order through each of the four paths -> one POST per order with the contract's body.

| Case | Type | Given / When / Then |
|---|---|---|
| S-314.1.1 | happy | Given the site is configured and page P is on, when an order for P is created by any of the four paths, then one job is queued after the transaction commits and POSTs the body below; on 2xx the row's state becomes `sent` with the time |
| S-314.1.2 | happy | Given the body, then `external_id` = `<site>-mo-<id>` (the same ref builder as `ForbeastOrders`), `source` = the site (`likha` or `incepxion`), `shop_name` = `PAGE`, `customer_name` = `FULL NAME` (or `fb_name` when empty), `customer_phone` = the 10-digit form from `OrderPhone::website`, `item` = `ITEM_NAME`, `cod_amount` = `COD` as a number when numeric (omitted otherwise), `ordered_at` = `TIMESTAMP` read in Asia/Manila, ISO 8601 with offset |
| S-314.1.3 | edge | Given the macro sheet import, which does not normalise phones, then the sent phone is still normalised (the stored row is not changed) |
| S-314.1.4 | edge | Given a sheet import that re-reads rows already in the table, then only newly inserted rows are sent, never an updated one |
| S-314.1.5 | edge | Given the same row is queued twice (retry, double dispatch), then TeleSMS's `duplicate` answer counts as sent; no second call results |

### S-314.2 Only what should be sent is sent (P1)

| Case | Type | Given / When / Then |
|---|---|---|
| S-314.2.1 | negative | Given the page has no `telesms.order_calls` setting, or it is off (the default for every page), then nothing is sent and no state is written |
| S-314.2.2 | negative | Given `TELESMS_URL` or `TELESMS_ORDER_FEED_KEY` is empty, then nothing is sent (and nothing errors) |
| S-314.2.3 | negative | Given the order was created before the go-live time (`telesms.order_feed.since`, empty = off), or its `TIMESTAMP` is more than 24 hours old, then it is not sent (no backlog) |
| S-314.2.4 | negative | Given the phone is not a valid 10-digit `9XXXXXXXXX` after normalising, then it is not sent; state `skipped:invalid_phone` |
| S-314.2.5 | negative | Given `STATUS` is `CANNOT PROCEED` when the job runs, then it is not sent; state `skipped:cannot_proceed` |
| S-314.2.6 | edge | Given a flow test run, then no order exists and nothing is sent |

### S-314.3 Failures are handled without hurting orders (P1)

| Case | Type | Given / When / Then |
|---|---|---|
| S-314.3.1 | negative | Given TeleSMS answers 408, 429, 5xx or times out, then the job retries with backoff (30 s … 30 min) until 6 hours after the order, then state `gave_up` |
| S-314.3.2 | negative | Given 401 or 403, then sending pauses for the site (like the Forbeast gateway pause) and resumes after a successful probe; queued orders wait, none is dropped while paused (within the 6 hours) |
| S-314.3.3 | negative | Given 422, then no retry; state `failed:422` with the field list from the answer |
| S-314.3.4 | edge | Given TeleSMS is down, then creating orders is never slowed or failed: the send is always a queued job dispatched after commit, and its errors never reach the order path |
| S-314.3.5 | edge | Given the state is written on `macro_output`, then `updated_at` is not changed (TeleSMS and other `?since=` readers key on it; see `BackfillJntAddressFromMacro`) |

### S-314.4 The owner can switch it per page and see what happened (P2)

| Case | Type | Given / When / Then |
|---|---|---|
| S-314.4.1 | happy | Given the page settings grid (`/chatblast/page-settings`), then `telesms.order_calls` can be set on/off per page, validated like other keys, with the change logged (who, when) |
| S-314.4.2 | happy | Given orders were sent, then an admin can see per day how many were sent, skipped (by reason), failed and gave up, and resend a failed or gave-up order, on a small page in the style of `/order-encode/forbeast` (English UI) |

**Tests:** one failing test per case first, named with its case id, at the seam the case describes. PHPUnit feature tests with `Queue::fake` / `Http::fake` as in `tests/Feature/OrderEncode/ForbeastOrdersTest.php`; run with `composer test`. Expected values come from the case, never recomputed the way the code does it.

## The order feed contract (shared with TeleSMS; do not change it)

`POST <TELESMS_URL>/api/v1/voice-notices/orders`, headers `Authorization: Bearer <TELESMS_ORDER_FEED_KEY>`, `Content-Type: application/json`, 10-second timeout.

| Field | Rule |
|---|---|
| `external_id` | required, 1–64 chars, `[A-Za-z0-9._:-]` |
| `source` | required, `likha` or `incepxion` |
| `shop_name` | required, 1–120 chars (cut to 120) |
| `customer_name` | required, 1–120 chars (cut to 120) |
| `customer_phone` | required, the 10-digit `9XXXXXXXXX` form |
| `item` | optional, max 255 (cut) |
| `cod_amount` | optional number ≥ 0 |
| `ordered_at` | required ISO 8601 with offset |

Answers: `202 {"status":"accepted",...}` and `200 {"status":"duplicate",...}` = sent; `202 {"status":"ignored","reason":"disabled"}` = state `skipped:telesms_disabled` (no retry); `401`/`403` = pause; `408`/`429`/`5xx`/timeout = retry; `413`/`422` = failed, no retry.

## Constraints

**Decisions already made** (settled with the owner; don't reopen them unless something is actually broken):

| Topic | Decision |
|---|---|
| Direction | Likha pushes each new order to TeleSMS; TeleSMS places the call. |
| Which orders | New orders only, from all four create paths, after the go-live time; no backlog. |
| Both sites | Same code and same values on `likha` and `incepxion`; each site has its own TeleSMS key in its env. |
| Switch | Per page, a `page_settings` row: provider `telesms`, key `order_calls`, value on/off; absent = off. |
| Secrets | `TELESMS_URL` and `TELESMS_ORDER_FEED_KEY` in env, read through `config/services.php`, blank in `phpunit.xml`; never stored in the database or logged. |
| One entry point | One service (for example `TelesmsOrders::queue($row)`) called right after each of the four inserts, dispatching on the database `default` queue after commit, mirroring `ForbeastOrders` / `SendOrderToForbeast`. |
| State | The owner's rule: no new table unless really needed. Store the send state on the order row in two nullable columns on `macro_output` (`telesms_state`, `telesms_sent_at`), added with an online/instant migration (state the method and the expected lock time in the result), written without touching `updated_at`. Check first that nothing reading `macro_output` (exports, `?since=` APIs, `SELECT *` consumers) changes because of the new columns; report what you checked. |

**Threat model.** Untrusted: order field values (customer text from chats and sheets) — sent as JSON data only, cut to the contract's lengths; TeleSMS's answers (parse defensively, store only the status, reason and field list). Trusted: repo files, config, env, page settings set by admins. Medium risk: the create paths must not slow or fail; a bug that sends old orders would call many customers, so the go-live and 24-hour checks are tested at every path. A major needs a one-line realistic scenario. Fix loops stop after two; remaining minors go to `TODO.md` with a reason.

**Rules**
- Don't start other Claude Code sessions; use subagents inside this session, in the foreground.
- Talk only to the reviewer (the session named in your start prompt). Plan first (`docs/plans/314-orders-to-telesms.md`), send it, wait for the go, then build.
- No `Co-Authored-By`, `Claude-Session` or "Generated with Claude Code" lines in commit messages or the PR body.
- Code comments explain the reason itself. Comments, commit messages, branch names and the PR never name people or decision ids; the spec number may appear in branch names and commits.
- No commands that start with an environment variable.
- Downloads: none. Network: none (TeleSMS is always faked).
- All UI text is English. Data pages: sticky top bar, filter row and table header (white, one thin bottom border), only rows scroll; no horizontal scrolling.
- UI cases behind sign-in use a seeded test user; never a real person's account.
- Keep your context small: long outputs to files, read only their last lines; commit after every stage that passes.

## Budget

- Attempts: at most 2 tries at the same step; then stop and report.
- Size: medium job. If it is turning out much bigger, stop and report before going on.

## Done when

- [ ] Cases S-314.1.1–S-314.4.2 pass, each with a test named after it.
- [ ] The result has a red line (test name, first failure line) for every feat/fix slice, watched before the code.
- [ ] `composer test` adds no new failures compared with origin/main (state the before and after counts).
- [ ] The migration runs up and down; the result states its lock behaviour on a large `macro_output`.
- [ ] `qa/stories.md` has this slice with "Last run" filled.
- [ ] `docs/specs/314-orders-to-telesms.result.md` is filled in, with the set-up steps for each site: env keys, the go-live setting, turning a page on, and how to see the sends.

## Out of scope

Cancel or update events; sending old orders; any TeleSMS code; per-team or per-page TeleSMS keys (one key per site); production deploy and the Incepxion release branch (the reviewer handles both).

## Report back

Fill in `docs/specs/314-orders-to-telesms.result.md` and commit it with the work, including every ruling (`Ruling: <decision> — <why> — <cost if wrong>`) and deferred minors, then message the reviewer. The PR (base `main`) carries what shipped, the final green output, accepted findings, and **Merge danger** (door type, blast radius, how to revert). Run the full suite on the tree that will be merged before opening it.

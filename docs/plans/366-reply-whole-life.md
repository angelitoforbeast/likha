# Plan 366: one row per outgoing message

Spec: `docs/specs/366-reply-whole-life.md`. Branch `feat/366-reply-whole-life`, based on `cfe1b2d6` (live).
Stages follow the spec budget. Each stage starts with red tests named after its cases, ends green and becomes its own commit.

## 1. Migration

File: `database/migrations/2026_12_09_366000_add_life_to_chatbot_replies.php`.

| Column | Type | Note |
|---|---|---|
| `sender` | `VARCHAR(20) NOT NULL DEFAULT 'bot'` | old rows read `bot` through the instant default, so no UPDATE runs |
| `message_ids` | `JSON NULL` | a list of strings, at most 20 items of at most 191 characters each |
| `echoed_at`, `delivered_at`, `seen_at`, `clicked_at` | `TIMESTAMP NULL` | the same type as `sent_at` and `confirmed_at` |
| `error_code` | `INT UNSIGNED NULL` | only 1 to 2147483647 is accepted; anything else is stored as null |

- **MySQL:** one statement, `ALTER TABLE chatbot_replies ADD COLUMN … , ADD COLUMN … , ALGORITHM=INSTANT`.
  - It adds only the columns that are missing (checked with `Schema::hasColumn` per column), so it is idempotent (A2).
  - MySQL 8 runs DDL atomically, so a half-applied run can only come from a crash between two separate deploys, and the per-column check covers that case too.
  - No `AFTER` clause, no index and no UPDATE. If INSTANT is impossible, MySQL raises an error and the migration fails. It never copies the table (A3).
  - One statement adds one row version, not seven.
- **Other drivers** (sqlite in tests): `Schema::table` adds the same columns without the ALGORITHM clause. This is guarded by `DB::getDriverName() === 'mysql'`, the same way as `2026_11_17_100000_add_route_to_chatbot_replies.php`.
- **down():** drops the columns that exist, with `ALGORITHM=INSTANT` on MySQL (the same as the route migration).
- **Model `ChatbotReply`:**
  - adds the new fillable fields;
  - adds casts: `message_ids` as an array, and the four new times as datetimes;
  - adds `hasLife()`, cached once per app like `hasVia()`/`hasRoute()`. It is true only when all 7 columns exist (one `Schema::getColumnListing`).
  - Every new write and every new read is behind `hasLife()`, so new code on an unmigrated table behaves exactly as today (A4).
- **Senders:** none of them change. Every app writer (`BotcakeOutbox::recordRow` and the Inbox manual `ChatbotReply::create`) gets `sender = 'bot'` from the default (A5). The pool, failover, sequences and Botcake all go through `recordRow`, and chatblast does not write `chatbot_replies`.

## 2. New service: `App\Services\Chatbot\ReplyLife`

One class holds every match. Every UPDATE has this shape:
`WHERE id = ? AND <column> IS NULL`, after a lookup on `page_id = ? AND psid = ? AND sent_at BETWEEN ? AND ?`.
For a watermark, the UPDATE itself uses that bounded range. The lookups use the index `chatbot_replies_page_id_psid_sent_at_index` from the 2026-10-30 migration. Untrusted values only reach bindings.

| Method | Called from | Match |
|---|---|---|
| `echo(array $e, bool $final): string` | `ChatEchoes::store` (when `hasLife`) | see section 3 |
| `delivery(array $e): string` | `HandleGatewayEvent` (`type = delivery`) | mids first, else watermark |
| `read(array $e): string` | `HandleGatewayEvent` (`type = read`) | watermark |
| `click(pageId, psid, payload, at): void` | `HandleGatewayEvent` (postback / quick reply) | payload rule of S-366.F |
| `messageIds(mixed): ?array` | `HandleGatewayEvent::send()` and `SendStatus` | cleans the list (D5) |
| `errorCode(mixed): ?int` | `SendStatus`, `BotcakeOutbox::recordRow` | range check (D3, D6) |
| `answers(array $pageIds, Carbon $since)` and `answers(page, psids, from, to)` | `ChatEchoes`, `ForbeastWatch` | the reader in section 5 |

Lookup windows (config `services.gateway.echo.*`, the same place as the existing echo limits):
- `match_seconds = 120` for the Botcake hash match. This is the same 120 s as `Inbox::ECHO_MATCH_SECONDS`.
- `mid_hours = 24`: how far back a mid lookup looks.
- `watermark_days = 7`: the lower bound of a watermark UPDATE.
- `click_days = 7`: how far back a click lookup looks.

A mid lookup reads the customer's rows in the window (`id`, `message_ids`, `via`, `echoed_at`/target column, at most 200) and checks the mid in PHP. I use PHP instead of `JSON_CONTAINS` because it behaves the same on sqlite and MySQL. The page + psid + time bound keeps the row count to tens.

## 3. Where each match happens

### send_status (stage 1)

- `HandleGatewayEvent::send()` keeps `message_ids` (cleaned by `ReplyLife::messageIds`, D5). It keeps `error_code` as today.
- `SendStatus::receive()` adds two fields to the same single UPDATE that sets `confirmed_status`:
  - `message_ids`, when present;
  - `error_code`, only when status ≠ sent and the code is valid.
- This happens only when `hasLife()`. The UPDATE is still guarded by `whereNull('confirmed_status')`, so a repeat or batched send_status changes nothing (D4).

### Botcake failure code (stage 1)

`BotcakeOutbox::recordRow()`: when status = failed, `error_code` is taken in this order:
1. `ForbeastWatch::metaCode(json_decode($raw))`, which reads the `code` fields of the body;
2. else the first `(#N)` in `$error`;
3. else null (D6).

### Own-bot echo (stage 2)

`ChatEchoes::store($e)` keeps its id checks (`echo_no_id`, B11) and the mid dedupe cache. Then:
- `hasLife()` false: the old `chatbot_events` insert, unchanged (A4).
- `hasLife()` true: `ReplyLife::echo()`, with `sender = ChatEchoes::sender(app_id)`:
  - **sender `forbeast` or `incepxionbot` (gateway route):**
    - Rows tried: `via IN Gateways::ALL`, `kind IN (send, manual)`, `sent_at` in `[echo − mid_hours, echo + 120 s]`, and the mid is in `message_ids`.
    - Found and `echoed_at` null: set it to the echo's Meta time (B1, B10, H2).
    - Found and already set: nothing changes (B5, B10).
    - If `metadata`/`client_ref` comes later, the code tries it first through the `client_ref` index (Constraints).
  - **sender `botcake` (Botcake route):**
    - Rows tried: `via = botcake`, `kind IN (send, manual)`, `sent_at` within ±120 s of the echo time.
    - Each content item is hashed with `ChatEchoes::hash(text)`; an image item hashes as `[Image]`, the echo's text for an image (B8, B9).
    - The oldest row with the hash and null `echoed_at` is updated with `whereNull('echoed_at')`. If another worker won the race, the next row is tried (B6).
    - If only already-echoed rows hold the hash, the echo is the 2nd or 3rd message of a multi-message send. It is absorbed and no row is added. Without this, a three-message reply would leave two extra Botcake rows.
    - B7: another psid, page or window does not match.
  - **No match, not `$final`:** return `NOT_YET`. `HandleGatewayEvent` re-dispatches the event with `SEND_STATUS_RETRIES` (B3, D7).
  - **No match, `$final`:** the event becomes one row, the same as the other senders below (B4).
  - **sender `person`, `chatbot_builder` or `other`:** one row right away, with no retries (C1, C2).
- **The echo row** is inserted on the model:
  - `kind = 'echo'`, `status = 'sent'`, `sender`;
  - `content = [{type: text, text}]`, with the full text after `fields()` (5000 characters), or `[Image]`/`[Video]` for attachments (C4, C5);
  - `sent_at = echoed_at = ` Meta time (`ChatEchoes::at`), `message_ids = [mid]`;
  - flow, node, chat, sequence, `via` and `user_id` stay null.
  - `route` holds the gateway address of an unmatched own echo, so the label "Bot (Incepxion)" still works.
  - `raw = {"app_id": …}` (when `hasRaw`), so Bot Health can still tell two unknown apps apart.
  - Dedupe: the existing `chat-echoes:seen:<mid>` cache, plus a DB check on the customer's echo rows in a ±1 day window for the same mid (C3).
- **No echo is written to `chatbot_events` once `hasLife()` is true** (B1, C1).
- `Cache::put('chat-echoes:page:<id>')`, which is the marker of active pages, still runs for every echo.
- A person echo never pauses the bot (C6): the branch returns before `ChatbotInbound`, as today.

### Delivery and read (stage 4)

- **Controller:** the single-event path already dispatches any type. The batch allow-list (`GatewayEventController` line 90) adds `delivery` and `read`.
- **`HandleGatewayEvent::fields()`** adds:
  - `watermark`: an int, or a digit string of at most 13 digits, in ms; anything else gives null;
  - `mids`: at most 100 scalar strings of at most 191 characters each.
- **`handle()`:** a branch before the echo branch.
  - An unknown page (not in `pageMap`) gives `unknown_page` with no change (E6).
  - The Botcake-route check does not apply (E11, so S-111.5 is rewritten).
- **delivery with mids:** each mid is matched like the gateway echo, setting `delivered_at` once (E1).
  - If no mid matches, the event retries with `SEND_STATUS_RETRIES`, then gives `delivery_unknown` (E8).
- **delivery without mids, and read:** one bounded UPDATE, with no retry (E2, E3, E8):
  - `SET delivered_at|seen_at = W WHERE page_id = ? AND psid = ? AND sent_at <= W AND sent_at >= W − 7 days AND <col> IS NULL AND status IN (sent, partial) AND kind IN (send, manual, echo)`.
  - An affected count of 0 gives `read_unknown`/`delivery_unknown` when the customer has no rows, else `read_repeat` (E4, E6).
  - Echo rows are included (E10); `status` is never touched (E8).
  - W is the watermark in ms, converted to app time. "At or before" includes equality (E7).
  - See question 3 for which time is compared with W.

### Click (stage 5)

- **Hook:** in `HandleGatewayEvent::handle()`, after the page lookup and before the Botcake-route / bot-off / dedupe returns, for `postback` (payload) and `quick_reply`. A tap still marks the reply after the page moves to Botcake.
- Buttons are only sent on gateway routes (`BotcakeOutbox::wire`), so the Botcake webhook path needs no hook.
- **Lookup:** `sender = 'bot'`, `kind IN (send, manual)`, `status IN (sent, partial)`, `sent_at` in `[tap − 7 d, tap]`, newest first, at most 50 rows. The payload is checked in PHP against `content[*].buttons[*].payload` and `content[*].quick_replies[*].payload` (exact string compare), skipping items with `left_out`.
- **Update:** the first row that offered the payload gets `clicked_at = tap time` with `whereNull('clicked_at')`. An older row is never tried after the newest offering row (F4, F5).
- **No match:** nothing happens, and the flow runs as today (F6).
- **Tap time:** the event's Meta `timestamp`, else now. A tap timed before `sent_at` is outside the range (F7).
- Any failure here is caught and reported, so it never stops the run.

## 4. Event contract handling (summary)

| Event | New handling | Count key |
|---|---|---|
| `send_status` | + `message_ids`, `error_code` | unchanged |
| echo, own bot | marks `echoed_at` / retries / final row | `echo_matched`, `echo_retry`, `echo` |
| echo, other sender | one `kind = echo` row | `echo` |
| `delivery` | mids, else watermark | `delivery`, `delivery_repeat`, `delivery_unknown`, `delivery_retry` |
| `read` | watermark | `read`, `read_repeat`, `read_unknown` |
| `postback` / quick reply | + click mark | unchanged |

- `later()` is made generic: the retry counter stays `send_try`, and the count key becomes `<type>_retry`.
- Bad signature or body: the controller's handling is unchanged (E6).
- An echo's `metadata` is accepted when present and is optional (Constraints).

## 5. Every reader of `chatbot_replies` and of echo rows

How echo rows get excluded:
- "Filtered" means the reader already filters `kind` to `send`/`manual`/`sheet`, or requires `via`, `sequence_id` or `client_ref`. That excludes `kind = echo` rows with no change.
- A reader without such a filter gets `sender = 'bot'` when `hasLife()`.

### `chatbot_replies`

| Reader | What it counts | Change |
|---|---|---|
| `BotHealth` 283, 345, 581, 591, 647, 774, 802, 830, 856 | tiles, failed reasons, first replies | none (filtered `kind`) |
| `ChatbotResults` 766 | sequence unsubscribes | none (`sequence_id` not null) |
| `ResultsPieces` 312 / 392 / 448 | Results, via buckets | none (`kind = send` / ids from it) |
| `ResponseSpeed` 785, 1020, 1407 | speed, sequences | none (`sequence_id` / `kind`) |
| `LiveFeed` 265, 338, 411, 420, 719, 722 / 342 | Live feed | none (`kind = send` / ids from it) |
| `MissedReplies` 133, 495 / 232 | "answered", floor id | none (`kind = send`; max id is only a floor) |
| `ChatbotSequences` 683 | step sent | none (`kind = send`) |
| `ChatbotTags` 191, 257, 314 / 196, 292, 316 | reply credit, `replied_at` | none (`kind IN` / by id / `sequence_id`) |
| `FlowEngine` 662 | previous sends | none (`kind = send`) |
| `FlowRun` 84 | AI marker: max reply id | **adds `sender = 'bot'`** (G2) |
| `ForbeastWatch` 1031, 1038, 1344 | failed/skip evidence | none (`kind = send`) |
| `SendStatus` match | client_ref / near-time match | none (`kind IN (send, manual)` + `via IN` gateways) |
| `RealSendTime` 32, 43, 56, 87 | real send time | none (`via IN` gateways) |
| `GatewayFailover` 372 | claim by `client_ref` | none |
| `ChatEchoes` 405 | main-flow double | none (`kind = send`) |
| `InboxFilters` 138 | last status | none (`kind = send`) |
| `Inbox` 160, 186, 301, 303, 583 | list, last out, statuses | none (`OUT_KINDS`, `kind = send`, failed only) |
| `Inbox::thread` 325 | thread | **shows echo rows** with their label (section 6) |
| `ChatbotTabsController::index` 92 | Replies tab list/counts | **adds `sender = 'bot'`** (G1) |
| `ChatbotTabsController::reply` 158 | reply detail | **adds** `sender`, `error_code`, all times (I2) |
| `SiteRead\ReplyRows` 61, 75 | signed read API | **adds `sender = 'bot'`** to both queries (G1) |
| `ChatbotFailedReasons` 40 | failed reasons | none (`status = failed`; echo rows are `sent`) |
| `ChatbotHealSendConfirmations`, `ChatbotRepliesViaBackfill` | repair commands | none (`kind IN`) |
| `BotcakeStressPage` 177 | status counts of test pages | **adds `sender = 'bot'`** (cheap, test pages) |
| `SendOnBotcake` 32, `SendStatus` 66 | by id | none |

### Echo rows (`chatbot_events` `type = echo`)

During the 30-day overlap, each of these reads both places through `ReplyLife::answers()`. It merges:
- old `chatbot_events` echo rows;
- `chatbot_replies` rows that are `kind = echo`, or bot rows that count as answered (question 1).

Each source returns the same shape: `page`, `psid`, `at`, `app`, `sender`, `label`. On a bot row:
- `app`/`sender`: `via = botcake` gives `botcake`; a gateway `via` gives `forbeast`/`incepxionbot`;
- label: `ChatEchoes::label(sender, route)`.

The query count is fixed: one query per source, regardless of pairs (G6). Bot Health reads the chatbot_replies source through `(page_id, sent_at)`, with the same window as today.

| Reader | What it counts | Change |
|---|---|---|
| `ChatEchoes::build` (Bot Health unanswered, who answered, doubles; ProblemsPanel and BotHealth read its cache) | S-183.3, .4, S-202.x | reads `answers()` instead of `chatbot_events` only |
| `ChatEchoes::newCustomers` 7-day CBB lookback | S-202.x | adds a `chatbot_replies` query per chunk: `page_id = ?`, `psid IN`, `sent_at` range, `sender = 'chatbot_builder'` (G8) |
| `ChatEchoes::latest` | the last answerer (G5) | the newer of the old echo row and the `chatbot_replies` candidate (`page_id` + `psid`, newest by `sent_at`) |
| `ForbeastWatch::echoes` 800 | S-183.6 evidence | reads `answers()` for the page |
| `Inbox::thread` / `echoes()` | thread labels | old echo rows are still matched to our replies as today. New echo rows come through `outQ`, so nothing is shown twice (G3, G7) |
| `ChatbotEvents::prune` / `PruneBotcakeChats` | 30-day prune | none. A test proves `chatbot_replies` is untouched (G8) |
| `BotcakeStressPage` 176 | event counts by type | none (test pages; types other than echo) |

`kind`-grouped counts (G9): every `kind` filter above already names `send`/`manual`/`sheet`. A test seeds echo rows and checks each grouped count.

## 6. Display (stage 6)

- **`Inbox::merge`:**
  - A `kind = echo` row becomes an `out` item with `by` = the label ("Person", "Chatbot Builder", "Botcake", "Other app", "Bot (Forbeast)"), `echo = true` and no via.
  - A bot row gets `life`, which holds one status: Failed (with the error code) > Seen > Delivered > Sent. It also holds `clicked` and the times.
  - The existing `sender` label of a bot row comes from `via` when `echoed_at` is set, so "Bot · via …" stays.
- **`inbox.blade.php`:** a small status line under each outgoing bubble, with the time in `title` (I1, I3). Null times show nothing, and Seen is never guessed.
- **`replies.blade.php` detail:** the sender, the error code, and the sent, confirmed, echoed, delivered, seen, clicked and replied times, each only when set (I2).
- All page text is in English (H3).

## 7. Stages and tests

| Stage | Cases | Test file (new unless noted) |
|---|---|---|
| 1 columns + send_status | A1–A5, D1–D7 (D7 in stage 2) | `tests/Feature/Chatblast/ReplyLifeColumnsTest.php`, `ReplyLifeSendStatusTest.php` |
| 2 own-bot echo | B1–B11, H2 | `ReplyLifeOwnEchoTest.php` |
| 3 other echoes + readers | C1–C7, G1–G10, H1, H4; rewrites of S-183.x, S-202.x, S-117.14, S-149.24/25, S-074.x, S-153, S-155, S-156.1, S-163.1/.1b, S-182.1, S-184.2 | `ReplyLifeOtherEchoTest.php`, `ReplyLifeReadersTest.php`, plus edits to the existing tests that assert `chatbot_events` echo rows (`ChatEchoTest`, `CbbEchoTest`, `IncepxionEchoTest`, `DoubleReplyUrgentTest`, `ForbeastSmartSwitchTest`, `ProblemsPanelTest`, `ChatbotInboxTest`) |
| 4 delivered + seen | E1–E11, S-111.5 rewrite | `ReplyLifeDeliveryReadTest.php` |
| 5 click | F1–F7 | `ReplyLifeClickTest.php` |
| 6 display | I1–I3, H3 | `ReplyLifeDisplayTest.php` |

- Test names follow `test_S_366_B2_…`. The rewritten old cases keep their numbers.
- G10 and E9 evidence: `EXPLAIN` on sqlite in a test (index named in the plan). In the MySQL run, `EXPLAIN` of the health and watermark queries on the 1M-row table goes to the result.
- **Instant proof:**
  - local MySQL 8.0.42 (≥ 8.0.29, running) with a seeded `chatbot_replies` of 1M rows, timing the migration;
  - `TOTAL_ROW_VERSIONS` read before and after from `INFORMATION_SCHEMA.INNODB_TABLES`.
  - The access path is question 4.
- The full suite runs at the end of each stage, with output saved to a file; only the tail is read.
- `qa/stories.md`: the new slice `## Slice 366 – One row per outgoing message`, and the listed cases rewritten in place.

## 8. Rulings already made (go into the result)

- `message_ids` keeps string items only. A number in the list is dropped, not cast, because a Meta mid is always a string. Cost if wrong: a numeric mid from a broken gateway is not stored.
- A "known" Botcake Meta code is any integer from 1 to 2147483647 found in the body's `code` fields or in a `(#N)` of the error. There is no list of allowed codes. Cost if wrong: a rare non-Meta number in parentheses gets stored as a code.
- The failover's Botcake retry of a failed gateway reply keeps the gateway's `error_code` on the row. It is the code of the reply's first failure.
- On an echo row, `app_id` is stored in `raw`, so a double reply between two unknown apps still counts as today.
- The batch envelope accepts `delivery` and `read`, the same as send_status and echoes ("same envelope").
- The Replies tab and the signed read API hide echo rows (G1: same numbers). The Inbox thread is where they are seen.

## 9. Questions and the reviewer's answers

**Answers (approved plan):**
- **A1:** as recommended. A bot row counts as answered only when status is sent/partial AND (echoed OR not on a gateway route); time = echoed_at, else confirmed_at, else sent_at.
- **A2:** no deletes. (a) Every retry of echo and delivery events goes to the `chatbot` queue (`RunChatbotFlow::QUEUE`), never `chatbot-high`, so waiting echoes never delay customer replies; send_status retries stay where they are. (b) Echoes get their own ladder of about 10 minutes (5, 15, 40, 60, 120, 180, 180 s); only after it does B4 make a row. A test checks that a retried echo job is on `chatbot`. Once the gateway sets `metadata = client_ref` (a later change), echoes match on arrival through the client_ref index and these retries become rare.
- **A3:** as recommended. `COALESCE(confirmed_at, sent_at) <= W`, index range on `sent_at` [W − 7 d, W], status sent/partial only, kind send/manual/echo.
- **A4:** a throwaway `mysqld` from the same install with `--initialize-insecure`, a scratch datadir, port 3399, bound to 127.0.0.1 only; the MySQL80 service is not touched; stopped and the datadir deleted afterwards.
- **Inbox list:** the list (last out per customer, statuses, failed filter, InboxFilters) must behave as today or better, stated in the result, with a test where a person echo row is the customer's last message.
- **Merge danger (PR body):** a code revert after deploy lets the old code see `kind = echo` rows in the readers without a kind filter (FlowRun max id, Replies tab, ReplyRows, stress page); the rows stay correct otherwise.

**The questions as asked:**

1. **Answered time of an unconfirmed gateway reply.**
   - The issue: G4 says "echoed_at, else confirmed_at, else sent_at". Today the echo-based checks (Bot Health unanswered and doubles, ForbeastWatch evidence) count only replies that Meta actually echoed.
   - With the sent_at fallback, a gateway reply that was accepted but never sent counts as answered. Then a broken gateway no longer shows as unanswered customers.
   - Recommendation: a bot row counts as answered only when its status is sent or partial and it is either echoed or not on a gateway route (Botcake and manual rows are confirmed when they are written). The time is echoed_at, else confirmed_at, else sent_at.
2. **send_status later than the echo retries (about 2 minutes).**
   - The issue: on a gateway reply whose send_status lags more than 2 minutes (S-156 saw 250 s), the echo becomes a `sender = forbeast` row. The Inbox then shows the reply twice.
   - Recommendation: when send_status stores the mids, it also looks for an unmatched own echo row of that customer (`kind = echo`, `sender` forbeast or incepxionbot, the same mid, within the window). It moves that row's time into the reply's `echoed_at` and deletes that one row by id.
   - Alternative: give echoes longer retries of their own (about 10 minutes).
3. **Watermark compare and the rows it touches.**
   - Recommendation: compare the watermark W with `COALESCE(confirmed_at, sent_at) <= W`, so a gateway reply accepted before W but sent after it is not marked seen. The index range stays on `sent_at` (W − 7 days to W).
   - Only rows with status sent or partial are touched: no failed, skipped or sheet rows.
4. **The instant-migration proof on local MySQL.**
   - The issue: MySQL 8.0.42 runs as the `MySQL80` service, but root needs a password I don't have.
   - Recommendation: start a throwaway second `mysqld` from the same install with `--initialize-insecure`, a scratch datadir and port 3399. Seed 1M rows, time the migration, then stop it and delete the datadir. The service is not touched.
   - Otherwise, give me a local user for a scratch database.

# 366 result: one row per outgoing message

Branch `feat/366-reply-whole-life` from `cfe1b2d6` (live). All six stages are built.

## Status

| Stage | Commit | State |
|---|---|---|
| 1 columns + send_status + Botcake error code | `91e7947b` | done |
| 2 own-bot echo (retries on `chatbot`, 10-minute ladder) | `1b4aff16` | done |
| 3 other echoes + readers; mid lookup newest first (review fix) | `b44a5b24` | done |
| 4 delivered + seen | `bba21938`, fix `4702e3d6` | done |
| 5 click | `ba636490` | done |
| 6 display | `342a0b07` | done |
| fix: delivery/read counted as before on an unmigrated table | `d54e05cd` | done |
| code review fixes 1-9 | `0c1c6151`, `e638b4d9`, `eee452c2`, `9dbf8826`, `e772bcd7` | done |
| answers() speed (strtotime, loops, one multisort) | `17e975dc` | done |

`4702e3d6` fixes a stage 4 slip. The new retry-count helper on the job was named `tries()`, which Laravel's queue calls on every job to get its max tries. Every dispatched gateway event then failed with "Call to private method …::tries()". The ReplyLife tests missed it because they call `handle()` directly; the existing `ChatEchoTest` / `SendStatusBatchTest`, which dispatch through HTTP, caught it before the commit of stage 5. The helper is now `tryNumber()`.

## Stage 1: columns, send_status, Botcake error code

- **Migration:** `database/migrations/2026_12_09_366000_add_life_to_chatbot_replies.php`.
  - MySQL: one statement, `ALTER TABLE … ADD COLUMN × 7, ALGORITHM=INSTANT`, with only the missing columns.
  - Other drivers: `Schema::table`.
  - No index and no UPDATE.
- **Model:** `ChatbotReply::hasLife()` (all seven columns exist, one look per app), plus fillable and casts.
- **`HandleGatewayEvent::send()`:** keeps `message_ids`, cleaned by `ReplyLife::messageIds`.
- **`SendStatus`:** writes `message_ids` and `error_code` in the same once-only update (`whereNull('confirmed_status')`).
- **`BotcakeOutbox::recordRow`:** a failed send stores `error_code`, taken from `ReplyLife::botcakeCode`.

**Red lines watched before the code:**

| Test | First failure line |
|---|---|
| `test_S_366_A1…`, `A2`, `A3`, `A5` | `ErrorException: require(…/2026_12_09_366000_add_life_to_chatbot_replies.php): Failed to open stream: No such file or directory` |
| `test_S_366_A4…` | `BadMethodCallException: Call to undefined method App\Models\ChatbotReply::hasLife()` |
| `test_S_366_D1…` to `D6` (10 tests with data sets) | `FileNotFoundException: File does not exist at path …/2026_12_09_366000_add_life_to_chatbot_replies.php` |

The D tests went red at setup (missing migration), not at their own assertion. Their assertions were first run against the finished stage-1 code and passed.

### Instant migration on local MySQL

Setup:
- A throwaway `mysqld` 8.0.42 from the local install, started with `--no-defaults --initialize-insecure`.
- Its datadir was in the session scratchpad, on port 3399, bound to 127.0.0.1, with X protocol, shared memory and named pipe off.
- The `MySQL80` service was not touched and was still `Running` afterwards.
- Afterwards the server was stopped (`mysqladmin shutdown`, "Shutdown complete") and the datadir deleted.

Data:
- `chatbot_replies` was created with the live columns and all ten live indexes.
- `route` was added with `ALGORITHM=INSTANT`, the same as live.
- Seeded with 1,000,000 rows.

| Measure | Before | After |
|---|---|---|
| `TOTAL_ROW_VERSIONS` (`INFORMATION_SCHEMA.INNODB_TABLES`) | 1 | 2 |
| Rows | 1,000,000 | 1,000,000 (all `sender = 'bot'`, all six other columns null) |
| Statement time (`NOW(6)` before and after) | | **0.111 s** (22:59:03.201351 → 22:59:03.312777) |

- The statement is exactly the migration's own `mysqlStatement()` output.
- One statement adds one row version for all seven columns.
- The spec's production deploy is MySQL 8.4. A run on 8.4 itself was not possible here; 8.0.42 has the same instant ADD COLUMN (8.0.29 or later).

**Production pre-check for the deploy:**
```sql
SELECT NAME, TOTAL_ROW_VERSIONS FROM INFORMATION_SCHEMA.INNODB_TABLES WHERE NAME LIKE '%/chatbot_replies';
```
It must be below 57. Instant columns are limited to 64 row versions; this migration adds 1.

## Stage 2: own-bot echo

- **`ChatEchoes::store($e, $final)`:** an echo from `forbeast`, `incepxionbot` or `botcake` goes to `ReplyLife::ownEcho` when `hasLife()`. Other senders keep the old `chatbot_events` path until stage 3.
- **`ReplyLife::ownEcho`:**
  - Gateway route: the mid must be in `message_ids`. The lookup is page + psid + `sent_at` in [echo − 24 h, echo + 120 s], with `via` a gateway.
  - Botcake route: the text hash must be among the content items' hashes (an image counts as `[Image]`). The lookup is page + psid + `sent_at` within ±120 s, with `via = botcake`. The oldest row not yet echoed wins.
  - The UPDATE is `WHERE id = ? AND echoed_at IS NULL`.
  - An echo whose reply was already marked (the later messages of one send, or a repeat) adds nothing.
- **No match:** `ReplyLife::NOT_YET`. `HandleGatewayEvent::echoLater()` re-dispatches the event with `echo_try`.
  - Queue: `chatbot` (`RunChatbotFlow::QUEUE`).
  - Ladder: `ECHO_RETRIES = [5, 15, 40, 60, 120, 180, 180]`, 600 s in all.
  - The last try stores one `kind = echo` row (B4).
  - send_status retries are unchanged (`chatbot-high`, `SEND_STATUS_RETRIES`).
- **Retry dedupe:** a retried echo skips the `chat-echoes:seen:<mid>` check (it already holds it). A copy from the other gateway is still a duplicate.
- **Once the gateway sets `metadata = client_ref`** (a later change), echoes will match on arrival through the `client_ref` index, and these retries will become rare.

**Red lines watched before the code** (`ReplyLifeOwnEchoTest`, 20 tests: 14 failures, 2 errors):

| Test | First failure line |
|---|---|
| `test_S_366_B1…` | `Failed asserting that null is identical to '2026-12-09 20:00:03'.` |
| `test_S_366_B2…` (both) | `Failed asserting that null is identical to '2026-12-09 20:00:04'.` / `'… 20:00:01'` |
| `test_S_366_B3_an_echo_before_send_status_waits…` | `ErrorException: Undefined array key 0` (no retry queued) |
| `test_S_366_D7…` | `ErrorException: Undefined array key 0` |
| `test_S_366_B4…` (gateway, botcake) | `Failed asserting that two arrays are identical.` (ladder) |
| `test_S_366_B5…` | `Failed asserting that null is identical to '2026-12-09 20:00:03'.` |
| `test_S_366_B6…` | `Failed asserting that null is identical to '2026-12-09 19:59:51'.` |
| `test_S_366_B7…` (3 data sets) | `it waits, then becomes its own row / Failed asserting that actual size 0 matches expected size 1.` |
| `test_S_366_B8…` | `Failed asserting that null is identical to '2026-12-09 20:00:02'.` |
| `test_S_366_B9…` | `Failed asserting that null is identical to '2026-12-09 20:00:02'.` |
| `test_S_366_B10…` | `Failed asserting that null is identical to '2026-12-09 20:00:02'.` |
| `test_S_366_H2…` | `Failed asserting that null is identical to '2026-12-09 20:00:02'.` |

These were green before any code, and they are guards:
- `B11` (bad ids): the existing `echo_no_id` path already holds.
- `B3_send_status_retries_stay_on_the_high_queue`: the existing behaviour that must not change.

## Stage 3: other echoes and readers

- **`ChatEchoes::store`:** with `hasLife()`, an echo of any other sender (person, chatbot_builder, other, or no app id) becomes one row through `ReplyLife::echoRow`. Nothing goes to `chatbot_events` any more.
- **Review fix:** the mid lookup (and, in stage 4, the delivery-by-mids lookup) reads newest first. The new test `test_S_366_B10_the_mid_lookup_reads_the_newest_rows_first…` uses LOOKUP_ROWS + 5 older rows.
- **`ReplyLife::answersQuery` / `answer`:** one answer per row.
  - Our reply counts if it is sent or partial AND (echoed OR not via a gateway), at `echoed_at`, else `confirmed_at`, else `sent_at`.
  - An echo row counts at its echo time; its `app` is the sender, or the stored `app_id` for "other".
- **`ChatEchoes::answers`:** both places (old `chatbot_events` echoes + `chatbot_replies`), in two queries.

**Red lines** (`ReplyLifeOtherEchoTest`, `ReplyLifeReadersTest` and the new B10 edge; 38 run, 12 failures, 4 errors):

| Test | First failure line |
|---|---|
| `…C1…` | `Failed asserting that actual size 0 matches expected size 1.` |
| `…C2…`, `…C3…`, `…C5…` | `Failed asserting that two arrays are identical.` |
| `…C4…` | `ErrorException: Undefined array key 0` |
| `test_S_183_3…` | `Failed asserting that 6 is identical to 4.` |
| `test_S_183_4…`, `…G6…` | `ErrorException: Undefined array key "doubles"` |
| `…G5…`, `…G1…`, `…G3_the_thread…`, `test_S_183_6…` | `Failed asserting that two arrays are identical.` / `…are equal.` |
| `…G8…` | `the customer CBB answered three days ago is not new / Failed asserting that 2 is identical to 1.` |
| `…G2…` | `Failed asserting that 2 is identical to 1.` (the person row was the AI marker) |
| `…G10…` | `Error: Call to undefined method App\Services\Chatbot\ReplyLife::answersQuery()` |
| `…B10_the_mid_lookup_reads_the_newest_rows_first…` | `Failed asserting that null is identical to '2026-12-09 20:00:02'.` |

These were green before the code, and they are guards:
- `…C6…`: the bot is not paused, as today.
- `…G3_the_inbox_list_is_as_today…`: the list must not change.

After the code, `G6` first compared a warm build with a cold one (15 vs 7 queries, because the first build reads the schema once). The test now warms up once, then compares 1 pair with 40.

**Inbox list: as today.** The list (last out per customer, the statuses, the failed filter, InboxFilters) reads only `kind IN (send, manual)`, so echo rows never enter it. A customer whose last message is a person's reply still shows our last reply / their message and "waiting" exactly as before; the test compares the whole JSON with and without the person row. "Better" (a person's reply counting as the last message) was not built, because the spec asks only for "as today or better" and it would change `waiting`.

## Stage 4: delivered and seen

- **`HandleGatewayEvent::fields`:**
  - `watermark`: an int, or a digit string of at most 13 digits, in ms;
  - `mids`: at most 100 cleaned strings.
- **Batch:** the allow-list accepts `delivery` and `read`.
- **`handle()`:** a branch before the echo branch, on any route (S-111.5 rewritten). An unknown page gives `unknown_page`.
- **`ReplyLife::read` / `delivery`:**
  - A watermark runs one UPDATE (`watermarkQuery`): page + psid + `sent_at` in [W − 7 d, W] + column null + status sent/partial + kind send/manual/echo + (`confirmed_at` null or ≤ W).
  - Mids: the rows holding them, newest first, `delivered_at` null only.
  - Unmatched mids wait `SEND_STATUS_RETRIES` on the `chatbot` queue, then give `delivery_unknown`.
- **Counts:** `read`, `read_repeat`, `read_unknown`, `read_bad`, and the same for `delivery`, plus `delivery_retry`.

**Red lines** (`ReplyLifeDeliveryReadTest`, 12 run, 11 failures, 1 error):
- `…E9…`: `Error: Call to undefined method App\Services\Chatbot\ReplyLife::watermarkQuery()`
- `…E6_a_signed_batch…`: `Expected response status code [200] but received 422.`
- E1, E3, E7: `Failed asserting that null is identical to '…'`
- E2, E4, E5, E6, E8, E10, S-111.5: `Failed asserting that two arrays are identical.`

## Stage 5: click

- **Hook:** in `HandleGatewayEvent::handle()`, after the page lookup and before the Botcake-route / bot-off / duplicate returns, for a postback payload or a quick-reply payload. Errors are reported and never stop the chat.
- **`ReplyLife::click`:**
  - Rows: `sender = 'bot'`, kind send/manual, status sent/partial, `sent_at` in [tap − 7 d, tap], newest first, 50 rows.
  - The first row whose content offered exactly the payload is the one; items with `left_out` offered nothing.
  - It is updated only if `clicked_at` is null. An older row is never tried.

**Red lines** (`ReplyLifeClickTest`, 7 run, 6 failures):
- F1, F2: `Failed asserting that null is identical to '2026-12-09 19:59:00'.`
- F3, F4, F5, F7: `Failed asserting that two arrays are identical.`
- F6 (no offer, nothing set) was green before the code; it is a guard.

## Stage 6: display

- **`ReplyLife::status`:** one Inbox status per outgoing message: `Failed (#code)`, else `Seen`, `Delivered` or `Sent`, plus the click. `title` holds the times, shown on hover.
- **`ReplyLife::detail`:** the Replies JSON gets `life`, which holds the sender, the error code and only the times the row has: Sent, Confirmed, Echoed, Delivered, Seen, Clicked, Replied (Manila).
- **Views:**
  - `inbox.blade.php`: a status line under each outgoing bubble, with the time in `title`. The failed line shows the code.
  - `replies.blade.php`: "Sender", "Error code" and the times.
- All text is English.

**Red lines** (`ReplyLifeDisplayTest`, 3 run, 2 failures, 1 error):
- I1: `Failed asserting that two arrays are identical.`
- I2: `Failed asserting that null is identical to Array …`
- I3: `ErrorException: Undefined array key "life"`

The I tests read the thread and Replies JSON and check the view source for the bindings (`x.life.title`, `' · Clicked'`, `['Sender', `). They were not run in a browser.

## Every reader of `chatbot_replies` and of echo rows

### `chatbot_replies`

| Reader | Counts | Change |
|---|---|---|
| `BotHealth` 283, 345, 581, 591, 647, 774, 802, 830, 856 | tiles, failed reasons, first replies | none: all filter `kind` (send / send+sheet) |
| `ChatbotResults` 766 | sequence unsubscribes | none: `sequence_id` not null |
| `ResultsPieces` 312, 392, 448 | Results, via buckets | none: `kind = send` / ids from it |
| `ResponseSpeed` 785, 1020, 1407 | speed, sequences | none: `sequence_id` / `kind = send` |
| `LiveFeed` 265, 338, 342, 411, 420, 719, 722 | Live feed | none: `kind = send` / ids from it |
| `MissedReplies` 133, 495, 232 | "answered", the floor id | none: `kind = send`; max id is only a floor |
| `ChatbotSequences` 683 | step sent | none: `kind = send` |
| `ChatbotTags` 191, 196, 257, 292, 314, 316 | reply credit, `replied_at` | none: `kind IN` / by id / `sequence_id` |
| `FlowEngine` 662 | previous sends | none: `kind = send` |
| `FlowRun` 84 | AI marker (max reply id) | **`sender = 'bot'`** |
| `ForbeastWatch` 1031, 1038, 1344 | failed / skip evidence | none: `kind = send` |
| `SendStatus::match` | client_ref / near-time match | none: `kind IN (send, manual)` + `via IN` gateways (G2 test) |
| `RealSendTime` 32, 43, 56, 87 | real send time | none: `via IN` gateways |
| `GatewayFailover` 372 | claim by client_ref | none |
| `ChatEchoes::newCustomers` 405 | main-flow double | none: `kind = send` |
| `InboxFilters` 138 | last status | none: `kind = send` |
| `Inbox` list 160, 186, 301, 303, 583 | list, last out, statuses, failed | none: `OUT_KINDS` / `kind = send` / failed only (test: as today) |
| `Inbox::thread` 325 / `merge` | thread | **echo rows shown with their label**; echoed bot rows carry the sender label; `life` added |
| `ChatbotTabsController::repliesData` 92 | Replies tab | **`sender = 'bot'`** |
| `ChatbotTabsController::reply` 158 | detail | **`life` added** |
| `SiteRead\ReplyRows` 61, 75 | signed read API | **`sender = 'bot'`** on both queries |
| `BotcakeStressPage` 177 | test-page status counts | **`sender = 'bot'`** |
| `ChatbotFailedReasons` 40 | failed reasons | none: echo rows are never failed |
| `ChatbotHealSendConfirmations`, `ChatbotRepliesViaBackfill` | repairs | none: `kind IN (send, manual)` |
| `SendOnBotcake` 32, `SendStatus` 66 | by id | none |
| New: `ReplyLife` (echo, delivery, read, click), `ChatEchoes::answers` / `latest` / `newCustomers` | the life of a message | all bounded by page + psid (or pages) + a `sent_at` range |

### Echo rows in `chatbot_events` (H4)

During the 30-day overlap, each of these reads both places:
- `ChatEchoes::answers`, which feeds `build` (Bot Health unanswered, who answered, doubles; ProblemsPanel and the BotHealth banner read its cache);
- `ChatEchoes::latest`;
- `ChatEchoes::newCustomers` (the CBB lookback);
- `ForbeastWatch::echoes`;
- `Inbox::thread` / `echoes()` (an old echo still labels our reply or shows once).

**Follow-up after the overlap:** remove the `chatbot_events` echo reads in those five places and the `type <> 'echo'` filter in `Inbox::thread`. `ChatEchoes::store`'s old insert stays only as the path for an unmigrated table and can go with them. `BotcakeStressPage` 176 counts only non-echo types. `ChatbotEvents::prune` keeps pruning `chatbot_events` and never touches `chatbot_replies` (G8 test).

## Merge danger

- **Door:** two-way for the code, one-way for the columns. The migration only adds seven columns instantly; they can stay. Reverting the code alone is safe for the rows.
- **Blast radius:** every chatbot page on both sites. Echoes, send_status, delivery/read and taps all go through the changed job.
- **A revert after deploy:** the old code would see `kind = echo` rows in the readers that don't filter `kind`: the FlowRun AI marker (max id), the Replies tab list, the signed read API (`ReplyRows`) and the stress-page counts. Everything else filters `kind` and stays correct. The rows themselves stay correct, and echoes would go back to `chatbot_events`.
- **Deploy order:** the code is safe before the migration (`hasLife()` false = old behaviour, A4). Running the migration switches the new behaviour on.
- **Production pre-check:** as in stage 1, `TOTAL_ROW_VERSIONS` of `chatbot_replies` must be below 57 on both sites.

## Rulings

- Ruling: an answered bot row is one with status sent/partial AND (echoed OR not on a gateway route), at echoed_at, else confirmed_at, else sent_at — the reviewer's answer to plan question 1 — cost if wrong: a gateway reply that never left counts as answered.
- Ruling: no deletes; echo and delivery retries go to the `chatbot` queue on a ladder of about 10 minutes, and B4 comes after it — the reviewer's answer to plan question 2 — cost if wrong: a send_status lagging more than 10 minutes leaves one extra `forbeast` echo row.
- Ruling: `message_ids` keeps string items only, trimmed. Empty strings and strings over 191 characters are dropped (not cut); at most 20 are kept — a Meta mid is never a number or that long, and a cut mid would never match — cost if wrong: a malformed id from the gateway is not stored.
- Ruling: `error_code` accepts 1 to 2147483647. A "known" Botcake code is any such number in the answer's `code` fields (`ForbeastWatch::metaCode`), else the first `(#N)` of the error; there is no list of allowed codes — cost if wrong: a rare non-Meta number in parentheses is stored as a code.
- Ruling: a sent send_status never stores `error_code`, even when the gateway sends one — D3 says a sent status leaves it null — cost if wrong: none known.
- Ruling: the Botcake echo window is ±120 s around `sent_at`, the same as `Inbox::ECHO_MATCH_SECONDS` — Botcake answers after Meta has sent, so the echo can be slightly before `sent_at` — cost if wrong: a Botcake send recorded more than 2 minutes after Meta sent it gets an extra `botcake` echo row.
- Ruling: an echo with no app id becomes an `other` row (not the old place) — C2 "an unknown app" — cost if wrong: none; the old code also called it other.
- Ruling: the Inbox list stays as today (echo rows never enter it) — the spec allows "as today or better", and "better" would change `waiting` — cost if wrong: a person's reply is not shown as the last message in the list (it is in the thread).
- Ruling: a watermark reaches back 7 days and only rows sent or partial whose `confirmed_at` is null or ≤ W — the reviewer's answer 3 — cost if wrong: a read of a customer silent for over 7 days leaves older replies unseen.
- Ruling: a delivery's own time is its watermark, else the time it is handled — Meta's delivery carries a watermark — cost if wrong: a mids-only delivery is stamped a few seconds late.
- Ruling: a tap is matched on any route and before the duplicate check; a second copy keeps the first time (F5) — the page may move to Botcake after the button was sent — cost if wrong: none known.
- Ruling: a tap compares the payload exactly as sent, with no trim or case folding (review fix: the job keeps an untrimmed copy, `tap`, cut to 1000) — F7, F7b — cost if wrong: none known; a payload that differs only in case or spaces is a different button.
- Ruling: the rewritten old cases are new tests in the ReplyLife files. The old tests stay, because they prove the unmigrated path (A4). The cases whose readers never read echoes keep their existing tests — no reader change — cost if wrong: S-183.1b, S-202.1a/.2a/.3a, S-182.1, S-184.2, S-153 and S-155 have no separate new-place test.
- Ruling: an echo row stores `raw = {"app_id": …}` and, for an unmatched gateway echo, `route` — so the double-reply count and the "Bot (Incepxion)" label work as before — cost if wrong: none to the data, `raw` is otherwise only for failed sends.

- Ruling: a watermark more than 5 minutes ahead of the server clock is refused, and counted `read_bad` / `delivery_bad` (review fix) — like `ChatEchoes::at`'s sanity bound — cost if wrong: a gateway whose clock runs over 5 minutes fast loses its delivery/read marks.
- Ruling: a Botcake-route echo with no text matches by placeholder. An item that is a card, gallery or template matches `[Template]`; any other non-text item matches `[Type]` (`[Image]`, `[Video]`, `[File]`, `[Audio]`). A text with buttons that were not left out matches its text or `[Template]` (review fix) — `fields()` keeps the attachment type as sent, and `echoText` makes `[Ucfirst(type)]` — cost if wrong: an echo of a button template that carries other text still becomes a `botcake` echo row after the retries.
- Ruling: on the switch day, an answer from the new place is dropped when an old `chatbot_events` echo has the same page, customer and app within 120 s (G7, review fix). The old row is kept — the same message seen twice — cost if wrong: two real replies of one app to one customer within 120 s, one stored before and one after the deploy, count once. This only matters for doubles, and only on that day.

## Code review fixes

| # | Fix | Commit | Test |
|---|---|---|---|
| 1 | `ReplyRows` bounds query: no `sender` filter (keeps the covering index); the page query keeps it | `0c1c6151` | `ReplyLifeReadersTest::…G1b…` |
| 2 | CBB 7-day lookback on `chatbot_replies` names `chatbot_replies_page_id_psid_sent_at_index`, falling back without the name when it is missing (`ReplyRows::noIndex`) | `0c1c6151` | `…G8b…` |
| 3 | FlowRun AI marker: `orderByDesc('id')->value('id')` with the sender filter | `0c1c6151` | `…G2b…` |
| 4 | Watermark more than 5 minutes ahead: `<type>_bad` | `e638b4d9` | `ReplyLifeDeliveryReadTest::…E7b…` |
| 5 | Watermark: select the ids through the (page_id, psid, sent_at) index, then `UPDATE … WHERE id IN (…) AND col IS NULL` (chunks of 500) | `e638b4d9` | `…E9b…` |
| 6 | Tap payload matched untrimmed (1000 cap) | `e638b4d9` | `ReplyLifeClickTest::…F7b…` |
| 7 | Botcake-route placeholders for templates and attachments | `eee452c2` | `ReplyLifeOwnEchoTest::…B9b…` (7 cases) |
| 8 | The Failed status shows its time on hover | `9dbf8826` | `ReplyLifeDisplayTest::…I1…` |
| 9 | Missing cases: G4, G7 (dedupe built, it was cheap: one in-memory pass), G9 | `e772bcd7` | see the case map |

**Red lines of the fixes** (each written before its code):
- G1b: `a non-indexed column in the bounds query costs one primary-key read per row of the day`
- G8b: `Failed asserting that false is true.` (no named index)
- G2b: `…'select max("id") as aggregate …' matches PCRE pattern …`
- E7b: `Failed asserting that two arrays are identical.`
- E9b: `no range in the UPDATE: no gap locks on the reply path`
- F7b: `Failed asserting that two arrays are identical.`
- B9b: 6 cases (`text with buttons`, `card`, `gallery`, `video`, `file`, `audio`) `Failed asserting that null is identical to '2026-12-09 20:00:02'.` The text-with-buttons-carrying-its-text case was green before the code.
- I1: `Failed asserting that two arrays are identical.` (no time on Failed)
- G7: `-7001 => 2, +7001 => 3`

G4 and G9 were green from the start. They prove behaviour that stage 3 had already built.

## Case map (cases with no test named after them)

| Case | Proved by |
|---|---|
| C7 (other-sender rows never counted as bot replies) | `ReplyLifeReadersTest::…G1…`, `…G1b…` (Replies tab, read API), `…G2…` (AI marker, send_status match), `…G9…` (counts by kind) |
| E11 (Botcake route: delivery and read applied) | `ReplyLifeDeliveryReadTest::test_S_111_5_on_a_botcake_page_a_message_only_counts_and_delivery_and_read_are_applied` |
| G4 | `ReplyLifeReadersTest::test_S_366_G4…` plus `test_S_183_3…`, `test_S_183_4…`, `test_S_183_6…` |
| G7 | `ReplyLifeReadersTest::test_S_366_G7…` |
| G9 | `ReplyLifeReadersTest::test_S_366_G9…` (BotHealth daily counts grouped by kind) |
| H1 (same columns and behaviour on both sites) | the same migration and code on `release/incx-366` and the same ReplyLife tests passing there (see "Incepxion port") |
| H3 (English text) | `ReplyLifeDisplayTest::…I1…`, `…I2…`, `…I3…` assert the exact English labels; no Tagalog string was added to a view |
| H4 (remaining `chatbot_events` echo readers) | this result, "Echo rows in `chatbot_events` (H4)" |

## MySQL plans (G10 / E9), review item 10

**Setup:**
- A throwaway `mysqld` 8.0.42 from the local install, the same way as stage 1: `--no-defaults`, datadir in the session scratchpad, 127.0.0.1:3399, X protocol, shared memory and named pipe off, 1 GB buffer pool.
- The schema comes from the app's own migrations (`migrateReplies()` + the 366 migration) on that connection, from a scratch PHPUnit file that is not committed. Every statement measured is the SQL the code itself builds, captured with `DB::listen` and re-run under `EXPLAIN ANALYZE` (updates under `EXPLAIN FORMAT=TREE`).
- Seed: 1,000,000 `chatbot_replies` rows in 36.6 s.
  - 90,001 in the last 70 minutes and 910,000 over the 29.5 days before, across 200 pages and 50,000 customers.
  - 5 % are echo rows (person / chatbot_builder); half go via forbeast with mids and 90 % echoed, half via botcake; 1 in 17 failed.
- Plus 300,000 `chatbot_events` rows: 20,000 in the last 70 minutes, 8/9 of them echoes.
- `ANALYZE TABLE` before measuring. The server was stopped ("Shutdown complete") and the datadir deleted. MySQL80 was not touched.

| Statement | Plan | Rows | SQL time |
|---|---|---|---|
| `answersQuery`, 200 pages, 60 min (Bot Health window) | index range scan on `chatbot_replies_page_id_sent_at_index`, 200 ranges | 84,971 | 126–134 ms in the plan, 256–334 ms with fetch |
| old half of `answers()` (`chatbot_events`, type echo) | range scan on `chatbot_events_type_created_at_index` | about 15k | 34–60 ms |
| CBB lookback, one page, 200 psids, 7 days (`chatbot_replies`, named index) | range scan on `chatbot_replies_page_id_psid_sent_at_index`, 200 ranges | 0 | 1.95 ms |
| CBB lookback, old place (`chatbot_events`, named index) | range scan on `chatbot_events_page_id_psid_created_at_index` | 0 | 2.24 ms |
| Watermark select (read) | range scan on `chatbot_replies_page_id_psid_sent_at_index` (page, psid, 7 days) | 7 | 0.37 ms |
| Read end to end | the select above, then `UPDATE … WHERE id IN (7 ids) AND seen_at IS NULL` | 7 | 0.44 + 1.64 ms |
| Delivery by mids | the same index, reverse (newest first), limit 200 | 3 | 0.44 ms |
| Click lookup | the same index, reverse, limit 50; then `UPDATE … WHERE id = ? AND clicked_at IS NULL` | 7 | 0.41 + 0.75 ms |
| ReplyRows bounds, 200 pages, one day | **covering** index range scan on `chatbot_replies_page_id_sent_at_index` (no PK lookups after fix 1) | 114,215 | 27.8 ms |
| ReplyRows page, 200 pages | PRIMARY range (reverse), limit 101 | 107 | 1.88 ms |
| ReplyRows bounds, all pages | covering index skip scan | 114,215 | 24.6 ms |
| ReplyRows page, all pages | PRIMARY range (reverse), limit 101 | 107 | 0.88 ms |
| FlowRun AI marker | `chatbot_replies_psid_index` lookup (reverse), limit 1 | 1 | 0.59 ms |

**`answers()` is heavy: 3.8–4.8 s wall for 200 pages × 60 minutes. Proposal below, not built.**
- The SQL is only about 0.3 s of that. The rest is PHP over about 100k rows.
- Measured parts:
  - the fetch: 266 ms;
  - `ReplyLife::answer()` over 84,971 rows: 1,098 ms;
  - the rest of `answers()` (the old half's `json_decode` + `Carbon::parse`, the switch-day dedupe and the two-key `sortBy` over 80k items): about 2.4 s;
  - for scale, one `Carbon::parse` per row costs 1,610 ms per 85k rows, while `strtotime` costs 53 ms.
- The base code had the same shape on the old place: one `chatbot_events` echo per sent message, each decoded and parsed. So this cost is not new in kind. But the new place feeds every bot reply of the hour into it.
- **Proposed fix (per-minute id watermark), not built:**
  - `build()` keeps, in the warm cache, the answers it already read together with the highest `chatbot_replies.id` and `chatbot_events.id` it saw.
  - Each minute it reads only `id > last` (the primary key, a few hundred rows per minute) and drops entries older than the window.
  - The per-minute PHP work then falls from about 100k rows to about 1.5k.
  - Two cheap changes can ship with it: `strtotime` in place of `Carbon::parse` in `answer()` and the old half, and one numeric sort key (`at * 1e7 + id`).
  - Risk: a reply whose `echoed_at` / `confirmed_at` is set after its row was read would keep its first time. The fix would also re-read rows updated in the last few minutes (the `(page_id, sent_at)` range of the last 10 minutes) to cover that.
  - Waiting for a go.

**Decision:** the watermark is not built now; it will be decided after release with production numbers. Only the small changes are built, in `17e975dc`:
- `ReplyLife::answer()` and the old half of `answers()` use `strtotime` (app timezone, the same value as `Carbon::parse`).
- `answers()` is plain loops over the rows: no `map` / `filter` / `reject` closures per row, no Collection per group in the switch-day dedupe, and no `array_diff_key` per row.
- The sender and label of an old echo are looked up once per distinct (app_id, sender), not once per row.
- The order is one `array_multisort` on three number columns: time, then id (old rows are 0), then the order read. This is the same order as the old two-key `sortBy`.
- Guard test first: `ReplyLifeReadersTest::test_S_366_G4b…` (order, old rows first within a second, exact unix times, the keys). It was green before the change and is green after.

**Re-timed on the same seed**, procedure as above: a fresh datadir, reseeded in 36.1 s with the same rows, then stopped and the datadir deleted.

| | Before | After |
|---|---|---|
| `answers()`, 200 pages × 60 min, first call | 4,801 ms | **640 ms** |
| `answers()`, warm | 4,018 ms | **675 ms** |
| `answers()` alone, split run | 3,832 ms | **553 ms** |
| of which the fetch of 84,971 rows | 266 ms | 289 ms |
| `answer()` over those rows | 1,098 ms | 185 ms |
| answers returned | 80,420 | 80,420 |

`answers()` is now under 1 s on this seed, well below the 2 s line. The SQL plans did not change.

## Suite

**After the review fixes: `e772bcd7`.** Nothing was edited while it ran. One phpunit process per test folder, 6 in parallel.
- Result: 9,104 tests, 24 failures, 2 errors, 27 skipped.
- Base `cfe1b2d6`: 9,013 tests, 3 failures. The branch adds 91 tests.
- 3 failures are the known base ones: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`.
- The other 23 are the parallel set seen before: SpeedMemoryTest, SpeedPrewarmTest, SpeedPrecomputedTest, SpeedSequencesSameTest, VoiceTest, AstraReplayCommandTest. Each file was run alone on this commit and passed: 4/4, 20/20, 9/9, 5/5, 7/7, 19/19.
- No failure comes from this branch.

**Final: `d54e05cd`** (all six stages and both fixes). Nothing was edited while it ran. One phpunit process per test folder, 6 in parallel.
- Result: 9,088 tests, 27 failures, 2 errors, 27 skipped.
- Base `cfe1b2d6`: 9,013 tests, 3 failures, 27 skipped. The branch adds 75 tests (the ReplyLife files).

| Failing in the parallel run | Verdict |
|---|---|
| `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private` | the 3 known base failures |
| `Chatblast\SpeedMemoryTest` (4), `SpeedPrewarmTest` (11), `SpeedPrecomputedTest` (1), `SpeedSequencesSameTest` (5) | load: the Chatblast folder runs beside five others. Each file passes alone (4/4, 20/20, 9/9, 5/5) |
| `Chat\VoiceTest` (4) | shared storage disk between folders; passes alone (7/7) |
| `NightRun\AstraReplayCommandTest::test_S_31_3…` | another process wrote files during its "no file changed" check; passes alone (19/19) |

**What the suite found:**
- The run before this one, on `342a0b07`, had one real failure from this branch: `ChatbotProviderTest::test_S_111_5…`.
  - Cause: on a table without the new columns, a `read` with no watermark was counted `read_bad` instead of `read`.
  - Fix (`d54e05cd`): the delivery/read branch runs only when `hasLife()` is true, so an unmigrated table counts as before (the A4 promise).
  - It passes in this run.
- That same run also failed `UnknownMetaCodeTest::test_S_235_2_5…`. It fails the same way on the base code (checked by running it with `app` and `resources` at `cfe1b2d6`), and it passes in this run after the date changed. So it depends on the time of day and is not from this branch.

**After stage 2** (`1b4aff16`, which includes stage 1):
- Run as one phpunit process per test folder, 6 in parallel.
- Result: 9,048 tests, 5 failures, 1 error, 27 skipped.

| Failing test | Cause | Verdict |
|---|---|---|
| `ExampleTest::test_the_application_returns_a_successful_response` | — | known base failure (365 result) |
| `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width…` | — | known base failure |
| `SharedPagesBasePinTest` `/owner/private` | — | known base failure |
| `Chat\MessagesTest::test_photos_and_files_up_to_5_of_10_mb_each…` | the file was gone from the shared storage disk while another folder ran | passes alone (12/12) |
| `Chatblast\SpeedMemoryTest::test_S_198_1…` (`Trying to access array offset on null`) | load from the parallel run | passes alone (4/4) |
| `NightRun\AstraReplayCommandTest::test_S_31_3…` ("changes no file") | another process wrote files during the check | passes alone (19/19) |

**The base:**
- Base `cfe1b2d6`, from the 365 result on the same tree: 9,013 tests, 3 failures (the three known ones above), 27 skipped.
- The branch adds 35 tests and no new failure.
- My own base run and the separate stage-1-only run were started in this worktree. They were stopped because the files changed under them while I worked on stage 2, which made them invalid. Only the stage-2 run counts.

## Incepxion port

**Branch:** `release/incx-366` in `C:\mira\mira\projects\likha-incx-366`, cut from `origin/release/incx-b31` (`3e4e1dc6`, Incepxion live). `vendor` is a real copy from this worktree.

**Cherry-picks:** all 18 commits of `cfe1b2d6..435a169a` were applied in order. **There were no conflicts.**
- After the picks, only two of the files this branch touches differ between the two branches, and only in lines the Incepxion line already had:
  - `app/Services/Chatbot/FlowRun.php`: Incepxion has no `encodeWait` property; the 366 marker change applies the same way;
  - `qa/stories.md`: Incepxion's own story rows; the slice 366 section is the same.
- Every other 366 file is byte-identical on both branches.
- The migration is the same file, so H1 holds: same columns, defaults and behaviour.
- This "Incepxion port" section was then added on the Likha branch and picked onto the port as one more commit.

**Tests on the port:**
- ReplyLife: 91 tests, all pass.
- Full suite, 6 folders in parallel, nothing edited during the runs:

| Run | Tests | Failures | Errors | Skipped |
|---|---|---|---|---|
| base `3e4e1dc6` (run first in that worktree) | 8,946 | 4 | 69 | 27 |
| port `release/incx-366` | 9,037 (+91) | 26 | 166 | 27 |

**What the extra failures on the port are:**
- `Chatblast\Speed*` (19), `Chat\VoiceTest` (2) and `Chat\MessagesTest` (1) are the known parallel set. Each passes alone on the port: 4/4, 20/20, 9/9, 5/5, 7/7, 12/12.
- `CopyValuesScreenTest` (87), `PagesScreenTest`, `PagesScreenPartsTest` and `PagesScreenFixesTest` all error with `tempnam(): file created in the system's temporary directory`. This is not the code. PHP's temp folder (`C:/Users/Forbeast/.config/herd/tmp`) now holds 65,535 `scr*.tmp` files, and Windows `GetTempFileName` allows at most 65,535 names per prefix. The base run already hit it partway through; that is where its 69 errors are.
  - `PagesScreenTest` now fails the same way in the Likha worktree too.
  - The files are leftovers of `PagesScreenTestCase` runs (it appends an extension to the `tempnam` name and never deletes the original). Clearing them fixes the screen tests. I did not delete them: they are outside both worktrees.
- No failure on the port comes from 366.

**After the `answers()` speed change** (`17e975dc` and its docs, picked onto the port with no conflicts), on both branches:
- ReplyLife: 92 tests pass.
- Bot Health / ChatEchoes / ProblemsPanel and related files: 183 tests in 20 files pass. These are every test file that names `BotHealth` or `ChatEchoes`, plus `ChatbotHealth*`, `ProblemsPanelTest`, `ChatEchoTest`, `CbbEchoTest`, `IncepxionEchoTest` and `DoubleReplyUrgentTest`.
- The temp-folder screen tests are left to the coordinator (a separate temp folder), as decided.

# 366 result: one row per outgoing message (in progress)

Branch `feat/366-reply-whole-life` from `cfe1b2d6` (live). This file grows per stage; the final version is filled at the end.

## Status

| Stage | Commit | State |
|---|---|---|
| 1 columns + send_status + Botcake error code | `91e7947b` | done |
| 2 own-bot echo (retries on `chatbot`, 10-minute ladder) | `1b4aff16` | done |
| 3 other echoes + readers | | next |
| 4 delivered + seen | | |
| 5 click | | |
| 6 display | | |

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

## Rulings

- Ruling: an answered bot row is one with status sent/partial AND (echoed OR not on a gateway route), at echoed_at, else confirmed_at, else sent_at — the reviewer's answer to plan question 1 — cost if wrong: a gateway reply that never left counts as answered.
- Ruling: no deletes; echo and delivery retries go to the `chatbot` queue on a ladder of about 10 minutes, and B4 comes after it — the reviewer's answer to plan question 2 — cost if wrong: a send_status lagging more than 10 minutes leaves one extra `forbeast` echo row.
- Ruling: `message_ids` keeps string items only, trimmed. Empty strings and strings over 191 characters are dropped (not cut); at most 20 are kept — a Meta mid is never a number or that long, and a cut mid would never match — cost if wrong: a malformed id from the gateway is not stored.
- Ruling: `error_code` accepts 1 to 2147483647. A "known" Botcake code is any such number in the answer's `code` fields (`ForbeastWatch::metaCode`), else the first `(#N)` of the error; there is no list of allowed codes — cost if wrong: a rare non-Meta number in parentheses is stored as a code.
- Ruling: a sent send_status never stores `error_code`, even when the gateway sends one — D3 says a sent status leaves it null — cost if wrong: none known.
- Ruling: the Botcake echo window is ±120 s around `sent_at`, the same as `Inbox::ECHO_MATCH_SECONDS` — Botcake answers after Meta has sent, so the echo can be slightly before `sent_at` — cost if wrong: a Botcake send recorded more than 2 minutes after Meta sent it gets an extra `botcake` echo row.
- Ruling: an echo row stores `raw = {"app_id": …}` and, for an unmatched gateway echo, `route` — so the double-reply count and the "Bot (Incepxion)" label work as before — cost if wrong: none to the data, `raw` is otherwise only for failed sends.

## Suite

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

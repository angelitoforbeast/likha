# 370 — Speed: a failed message counts as never sent, not as a slow reply

**Project:** Likha / Incepxion.pro (same code; both deploy `main`). **Shape:** bug · **Weight:** bounded · **Risk tier:** low (a read-only report; no customer-facing change, no migration).

## Why
The Chatbot Speed screen (`/chatbot/speed`, `app/Services/Chatbot/ResponseSpeed.php`) times each customer message to the **first sent reply to the same customer after it** (`firstReply`), whichever message that reply answered. When a message's own reply fails (for example, Meta refuses the page with `#2022`) and is never retried, nothing goes out. When that customer writes again hours later and the new message is answered, the screen pins that later reply to the old, unanswered message. The old message then counts as one very slow reply, not as never sent.

Measured on Incepxion.pro, 2026-12-10:
- Message at 00:18:47. Its own reply failed (`#2022`). Four more messages from the same customer also failed. The next sent reply was at 14:53:33, to a new message received at 14:53:33 (`chat_id` = that new message). The screen showed **52,486 s** for the 00:18 message and listed it as "sent late".
- 82 such messages between 00:00 and 11:59 (about 46,700 answered) raised the hourly average from about 3.1–3.6 s to 12–159 s. Without them, every hour of the day is 3.1–3.6 s. Their sum was about 1.5 million seconds; the real slow replies (the reply's `chat_id` is the message itself) were about 33,000 s over the whole day.
- The same logic has been in place since the screen was built (spec 182), so every past day with failed sends is affected the same way.

The owner's ruling: a message that failed and was never answered is **not** a reply time. It belongs in Not sent as **never sent**.

## Decisions already made (do not reopen)
| Decision | Reason |
|---|---|
| A message with a failed send whose next sent reply answers a **later** message of the same customer (by `chat_id`) is **never sent** | It was never answered; the later reply belongs to the later message |
| The rule applies only when the message had at least one failed send | Quick doubles (two messages, one reply) and other no-failure cases keep today's timing; that case is out of scope |
| A failed send followed by a sent reply to **the same message** stays "sent late" with its real wait | That is a true slow reply (today these are retries of a few seconds) |
| A next sent reply with `chat_id` null, or pointing to an earlier message, keeps today's behaviour | No evidence either way; don't guess |
| Past days are recomputed from the data (cache versions bumped); no data is changed | The numbers are computed, not stored per message |
| No migration, no new table, no new setting | The rows already carry `chat_id` (= `botcake_chats.id`) |
| Page text in English | Site rule |

## Stories and cases
**S-370.A (P1). A failed, unanswered message is never sent.** Tests in `tests/Feature/Chatblast/ResponseSpeedTest.php`, one per case, named `test_S_370_A1…` and so on.

| Case | Kind | Given / When / Then |
|---|---|---|
| A1 | happy | Message M (00:18:47) has a failed send with `chat_id` = M at 00:18:48. Later message M2 (14:53:33) has a sent reply with `chat_id` = M2 at 14:53:33. Then M is not in the average, median, p90, With AI or No AI of its hour or the day; it adds 1 to **never**; the Not sent list shows M as kind `never` with attempts 1 and an empty wait. M2 counts as 0 s. |
| A2 | happy | M has a failed send, then a sent reply with `chat_id` = M 4 s later. Then M counts 4 s and is listed `late`, as today. |
| A3 | edge | No failed send. The customer sends M1 and M2 two seconds apart, and one reply has `chat_id` = M2. Then M1 keeps today's timing (counted, not never). |
| A4 | edge | M has a failed send; the next sent reply has `chat_id` null. Then today's behaviour (counted, `late`). |
| A5 | edge | M has a failed send; the next sent reply's `chat_id` is an earlier message than M. Then today's behaviour. |
| A6 | negative | M has failed sends and no sent reply within 24 h. Then never, as today. |
| A7 | edge | Several messages fail, then a later message is answered (the 2026-12-10 pattern: 5 failed messages, then a reply to the 6th). Then all 5 are never; the 6th counts its own time. |

**S-370.B (P1). Every place that times a message by its first reply uses the same rule.** `pageSeconds()` (used by the problems panel's "Slow: median first reply", S-184.4) leaves out the messages A1 calls never, so one failed page doesn't show as "slow". Case B1: the A1 data in the last hour gives no slow seconds for M.

**S-370.C (P1). Past days show the corrected numbers.** Bump the Speed cache key versions (`PAGE_KEY`, `DAY_KEY`, `NOT_SENT_KEY`) so a stored day (today, yesterday or a final day) rebuilds with the new rule on its next build or warm. Case C1: a day stored under the old key is rebuilt, not served. Warming must not rebuild every past day at once: only the days it warms today, plus any day someone opens.

**S-370.D (P2). The screen says what never means.** Under the Not sent list, one line: "Never sent: the bot's reply to that message never went out within 24 h, even if the customer was answered later for a newer message." English. Case D1: the line shows.

## Constraints
- Keep the day build light. It runs for a whole day of an Incepxion page set (about 100,000 messages). Read `botcake_chats.id` with the columns already selected, keep scalars in arrays, and add no extra query per message. Measure the day build on the local seed before and after; it may not get more than 10% slower. Put both numbers in the result.
- `chat_id` on `chatbot_replies` is `botcake_chats.id`. Use it as is.
- Don't change how sends, retries or the failover work. This is a report fix only.
- The rest of the screen stays as it is.
- Commit messages and the result carry no `Co-Authored-By`, `Claude-Session` or "Generated with" lines, and name no people.

## Threat model
- Untrusted: nothing new. The screen reads our own tables.
- Trusted: the existing role check on `/chatbot/speed` (S-182.6) is unchanged.

## Done when
- `php artisan test --filter=ResponseSpeed` passes, with a test per case above.
- The ProblemsPanel tests pass.
- The whole suite adds no new failures compared with base `0dedd97c`.
- `qa/stories.md` has the S-370 section, with each case naming its test.
- `docs/specs/370-speed-own-reply.result.md` holds:
  - what changed;
  - the before/after timing of one day build on the seed;
  - the cases and how each was checked;
  - the merge danger (blast radius, how to revert);
  - one paragraph on the cache rebuild after deploy (which keys, and what the first open of an old day costs).

## Out of scope
- Resending the never-sent messages (the Missed Replies screen already exists).
- Retrying failed sends more times.
- Why Meta refused (`#2022`) or why Botcake failed (`#100 Upload attachment failure`).
- Quick doubles with no failure.
- Any change to `error_code` (spec 366 fills it for new rows; the screen reads the code from the error text, as today).

## Budget
Small job. At most 2 attempts on the same step, then stop and report what was tried.

## Report back
Commit on `feat/370-speed-own-reply`, push it, and fill in the result file. Don't merge, and don't deploy.

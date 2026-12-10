# 370 result: a failed, unanswered message is never sent, not a slow reply

Branch `feat/370-speed-own-reply` from `0dedd97c`. Pushed, not merged, not deployed.

## Commits

| Step | Commit |
|---|---|
| Spec (unchanged) | `7e2ad3a6` |
| Code, tests, cache keys, Not sent note | `70f9922c` |
| qa stories | `b7f4b5bf` |
| This result | the commit that adds this file |

## What changed

| File | Change |
|---|---|
| `app/Services/Chatbot/ResponseSpeed.php` | New `ownReply($tries, $own, $id)`: false when the message had a failed send (`failedBefore` count > 0) and the first sent reply after it has a `chat_id` above the message's `botcake_chats.id`. Then the message is **never sent**: no seconds, not in the average, median, p90, max, With AI, No AI or the "within" counts; it adds 1 to never and is listed `never` (wait empty, attempts = the failed sends before that later reply). A `chat_id` that is null, equal (the message itself) or lower (an earlier message) keeps the old timing. |
| same, `buildAll()` | `botcake_chats.id` is read with the columns already selected (`id` added to the `select`), kept in one more scalar array `$ids`. No extra query. |
| same, `seenTwice()` | A double of a message (same page, PSID, second) keeps the **highest** id of the message and its doubles, so a reply to the double (consecutive id) is still the message's own reply. |
| same, `replies()` / `firstReply()` | `firstReply()` also returns the `chat_id` of the first reply sent after the message (by `sent_at`, then id). The earliest-real-time pass can replace a reply's `chat` with the next reply's (used for the AI split, unchanged); the reply's own value is then kept in `own`, only for those few rows. |
| same, `pageSeconds()` | Reads the failed sends in the same query (`replies(..., true)`) and leaves out the messages A1 calls never, so the problems panel's "Slow: median first reply" doesn't count them. |
| same, keys | `PAGE_KEY` `v6` → `v7`, `DAY_KEY` `v1` → `v2`, `NOT_SENT_KEY` `v2` → `v3`. `SEQUENCES_KEY`, `SEQ_HOUR_KEY`, `WANTED` unchanged (their numbers don't change). |
| `resources/views/chatbot/partials/speed-not-sent.blade.php` | New line under the list: "Never sent: the bot's reply to that message never went out within 24 h, even if the customer was answered later for a newer message." The old note's "Never sent = no reply went through within 24 hours" is taken out of the second line so the two don't contradict; the rest of that line is as before. |
| `tests/Feature/Chatblast/ResponseSpeedTest.php` | 10 tests `test_S_370_*` (A1–A7, B1, C1, D1). |
| `tests/Feature/Chatblast/Support/BaseResponseSpeed.php` | The frozen per-filter copy that `SpeedPrecomputedTest::test_SP_2_every_filter_gives_exactly_…` compares against gets the same 370 rule in its per-filter build (marked "Spec 370"). Its fixture has exactly this pattern (one hour-0 message pinned to a reply 27,221 s later), so without this the comparison failed on the intended change. With it, SP_2 again proves the one-pass build equals the per-filter build for all 96 filters, under one rule. |

Not changed: sends, retries, failover, `error_code`, the Sequences section, the page's other numbers, the role check.

## Timing of one day build (S-370 constraint)

No MySQL is installed on this machine, so the "local seed" is a SQLite day built by a throwaway bench test (kept in the session scratchpad, not committed): 20 pages (half gateway, half Botcake), **100,000 messages** in one day (2026-10-21), 40,000 customers, 3% with a failed first send (half retried, half never), 90% of the rest answered, every reply with `chat_id`. Timed: `buildDay('2026-10-21')` with an empty cache, 3 builds per run, Herd PHP 8.4 `php.exe`, `memory_limit=4G`.

Base and branch were run **interleaved** (base, branch, base, branch … 4 rounds, the same seed), because the laptop's speed drifts between runs:

| | 12 builds (s) | Median | Peak memory |
|---|---|---|---|
| Base `0dedd97c` | 3.38 3.40 3.50 3.58 3.61 3.63 3.66 3.68 3.71 3.76 4.02 4.09 | **3.65 s** | 206 MB |
| Branch | 3.36 3.41 3.46 3.51 3.51 3.55 3.57 3.60 3.78 3.85 3.91 3.95 | **3.56 s** | 212 MB |

No measurable slowdown (the branch median is 2% lower, inside the noise); +6 MB for the `$ids` array (100,000 ints). Earlier single runs on a cooler machine: base 2.31–2.59 s, branch 2.93–3.56 s; those were with different PHP launchers (`php.bat` vs `php.exe`) and not interleaved, so they are not a fair pair, which is why the interleaved table is the measurement.

Same seed, the day's numbers: base 89,514 answered, average 374.3 s, never 1,034, late 2,241; branch 89,124 answered, average **200.3 s**, never **1,424**, late 1,851 (390 messages moved from a pinned "late" to never).

## Cases and how each was checked

| Case | Test | Before the change | After |
|---|---|---|---|
| A1 | `test_S_370_A1_a_failed_message_answered_only_for_a_later_message_is_never_sent` | fail (M counted 52,486 s) | pass |
| A2 | `test_S_370_A2_a_failed_send_then_a_sent_reply_to_the_same_message_stays_sent_late` | pass (today's behaviour, kept) | pass |
| A3 | `test_S_370_A3_a_quick_double_with_no_failure_keeps_its_timing` | pass (kept) | pass |
| A4 | `test_S_370_A4_a_failed_message_whose_next_reply_has_no_chat_keeps_todays_timing` | pass (kept) | pass |
| A5 | `test_S_370_A5_a_failed_message_whose_next_reply_is_for_an_earlier_message_keeps_todays_timing` | pass (kept) | pass |
| A6 | `test_S_370_A6_a_failed_message_with_no_sent_reply_within_24_hours_is_never_sent_as_today` | pass (kept) | pass |
| A7 | `test_S_370_A7_five_failed_messages_then_a_reply_to_the_sixth_are_five_never_and_one_own_time` | fail (0 never) | pass |
| B1 | `test_S_370_B1_the_problems_panel_seconds_leave_out_a_failed_message_answered_for_a_later_one` | fail (`[2400, 0]`) | pass (`[0]`) |
| C1 | `test_S_370_C1_a_day_stored_under_the_old_keys_is_rebuilt_not_served` | fail (old day served) | pass |
| D1 | `test_S_370_D1_the_not_sent_list_says_what_never_sent_means` | fail (no line) | pass |

A2–A6 are the "keep today's behaviour" guards, so they pass before and after by design.

Notes on the cases as built (no case changed):
- A1 checks the day with the Page Dos filter (the fixture's 7007 at 09:00, 3 s, is also on that page): day answered 2, average 1.5 s, max 3 s.
- A4 and A5 put the next sent reply after a newer message (5 h later), the case where the old timing matters most; both stay `late` with 18,002 s.
- A7 uses five messages spread over hours 0, 1, 3 and 9; attempts per message are the failed sends between it and the later reply, as `failedBefore` already counts them.
- C1 builds the days with the branch code and moves every entry to the old key names (`response-speed-day:v1:`, `response-speed:v6:`, `response-speed-not-sent:v2:`), which is what an earlier deploy left in the cache; the page says computing, the warm builds today, yesterday, the day before and the asked days, and an old day (2026-10-10) stays computing until someone asks for it.

## Tests

- `php artisan test --filter=ResponseSpeed`: 43 tests, 542 assertions, all pass (the only warning is the missing `.env` in this worktree)
- `php artisan test --filter=ProblemsPanel`: 17 tests, 108 assertions, all pass (same `.env` warning only)
- Speed and Problems panel group (`--filter 'S_370|ResponseSpeed|ProblemsPanel|Speed'`): 157 tests, 2,171 assertions, OK.
- Whole suite, branch vs base `0dedd97c` (a clean `git archive` of the base with the same `vendor/`, same PHP, `-d memory_limit=4G`): branch 9,123 tests / 288,789 assertions, base 9,113 / 288,737 (the 10 new S-370 tests). Both runs have the same 167 tests not passing (164 errors, 3 failures), test for test, so the branch adds no new failure. The 164 errors are `tempnam(): file created in the system's temporary directory` on this Windows machine. The 3 failures are `ExampleTest` (302), `ItemTableFitScriptTest` (catalog column ids) and `SharedPagesBasePinTest` `/owner/private`, all already failing on the base.

The "warnings" in `php artisan test` output are all `file_get_contents(.env)`: the worktree has no `.env` (the tests set their own env in `phpunit.xml`).

## Merge danger

- **Blast radius:** read-only report numbers on `/chatbot/speed` (hour table, day totals, charts, Not sent list and counts) and the problems panel's "Slow: median first reply" line. Messages that had a failed send and were then answered only for a newer message move from "Sent late" with a huge wait to "Never sent"; averages, medians, p90 and max drop for those hours. Nothing is written to any table; sends, retries and failover are untouched.
- **What could be wrong:** a reply whose `chat_id` points to a later message although it truly answered the older one (for example a flow that answers two messages in one reply and stores the later chat id). That needs a failed send first, so it is rare; such a message now shows as never sent instead of late. A `chat_id` null keeps the old behaviour.
- **Cost:** one more column (`id`, the primary key) in the existing chat reads and one scalar array; the problems panel's hourly read also reads `failed` rows (same query, same index range). Day build time unchanged within noise (table above).
- **Revert:** `git revert` the code commit `70f9922c`. The key versions go back to v6 / v1 / v2; entries written under those old names may still be in the cache (7 days for a final day) and would be served again with the old numbers, which is correct for the old code. No data to undo.

## Cache rebuild after deploy

The deploy bumps `response-speed:v7:` (page entries), `response-speed-day:v2:` (day record) and `response-speed-not-sent:v3:` (Not sent lists). The first `chatbot:speed-warm` run after the deploy finds no day record under the new names, so it builds yesterday, today and the day before yesterday in that run (three full-day builds; on the busy site each day is like the 306 numbers, about 15–40 s, so that one run is longer than usual, then back to normal). Until that run finishes, the page shows "Computing the numbers for this day" for every day. Older days are not rebuilt in bulk: each one is rebuilt only when someone opens it (the page adds the day and its previous day to the wanted list; the warm builds at most `WANTED_PER_RUN` = 2 per run, the oldest first), so the first open of an old day costs that person one "computing" view and about 1–2 warm cycles (each a full-day build of that day and its previous day). The old entries are not read again and expire on their own TTL (at most 7 days for a final day). The Sequences cache (`response-speed-seq:v3:`) and the closed sequence hours (`response-speed-seq-hour:v1:`) are kept, since their numbers don't change.

## Follow-ups (not done here)

- None needed for this spec. Out of scope as written: resending never-sent messages, more retries, why Meta refused (`#2022`), quick doubles without a failure.

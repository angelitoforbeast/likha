# 361 result: a reply to a gateway page never holds a chatbot worker, and replies keep their own workers

Branch `feat/361-gateway-replies-off-the-worker`, from `origin/main` `4fb1fe24`. Pushed to `origin` only. Not merged,
not deployed, no `.env` touched.

Commits, oldest first:
- `7bd04932` the spec;
- `9ac409c6` the Horizon split (S-361.3). It is its own commit at the bottom, so it can be released alone;
- `213ba214` the `GatewayFailover` split (behaviour unchanged);
- `0202d85e` gateway replies through the pool (S-361.1, S-361.2, S-361.4);
- `800abc63` the review hardening (see "Review hardening");
- this result file.

`origin/main` already holds `9ac409c6` (the Horizon split, released alone).

## Story change (reviewer's decision, 2026-12-08)
The first build stopped, for three reasons:
- the spec 324 failover to Botcake "in the same run" was a blocking Botcake call (`GatewayFailover::attempt`), and inside the one-process pool that would freeze every send;
- doing it without blocking needed files the spec did not name;
- the gateway does not answer 409 to a repeated `client_ref`.

The reviewer chose **option B**: the pool turns the failed ticket into a Botcake send in the page's Botcake lane
(non-blocking, ref `likha-fb-<row>-1`), and the run goes on with Botcake's result. The reviewer allowed changes to
`GatewayFailover.php` and `FlowEngine.php`. `FlowEngine.php` turned out not to need any change (see "No double sends").

## What changed
- **Hand-off.** `BotcakeSendQueue::async()` no longer requires a Botcake page. A live reply goes to `botcake:send-pool` the same way on both providers. A live reply here means: not a Test run, not a sequence step, not a run started by a person (`startedBy`), with the pool on and alive.
- **No Botcake token needed.** `submitChatbot()` skips the Botcake token check on a gateway page.
- **Pool, take.** The page's provider is read when the pool takes a chatbot ticket. On a gateway page the job is built with `GatewayProvider::request()`, so it carries the same URL, key, body, `client_ref` and `messaging_type`. The type is `RESPONSE` for a reply to a chat and `UPDATE` without one, as in `BotcakeOutbox::send`.
- **Pool, gateway lane.** Each gateway page has its own lane (`gw:<sha1(page)>`). It has no Botcake rate slot, and each page is capped by `perPage()`.
- **Pool, before the call.** The checks are the same as for a Botcake reply: owner, pause and emergency stop (`skipNow`), then `called()`. `called()` now also stores `{via, client_ref, route}` in `result`.
- **Pool, the call.** The gateway call goes out with `requestAsync` and nothing waits on it.
- **Pool, the answer.**
  - The connect-phase retry from spec 273 runs once after `connect_retry_ms`, with the same job and the same `client_ref`.
  - The no-answer detail and log come from `GatewayProvider::noAnswer` / `logNoAnswer`.
  - The outcome comes from `GatewayProvider::outcome`, so the labels are unchanged.
- **After the answer**, the same steps as `BotcakeOutbox::send`:
  - `ForbeastWatch::answered($chatId)` on a send;
  - the watcher (`ForbeastWatch::afterSend`) runs through `GatewayAfterSend`, on `chatbot-high`, with the reply's messaging type. `GatewayAfterSend` gained a `type` property, default `UPDATE`, so jobs already in the queue behave as before;
  - on a failure with the failover on:
    1. the gateway's row is recorded (via, ref, route, raw);
    2. `GatewayFailover::fallback()` runs `afterFailure`'s checks, alerts and claim;
    3. the job moves to the page's Botcake lane with ref `likha-fb-<row>-1` (ImageFlow steps when the page's SEND IMAGE check is OK);
    4. when Botcake answers, `GatewayFailover::finish()` writes its row and verdict: asked, count, block, customer, and the retry 1 minute later;
    5. the ticket's result is Botcake's, and `ResumeChatbotSend` continues the run on it;
  - with no Botcake try, the run continues with the gateway's failure, as today.
- **`GatewayFailover`.** `afterFailure` = `wants()` + (sync `attempt` | queued `SendOnBotcake`). `attempt` = `begin()` + Botcake send + `finish()`. `fallback()` = `wants()` + `begin()`. The existing callers behave as before.
- **Horizon.**
  - New `chatbot-high` supervisor: queue `['chatbot-high']`, min `HORIZON_CHATBOT_HIGH_MIN` (default **8**), max `HORIZON_CHATBOT_HIGH_MAX` (default **16**).
  - `chatbot` supervisor: queue `['chatbot']`, min 4, max `HORIZON_CHATBOT_MAX` (default **40**).
  - All other settings are the old `chatbot` values. Both are under `environments.*`, so production gets them.

## Review hardening (`800abc63`)
Each fix has a test that fails on `0202d85e` and passes now.
- **The pool survives errors.** `callGateway()` runs from `issue()` in `lanes()`. Any error there (the not-set-up path writes to the database) now fails that ticket through `failed()`, never the pool. Test: `test_S_361_1_6_an_error_after_a_not_set_up_gateway_fails_the_ticket_not_the_pool`.
- **Gateway replies have their own places.** They no longer share the Botcake replies' `send_concurrency`. The caps are `services.gateway.pool_in_flight` (`GATEWAY_POOL_IN_FLIGHT`, default 100) in all and `pool_per_page` (`GATEWAY_POOL_PER_PAGE`, default 20) per page. The claim count and `room()`/`fullPages()` count gateway lanes apart, so hanging gateway calls never stop Botcake-page replies. Test: `test_S_361_1_7_hanging_gateway_calls_never_take_the_places_of_a_botcake_page_reply`.
- **The token is read fresh.** The failover reads the page's Botcake token straight from page settings before claiming the Botcake attempt, not from the pool's 10 s copy, so a claimed attempt is never left unsent. Test: `test_S_361_1_8_the_failover_reads_the_botcake_token_fresh_not_the_pools_10_s_copy`.

## Known gaps (follow-ups, not fixed here)
- `recover($owner)` takes the other pool's `sending` rows, and `sweepWithin` calls `recover(null)` while `botcake:reply-pool` is alive. This is today's code, not new, but it now also covers gateway tickets.
- A duplicate gateway row is possible when `failed()`, the unreachable check, `skipNow` or `recover()` finishes a ticket in the middle of the failover. The Botcake attempt is never sent twice; only an extra failed gateway row can appear.
- The deadline sweep ("The send pool did not send it in time") records a never-taken gateway-page ticket as via Botcake.

## Changed files
| File | Change |
|---|---|
| `config/horizon.php` | The `chatbot-high` supervisor; `chatbot` serves `chatbot` only. |
| `app/Services/Chatbot/BotcakeSendQueue.php` | `async()` (and its comment); `submitChatbot()` token check only on Botcake pages; `called()` keeps the gateway call; `finishChatbot()` takes `via/ref/route`, `recorded`, sets `context.retry` on gateway tickets, `botcakeResult` only for Botcake; `recover()` records a called gateway ticket on its gateway. |
| `app/Services/Chatbot/BotcakeSendPool.php` | Gateway jobs: `takeGateway`, `callGateway` (errors fail the ticket), `gatewayAnswer`, `gatewayDone` (fresh Botcake token), `finishBot`; gateway lanes in `room()`, `fullPages()` and `lanes()`, with their own caps (`gatewayMax`, `laneCap`); via on every finish. |
| `config/services.php` | `services.gateway.pool_in_flight` (100), `pool_per_page` (20). |
| `app/Services/Chatbot/GatewayFailover.php` | `wants()`, `fallback()`, `begin()`, `finish()` (split of `afterFailure` / `attempt`). |
| `app/Jobs/GatewayAfterSend.php` | `type` property (default `UPDATE`). |
| `tests/Feature/Chatblast/ReplyWorkersTest.php` | New, S-361.3. |
| `tests/Feature/Chatblast/GatewayRepliesPoolTest.php` | New, S-361.1, S-361.2, S-361.4, and the review hardening. |
| `tests/Feature/Chatblast/QueueRedisHorizonTest.php`, `ChatbotPriorityTest.php` | Queue shape of the two supervisors. |
| `tests/Feature/Chatblast/ChatbotProviderTest.php` | S-111.3 reversed by spec 361: a gateway page hands its reply to the pool (`test_S_111_3_a_gateway_page_hands_its_reply_to_the_send_pool_since_spec_361`). |

No migration, no new table or column, no new supervisor program, no setting row. `FlowEngine.php` and
`ChatbotRunner.php` are unchanged.

## Tests per case
All of these are new. Every one failed on the base `4fb1fe24` and passes on the branch, except S-361.1 negative (pool
off): that case checks that today's path is kept, so it passes on both by nature.

| Case | Test |
|---|---|
| S-361.1 happy | `GatewayRepliesPoolTest::test_S_361_1_1_a_gateway_reply_is_a_ticket_and_the_pool_sends_it_through_the_gateway_with_the_same_body_and_ref` |
| S-361.1 edge, no answer | `test_S_361_1_2_no_answer_retries_once_on_connect_with_the_same_ref_then_fails_over_to_botcake_in_the_same_run` |
| S-361.1 edge, refusal with a Meta code | `test_S_361_1_3_a_refusal_with_a_meta_code_is_recorded_and_labelled_as_today_and_the_watcher_gets_it_as_a_response` |
| S-361.1 negative, Test / sequence / person | `test_S_361_1_4_a_test_run_a_sequence_step_and_a_run_started_by_a_person_keep_todays_path` |
| S-361.1 negative, pool off or not alive | `test_S_361_1_5_with_the_pool_switched_off_or_not_alive_the_reply_is_sent_directly_as_today` (passes on base too) |
| S-361.2 crash after `called_at` | `test_S_361_2_1_a_pool_crash_after_the_gateway_call_never_calls_again` |
| S-361.2 retry keeps the `client_ref` | `test_S_361_2_2_a_retry_keeps_the_client_ref_and_the_gateways_duplicate_answer_counts_as_sent` |
| S-361.3 | `ReplyWorkersTest::test_S_361_3_replies_have_their_own_supervisor_apart_from_the_sequences`, `test_S_361_3_the_reply_supervisor_reads_its_own_env_keys` |
| S-361.4 | `test_S_361_4_a_customers_second_chat_waits_for_the_first_gateway_send_and_goes_out_after_it` |

## Suite
**Full suite after the change** (branch at `0202d85e`, one process, 8,776 tests): 23 failures and 5 errors in 7 classes.
- `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` (/owner/private): the known base failures.
- 25 tests in `ResponseSpeedTest`, `SpeedMemoryTest`, `SpeedPrecomputedTest`, `SpeedPrewarmTest`. Run alone, each of these four files passes on both base `9ac409c6` and head `800abc63`. They fail only inside the long full run. Their Sequences section falls back to `too_large` when the run hits a memory budget or an error, and a long single-process run is the likely trigger.

| File | Base `9ac409c6` alone | Head `800abc63` alone |
|---|---|---|
| `ResponseSpeedTest` | OK (33) | OK (33) |
| `SpeedMemoryTest` | OK (4) | OK (4) |
| `SpeedPrecomputedTest` | OK (9) | OK (9) |
| `SpeedPrewarmTest` | OK (20) | OK (20) |
| `ExampleTest` | 1 failure | 1 failure |
| `ItemTableFitScriptTest` | 1 failure | 1 failure |
| `SharedPagesBasePinTest` | 1 failure | 1 failure |

The clean full base run was stopped at 31% (to finish the branch run sooner), before these tests, so the two full runs
cannot be compared there. Nothing in the change touches the Speed screen.

**Targeted runs on the head:**
- the related chatbot, gateway, pool and sequence files (66 files, 784 tests): OK on `0202d85e`;
- the whole `tests/Feature/Chatblast` folder on `800abc63`: 3,095 tests, 0 failures, 1 error. The error is `SpeedMemoryTest::test_S_198_1_a_late_day_volume_renders_under_192_mb_with_the_same_numbers`: it measures the memory of the whole process, which already holds everything the folder loaded before it. It passes when run alone, on base and on head (table above);
- the new tests: 11 in `GatewayRepliesPoolTest`, 2 in `ReplyWorkersTest`, all OK.

There is no separate gateway test folder: the gateway tests are in `tests/Feature/Chatblast`.

## The `client_ref` / 409 answer
The gateway does **not** answer 409 to a repeated `client_ref`. Live Forbeast `4b8f7d7a`,
`app/Http/Controllers/Api/SendController.php::store`, answers **200 `{"duplicate": true, ...first send}`** and does not
queue the message again. Two requests with the same ref at the same moment hit the unique index
(`external_system_id, client_ref`) and get the same 200 duplicate answer. Its 409s are `app_not_connected` (the page is not
connected to the Meta app of the called address), which `GatewayProvider::outcome` already labels.

So a retry with the same ref cannot double-send, and Likha reads the duplicate answer as `sent` (2xx). The S-361.2 test
mocks exactly that. The older Laravel `forbeast-gateway` (Oct 22) has the same 200-duplicate rule.

## No double sends
- **Ticket.** `called()` is written before the gateway call, with via, ref and route. After a pool crash, `recover()` records it failed ("Gateway did not answer (HTTP 0)") on that gateway with its `client_ref`, and never calls again.
- **Gateway retry.** The only gateway retry is the connect-phase one, in the same job, with the same `client_ref`.
- **No flow retry.** `FlowEngine::retrySend` never re-sends a gateway ticket: `finishChatbot` sets `context.retry = 1` on it, which `retrySend` already reads as "already retried". That matches today, where a direct gateway send was never retried by the flow, and it avoids a gateway retry on top of the Botcake failover.
- **Botcake attempt.** It is claimed once (cache key plus the `likha-fb-` row check), as today.
- **Edge.** If the pool dies while the failover's Botcake call is out, `recover()` records one more gateway "did not answer" row for that ticket and the run goes on. The Botcake attempt is never sent twice.
- **Edge.** The same holds for a pool exception during the fallback, and for a 429 retry of a fallback whose customer turned unreachable (no-chat tickets only): the ticket finishes as failed or skipped without `GatewayFailover::finish`. The claim stays, so nothing is sent twice.

## Parity with Incepxion (`origin/release/incx-360`, `aa98e001`)
`git diff --stat 4fb1fe24 origin/release/incx-360` is empty for every changed file: `config/horizon.php`,
`config/services.php`, `BotcakeSendQueue.php`, `BotcakeSendPool.php`, `GatewayFailover.php`, `GatewayAfterSend.php` and the changed test files.
So the code commits should cherry-pick as they are.

`origin/main` has since moved to `9ac409c6` (the Horizon commit alone, 13:59). Now `origin/main` and `incx-360` differ in
`config/horizon.php`, `ChatbotPriorityTest.php` and `QueueRedisHorizonTest.php`, and in nothing else. That difference is
exactly that commit.

`FlowEngine.php` differs (Likha has spec 315's "Wait for the result" on Encode order: `EncodeWait` in `encodeMacro` and
the "waiting for the encode" reason in `steps`). It is not changed here, so the port does not touch it.
`ChatbotRunner.php` differs too and is not changed.

## Notes for release
- New env keys, all optional: `HORIZON_CHATBOT_HIGH_MIN` (8), `HORIZON_CHATBOT_HIGH_MAX` (16), `GATEWAY_POOL_IN_FLIGHT` (100), `GATEWAY_POOL_PER_PAGE` (20). `HORIZON_CHATBOT_MAX` now caps the `chatbot` queue only. Horizon has to be restarted (`horizon:terminate`) to start the new supervisor.
- After the release, the pool (`botcake:send-pool` / `botcake:reply-pool`) sends every gateway reply. If the pool is down or `services.botcake.async_sends` is false, replies take the old direct path.
- The `services.chatbot.sequence_gateway_per_page` setting is not used for replies. A reply's gateway lane has its own caps (`services.gateway.pool_in_flight`, `pool_per_page`).
- Setup on this machine: the worktree's `vendor/` was installed with `--ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` (Windows). The base suite ran in a throwaway detached checkout of `4fb1fe24` in the scratchpad, so the branch's edits could not leak into it.

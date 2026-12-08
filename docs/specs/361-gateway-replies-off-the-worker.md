# 361: A reply to a gateway page never holds a chatbot worker, and customer replies always keep their own workers

## Why
On 2026-12-08, starting at 12:17 Manila, Incepxion's replies slowed from about 7 s to 70–165 s on average. Likha stayed at 4–10 s.

1. **Replies to gateway pages are sent from inside the Horizon worker.**
   - For a page on Botcake, the flow hands the reply to `botcake:send-pool` (`BotcakeSendQueue::submitChatbot`) and the worker is free at once. `ResumeChatbotSend` continues the run when the result is in.
   - For a page on the Forbeast Gateway (`ChatbotProvider::GATEWAY`), `BotcakeSendQueue::async()` returns false, so `FlowEngine` calls `BotcakeOutbox::send()` → `GatewayProvider::send()` synchronously in the `chatbot-high` job. The comment in `BotcakeSendQueue` says the gateway has its own queue, so the direct call was thought to be fine.
   - From 12:17, about 4–5% of Incepxion's gateway sends got no answer (3,800+ log lines `gateway send: no answer`, curl 28). Each one held a worker for 10–41 s.
   - The gateway's own logs show that every request it received was answered in 0.15–0.7 s. The failing requests never reached it. The likely cause is the busy Incepxion box not servicing its cURL handles in time. Likha had 0 such failures.
2. **Customer replies share one balanced pool with sequences.**
   - The Horizon supervisor `chatbot` runs `['chatbot-high', 'chatbot']` with `balance => auto` and one `maxProcesses` (`HORIZON_CHATBOT_MAX`).
   - When the sequence queue (`chatbot`) is long, the balancer gives it most of the workers.
   - With 18 workers, replies had 4. After raising the cap to 40, sequences took 33 and replies 7, and the reply queue grew from 4,325 to 8,000.

The owner wants gateway pages to work the same way as Botcake pages: the reply is handed off and the worker moves on. He also wants it fixed fast, on both sites.

## Decisions already made (the owner, 2026-12-08; don't reopen)
| Topic | Decision |
|---|---|
| Gateway replies | A live reply (not a Test run, not a sequence step) on a gateway page goes through the same hand-off as Botcake: a ticket that a pool sends, and the run continues on the result through `ResumeChatbotSend`, the same as a Botcake reply today. The worker never waits on the gateway HTTP call. |
| Which pool | Use the existing `botcake:send-pool` and `botcake_send_requests` table, with the page's provider deciding the HTTP call (`GatewayProvider` or Botcake). No new table and no new supervisor program, unless the existing pool cannot do it without blocking. In that case stop and report. Sequences already use `chatbot:sequence-pool` for both providers; follow its gateway handling. |
| Failover and statuses | Everything that happens after a gateway send today happens the same way from the pool: spec 324 failover to Botcake, `ForbeastWatch::answered`, the `chatbot_replies` row (via, route, ref), the failed and probe handling, and the error labels. Only the place of the HTTP call changes. |
| No double sends | A gateway retry keeps the same `client_ref`, so the gateway can refuse a duplicate. Confirm that the gateway refuses a repeated `client_ref` (it answers 409 for some requests today) and say so in the result. A send that was called (`called_at`) is never called again after a crash, as for Botcake. |
| Reply workers | Customer replies (`chatbot-high`) get their own Horizon supervisor, so sequences can never take their workers. Two supervisors replace the shared `chatbot` one: `chatbot-high` with min/max from `HORIZON_CHATBOT_HIGH_MIN` (default 8) and `HORIZON_CHATBOT_HIGH_MAX` (default 16), and `chatbot` (sequences and the rest) with `HORIZON_CHATBOT_MAX`. Keep the other settings as they are. |
| Both sites | Same code on Likha and Incepxion. |

## Stories and cases
**S-361.1 A gateway reply doesn't hold the worker.**
- Happy: the flow sends to a gateway page. The job ends without an HTTP call. A ticket is in `botcake_send_requests`, and the pool sends it through `GatewayProvider` with the same body, `client_ref` and `messaging_type` RESPONSE. `ResumeChatbotSend` continues the run, and the next nodes run as today.
- Edge: the gateway does not answer (curl 28 / HTTP 0). Today's handling runs from the pool: the connect-phase retry and spec 324 failover to Botcake in the same run. No worker waits.
- Edge: the gateway refuses (4xx with a Meta code). The row, the labels and ForbeastWatch are as today.
- Negative: a Test run, a sequence step and a run started by a person (`startedBy`) keep today's path.
- Negative: pool switched off (`services.botcake.send_async` or its equivalent false, or the pool not alive): today's direct send, as for Botcake.

**S-361.2 No double reply.**
- A pool crash after `called_at` doesn't call again. A retry uses the same `client_ref`. Test it with the gateway mock answering 409 for a repeated ref.

**S-361.3 Replies keep their workers.**
- `config('horizon.defaults')` (and the production environment) has a separate `chatbot-high` supervisor, with min and max from the new env keys and the defaults above, and a `chatbot` supervisor for the other queue.
- A test reads the config and proves `chatbot-high` is not in the balanced supervisor with `chatbot`.

**S-361.4 Order and the customer lock.** The order of a customer's messages and the customer lock behave as for a Botcake reply in the pool. A second chat from the same customer waits for the first send's result, as today.

## Constraints
- **Base and branch:** base `origin/main` `4fb1fe24` (Likha live, spec 360). Branch `feat/361-gateway-replies-off-the-worker`. Worktree `C:\mira\mira\projects\likha-wt361` is already created. Push only this branch to `origin`. Incepxion's live is `aa98e001` (`origin/release/incx-360`). Report whether your changed files differ between `origin/main` and `origin/release/incx-360`, so the reviewer can apply the same commits there.
- **Smallest change:** `BotcakeSendQueue::async` (and its comment), the pool's send step (`RunBotcakeSendPool` and what it calls for chatbot tickets), and `config/horizon.php`. Read `FlowEngine` around the send node, `BotcakeOutbox::send`, `GatewayProvider::send`, `SequenceSendPool` (gateway handling) and `ResumeChatbotSend`.
- **TDD:** each case gets a test that fails on the base and passes after. Mock the gateway as the existing gateway and failover tests do (search the tests for `GatewayProvider`, `GatewayFailover`, `ForbeastWatch`).
- **Lean schema:** no new table and no migration, unless a column is truly needed. In that case stop and report first.
- **Threat model.** Untrusted: gateway and Botcake answer bodies (data only). Trusted: page settings and env written by the owner.
- **Risk tier:** high. This changes how every customer reply on gateway pages is sent, on both live sites. The main risks are a double send or a lost reply.
- **Commit lines:** commit messages carry no `Co-Authored-By`, `Claude-Session` or "Generated with" lines. Commits never name people.
- **Budget:** medium job, 2 attempts per step. The owner wants it fast: keep to the smallest change, no refactors.

## Done when
- Every case has a passing test.
- The full suite adds no new failures against the base. Known base failures: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` for /owner/private. Name any others you find on the base.
- `docs/specs/361-gateway-replies-off-the-worker.result.md` lists:
  - the changed files;
  - the test name per case;
  - the suite result;
  - the 409/`client_ref` answer;
  - the env keys and defaults for the two supervisors;
  - the parity of the changed files between Likha main and `release/incx-360`;
  - any story change.

## Out of scope
- The gateway (incepxionbot) code and its servers.
- Pool concurrency settings, the CPU load on the Incepxion box, and the warm/backfill jobs.
- Release, `.env` changes and deploys. The reviewer asks the owner for them after checking.

## Report back
Commit this spec as `docs/specs/361-gateway-replies-off-the-worker.md` first. Then the work and the result file. Push, and report the head sha, the test names, the suite result and the parity answer.

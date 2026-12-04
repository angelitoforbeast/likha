# Result: spec 353, Botcake failover also covers "held: page_restricted" and sequence steps

**Status: built and tested. Nothing was pushed, merged or released.**
**Date:** 2026-12-04
**Branch:** `fix/353-failover-held-and-sequences`, from `2b9d1a67`. Commits: `b910d3cf` (spec), `dbaa6b14` (code and tests), `823e6bd8` (comment in `PageRestriction`), and this result with the stories (`qa/stories.md`, Slice 353).

## In short

- **`held.page_restricted` is now "Botcake decides (#2022)"**: tried once on Botcake, counted toward the switch. The gateway's held answer alone never writes `restricted_until` / `restricted_by`, so it never holds follow-ups. Only Botcake's own #2022 / "restricted" / "temporarily blocked" sets the known block, as before.
- **Sequence steps are no longer excluded.** A step that finally fails on the gateway with a try class is sent once on Botcake with the same content, through the same `GatewayFailover::afterFailure` → `attempt` path as a reply.
- **The second sequence gap was bigger than the spec's one line.** Removing the exception in `noFallback()` covers a step that fails **after the 202** (the gateway's send_status, e.g. #2022/1404132 and "held"). But a step the gateway **refused or did not answer** in the sequence pool (`chatbot:sequence-pool`: HTTP 5xx/4xx, timeout, connect) never reached the failover at all. `BotcakeSendQueue::finishSequence` now sends those to `afterFailure` too (queued, so the pool never waits on Botcake).
- **The sequence goes on exactly as after a sent step.** The fallback is its own reply row and its own queued job; it does not touch the subscription. A failed send in a step already takes the same `continue` port and the same `advance` as a sent one, so there is no second send of the step and no skipped step.
- No new table, no migration, no new setting, no number changed.

## Changed files

| File | Change |
|---|---|
| `app/Services/Chatbot/GatewayFailover.php` | SEED `held.page_restricted` → `page_block_check`, try yes, counts yes, new meaning. `noFallback()`: the `sequence_id` exception is gone (Inbox `manual` stays out). `afterFailure()`: a `page_block` class never calls `knownBlock()` for a gateway **held** answer (only reachable through a saved rule now). Docblocks. |
| `app/Services/Chatbot/BotcakeSendQueue.php` | `finishSequence()` records with `recordRow()` (same row) and, for a failed step whose `via` is a gateway, calls the new private `failover()`: Meta code from the raw body, `failureOf(...)`, `afterFailure(..., sync: false)`, wrapped in try/catch so it never stops the step. |
| `app/Services/Chatbot/PageRestriction.php` | Comment only: `block()` no longer says the gateway's held answer comes there. |
| `tests/Feature/Chatblast/GatewayFailoverTest.php` | 8 new tests (S-353.1, .2, .4, .5) and helpers `held()`, `restrictionRows()`, `runBotcakeJobs()`. |
| `tests/Feature/Chatblast/GatewayFailoverSequenceTest.php` | New, 6 tests (S-353.3), on the `SequenceHandoffTestCase` harness (the real sequence pool with promises the test answers). |

Every place that could write PageRestriction / `restricted_until` from a held answer, checked:

| Place | Before | Now |
|---|---|---|
| `GatewayFailover::afterFailure`, class `page_block` → `knownBlock()` | the held answer set the block | seed is `page_block_check`; a saved `page_block` rule on a held answer is guarded too |
| `GatewayFailover::attempt` → `knownBlock()` | only on Botcake's block text | unchanged (Botcake decides) |
| `GatewayFailover::afterFailure`, no Botcake token + `page_block_check` → `PageRestriction::note()` | `note()` needs "#2022" in the text | unchanged: the held text has no #2022, so no block |
| `SendStatus::receive` → `PageRestriction::note()` | off for failures while the failover is on | unchanged |
| `BotcakeOutbox::recordRow` → `PageRestriction::note()` | off for gateway failures while the failover is on | unchanged |
| `ForbeastWatch::afterResult` / `afterSend` | count every class but `page_block_check` (held counted 0: counts false) | held is now `page_block_check`, so it is counted after Botcake's verdict in `attempt()`, like #2022 |

## Per story

**S-353.1 A held reply goes to Botcake.**
- `test_S_353_1_1_a_held_reply_is_sent_once_on_botcake_and_no_known_block_is_written`: one Botcake send, client_ref `likha-fb-<id>-1`, the same text, no `restricted_until`/`restricted_by` row at all, no page_block alert, run `held-page_restricted` = 1. A second held reply whose Botcake try fails for another reason still writes no block.
- `test_S_353_1_2_botcake_refusing_a_held_reply_with_a_block_sets_the_known_block_as_today`: Botcake "(#2022) … until December 11 at 3:10 AM" → until 2026-12-11 03:10; "(#10) … temporarily blocked" and "(#2022) Permission Error" → 30 min. One alert per page.
- `test_S_353_1_3_replay_super_saver_depot_dec_4_…`: 16:45:30 a 10/1893063 refusal, 16:45:32 two held answers (no block written), 16:45:35 the queued Botcake tries all send. Then a held reply every 30 s, each sent on Botcake: still no block, and **the page switches by itself** 180 s after Botcake's first send (send_failures, key `held-page_restricted`).

**S-353.2 The page switches on held failures.**
- `test_S_353_2_1_five_held_failures_in_a_row_over_3_minutes_switch_the_page_to_botcake`.
- `test_S_353_2_2_a_page_switched_on_held_failures_comes_back_by_the_probes_and_a_held_probe_restarts_the_count`: one probe sent (ok 1), the next probe held → ok 0, the probe reply itself sent on Botcake, no block; then 3 probes sent → back on the gateway (condition probe). Before, the held probe set a known block, which stopped the probes.
- `test_S_353_2_3_a_gateway_success_between_held_failures_resets_the_run`: 4 held, a final sent, 4 held → no switch, run = 4.

**S-353.3 A failed sequence step goes to Botcake.**
- `test_S_353_3_1_a_sequence_step_failing_at_meta_after_the_202_…`: three customers, after the 202: #2022/1404132, held, an unknown code. Each is sent once on Botcake with the step's text. The subscription is untouched by the fallback (same step, same due). A repeated send_status and a re-run job send nothing more. Step 2 goes out once, 10 min later, step 1 never again, and the sequences complete.
- `test_S_353_3_2_a_sequence_step_the_gateway_refused_is_sent_on_botcake_from_the_pool`: HTTP 500 in the pool → Botcake, step 2 as usual.
- `test_S_353_3_3_a_botcake_failure_leaves_the_step_failed_as_today`: Botcake fails twice (attempt 1 and the retry) → "failed on both", the gateway row stays failed, the step moved on as today.
- `test_S_353_3_4_customer_and_content_classes_and_a_last_message_older_than_24_hours_are_not_tried`: 551/1545041, 100/2018047 (the image alert still fires) and a customer last seen 23 h 59 min 30 s ago are not tried; the control (#2022 on a fourth customer) is.
- `test_S_353_3_5_a_read_timeout_on_a_sequence_step_is_sent_on_botcake_even_if_it_doubles`: no gateway retry, one Botcake send, a later send_status sends nothing more.
- `test_S_353_3_6_without_the_sequence_pool_a_step_the_gateway_refused_is_sent_on_botcake_in_the_run`: the old inline path (no pool) uses the reply path (`BotcakeOutbox::send`, sync): Botcake sends in the run, the step runs once.

**Same path, and can it double? (the edge case)**
- Same machinery as replies: `afterFailure` → `attempt`, one row per attempt (`likha-fb-<gateway row id>-<n>`), claimed in the cache and checked against the row, so two triggers for one gateway row (pool failure and a later send_status, a retried job, a repeated send_status) give one Botcake send. Tested in 3.1 and 3.5.
- The entry differs: a reply's sync failure goes to Botcake **in the run** (the flow sees Botcake's result); a sequence step from the pool goes **queued** (`SendOnBotcake`), and the step goes on with the gateway's result. The inline sequence path (no pool) is the reply path.
- **A double is possible only where it is for replies:** a read timeout (the request may have left) or a pool that died after the call (`recoverSequence` writes "Gateway did not answer (HTTP 0)", classed timeout). If the gateway did deliver, the customer gets the step twice. The sequence itself never sends a step twice because of this change: the fallback never touches the subscription.
- Botcake's attempt 2 (one retry after 60 s when attempt 1 failed for a non-block reason) exists for replies too; a Botcake attempt 1 that delivered but answered an error could double. Unchanged.

**S-353.4 The rules screen.** `test_S_353_4_the_rules_screen_shows_held_page_restricted_as_botcake_decides_and_a_saved_row_still_overrides_the_seed`: the row shows class "Botcake decides (#2022)", try yes, counts yes. A saved `failover.rule.held.page_restricted` (class page_block, try no, counts no) wins: no Botcake try, no count, and still no known block.

**S-353.5 Nothing else changes.** `test_S_353_5_inbox_sends_and_test_runs_are_still_not_resent_on_botcake` (passes on the base too: it guards behaviour that must not move). Chatblast and the broadcast pools are untouched: `finishSequence` is only the sequence kind, and `finishChatbot` / the chatblast paths do not call the failover. The 32 earlier `GatewayFailoverTest` tests and `GatewayFailoverPoolTest` pass unchanged.

Every new test except S-353.5 fails on `2b9d1a67` (13 of 13 run with the app files reverted) and passes on the branch.

## Story changes

- **S-353.3 grows one case:** a step the gateway refused or did not answer *in the sequence pool* (sync failure) also goes to Botcake. Without it, "no answer, timeout" from the spec's own list would never be tried, since those never come back as a send_status.
- **S-353.4 reading:** a saved rule that sets `held.page_restricted` to "Known page block" is honoured for try/count, but still writes no known block, per "the gateway's held answer alone never sets PageRestriction".

## Tests

| Run (Herd PHP 8.4.16) | Result |
|---|---|
| `GatewayFailoverTest` + `GatewayFailoverSequenceTest` + `GatewayFailoverPoolTest` | OK (48 tests, 325 assertions) |
| The same 3 files on Incepxion's `1a3f7f23` with `dbaa6b14` cherry-picked (scratch worktree) | OK (48 tests, 325 assertions) |
| New tests with the two app files reverted to `2b9d1a67` | 13 of 13 S-353 tests fail (S-353.5 excluded) |
| Full suite on the branch, in two processes (`-d memory_limit=-1`, no logging): `tests/Feature/Chatblast`, then everything else | **8,350 tests, 274,291 assertions: 3 failures, 19 skipped, no new failures.** Chatblast: 2,949 tests, 0 failures, 2 skipped. The rest: 5,401 tests, 3 failures, 17 skipped. The 3 are the known base failures: `ExampleTest`, `ItemTableFitScriptTest` and `SharedPagesBasePinTest` for `/owner/private` |
| `tests/Feature/Chatblast` on base `2b9d1a67`, same flags (scratch worktree) | 2,935 tests, 0 failures, 2 skipped (the branch adds the 14 new tests) |

**How the suite was run, and why in two parts.** One process for the whole suite didn't work here:
- At Herd's default `memory_limit=1024M`, the suite ran out of memory in `JntCheckerLettersTest::test_S_344_7_2_a_large_upload_takes_about_the_same_time_and_memory`.
- A first `-d memory_limit=-1` run stalled for about 3 hours with no output after 26 minutes. It was stopped. It had no event log, so the stuck test is unknown, and a second run didn't repeat it. Other test runs (mine and other workers') were on the machine at the same time.
- A second `-1` run with `--log-junit` and `--log-events-text` finished in 35 minutes, but 25 tests of `/chatbot/speed` (`ResponseSpeedTest`, `SpeedMemoryTest`, `SpeedPrecomputedTest`, `SpeedPrewarmTest`) failed with "Sequences section too large to compute now". The process had grown to 1.4 GB. All 66 tests of those four files pass alone, right after `GatewayFailoverSequenceTest`, and in the full Chatblast directory on both base and branch. So they belong to that long logged run, not to this change.

## Parity with Incepxion (`1a3f7f23`)

`git diff 2b9d1a67 1a3f7f23 -- <file>`:

| File | Same on both? |
|---|---|
| `app/Services/Chatbot/GatewayFailover.php` | yes |
| `app/Services/Chatbot/BotcakeSendQueue.php` | yes |
| `app/Services/Chatbot/PageRestriction.php` | yes |
| `tests/Feature/Chatblast/GatewayFailoverTest.php` | yes |
| `tests/Feature/Chatblast/SequenceHandoffTestCase.php` (the new test's base) | yes |
| `SendOnBotcake.php`, `ForbeastWatch.php`, `SendStatus.php`, `BotcakeOutbox.php`, `SequenceSendPool.php`, the failover screen and controller (read, not changed) | yes |
| `ChatbotSequences.php`, `FlowEngine.php` (read, not changed; the step flow the tests drive) | **differ**: Incepxion lacks the spec 315 encode wait. Not on this path; the new tests pass on `1a3f7f23` + the patch |

So `dbaa6b14` (and the comment commit) cherry-picks cleanly onto `1a3f7f23`.

## Risks and questions

1. **Load on the chatbot queue (question).** `SendOnBotcake` runs on the chatbot queue, the same queue as flow runs, and waits for the page's Botcake slot (2 per second per page). Sequence failures are many: 61,910 #2022/1404132 in 7 days on Incepxion, ~8,800 a day, and sequence steps go out in batches. A batch of failures on one busy page could keep chatbot workers busy and delay live replies. Replies already work this way, at lower volume. If that worries you, the fallback for sequence steps could go through the sequence pool's Botcake lane instead (a bigger change, past this spec's files). I did not do that.
2. **24 h check source.** The fallback uses the customer's last message in `botcake_chats` (as for replies). A customer whose only recent message came with a page transfer (`last_message_at` field) is not tried. Conservative; unchanged rule.
3. **The Botcake fallback row has no `sequence_id`/`sequence_step`** (it is recorded like a reply's fallback). "By sequence step" results count the gateway row, not the Botcake one.
4. A pool that dies after the call (`recoverSequence`) or a pool exception after `called_at` now leads to a Botcake try (classed timeout), the same as a reply that got no answer.

## Not done

- No push, merge, release commit or deploy.
- No live data checked (no server access in this job).
- Forbeast's 60-minute page hold is unchanged (out of scope).

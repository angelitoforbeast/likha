# 460 result: A slow gateway answer is not a page block

Base f6ee0b45, branch fix/460-slow-answer-not-a-block.
Code at dbf32f54, tests at 561a7c44. Not pushed, not released. No migration, no new
table, no new screen, no new setting.

## What changed

When the gateway did not answer (timeout, connect, http.5xx) and Botcake refuses the copy with a block, nothing is recorded
at once. One job per page, gateway and 60-second window then looks for a gateway delivery of the page since the failure:

- Meta refused the reply itself on the gateway too, with a page block: the block and the alert (amendment 460-1);
- a delivery found: no block, no hold, no alert (a log line "no page block, the gateway delivers");
- not found: the block and the alert, with the same text as today;
- the page already under a block: nothing.

There were **two** places that held the page, not one. Besides `knownBlock`, writing Botcake's refused row
(`BotcakeOutbox::recordRow`) restricted the page by itself when the text had "#2022". Both wait now.

## Amendment 460-1

After a review of d0631f56. Lines are in GatewayFailover.php.

| | Change | Lines | Test (after `test_S_460_`) |
|---|---|---|---|
| 1 | The reply's own page block from Meta wins over a delivery of another send. The same for the later reply of the window: the block at once, without another wait. No extra query | 476, 482, 495-499 | a1_meta_refusing_the_same_reply_…; a1_the_same_for_the_later_reply_…; a1_a_customer_side_refusal_of_the_reply_is_not_a_block_… |
| 2 | The decision reads the note and lets go of it only at the end, and only when it is still the same note | 474, 486, 491-492 | a2_a_decision_tried_again_after_an_error_…; a2_a_refusal_that_comes_while_a_decision_runs_keeps_its_note (2) |
| 3 | The decision cannot be queued: the error is reported, the window is released, the block is recorded at once | 453-459 | a3_a_decision_that_cannot_be_queued_… |
| 4 | The key of the window has the page id, not the page name. The run and probe keys are as before | 433-437, 447, 472 | a4_two_pages_with_one_name_have_their_own_decisions |
| 5 | Tests only: the upper bound of the lookup, the window's 60 seconds, its release by the decision, one decision per gateway, a late decision that finds a delivery made minutes after the failure | | a5_… (5 tests) |

Queue, query, index hint and the 60 seconds are unchanged. Of the first 12 tests, 5 failed before the change (1 twice, 2, 3,
4); the others cover behaviour that was already there. The test of a refusal during a running decision was made stricter
afterwards, because two deliberate mistakes passed it; it now has two data sets.

## Files

| File | Lines | What |
|---|---|---|
| app/Services/Chatbot/GatewayFailover.php | 116-123 | the no-answer ids, `DOUBT_SECONDS = 60`, the lookup bound, the index name |
| | 395-418 | `finish()`: a refused copy after a no-answer failure goes to `doubt()`; everything else as before |
| | 433-460 | `doubtKey()`, `doubt()`: one job per window; later refusals only leave a note in the cache (no query) |
| | 462-499 | `decide()`, `refusedByMeta()`: the decision |
| | 501-519 | `delivering()`, `deliveredSince()`: the proof |
| app/Services/Chatbot/BotcakeOutbox.php | 212-240 | `record` / `recordRow`: `$restriction = false` writes the row only |
| app/Jobs/DecidePageBlock.php | new | the delayed job, queue `chatbot` (the queue of `SendOnBotcake`), 3 tries |
| tests/Feature/Chatblast/GatewayFailoverTest.php | 944-end | 35 tests (34 methods) |
| tests/Feature/Chatblast/GatewayRepliesPoolTest.php | 407-end | 2 tests (the pool) |
| tests/Feature/Chatblast/GatewayFailoverSequenceTest.php | 258-end | 1 test (the next follow-up) |
| tests/Feature/Company/scan-allow-381.php | 9-15 | 6 reviewed entries: the company scan asks a reason for each new read (all by the reply's own id or page) |

## Cases

All 38 pass: 35 tests / 410 assertions, 2 / 16, 1 / 12. Of the first 25, 22 failed before the change; the three that passed
(6, the first of 7, 14) cover behaviour that must not change. Test names start with `test_S_460_<case>_`.

| Case | Test (after the prefix) | Result |
|---|---|---|
| 1 | the_timed_out_reply_itself_was_sent_after_all_…; a_final_sent_that_meta_took_just_before_the_site_gave_up_… | pass |
| 1, follow-ups | `test_S_460_the_next_follow_up_goes_out_when_the_gateway_delivered_the_slow_step_and_is_held_when_it_did_not` | pass |
| 2 | another_bot_send_of_the_page_through_the_gateway_was_delivered_since_no_block; the_echo_of_a_sent_reply_since_the_failure_is_proof_too | pass |
| 3 | no_gateway_delivery_since_the_failure_records_the_block_and_the_alert_after_the_wait; the_date_in_any_refusal_of_the_window_is_kept | pass |
| 4 | a_meta_2022_of_another_reply_…_records_the_block_at_once; the_timed_out_reply_itself_ends_in_a_meta_2022_…; a_page_that_really_gets_blocked_after_a_delivery_is_still_held_at_once | pass |
| 5 | deliveries_that_say_nothing_about_this_page_on_this_gateway_since_the_failure_are_not_proof (9 kinds of rows) | pass |
| 6 | 2022_10_1893063_and_held_from_the_gateway_are_recorded_at_once_as_before | pass |
| 7 | a_timeout_that_botcake_sends_or_fails_for_another_reason_is_unchanged; the_second_botcake_try_refused_with_a_block_waits_for_the_decision_too | pass |
| 8 | connect_and_http_5xx_behave_like_a_timeout | pass |
| 9 | many_timed_out_replies_of_one_page_make_one_decision_per_window_and_one_alert; a_later_refusal_in_the_window_…_gets_one_more_decision; each_page_has_its_own_decision | pass |
| 10 | a_page_already_under_a_block_when_the_decision_runs_is_left_as_it_is | pass |
| 11 | the_decision_run_twice_or_late_on_the_same_deliveries_gives_the_same_result; a5_a_late_decision_counts_a_delivery_made_minutes_after_the_failure; a_page_or_a_reply_that_no_longer_exists_is_no_error | pass |
| 12 | GatewayFailoverTest = the direct send (`attempt`); the_pools_refused_copy_…; the_pools_refused_copies_… = the pool (`fallback` / `finish`) | pass |
| 13 | the_proof_lookup_is_one_query_bound_to_the_page_and_the_time_on_an_index | pass |
| 14 | a_saved_page_block_rule_for_a_no_answer_class_still_blocks_at_once_without_a_botcake_try | pass |

Case 13, the query: page id, `sent_at` from 10 minutes before the failure to 1 hour after it, at most two runs per decision,
none on a send or on a refusal. SQLite's plan:
`SEARCH chatbot_replies USING INDEX chatbot_replies_page_id_sent_at_index (page_id=? AND sent_at>? AND sent_at<?)`. The MySQL
text has `use index (chatbot_replies_page_id_sent_at_index)`, only when that index exists. No MySQL plan was taken (no
access).

Case 14, today and kept: a no-answer class saved as "Known page block" records the block at once, with no Botcake try and no
wait. A no-answer failure saved under any other class than "No answer" also keeps today's path.

Case 11, late: a decision that runs late looks at everything delivered up to 1 hour after the failure, so it can find a
delivery that it would not have found after 60 seconds. Then there is no block. With the same deliveries the result is the
same.

**Deliberate mistakes**, each made alone in a copy of the code. Every one is caught (failing tests of the 35):

| Mistake | Fail | Mistake | Fail |
|---|---|---|---|
| the row's own "#2022" note left on | 28 | the reply's own Meta refusal not read | 1 |
| no "since the failure" bound | 7 | the later reply's own refusal not read | 1 |
| no gateway in the lookup | 2 | the note deleted before the lookup | 1 |
| the later refusal not followed | 5 | a newer note deleted | 1 |
| no upper bound of the lookup | 1 | a newer note overwritten | 1 |
| the window 600 seconds | 1 | failed dispatch: the window not released | 1 |
| the window not released by the decision | 1 | failed dispatch: no block | 1 |
| no gateway in the window's key | 1 | the page name in the key | 1 |

**Pint.** The repo has no Pint settings, and the changed files already fail Pint's default at the base (one-line ifs). They
were not reformatted. The new job file passes; scan-allow-381.php passes.

## Suite against the base

470 units, each on its own code; the base with 12 at once, the branch with 6 at once.

| | Tests | Failures | Errors | Skipped | Risky |
|---|---|---|---|---|---|
| Base f6ee0b45 | 12,114 | 13 | 6 | 30 | 2 |
| Branch dbf32f54 | 12,151 (+37) | 14 | 0 | 30 | 2 |

561a7c44 came after that run and only changes one test of GatewayFailoverTest (+1 data set). That file and the related ones
were run again on it, all pass: GatewayFailoverTest 75, GatewayRepliesPool 13, GatewayFailoverSequence 7, GatewayFailoverPool
2, QueuedJobCompat 5, SendStatusBatch 16, PageRestrictionDeadlock 6, CompanyScan 6, SendStatusCompany 5.

- In the branch run only, 3: BigBroadcast S_167_1 (4,416 of 5,000 handed out in its time), ChatbotTestTab S_091_1 and
  AstraAddressRules S_26_18 (26.2 s, limit 25 s). Other work was running on the PC. Run alone, all three pass on the branch
  and on the base.
- In both runs, 11. Three are the SiteRead race tests, which start their own PHP processes and need a `vendor/` folder in the
  worktree, so **they did not run for this branch**. The other 8: ExampleTest, ItemTableFitScript, ChatbotDataSpeed S_207_9,
  CopyValuesScreen S_343_4, CopyValuesServer S_343_3, Read395Pin (2), AstraReplayCommand S_31_3.
- In the base run only, 8: PageSettingsValuesTest A6_5 (5) and AstraOwnCheckRunTest S_347_2_8, caused by a line that the test
  setup printed in the base run (without it they pass on the base too); PageSettings4214ScriptTest 421_4_5 and
  FreezeSentinelTest (checksum records), not looked into.
- So: no new failure that stays when the test runs alone.

**Loaded code.** `composer install` failed twice here (Horizon needs `ext-pcntl`, then `ext-posix`, which Windows lacks), so
the two-try limit stopped it. The tests used an outside bootstrap instead: packages from the `vendor/` of the 458 worktree
(same composer.lock, only read), and `App\`, `Tests\`, `Database\` from this worktree only, with the other worktree's entries
removed from the class map. Loaded files from another worktree: 0 in all 470 units of the base run and of the run of dca6c37d,
and 0 in the related files on 561a7c44. The suite run of dbf32f54 used the same bootstrap without that list.

## Rulings made on the way

1. **The reply's own Meta refusal wins; a #2022 on another reply does not** (corrected by 460-1). When the unanswered reply
   itself ends in a page block from Meta, both routes refused the same message and the page is held, even if another send was
   delivered: that reply's Botcake try is already used, so nothing else would hold the page. A #2022 on a different reply in
   the same minute has its own Botcake try, which holds the page at once. The exception is a #2022 on a send that is not
   tried on Botcake (an Inbox send, a customer outside 24 hours): the page is then held at its next refused send.
2. **A later refusal gets its own wait.** If a delivery clears the first refused reply but nothing was delivered after the
   last one in the window, one more decision follows 60 seconds later. Otherwise a page blocked in the middle of the window
   would be missed.
3. **The reply's own "sent" always counts**, also when Meta took it a second before the site gave up. For other sends the
   delivery must be at or after the failure.
4. **A "partial" result and an Inbox send are not proof** (the safe side). An echo counts on a reply with a final "sent": the
   site cannot match an echo to a reply before that result.
5. **The date is kept.** If any refusal in the window says "until <date>", the block uses it.
6. Only failures that are timeout, connect or http.5xx wait. A Meta code that somebody saves under "No answer" keeps today's
   path.

## Risks

- A page that is really blocked keeps sending follow-ups for up to about 60 seconds longer, or 120 with ruling 2.
- A "sent" that arrives more than 60 seconds after the refusal, on a page with no other gateway delivery, still ends in the
  false block (case 3).
- Meta sometimes lets a send through on a restricted page. One such delivery clears a refusal after a timeout, unless Meta
  refused the reply itself; the next #2022 holds the page.
- A decision that cannot be queued records the block at once. One that is lost after it was queued (queue cleared, an old
  worker that does not know the job, three failed tries) records nothing for that refusal. Restart the workers with the
  release.
- Not covered, by the spec: once the watcher moves a page to Botcake, a normal Botcake send refused with #2022 still holds it
  at once.

## Way back

Revert dbf32f54, 30b34d4a and dca6c37d (the code; the tests are 00440427, d4b852e2 and 561a7c44, and 30b34d4a also has one
reason in scan-allow-381.php). No data to undo. Decisions still queued at that moment (one minute's worth) fail as an
unknown job and record nothing.

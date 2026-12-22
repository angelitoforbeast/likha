# 460 result: A slow gateway answer is not a page block

Base f6ee0b45, branch fix/460-slow-answer-not-a-block, code at dca6c37d. Not pushed, not released. No migration, no new
table, no new screen, no new setting.

## What changed

When the gateway did not answer (timeout, connect, http.5xx) and Botcake refuses the copy with a block, nothing is recorded
at once. One job per page, gateway and 60-second window then looks for a gateway delivery of the page since the failure:

- found: no block, no hold, no alert (a log line "no page block, the gateway delivers");
- not found: the block and the alert, with the same text as today;
- the page already under a block: nothing.

There were **two** places that held the page, not one. Besides `knownBlock`, writing Botcake's refused row
(`BotcakeOutbox::recordRow`) restricted the page by itself when the text had "#2022". Both wait now.

## Files

| File | Lines | What |
|---|---|---|
| app/Services/Chatbot/GatewayFailover.php | 116-123 | the no-answer ids, `DOUBT_SECONDS = 60`, the lookup bound, the index name |
| | 395-418 | `finish()`: a refused copy after a no-answer failure goes to `doubt()`; everything else as before |
| | 433-446 | `doubt()`: one job per window; later refusals only leave a note in the cache (no query) |
| | 448-470 | `decide()`: the decision |
| | 472-490 | `delivering()`, `deliveredSince()`: the proof |
| app/Services/Chatbot/BotcakeOutbox.php | 212-240 | `record` / `recordRow`: `$restriction = false` writes the row only |
| app/Jobs/DecidePageBlock.php | new | the delayed job, queue `chatbot` (the queue of `SendOnBotcake`), 3 tries |
| tests/Feature/Chatblast/GatewayFailoverTest.php | 944-end | 22 tests |
| tests/Feature/Chatblast/GatewayRepliesPoolTest.php | 407-end | 2 tests (the pool) |
| tests/Feature/Chatblast/GatewayFailoverSequenceTest.php | 258-end | 1 test (the next follow-up) |
| tests/Feature/Company/scan-allow-381.php | 9-15 | 6 reviewed entries: the company scan asks a reason for each new read (all by the reply's own id or page) |

## Cases

All 25 pass: 22 tests / 275 assertions, 2 / 16, 1 / 12. Before the change 22 of them failed; the three that passed (6, the
first of 7, 14) cover behaviour that must not change. Test names start with `test_S_460_<case>_`.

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
| 11 | the_decision_run_twice_or_late_gives_the_same_result (2 hours late); a_page_or_a_reply_that_no_longer_exists_is_no_error | pass |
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

The tests catch the two dangerous mistakes. In a copy of the code: with the row's own "#2022" note left on, 17 tests fail;
without the "since the failure" bound 4 fail; without the gateway filter 1 fails; without the look at the later refusal 2 fail.

## Suite against the base

Both runs: 470 units, 12 at once, each on its own code.

| | Tests | Failures | Errors | Skipped | Risky |
|---|---|---|---|---|---|
| Base f6ee0b45 | 12,114 | 13 | 6 | 30 | 2 |
| Branch dca6c37d | 12,139 (+25) | 12 | 6 | 30 | 2 |

- In the branch run only: AstraAddressRulesTest S_26_18, a time limit (29.1 s, limit 25 s) with 12 processes at once. Run
  alone it passes on both (branch 22.4 s, base 23.1 s).
- In the base run only: PageSettings4214ScriptTest 421_4_5 and FreezeSentinelTest (checksum records). Not looked into.
- The other 17 are the same tests in both runs. Of these, 9 come from the test setup below: PageSettingsValuesTest A6_5 (5)
  and AstraOwnCheckRunTest S_347_2_8 pass on both once the setup prints nothing; the three SiteRead race tests start their
  own PHP processes that need a `vendor/` folder in the worktree, so **they did not run for this branch**. The remaining 8:
  ExampleTest, ItemTableFitScript, ChatbotDataSpeed S_207_9, CopyValuesScreen S_343_4, CopyValuesServer S_343_3, Read395Pin
  (2), AstraReplayCommand S_31_3 (passes when run alone on both).
- So: no new failure.

**Loaded code.** `composer install` failed twice here (Horizon needs `ext-pcntl`, then `ext-posix`, which Windows lacks), so
the two-try limit stopped it. The tests used an outside bootstrap instead: packages from the `vendor/` of the 458 worktree
(same composer.lock, only read), and `App\`, `Tests\`, `Database\` from this worktree only, with the other worktree's entries
removed from the class map. Every process listed its loaded files: 0 from another worktree in all 470 units of both runs.

## Rulings made on the way

1. **A delivery wins over a gateway #2022 in the same minute**, the order of the spec. A page that really gets blocked is
   still held at once: the reply with the #2022 has its own Botcake try, which does not wait. The exception is a #2022 on a
   send that is not tried on Botcake (an Inbox send, a customer outside 24 hours): the page is then held at its next refused
   send.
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
- Meta sometimes lets a send through on a restricted page. One such delivery clears a refusal after a timeout; the next #2022
  holds the page.
- The decision lives in the queue. If it is lost (queue cleared, or an old worker that does not know the job), that refusal
  records nothing. Restart the workers with the release.
- Not covered, by the spec: once the watcher moves a page to Botcake, a normal Botcake send refused with #2022 still holds it
  at once.

## Way back

Revert dca6c37d (the code; its tests are 00440427). No data to undo. Decisions still queued at that moment (one minute's
worth) fail as an unknown job and record nothing.
